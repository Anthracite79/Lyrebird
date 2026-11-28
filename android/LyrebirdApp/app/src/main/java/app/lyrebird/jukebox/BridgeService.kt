package app.lyrebird.jukebox

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.Service
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.provider.DocumentsContract
import android.util.Log
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.util.concurrent.Executors

/**
 * Always-on bridge. Plays the crowd's voted songs through its own crossfading player (no external
 * player is involved, so nothing else can decide the next track). Reports the real now-playing
 * back and surfaces the cued count. Audio routes to whatever output is active — pair a Bluetooth
 * speaker and it plays there automatically.
 */
class BridgeService : Service() {

    companion object {
        const val ACTION_LOG = "app.lyrebird.jukebox.LOG"
        @Volatile var running = false
    }

    private val exec = Executors.newSingleThreadExecutor()
    private val main = Handler(Looper.getMainLooper())
    private var heartbeat: Runnable? = null
    private var ticker: Runnable? = null

    private lateinit var player: CrossfadePlayer

    private var serverUrl = ""
    private var apiKey = ""
    private var nextActionAllowedMs = 0L
    @Volatile private var cuedCount = -1
    @Volatile private var analyzing = false
    private var liveWake: android.os.PowerManager.WakeLock? = null

    // ---- Offline autopilot: if the server can't be reached, keep the party going from the phone's
    // own scanned folders (no network at all) until it comes back. Never a gap. ----
    data class LocalTrack(val uri: Uri, val title: String, val artist: String)
    @Volatile private var offline = false          // currently playing from the local pool?
    @Volatile private var localPool: List<LocalTrack> = emptyList()
    private var lastLocalIx = -1
    private var fetchFails = 0                      // consecutive server-contact failures
    private val OFFLINE_AFTER_FAILS = 2            // switch to local playback after this many in a row

    override fun onCreate() {
        super.onCreate()
        Net.init(this)
        val defaultHandler = Thread.getDefaultUncaughtExceptionHandler()
        Thread.setDefaultUncaughtExceptionHandler { thread, ex ->
            Log.e("PABRIDGE", "FATAL uncaught exception on ${thread.name}", ex)
            defaultHandler?.uncaughtException(thread, ex)
        }
        player = CrossfadePlayer(this)
        player.onNeedNext = { if (isLive() && !bandOn()) exec.execute { fetchNextAndPlay() } }
        player.onIdle = { log("Queue empty — waiting for votes"); notifyNow("—") }
        startForeground(1, buildNotification("Starting…"))
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val p = getSharedPreferences("cfg", MODE_PRIVATE)
        serverUrl = (p.getString("url", "") ?: "").trimEnd('/')
        apiKey = p.getString("key", "") ?: ""
        when (intent?.getStringExtra("cmd")) {
            "play_now"   -> { endBandIfOn(); log("Manual: playing the top voted song now"); exec.execute { fetchNextAndPlay() }; return START_STICKY }
            "band"       -> {
                if (bandOn()) {
                    log("Band on — fading the music out")
                    main.post { player.fadeOutAndStop(8000) }
                    exec.execute { runCatching { postJson("band", "{\"on\":1}") } }
                } else {
                    log("Break — music back on")
                    exec.execute { runCatching { postJson("band", "{\"on\":0}") }; fetchNextAndPlay() }
                }
                return START_STICKY
            }
            "skip"       -> { log("Skip → next voted song"); exec.execute { fetchNextAndPlay() }; return START_STICKY }
            "seek_xfade" -> { main.post { player.seekToLead() }; return START_STICKY }
            "seek_end"   -> { log("Jumping to the last 10 seconds"); main.post { player.seekToEndSeconds(10) }; return START_STICKY }
            "analyze"      -> { startLibraryAnalysis(); return START_STICKY }
            "stop_analyze" -> { analyzing = false; log("Stopping library analysis after this song…"); return START_STICKY }
        }
        running = true
        // Hold a partial wake lock while live so the crossfade watcher + heartbeat timers keep firing
        // with the screen off / in doze — otherwise Samsung sleeps the CPU and songs stop advancing
        // mid-event (the classic "it went silent" failure). Released in onDestroy.
        if (liveWake == null) {
            val pm = getSystemService(Context.POWER_SERVICE) as android.os.PowerManager
            liveWake = pm.newWakeLock(android.os.PowerManager.PARTIAL_WAKE_LOCK, "jukebox:bridge").also { it.acquire() }
        }
        log("Bridge started → $serverUrl")
        buildLocalPool()   // cache local songs so offline autopilot is ready if the network drops
        startHeartbeat()
        startTicker()
        return START_STICKY
    }

    private fun startTicker() {
        ticker?.let { main.removeCallbacks(it) }
        val r = object : Runnable {
            override fun run() {
                val now = System.currentTimeMillis()
                // While nothing is playing (startup, or the queue went dry), poll for a winner and
                // start it. Once playing, the player's own watcher handles the crossfade to the next.
                if (isLive() && !bandOn() && !player.isPlaying() && now >= nextActionAllowedMs) {
                    nextActionAllowedMs = now + 5000L
                    exec.execute { fetchNextAndPlay() }
                }
                main.postDelayed(this, 4000)
            }
        }
        ticker = r
        main.postDelayed(r, 3000)
    }

    private fun isLive() = getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("live", false)
    /** Band on stage: music held, guests vote for the break. Set by the app's Band on / Break button. */
    private fun bandOn() = getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("bandOn", false)
    private fun endBandIfOn() {
        if (!bandOn()) return
        getSharedPreferences("cfg", MODE_PRIVATE).edit().putBoolean("bandOn", false).apply()
        exec.execute { runCatching { postJson("band", "{\"on\":0}") } }
    }

    /** Fetch the top voted song and play it (crossfading from the current one). If the server can't
     *  be reached repeatedly, fall back to the local pool so the music never stops. */
    private fun fetchNextAndPlay(): Boolean {
        val song: JSONObject?
        try {
            song = JSONObject(httpGet("$serverUrl/api.php?a=next")).optJSONObject("song")
            // Contact succeeded → we're online. If we were in offline autopilot, announce the recovery.
            if (offline) { offline = false; log("Back online — resuming the crowd's votes") }
            fetchFails = 0
        } catch (e: Exception) {
            fetchFails++
            log("fetch error (${fetchFails}): ${e.message}")
            // After a couple of consecutive failures, keep the party alive from the phone's own folders.
            if (fetchFails >= OFFLINE_AFTER_FAILS && localPool.isNotEmpty()) { playLocalRandom(); return true }
            return false
        }
        if (song == null) { log("No winner — nothing to play"); return false }
        val title = song.optString("title", "?")
        val artist = song.optString("artist", "")
        val ref = song.optString("pa_ref", "")
        val uri = refToUri(ref)
        if (uri == null) { log("Winner \"$title\" — bad/missing file ref, skipped"); return false }
        val prefs = getSharedPreferences("cfg", MODE_PRIVATE)
        val xfMax = prefs.getInt("crossfadeSec", 6)
        val level = prefs.getBoolean("levelVolume", true)
        // Adaptive crossfade: the server sends a 0..1 "blend" = how smoothly this song follows the
        // last one (key + tempo). Smooth pairs get a long luxurious fade; deliberate jumps get a
        // short, punchy cut. No hint (chart mode / unanalysed) → the configured fade.
        val blend = if (song.isNull("blend")) -1.0 else song.optDouble("blend", -1.0)
        val xf = if (blend >= 0) (3.0 + blend * (xfMax - 3).coerceAtLeast(0)).toInt().coerceIn(2, xfMax) else xfMax
        val startMs = startTrim(uri)
        main.post {
            player.crossfadeMs = xf * 1000
            player.leadMs = maxOf(xf, 1) * 1000
            player.leveling = level
            player.play(uri, startMs) { durMs ->
                log("Playing \"$title\" — $artist (${durMs / 1000}s, ${xf}s crossfade)" + if (startMs >= 1000) " · skipped ${startMs / 1000}s of silence" else "")
                trimEndLater(uri, durMs, title)
                notifyNow("$title — $artist")
                exec.execute { runCatching { postJson("now_playing", "{\"pa_ref\":${JSONObject.quote(ref)}}") } }
            }
        }
        return true
    }

    // Dead air at each end of a song, cached (a file's silence never changes). Any failure = 0,
    // which plays the whole file exactly as before.
    private val headCache = java.util.concurrent.ConcurrentHashMap<String, Int>()
    private val tailCache = java.util.concurrent.ConcurrentHashMap<String, Int>()
    private val trimExec = Executors.newSingleThreadExecutor()
    private fun startTrim(uri: Uri): Int = headCache.getOrPut(uri.toString()) {
        try { AudioAnalyzer.audibleStart(this, uri) } catch (e: Exception) { 0 }
    }

    /** Once [uri] is playing, find where its music really ends and move the crossfade there. */
    private fun trimEndLater(uri: Uri, durMs: Int, label: String) = trimExec.execute {
        val end = tailCache.getOrPut(uri.toString()) {
            try { AudioAnalyzer.audibleEnd(this, uri) } catch (e: Exception) { 0 }
        }
        if (end in 1 until durMs) {
            main.post { player.setAudibleEnd(uri, end) }
            log("\"$label\" really ends ${(durMs - end) / 1000}s early — crossfading there")
        }
    }

    /** Offline autopilot: play a random track straight from the phone's scanned folders, crossfading
     *  like normal. Used only when the server is unreachable — the same watcher fires onNeedNext near
     *  the end, which retries the server first (recovering automatically) and falls back here again if
     *  it's still down. Configured crossfade (no blend hint offline). */
    private fun playLocalRandom() {
        val held = getSharedPreferences("cfg", MODE_PRIVATE).getStringSet("heldRefs", emptySet()) ?: emptySet()
        val pool = if (held.isEmpty()) localPool else localPool.filter { it.uri.toString() !in held }   // never the Song bank
        if (pool.isEmpty()) { log("Offline and no local songs scanned — cannot autopilot"); return }
        if (!offline) { offline = true; log("Server unreachable — offline autopilot from your folders") }
        var ix = (Math.random() * pool.size).toInt().coerceIn(0, pool.size - 1)
        if (pool.size > 1 && ix == lastLocalIx) ix = (ix + 1) % pool.size
        lastLocalIx = ix
        val t = pool[ix]
        val prefs = getSharedPreferences("cfg", MODE_PRIVATE)
        val xf = prefs.getInt("crossfadeSec", 6).coerceAtLeast(2)
        val level = prefs.getBoolean("levelVolume", true)
        val startMs = startTrim(t.uri)
        main.post {
            player.crossfadeMs = xf * 1000
            player.leadMs = maxOf(xf, 1) * 1000
            player.leveling = level
            player.play(t.uri, startMs) { durMs ->
                trimEndLater(t.uri, durMs, t.title)
                log("Playing (offline) \"${t.title}\" — ${t.artist} (${durMs / 1000}s)")
                notifyNow("(offline) ${t.title} — ${t.artist}")
            }
        }
    }

    /** Walk the SAF folder tree(s) the user picked (stored in prefs "folders") and cache every audio
     *  file as a LocalTrack. Runs once on go-live in the background so offline autopilot is ready the
     *  instant the network drops — no scan needed at the moment of failure. */
    private fun buildLocalPool() {
        val folders = getSharedPreferences("cfg", MODE_PRIVATE).getStringSet("folders", emptySet()) ?: emptySet()
        if (folders.isEmpty()) return
        Thread {
            val out = ArrayList<LocalTrack>()
            for (f in folders) {
                try {
                    val tree = Uri.parse(f)
                    val rootId = DocumentsContract.getTreeDocumentId(tree)
                    collectAudio(tree, rootId, out)
                } catch (_: Exception) { /* skip a folder we lost access to */ }
            }
            localPool = out
            log("Offline backup ready: ${out.size} local songs")
        }.start()
    }

    private fun collectAudio(tree: Uri, docId: String, out: ArrayList<LocalTrack>) {
        val children = DocumentsContract.buildChildDocumentsUriUsingTree(tree, docId)
        contentResolver.query(children, arrayOf(
            DocumentsContract.Document.COLUMN_DOCUMENT_ID,
            DocumentsContract.Document.COLUMN_DISPLAY_NAME,
            DocumentsContract.Document.COLUMN_MIME_TYPE), null, null, null)?.use { c ->
            while (c.moveToNext()) {
                val id = c.getString(0); val name = c.getString(1) ?: ""; val mime = c.getString(2) ?: ""
                if (name.startsWith(".")) continue
                if (mime == DocumentsContract.Document.MIME_TYPE_DIR) {
                    collectAudio(tree, id, out)
                } else if (Regex("\\.(mp3|m4a|aac|flac|wav|ogg|opus)$", RegexOption.IGNORE_CASE).containsMatchIn(name)) {
                    var n = name.substringBeforeLast('.').replace(Regex("\\s*\\(\\d{4}\\)\\s*$"), "").trim()
                    val idx = n.indexOf(" - ")
                    val (artist, title) = if (idx >= 0) n.substring(0, idx).trim() to n.substring(idx + 3).trim() else "" to n
                    out.add(LocalTrack(DocumentsContract.buildDocumentUriUsingTree(tree, id), title, artist))
                }
            }
        }
    }

    /** The server stores each song's file reference (a SAF document URI, or a plain path). */
    private fun refToUri(ref: String): Uri? {
        if (ref.isBlank()) return null
        return try {
            if (ref.startsWith("content://") || ref.startsWith("file://")) Uri.parse(ref)
            else Uri.fromFile(java.io.File(ref))
        } catch (e: Exception) { null }
    }

    private fun startHeartbeat() {
        heartbeat?.let { main.removeCallbacks(it) }
        val r = object : Runnable {
            override fun run() {
                exec.execute {
                    try {
                        val j = JSONObject(httpGet("$serverUrl/api.php?a=heartbeat"))
                        fetchFails = 0   // server answered — a recovered blip shouldn't trip offline mode
                        val cued = j.optInt("cued", cuedCount)
                        if (cued != cuedCount) {
                            cuedCount = cued
                            sendBroadcast(Intent(ACTION_LOG).setPackage(packageName).putExtra("cued", cued))
                            main.post { notif("$cued cued") }
                        }
                        // The tablet's Band on / Break is the truth: if a tap didn't reach the server, say it again.
                        val band = bandOn()
                        if ((j.optInt("band_on", 0) == 1) != band) runCatching { postJson("band", "{\"on\":${if (band) 1 else 0}}") }
                        analyzeBpmTodo(j.optJSONArray("bpm_todo"))
                    } catch (_: Exception) { /* keep looping */ }
                }
                main.postDelayed(this, 15000)
            }
        }
        heartbeat = r
        main.post(r)
    }

    // Analyse a couple of the server's "needs BPM" songs per heartbeat (each ~3s; drip-feeds so we
    // only ever analyse the handful the crowd actually voted for, never the whole library). On any
    // failure we still report a neutral fallback (bpm 0, energy 0.5) so a bad file isn't retried
    // every heartbeat forever — it just sits arc-neutral in Journey mode.
    private fun analyzeBpmTodo(todo: org.json.JSONArray?) {
        if (todo == null) return
        var done = 0
        var i = 0
        while (i < todo.length() && done < 2) {
            val t = todo.optJSONObject(i); i++
            val id = t?.optInt("id", -1) ?: -1
            val ref = t?.optString("pa_ref") ?: ""
            if (id < 0) continue
            val uri = refToUri(ref)
            val res = if (uri != null) try { AudioAnalyzer.analyze(this, uri) } catch (_: Exception) { null } else null
            postAnalysis(id, res)
            done++
        }
    }

    /** POST one song's analysis. On a failed decode (res null) we still report a neutral fallback
     *  (bpm 0, energy 0.5, key "") so the song isn't retried forever. */
    private fun postAnalysis(id: Int, res: AudioAnalyzer.Result?) {
        val bpm = res?.bpm ?: 0f
        val energy = res?.energy ?: 0.5f
        val key = res?.key ?: ""
        runCatching {
            postJson("set_bpm", "{\"id\":$id,\"bpm\":$bpm,\"energy\":$energy,\"key\":${JSONObject.quote(key)}}")
        }
    }

    /** Whole-library analysis: pull the server's "still needs BPM/key" queue in chunks, analyse each
     *  song on-device, report it back, and repeat until the queue is empty. Resumable — if the
     *  service is killed mid-run, tapping Analyse again picks up where it left off (the server only
     *  ever hands out songs that still lack analysis). Holds a wake lock so it keeps running with the
     *  screen off. Runs on its OWN thread (not the playback executor) so a multi-hour analysis
     *  can't starve live vote-fetches if the bridge happens to be live at the same time. */
    private fun startLibraryAnalysis() {
        if (analyzing) { log("Analysis already running"); return }
        if (serverUrl.isEmpty()) { log("Set the server URL first."); return }
        analyzing = true
        Thread {
            val pm = getSystemService(Context.POWER_SERVICE) as android.os.PowerManager
            val wl = pm.newWakeLock(android.os.PowerManager.PARTIAL_WAKE_LOCK, "jukebox:analyze")
            wl.acquire(3 * 60 * 60 * 1000L)   // 3h safety cap
            var done = 0
            try {
                log("Library analysis started…")
                while (analyzing) {
                    val resp = JSONObject(httpGet("$serverUrl/api.php?a=analysis_pending&limit=6"))
                    val pending = resp.optInt("pending", 0)
                    val arr = resp.optJSONArray("songs")
                    if (arr == null || arr.length() == 0) { log("Library analysis complete — $done analysed this run"); notif("Analysis complete"); break }
                    for (i in 0 until arr.length()) {
                        if (!analyzing) break
                        val o = arr.getJSONObject(i)
                        val id = o.optInt("id", -1)
                        val uri = refToUri(o.optString("pa_ref"))
                        if (id < 0) continue
                        val res = if (uri != null) try { AudioAnalyzer.analyze(this, uri) } catch (_: Exception) { null } else null
                        postAnalysis(id, res)
                        done++
                        val left = (pending - i - 1).coerceAtLeast(0)
                        main.post { notif("Analysing library… $left to go") }
                        sendBroadcast(Intent(ACTION_LOG).setPackage(packageName).putExtra("analysisLeft", left))
                    }
                }
            } catch (e: Exception) {
                log("Analysis paused: ${e.message} — tap Analyse to resume")
            } finally {
                analyzing = false
                runCatching { wl.release() }
            }
        }.start()
    }

    // ---- HTTP ----
    private fun httpGet(urlStr: String): String {
        val c = URL(urlStr).openConnection() as HttpURLConnection
        c.requestMethod = "GET"
        c.setRequestProperty("X-Api-Key", apiKey)
        c.connectTimeout = 5000; c.readTimeout = 8000
        if (c.responseCode !in 200..299) {
            val err = c.errorStream?.bufferedReader()?.use { it.readText() } ?: ""
            throw java.io.IOException("HTTP ${c.responseCode} from $urlStr: $err")
        }
        c.inputStream.bufferedReader().use { return it.readText() }
    }

    private fun postJson(action: String, json: String): String {
        val c = URL("$serverUrl/api.php?a=$action").openConnection() as HttpURLConnection
        c.requestMethod = "POST"
        c.setRequestProperty("X-Api-Key", apiKey)
        c.setRequestProperty("Content-Type", "application/json")
        c.doOutput = true; c.connectTimeout = 5000; c.readTimeout = 8000
        c.outputStream.use { it.write(json.toByteArray()) }
        return if (c.responseCode in 200..299) c.inputStream.bufferedReader().use { it.readText() } else ""
    }

    // ---- notification / log ----
    private fun buildNotification(text: String): Notification {
        val chId = "bridge"
        if (Build.VERSION.SDK_INT >= 26) {
            val ch = NotificationChannel(chId, "Jukebox", NotificationManager.IMPORTANCE_LOW)
            (getSystemService(NOTIFICATION_SERVICE) as NotificationManager).createNotificationChannel(ch)
        }
        val title = if (cuedCount >= 0) "Jukebox — $cuedCount cued" else "Jukebox"
        val b = if (Build.VERSION.SDK_INT >= 26) Notification.Builder(this, chId) else Notification.Builder(this)
        return b.setContentTitle(title).setContentText(text)
            .setSmallIcon(R.drawable.ic_stat_jukebox).setOngoing(true).build()
    }

    private fun notif(text: String) {
        (getSystemService(NOTIFICATION_SERVICE) as NotificationManager).notify(1, buildNotification(text))
    }

    /** Push the current track to the config screen's status line. */
    private fun notifyNow(text: String) {
        sendBroadcast(Intent(ACTION_LOG).setPackage(packageName).putExtra("now", text))
    }

    private fun log(s: String) {
        Log.i("PABRIDGE", s)
        sendBroadcast(Intent(ACTION_LOG).setPackage(packageName).putExtra("msg", s))
        main.post { notif(s) }
    }

    override fun onDestroy() {
        super.onDestroy()
        running = false
        analyzing = false
        heartbeat?.let { main.removeCallbacks(it) }
        ticker?.let { main.removeCallbacks(it) }
        runCatching { player.stop() }
        runCatching { liveWake?.release() }; liveWake = null
        Log.i("PABRIDGE", "Bridge stopped")
    }

    override fun onBind(intent: Intent?): IBinder? = null
}
