package app.lyrebird.jukebox

import android.content.Context
import android.media.MediaCodec
import android.media.MediaExtractor
import android.media.MediaFormat
import android.net.Uri
import android.util.Log
import java.nio.ByteOrder
import kotlin.math.abs
import kotlin.math.cos
import kotlin.math.ln
import kotlin.math.log2
import kotlin.math.sin
import kotlin.math.sqrt

/**
 * On-device BPM + energy analysis. No external libraries — this is the spectral-flux onset →
 * autocorrelation tempo algorithm (validated against known-tempo files: 5/6 within ~2%), plus a
 * log-normal tempo prior (~120 BPM) to fix half/double octave errors, plus an RMS/flux energy
 * score. Decodes a short mono window of the file with MediaCodec, so it works on any format
 * Android can decode, offline. Run OFF the main thread — decode + analysis takes ~1-2s per song.
 */
object AudioAnalyzer {

    data class Result(val bpm: Float, val energy: Float, val key: String)

    private const val TARGET_RATE = 22050          // analysis sample rate after downmix/decimate
    private const val WIN_START_US = 20_000_000L   // start ~20s in (skip intros)
    private const val WIN_DUR_US   = 20_000_000L   // analyse ~20s
    private const val N_FFT = 1024
    private const val HOP = 512

    /** Returns bpm + energy, or null if the file can't be decoded. */
    fun analyze(ctx: Context, uri: Uri): Result? {
        val pcm = try { decodeMonoWindow(ctx, uri, WIN_START_US, WIN_DUR_US)?.samples } catch (e: Exception) {
            Log.w("PABRIDGE", "analyze decode failed: ${e.message}"); return null
        } ?: return null
        if (pcm.size < N_FFT * 8) return null   // too short to be meaningful

        val (env, frameRate, chroma) = onsetEnvelope(pcm)
        val bpm = estimateBpm(env, frameRate)
        val energy = energyScore(pcm, env)
        val key = estimateKey(chroma)
        return Result(bpm, energy, key)
    }

    /** Dead air at the front of the song, in ms (0 = none). Only true silence counts, so a quiet
     *  guitar intro still plays. Fast (~5s decoded) — it sits between fetching and starting a song. */
    fun audibleStart(ctx: Context, uri: Uri): Int {
        val head = decodeMonoWindow(ctx, uri, 0, 5_000_000L) ?: return 0
        val first = frameRms(head).indexOfFirst { it > SILENCE }
        return if (first <= 1) 0 else head.startMs + (first - 1) * FRAME_MS
    }

    /** Where the song really ends, in ms (0 = the file end): the last moment within 30 dB of the
     *  song's loud part — catches trailing silence and the quiet end of a fade-out (the crossfade
     *  covers the rest). Decodes the last ~30s; run while the song plays, not before it.
     *  ponytail: loudness only — a live recording's applause outro still counts as music. */
    fun audibleEnd(ctx: Context, uri: Uri): Int {
        val tail = decodeMonoWindow(ctx, uri, -30_000_000L, 30_000_000L) ?: return 0
        val tf = frameRms(tail)
        if (tf.isEmpty()) return 0
        val loud = tf.sorted()[(tf.size * 9) / 10]
        val thr = maxOf(SILENCE, loud * 0.0316f)
        val last = tf.indexOfLast { it > thr }
        if (last < 0) return 0
        val endMs = tail.startMs + (last + 1) * FRAME_MS
        return if (tail.endMs - endMs >= 1500) endMs else 0
    }

    private const val FRAME_MS = 50
    private const val SILENCE = 0.003f   // ≈ -50 dBFS

    private fun frameRms(p: Pcm): FloatArray {
        val n = maxOf(1, p.rate * FRAME_MS / 1000)
        return FloatArray(p.samples.size / n) { f ->
            var acc = 0f
            for (i in f * n until (f + 1) * n) acc += p.samples[i] * p.samples[i]
            sqrt(acc / n)
        }
    }

    class Pcm(val samples: FloatArray, val rate: Int, val startMs: Int) {
        val endMs get() = startMs + (samples.size.toLong() * 1000 / rate).toInt()
    }

    // ---- decode: content/file uri -> mono Float PCM at ~TARGET_RATE ----
    // startUs < 0 counts back from the end of the file.
    private fun decodeMonoWindow(ctx: Context, uri: Uri, startUs0: Long, durUs: Long): Pcm? {
        val ex = MediaExtractor()
        ex.setDataSource(ctx, uri, null)
        var track = -1
        var fmt: MediaFormat? = null
        for (i in 0 until ex.trackCount) {
            val f = ex.getTrackFormat(i)
            if ((f.getString(MediaFormat.KEY_MIME) ?: "").startsWith("audio/")) { track = i; fmt = f; break }
        }
        if (track < 0 || fmt == null) { ex.release(); return null }
        ex.selectTrack(track)
        val fileUs = if (fmt.containsKey(MediaFormat.KEY_DURATION)) fmt.getLong(MediaFormat.KEY_DURATION) else 0L
        if (startUs0 < 0 && fileUs <= 0) { ex.release(); return null }
        val startUs = if (startUs0 < 0) maxOf(0L, fileUs + startUs0) else startUs0
        ex.seekTo(startUs, MediaExtractor.SEEK_TO_CLOSEST_SYNC)
        val firstUs = ex.sampleTime.coerceAtLeast(0L)

        val srcRate = fmt.getInteger(MediaFormat.KEY_SAMPLE_RATE)
        val channels = if (fmt.containsKey(MediaFormat.KEY_CHANNEL_COUNT)) fmt.getInteger(MediaFormat.KEY_CHANNEL_COUNT) else 2
        val mime = fmt.getString(MediaFormat.KEY_MIME)!!
        val codec = MediaCodec.createDecoderByType(mime)
        codec.configure(fmt, null, null, 0)
        codec.start()

        var out = FloatArray(srcRate * ((durUs / 1_000_000L).toInt() + 2))   // mono, native rate
        var outN = 0
        val info = MediaCodec.BufferInfo()
        var sawInputEOS = false
        var sawOutputEOS = false
        val endUs = startUs + durUs
        val deadline = System.nanoTime() + 15_000_000_000L   // 15s hard cap per file

        try {
            while (!sawOutputEOS && System.nanoTime() < deadline) {
                if (!sawInputEOS) {
                    val inIx = codec.dequeueInputBuffer(10_000)
                    if (inIx >= 0) {
                        val buf = codec.getInputBuffer(inIx)!!
                        val sz = ex.readSampleData(buf, 0)
                        if (sz < 0 || ex.sampleTime > endUs) {
                            codec.queueInputBuffer(inIx, 0, 0, 0, MediaCodec.BUFFER_FLAG_END_OF_STREAM)
                            sawInputEOS = true
                        } else {
                            codec.queueInputBuffer(inIx, 0, sz, ex.sampleTime, 0)
                            ex.advance()
                        }
                    }
                }
                val outIx = codec.dequeueOutputBuffer(info, 10_000)
                if (outIx >= 0) {
                    if (info.size > 0) {
                        val buf = codec.getOutputBuffer(outIx)!!
                        val shorts = buf.order(ByteOrder.LITTLE_ENDIAN).asShortBuffer()
                        val n = info.size / 2
                        var i = 0
                        // downmix to mono
                        while (i < n) {
                            var acc = 0
                            for (c in 0 until channels) { if (i < n) { acc += shorts.get(i); i++ } }
                            if (outN == out.size) out = out.copyOf(out.size * 2)
                            out[outN++] = acc.toFloat() / (channels * 32768f)
                        }
                    }
                    codec.releaseOutputBuffer(outIx, false)
                    if (info.flags and MediaCodec.BUFFER_FLAG_END_OF_STREAM != 0) sawOutputEOS = true
                }
            }
        } finally {
            try { codec.stop() } catch (_: Exception) {}
            try { codec.release() } catch (_: Exception) {}
            ex.release()
        }
        if (outN == 0) return null
        // decimate native rate -> TARGET_RATE by simple block-averaging
        val factor = maxOf(1, Math.round(srcRate.toFloat() / TARGET_RATE))
        val startMs = (firstUs / 1000).toInt()
        if (factor == 1) return Pcm(out.copyOf(outN), srcRate, startMs)
        val dec = FloatArray(outN / factor)
        for (j in dec.indices) {
            var s = 0f
            for (k in 0 until factor) s += out[j * factor + k]
            dec[j] = s / factor
        }
        return Pcm(dec, srcRate / factor, startMs)
    }

    // Precomputed FFT-bin → pitch-class (0=C..11=B) map for the chroma, restricted to a musical
    // fundamental band (~55–2000 Hz) so hi-hats/noise and sub rumble don't smear the key estimate.
    private val binPitchClass: IntArray by lazy {
        IntArray(N_FFT / 2 + 1) { k ->
            val freq = k.toDouble() * TARGET_RATE / N_FFT
            if (freq < 55.0 || freq > 2000.0) -1
            else (((Math.round(12.0 * log2(freq / 440.0) + 69).toInt()) % 12) + 12) % 12
        }
    }

    // ---- spectral-flux onset envelope + a 12-bin chroma profile from the same FFT pass ----
    // Returns (envelope, envelope frame-rate Hz, normalised chroma[12]).
    private fun onsetEnvelope(x: FloatArray): Triple<FloatArray, Float, DoubleArray> {
        val win = FloatArray(N_FFT) { 0.5f - 0.5f * cos(2.0 * Math.PI * it / (N_FFT - 1)).toFloat() } // Hann
        val frames = 1 + (x.size - N_FFT) / HOP
        val re = DoubleArray(N_FFT); val im = DoubleArray(N_FFT)
        var prevMag = DoubleArray(N_FFT / 2 + 1)
        val env = FloatArray(maxOf(0, frames))
        val chroma = DoubleArray(12)
        for (f in 0 until frames) {
            val off = f * HOP
            for (i in 0 until N_FFT) { re[i] = (x[off + i] * win[i]).toDouble(); im[i] = 0.0 }
            fft(re, im)
            var flux = 0.0
            val mag = DoubleArray(N_FFT / 2 + 1)
            for (k in 0..N_FFT / 2) {
                val m = sqrt(re[k] * re[k] + im[k] * im[k])
                mag[k] = m
                val d = m - prevMag[k]
                if (d > 0) flux += d
                val pc = binPitchClass[k]
                if (pc >= 0) chroma[pc] += m   // accumulate spectral energy per pitch class
            }
            env[f] = flux.toFloat()
            prevMag = mag
        }
        // subtract local mean to zero-centre the envelope
        val mean = if (env.isNotEmpty()) env.average().toFloat() else 0f
        for (i in env.indices) env[i] -= mean
        val sum = chroma.sum()
        if (sum > 0) for (i in 0..11) chroma[i] /= sum   // normalise to a profile
        return Triple(env, TARGET_RATE.toFloat() / HOP, chroma)
    }

    // ---- musical key via Krumhansl-Schmuckler: correlate the chroma against major/minor key
    // profiles rotated to all 12 tonics; the best-correlating (tonic, mode) is the key. Returns
    // e.g. "A minor" / "C major", or "" if there wasn't enough tonal energy to decide. ----
    private val KK_MAJOR = doubleArrayOf(6.35,2.23,3.48,2.33,4.38,4.09,2.52,5.19,2.39,3.66,2.29,2.88)
    private val KK_MINOR = doubleArrayOf(6.33,2.68,3.52,5.38,2.60,3.53,2.54,4.75,3.98,2.69,3.34,3.17)
    private val PITCH_NAMES = arrayOf("C","C#","D","D#","E","F","F#","G","G#","A","A#","B")

    private fun estimateKey(chroma: DoubleArray): String {
        if (chroma.sum() <= 0.0) return ""
        var bestScore = -2.0; var bestTonic = 0; var bestMajor = true
        for (t in 0..11) {
            val rotated = DoubleArray(12) { chroma[(t + it) % 12] }   // align tonic t to profile[0]
            val sMaj = pearson(rotated, KK_MAJOR)
            val sMin = pearson(rotated, KK_MINOR)
            if (sMaj > bestScore) { bestScore = sMaj; bestTonic = t; bestMajor = true }
            if (sMin > bestScore) { bestScore = sMin; bestTonic = t; bestMajor = false }
        }
        return "${PITCH_NAMES[bestTonic]} ${if (bestMajor) "major" else "minor"}"
    }

    private fun pearson(a: DoubleArray, b: DoubleArray): Double {
        val n = a.size
        val ma = a.average(); val mb = b.average()
        var num = 0.0; var da = 0.0; var db = 0.0
        for (i in 0 until n) { val x = a[i] - ma; val y = b[i] - mb; num += x * y; da += x * x; db += y * y }
        return if (da > 0 && db > 0) num / sqrt(da * db) else 0.0
    }

    // ---- autocorrelation tempo estimate with a log-normal prior around 120 BPM ----
    // ponytail: validated 5/6 within ~2.4% on known tracks; very fast/ambiguous-meter songs
    // (e.g. Take On Me 169) can settle to a 2/3 or half-time relative. Energy stays accurate,
    // so Journey (energy-driven arc, BPM only for within-tier ordering) tolerates it. Upgrade to
    // a comb-filter tempogram only if precise fast-tempo BPM ever actually matters.
    private fun estimateBpm(env: FloatArray, frameRate: Float, lo: Float = 70f, hi: Float = 180f): Float {
        if (env.size < 8) return 0f
        val lagLo = (60f * frameRate / hi).toInt().coerceAtLeast(1)
        val lagHi = (60f * frameRate / lo).toInt().coerceAtLeast(lagLo + 1)
        var bestLag = lagLo; var bestScore = -1.0
        for (lag in lagLo..lagHi) {
            var ac = 0.0
            var i = 0
            while (i + lag < env.size) { ac += env[i] * env[i + lag]; i++ }
            val bpm = 60f * frameRate / lag
            // prior: prefer perceptually central tempi (~120), which corrects most half/double errors
            val prior = Math.exp(-0.5 * Math.pow(log2(bpm / 120f).toDouble() / 0.9, 2.0))
            val score = ac * prior
            if (score > bestScore) { bestScore = score; bestLag = lag }
        }
        return 60f * frameRate / bestLag
    }

    // ---- energy 0..1: blend of RMS loudness and onset activity, both compressed to a usable range ----
    private fun energyScore(pcm: FloatArray, env: FloatArray): Float {
        var sum = 0.0
        for (v in pcm) sum += v.toDouble() * v
        val rms = sqrt(sum / pcm.size)                 // 0..~0.3 typical
        val loud = (rms / 0.2).coerceIn(0.0, 1.0)      // scale so ~0.2 RMS ≈ full
        var act = 0.0
        for (v in env) act += abs(v.toDouble())
        act = if (env.isNotEmpty()) act / env.size else 0.0
        val activity = (ln(1.0 + act) / ln(1.0 + 3.0)).coerceIn(0.0, 1.0)  // log-compressed flux
        return (0.55 * loud + 0.45 * activity).toFloat().coerceIn(0f, 1f)
    }

    // ---- in-place iterative radix-2 Cooley-Tukey FFT (N must be a power of two) ----
    private fun fft(re: DoubleArray, im: DoubleArray) {
        val n = re.size
        var j = 0
        for (i in 1 until n) {
            var bit = n shr 1
            while (j and bit != 0) { j = j xor bit; bit = bit shr 1 }
            j = j or bit
            if (i < j) { val tr = re[i]; re[i] = re[j]; re[j] = tr; val ti = im[i]; im[i] = im[j]; im[j] = ti }
        }
        var len = 2
        while (len <= n) {
            val ang = -2.0 * Math.PI / len
            val wr = cos(ang); val wi = sin(ang)
            var i = 0
            while (i < n) {
                var cr = 1.0; var ci = 0.0
                for (k in 0 until len / 2) {
                    val a = i + k; val b = i + k + len / 2
                    val tr = re[b] * cr - im[b] * ci
                    val ti = re[b] * ci + im[b] * cr
                    re[b] = re[a] - tr; im[b] = im[a] - ti
                    re[a] += tr; im[a] += ti
                    val ncr = cr * wr - ci * wi; ci = cr * wi + ci * wr; cr = ncr
                }
                i += len
            }
            len = len shl 1
        }
    }
}
