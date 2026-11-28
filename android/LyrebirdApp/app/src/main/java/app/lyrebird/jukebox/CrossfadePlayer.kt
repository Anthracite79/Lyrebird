package app.lyrebird.jukebox

import android.content.Context
import android.media.AudioAttributes
import android.media.AudioManager
import android.media.MediaPlayer
import android.media.audiofx.LoudnessEnhancer
import android.net.Uri
import android.os.Handler
import android.os.Looper
import android.util.Log

/**
 * Self-contained crossfading player. We own playback entirely — nothing else ever decides the
 * next track. play() fades the current song out while the new one fades in (two MediaPlayers).
 * A position watcher fires onNeedNext ~leadMs before the current song ends, which is when the
 * service fetches the next voted song and calls play() again — producing the crossfade.
 * All MediaPlayer calls happen on the main thread (callers post here).
 */
class CrossfadePlayer(private val ctx: Context) {
    private val main = Handler(Looper.getMainLooper())
    private var current: MediaPlayer? = null
    private var fade: Runnable? = null
    private var watcher: Runnable? = null
    private var needNextFired = false
    // Where the current song's music really ends (ms), from AudioAnalyzer.audibleBounds; 0 = file end.
    private var currentEnd = 0
    private var currentUri: Uri? = null

    /** Set where [uri]'s music really ends, once the background check finishes (ignored if a
     *  different song is playing by then). Call on the main thread. */
    fun setAudibleEnd(uri: Uri, endMs: Int) { if (uri == currentUri) currentEnd = endMs }
    // Every MediaPlayer we've created and not yet released — so stop() tears down ALL of them,
    // including a track caught mid-crossfade (a partially-faded 'old' player). Tracking only
    // 'current' once let a half-faded track keep playing quietly forever after stop().
    private val players = java.util.Collections.synchronizedSet(HashSet<MediaPlayer>())
    @Volatile private var stopped = false

    @Volatile var crossfadeMs = 12000
    @Volatile var leadMs = 12000
    @Volatile private var ducked = false

    // Automatic volume leveling: all tracks share one audio session so a single LoudnessEnhancer
    // (a dynamic compressor) lifts quieter songs toward a consistent loudness with clip protection.
    // Set per play by the service; ~7 dB target is a good party default.
    @Volatile var leveling = true
    @Volatile var levelGainMb = 700
    private val am = ctx.getSystemService(Context.AUDIO_SERVICE) as AudioManager
    private val sessionId = try { am.generateAudioSessionId() } catch (e: Exception) { AudioManager.ERROR }
    private var enhancer: LoudnessEnhancer? = null

    /** Fired once, ~leadMs before the current track ends: time to fetch + start the next song. */
    var onNeedNext: (() -> Unit)? = null
    /** Fired when a track ends and nothing was queued to crossfade into it (queue ran dry). */
    var onIdle: (() -> Unit)? = null

    private val attrs = AudioAttributes.Builder()
        .setUsage(AudioAttributes.USAGE_MEDIA)
        .setContentType(AudioAttributes.CONTENT_TYPE_MUSIC).build()

    fun isPlaying(): Boolean = try { current?.isPlaying == true } catch (e: Exception) { false }

    /** Start playback of [uri], crossfading from whatever is currently playing. onStarted gets
     *  the track duration in ms once it begins. [startMs] skips dead air at the front. */
    fun play(uri: Uri, startMs: Int = 0, onStarted: (Int) -> Unit) {
        stopped = false
        val next = MediaPlayer()
        players.add(next)
        try {
            if (sessionId > 0) next.audioSessionId = sessionId   // must be set before setDataSource
            next.setAudioAttributes(attrs)
            next.setDataSource(ctx, uri)
        } catch (e: Exception) {
            Log.e("PABRIDGE", "player setDataSource failed for $uri", e)
            discard(next)
            // If nothing else is already playing (starting fresh, or resuming from idle), a bad/
            // missing file here would otherwise stall the party in total silence with no retry —
            // auto-skip to try a different song, same as the async OnErrorListener path below.
            // If something IS still playing (a crossfade attempt failed), leave it alone: it keeps
            // playing to its own natural end and the normal idle/ticker cycle recovers from there.
            if (current == null) main.post { onNeedNext?.invoke() }
            return
        }
        val target = if (ducked) DUCK else 1f
        next.setVolume(0f, 0f)
        next.setOnPreparedListener { mp ->
            if (stopped) { discard(mp); return@setOnPreparedListener }   // stopped mid-prepare — don't start
            if (startMs > 0) runCatching { mp.seekTo(startMs) }
            runCatching { mp.start() }
            applyLeveling()
            val old = current
            current = mp
            currentEnd = 0
            currentUri = uri
            needNextFired = false
            startFade(old, mp, target)
            startWatcher()
            onStarted(try { mp.duration } catch (e: Exception) { 0 })
        }
        next.setOnCompletionListener { mp ->
            // Fires only for a track that played to its natural end without a crossfade replacing
            // it (queue dry). If a crossfade already swapped current, mp !== current → ignore.
            if (mp === current) {
                stopWatcher()
                current = null
                discard(mp)
                main.post { onIdle?.invoke() }
            } else discard(mp)
        }
        next.setOnErrorListener { mp, what, extra ->
            Log.e("PABRIDGE", "player error what=$what extra=$extra uri=$uri")
            val wasCurrent = mp === current
            if (wasCurrent) current = null
            discard(mp)
            if (wasCurrent) main.post { onNeedNext?.invoke() }   // skip the bad file, try next
            true
        }
        runCatching { next.prepareAsync() }
    }

    /** Jump the current track to just before the crossfade point (test aid): the watcher then
     *  fires onNeedNext within ~2s and the crossfade to the next voted song begins. */
    fun seekToLead() {
        val mp = current ?: return
        try {
            val dur = end(mp)
            if (dur > 0) { mp.seekTo((dur - leadMs - 2000).coerceAtLeast(0)); needNextFired = false }
        } catch (e: Exception) { /* ignore */ }
    }

    /** Jump the current track to its final [secs] seconds (DJ aid — lets a song wind down fast). */
    fun seekToEndSeconds(secs: Int) {
        val mp = current ?: return
        try {
            val dur = end(mp)
            if (dur > 0) { mp.seekTo((dur - secs * 1000).coerceAtLeast(0)); needNextFired = false }
        } catch (e: Exception) { /* ignore */ }
    }

    /** Attach/refresh the shared-session loudness leveler. Called when a track starts and whenever
     *  the setting changes. Fails soft — some devices/sessions don't support the effect. */
    fun applyLeveling() {
        if (sessionId <= 0) return
        try {
            if (enhancer == null) enhancer = LoudnessEnhancer(sessionId)
            enhancer?.let { it.setTargetGain(levelGainMb); it.enabled = leveling }
        } catch (e: Exception) { Log.e("PABRIDGE", "loudness leveling unavailable", e) }
    }

    /** Band's on: fade whatever is playing down to nothing over [ms], then stop everything. */
    fun fadeOutAndStop(ms: Int) {
        val mp = current ?: run { stop(); return }
        stopWatcher()
        fade?.let { main.removeCallbacks(it) }
        val steps = 40
        val stepMs = (ms / steps).coerceAtLeast(20).toLong()
        val from = if (ducked) DUCK else 1f
        var i = 0
        val r = object : Runnable {
            override fun run() {
                i++
                val v = from * (1f - i.toFloat() / steps).coerceIn(0f, 1f)
                runCatching { mp.setVolume(v, v) }
                if (i < steps) main.postDelayed(this, stepMs) else stop()
            }
        }
        fade = r
        main.postDelayed(r, stepMs)
    }

    /** Immediately silence + free a player and forget it. reset() before release() halts audio at once. */
    private fun discard(mp: MediaPlayer) {
        players.remove(mp)
        runCatching { mp.reset() }
        runCatching { mp.release() }
    }

    fun stop() {
        stopped = true
        stopWatcher()
        fade?.let { main.removeCallbacks(it) }; fade = null
        // Release EVERY player we own, not just current — this is what kills a mid-crossfade track.
        synchronized(players) { players.toList() }.forEach { discard(it) }
        current = null
        runCatching { enhancer?.release() }; enhancer = null
    }

    private fun startFade(old: MediaPlayer?, new: MediaPlayer, target: Float) {
        fade?.let { main.removeCallbacks(it) }
        if (old == null) { runCatching { new.setVolume(target, target) }; return }
        val steps = 40
        val stepMs = (crossfadeMs / steps).coerceAtLeast(20).toLong()
        var i = 0
        val r = object : Runnable {
            override fun run() {
                i++
                val f = (i.toFloat() / steps).coerceIn(0f, 1f)
                runCatching { new.setVolume(f * target, f * target) }
                runCatching { old.setVolume((1f - f) * target, (1f - f) * target) }
                if (i < steps) main.postDelayed(this, stepMs)
                else discard(old)
            }
        }
        fade = r
        main.postDelayed(r, stepMs)
    }

    private fun startWatcher() {
        stopWatcher()
        val r = object : Runnable {
            override fun run() {
                val mp = current
                if (mp != null) {
                    val dur = end(mp)
                    val pos = try { mp.currentPosition } catch (e: Exception) { 0 }
                    if (dur > 0 && !needNextFired && dur - pos <= leadMs) {
                        needNextFired = true
                        main.post { onNeedNext?.invoke() }
                    }
                }
                main.postDelayed(this, 500)
            }
        }
        watcher = r
        main.postDelayed(r, 500)
    }

    /** The current song's audible end, falling back to the file's length. */
    private fun end(mp: MediaPlayer): Int {
        val d = try { mp.duration } catch (e: Exception) { 0 }
        return if (currentEnd in 1 until d) currentEnd else d
    }

    private fun stopWatcher() { watcher?.let { main.removeCallbacks(it) }; watcher = null }

    companion object { private const val DUCK = 0.15f }
}
