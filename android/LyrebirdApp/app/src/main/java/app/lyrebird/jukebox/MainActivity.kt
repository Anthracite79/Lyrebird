package app.lyrebird.jukebox

import android.app.Activity
import android.app.AlertDialog
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.graphics.BitmapFactory
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.os.Handler
import android.os.Looper
import android.os.storage.StorageManager
import android.os.storage.StorageVolume
import android.provider.DocumentsContract
import android.text.InputType
import android.util.Log
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.view.ViewGroup.LayoutParams.MATCH_PARENT
import android.view.ViewGroup.LayoutParams.WRAP_CONTENT
import org.json.JSONArray
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.SeekBar
import android.view.WindowInsets
import android.view.WindowManager
import android.text.TextUtils
import android.view.inputmethod.EditorInfo
import android.view.inputmethod.InputMethodManager
import android.graphics.drawable.InsetDrawable
import android.graphics.drawable.RippleDrawable
import android.content.res.ColorStateList
import android.widget.Switch
import android.widget.TextView

/**
 * Config + control screen for the jukebox bridge.
 * Enter server URL + API key, Start the bridge (a foreground service that then
 * runs on its own). The manual Poweramp buttons are kept for debugging.
 */
class MainActivity : Activity() {

    // ---- Views the logic below updates ----
    private lateinit var urlField: EditText
    private lateinit var keyField: EditText
    private lateinit var liveBtn: Act
    private lateinit var testBtn: Act
    private lateinit var bandBtn: Act
    private lateinit var playSkip: Act
    private lateinit var fadeBtn: Act
    private lateinit var endBtn: Act
    private lateinit var log: TextView
    private lateinit var folderList: LinearLayout
    private lateinit var xfValue: TextView
    private lateinit var levelSwitch: Switch
    private lateinit var votingSwitch: Switch
    private lateinit var fillSwitch: Switch
    private lateinit var modeSeg: Segmented
    private lateinit var freqSeg: Segmented
    private lateinit var tabSeg: Segmented
    private lateinit var poolValue: TextView
    private lateinit var nowCard: View
    private lateinit var nowTitle: TextView
    private lateinit var nowArtist: TextView
    private lateinit var nowWaiting: TextView
    private lateinit var art: ImageView
    private lateinit var artNote: ImageView
    private lateinit var queueCard: View
    private lateinit var queueList: LinearLayout
    // Song bank (held songs: never auto-played, the DJ taps one to play it next) + Tonight numbers
    private lateinit var bankRows: LinearLayout
    private lateinit var bankResults: LinearLayout
    private lateinit var bankSearch: EditText
    private var bankSearchRunnable: Runnable? = null
    private var bankSongs: List<JSONObject> = emptyList()   // [{id,title,artist,pa_ref,next,played}]
    private val statValues = mutableMapOf<String, TextView>()
    // On-screen feedback: a banner at the bottom (the A11+ has no vibration motor, so no haptics)
    private lateinit var noticeView: LinearLayout
    private lateinit var noticeIcon: ImageView
    private lateinit var noticeSpin: android.widget.ProgressBar
    private lateinit var noticeText: TextView
    private lateinit var scanBtn: Act
    private lateinit var analyseBtn: Act
    private val hideNotice = Runnable {
        noticeView.animate().alpha(0f).setDuration(200).withEndAction { noticeView.visibility = View.GONE }
    }
    private lateinit var transportBar: View
    private lateinit var liveScroll: ScrollView
    private lateinit var setupScroll: ScrollView
    private lateinit var openingRows: LinearLayout
    private lateinit var openingSearch: EditText
    private lateinit var openingResults: LinearLayout
    private lateinit var mustPlayRows: LinearLayout
    private lateinit var mustPlaySearch: EditText
    private lateinit var mustPlayResults: LinearLayout

    private var artUrl: String? = null
    private var openingSlots: MutableMap<Int, JSONObject> = mutableMapOf()   // slot 1..3 -> {id,title,artist,played}, sparse
    private var openingSearchRunnable: Runnable? = null
    private var mustPlaySongs: List<JSONObject> = emptyList()   // [{id,title,artist,played}]
    private var mustPlayEveryN: Int = 5
    private var mustPlaySearchRunnable: Runnable? = null
    private var adminPaused = false
    private var adminFill = false
    private var adminMode = "chart"
    private var adminPools: List<String> = emptyList()
    private var adminPool = "__all__"
    private var binding = false          // true while server state is pushed into switches (don't echo it back)
    private var somethingPlaying = false
    private var active = false          // live, or the bridge is playing (e.g. an opening song before going live)
    private var tab = 0
    private var wide = false

    // ---- Status traffic lights (Server / Songs / Analysis / Live) ----
    private lateinit var lightConn: View
    private lateinit var lightSongs: View
    private lateinit var lightAnalysis: View
    private lateinit var lightLive: View
    private lateinit var lightConnLabel: TextView
    private lateinit var lightSongsLabel: TextView
    private lateinit var lightAnalysisLabel: TextView
    private lateinit var lightLiveLabel: TextView
    private lateinit var statusMsg: TextView
    private var lightConnWhy = "Not checked yet."
    private var lightSongsWhy = "Not checked yet."
    private var lightAnalysisWhy = "Not checked yet."
    private var lightLiveWhy = "Not live."
    @Volatile private var goingLive = false   // guards the one-tap sequence from double-fire

    private val REQ_PICK_FOLDER = 101
    private val ui = Handler(Looper.getMainLooper())
    private val queuePoll = object : Runnable {
        override fun run() { refreshQueue(); loadStats(); loadBank(); ui.postDelayed(this, 5000) }
    }

    private val logReceiver = object : BroadcastReceiver() {
        override fun onReceive(c: Context?, i: Intent?) {
            i?.getStringExtra("msg")?.let { m ->
                val analysisEnd = m.startsWith("Library analysis complete") || m.startsWith("Analysis paused") || m.startsWith("Analysis already")
                logln(m, show = analysisEnd)
                if (analysisEnd && ::analyseBtn.isInitialized) paint(analyseBtn, R.drawable.ic_wave, "Analyse songs", SECONDARY)
            }
            i?.getIntExtra("analysisLeft", -1)?.takeIf { it >= 0 }?.let { left ->
                notice("Analysing songs… %,d to go".format(left), busy = true)
                if (::analyseBtn.isInitialized) paint(analyseBtn, R.drawable.ic_wave, "Analysing… %,d to go".format(left), SECONDARY)
            }
            if (i?.hasExtra("now") == true) refreshQueue()   // a new track started: refresh Now playing straight away
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        Net.init(this)
        val p = getSharedPreferences("cfg", MODE_PRIVATE)
        // ponytail: one breakpoint on the CURRENT window width, so split-screen beside MixPad falls back to one column.
        wide = resources.configuration.screenWidthDp >= 700
        window.statusBarColor = BG_TOP
        window.navigationBarColor = BAR
        window.setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE)
        log = TextView(this).apply { textSize = 12f; setTextColor(BODY); typeface = Typeface.MONOSPACE }

        // ---- Top bar: brand mark · Live | Setup · activity log ----
        tabSeg = Segmented(listOf("Live", "Setup")) { showTab(it) }
        val topBar = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setPadding(dp(16), dp(10), dp(10), dp(6))
            addView(ImageView(this@MainActivity).apply { setImageResource(R.drawable.ic_launcher_art) },
                LinearLayout.LayoutParams(dp(36), dp(36)).apply { marginEnd = dp(12) })
            addView(tabSeg.view, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
            addView(iconButton(R.drawable.ic_log, BODY, 44) { showLogDialog() })
        }

        // ---- LIVE: status lights + the one button, now playing, the crowd's queue ----
        val lightsRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        fun makeLight(label: String, onTap: () -> Unit): Pair<View, TextView> {
            val dot = View(this).apply { background = rounded(OFF, 5) }
            val lbl = oneLine(label, 12f, MUTED, MEDIUM).apply { gravity = Gravity.CENTER }
            lightsRow.addView(LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER
                minimumHeight = dp(52); background = pressableClear(12); isClickable = true
                setOnClickListener { onTap() }
                addView(dot, LinearLayout.LayoutParams(dp(10), dp(10)))
                addView(lbl, LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT).apply { topMargin = dp(8) })
            }, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
            return dot to lbl
        }
        makeLight("Server") { explainLight("Server", lightConnWhy) }.also { lightConn = it.first; lightConnLabel = it.second }
        makeLight("Songs") { explainLight("Songs", lightSongsWhy) }.also { lightSongs = it.first; lightSongsLabel = it.second }
        makeLight("Analysis") { explainLight("Analysis", lightAnalysisWhy) }.also { lightAnalysis = it.first; lightAnalysisLabel = it.second }
        makeLight("Not live") { explainLight("Live", lightLiveWhy) }.also { lightLive = it.first; lightLiveLabel = it.second }
        statusMsg = TextView(this).apply {
            textSize = 14f; gravity = Gravity.CENTER; visibility = View.GONE; setPadding(0, dp(10), 0, 0)
        }
        liveBtn = actionButton(R.drawable.ic_play, "Go live", PRIMARY) { onLiveTap() }
        testBtn = actionButton(R.drawable.ic_test, "Test setup", SECONDARY) { runPreflight() }
        bandBtn = actionButton(R.drawable.ic_wave, "Band on", SECONDARY) { toggleBand() }
        (liveBtn.view.layoutParams as LinearLayout.LayoutParams).topMargin = dp(12)
        val statusCard = card(null, lightsRow, statusMsg, liveBtn.view, bandBtn.view, testBtn.view)

        art = ImageView(this).apply { scaleType = ImageView.ScaleType.CENTER_CROP }
        artNote = icon(R.drawable.ic_note, MUTED)
        val artFrame = FrameLayout(this).apply {
            background = rounded(FILL, 14); clipToOutline = true
            addView(art, FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT))
            addView(artNote, FrameLayout.LayoutParams(dp(26), dp(26), Gravity.CENTER))
        }
        nowTitle = TextView(this).apply {
            textSize = if (wide) 24f else 18f; setTextColor(TEXT); typeface = Typeface.DEFAULT_BOLD
            maxLines = 2; ellipsize = TextUtils.TruncateAt.END
        }
        nowArtist = oneLine("", if (wide) 18f else 14f, BODY, Typeface.DEFAULT).apply { setPadding(0, dp(2), 0, 0) }
        nowWaiting = oneLine("", 13f, MUTED, MEDIUM).apply { setPadding(0, dp(6), 0, 0) }
        nowCard = card("Now playing", LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            addView(artFrame, LinearLayout.LayoutParams(dp(if (wide) 120 else 64), dp(if (wide) 120 else 64)).apply { marginEnd = dp(if (wide) 20 else 14) })
            addView(LinearLayout(this@MainActivity).apply {
                orientation = LinearLayout.VERTICAL
                addView(nowTitle); addView(nowArtist); addView(nowWaiting)
            }, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
        }).apply { visibility = View.GONE }

        queueList = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        queueCard = card("Up next", queueList).apply { visibility = View.GONE }

        // ---- Tonight: how the crowd is using it ----
        val statsGrid = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        listOf(listOf("guests_total" to "Guests tonight", "guests_now" to "On the page now", "voting_now" to "Voting now"),
               listOf("votes_total" to "Votes cast", "songs_played" to "Songs played", "requests_waiting" to "Requests waiting")
        ).forEachIndexed { r, row ->
            statsGrid.addView(LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                row.forEach { (k, label) ->
                    val v = oneLine("–", if (wide) 30f else 24f, TEXT, Typeface.DEFAULT_BOLD)
                    statValues[k] = v
                    addView(LinearLayout(this@MainActivity).apply {
                        orientation = LinearLayout.VERTICAL
                        addView(v); addView(oneLine(label, 13f, MUTED, MEDIUM))
                    }, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
                }
            }, LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT).apply { if (r > 0) topMargin = dp(14) })
        }
        val statsCard = card("Tonight", statsGrid)

        // ---- Song bank: held back until you tap one ----
        bankRows = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        bankResults = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        bankSearch = searchField("Add a song to the bank") { q ->
            bankSearchRunnable?.let { ui.removeCallbacks(it) }
            if (q.isEmpty()) bankResults.removeAllViews()
            else Runnable { searchBank(q) }.also { bankSearchRunnable = it; ui.postDelayed(it, 300) }
        }
        val bankCard = card("Song bank",
            oneLine("Never plays on its own. Tap a song to play it next.", 13f, MUTED, Typeface.DEFAULT).apply { setPadding(0, 0, 0, dp(6)) },
            bankRows, bankSearch, bankResults)

        liveScroll = scroller(if (wide) twoColumns(listOf(statusCard, nowCard, bankCard), listOf(statsCard, queueCard))
                              else column(statusCard, nowCard, bankCard, queueCard, statsCard))

        // ---- SETUP: everything you set before the night ----
        openingRows = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        openingResults = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        openingSearch = searchField("Add a song") { q ->
            openingSearchRunnable?.let { ui.removeCallbacks(it) }
            if (q.isEmpty()) openingResults.removeAllViews()
            else Runnable { searchOpening(q) }.also { openingSearchRunnable = it; ui.postDelayed(it, 300) }
        }
        val openingCard = card("Opening songs", openingRows, openingSearch, openingResults,
            pairRow(actionButton(R.drawable.ic_play, "Play now", SECONDARY) {
                        cmd("play_now"); logln("Playing the next opening song") }.view,
                    textButton("Start over", BODY) {
                        confirm("Play the opening songs again?", "They'll start again from song 1.", "Start over") { resetOpening() }
                    }))

        mustPlayRows = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        mustPlayResults = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        mustPlaySearch = searchField("Add a song") { q ->
            mustPlaySearchRunnable?.let { ui.removeCallbacks(it) }
            if (q.isEmpty()) mustPlayResults.removeAllViews()
            else Runnable { searchMustPlay(q) }.also { mustPlaySearchRunnable = it; ui.postDelayed(it, 300) }
        }
        freqSeg = Segmented(listOf("Often", "Normal", "Rare")) { i -> setMustPlayEveryN(intArrayOf(3, 5, 8)[i]) }
        val mustPlayCard = card("Must-play songs", mustPlayRows, mustPlaySearch, mustPlayResults,
            actionButton(R.drawable.ic_folder, "Add a whole folder", SECONDARY) { pickMustPlayPlaylist() }.view,
            segRow("How often", freqSeg),
            pairRow(actionButton(R.drawable.ic_play, "Play one now", SECONDARY) { forceMustPlay() }.view,
                    textButton("Start over", BODY) {
                        confirm("Make every must-play song available again?", null, "Start over") { resetMustPlay() }
                    }))

        votingSwitch = houseSwitch { open -> adminSet(JSONObject().put("paused", !open)) }
        fillSwitch = houseSwitch { on -> adminSet(JSONObject().put("fill_random", on)) }
        modeSeg = Segmented(listOf("Chart", "Journey")) { i ->
            adminSet(JSONObject().put("queue_mode", if (i == 1) "journey" else "chart")) }
        poolValue = oneLine("Everything", 15f, BODY, Typeface.DEFAULT)
        val votingCard = card("Voting",
            switchRow("Voting open", votingSwitch),
            switchRow("Fill quiet moments", fillSwitch),
            segRow("Queue style", modeSeg),
            textButton("Reset for a new event", RED_TEXT) { confirmResetEvent() })

        xfValue = oneLine("", 15f, BODY, Typeface.DEFAULT)
        val xfSec = p.getInt("crossfadeSec", 6)
        val xfBar = SeekBar(this).apply {
            max = 12; progress = xfSec
            progressTintList = ColorStateList.valueOf(ACCENT)
            progressBackgroundTintList = ColorStateList.valueOf(OFF)
            thumbTintList = ColorStateList.valueOf(TEXT)
            setOnSeekBarChangeListener(object : SeekBar.OnSeekBarChangeListener {
                override fun onProgressChanged(sb: SeekBar, v: Int, fromUser: Boolean) { setXfLabel(v) }
                override fun onStartTrackingTouch(sb: SeekBar) {}
                override fun onStopTrackingTouch(sb: SeekBar) {
                    getSharedPreferences("cfg", MODE_PRIVATE).edit().putInt("crossfadeSec", sb.progress).apply()
                    logln("Crossfade set to ${sb.progress}s.")
                }
            })
        }
        levelSwitch = houseSwitch { on ->
            getSharedPreferences("cfg", MODE_PRIVATE).edit().putBoolean("levelVolume", on).apply()
            logln(if (on) "Even volume on from the next song" else "Even volume off from the next song")
        }
        val soundCard = card("Sound", valueRow("Crossfade", xfValue, null), xfBar, switchRow("Even out volume", levelSwitch))

        folderList = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        val musicCard = card("Music",
            oneLine("Tap the folder guests can choose from.", 13f, MUTED, Typeface.DEFAULT).apply { setPadding(0, 0, 0, dp(6)) },
            folderList,
            actionButton(R.drawable.ic_add, "Add a folder", SECONDARY) { addFolder() }.view,
            actionButton(R.drawable.ic_upload, "Scan and upload songs", SECONDARY) { scanAndUpload() }.also { scanBtn = it }.view,
            actionButton(R.drawable.ic_wave, "Analyse songs", SECONDARY) { startAnalysis() }.also { analyseBtn = it }.view)

        urlField = field(p.getString("url", "https://your-domain.example/jukebox")!!, null, uri = true)
        keyField = field(p.getString("key", "")!!, "API key", uri = false)
        val connectionCard = card("Connection", fieldLabel("Server URL"), urlField, fieldLabel("API key"), keyField,
            actionButton(R.drawable.ic_check, "Save", SECONDARY) { save(); hideKeyboard() }.view)

        setupScroll = scroller(if (wide) twoColumns(listOf(openingCard, mustPlayCard, soundCard), listOf(votingCard, musicCard, connectionCard))
                               else column(openingCard, mustPlayCard, votingCard, soundCard, musicCard, connectionCard))

        // ---- Transport, pinned under the Live tab ----
        playSkip = actionButton(R.drawable.ic_play, "Play", PRIMARY) {
            if (bandOn()) { toggleBand(); return@actionButton }   // Play during the band's set = Break
            cmd("play_now"); logln(if (somethingPlaying) "Skipping to the next song" else "Playing the next song")
        }
        fadeBtn = actionButton(R.drawable.ic_fade, "Fade out", SECONDARY) { cmd("seek_xfade"); logln("Fading into the next song") }
        endBtn = actionButton(R.drawable.ic_end, "Last 10 s", SECONDARY) { cmd("seek_end"); logln("Jumping to the last 10 seconds") }
        listOf(playSkip, fadeBtn, endBtn).forEach {
            it.height = 58; it.compact = true
            it.view.orientation = LinearLayout.VERTICAL; it.view.setPadding(dp(6), dp(6), dp(6), dp(6))
            it.icon.layoutParams = LinearLayout.LayoutParams(dp(22), dp(22)).apply { bottomMargin = dp(3) }
        }
        paint(fadeBtn, R.drawable.ic_fade, "Fade out", SECONDARY); paint(endBtn, R.drawable.ic_end, "Last 10 s", SECONDARY)
        transportBar = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(BAR)
            addView(View(this@MainActivity).apply { setBackgroundColor(EDGE) }, LinearLayout.LayoutParams(MATCH_PARENT, 1))
            addView(LinearLayout(this@MainActivity).apply {
                orientation = LinearLayout.HORIZONTAL
                setPadding(dp(16), dp(10), dp(16), dp(12))
                listOf(playSkip, fadeBtn, endBtn).forEachIndexed { i, a ->
                    addView(a.view, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f).apply { if (i > 0) marginStart = dp(8) })
                }
            })
        }

        setContentView(LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            background = GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, intArrayOf(BG_TOP, BG_MID, BG_BOT))
            addView(topBar)
            addView(FrameLayout(this@MainActivity).apply {
                addView(liveScroll, FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT))
                addView(setupScroll, FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT))
                noticeIcon = ImageView(this@MainActivity)
                noticeSpin = android.widget.ProgressBar(this@MainActivity, null, android.R.attr.progressBarStyleSmall).apply {
                    indeterminateTintList = ColorStateList.valueOf(ACCENT) }
                noticeText = TextView(this@MainActivity).apply { textSize = 16f; setTextColor(TEXT); typeface = MEDIUM; maxLines = 2 }
                noticeView = LinearLayout(this@MainActivity).apply {
                    orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
                    setPadding(dp(18), dp(14), dp(22), dp(14)); elevation = dp(8).toFloat(); visibility = View.GONE
                    background = GradientDrawable().apply { setColor(DIALOG); cornerRadius = dp(18).toFloat(); setStroke(1, EDGE) }
                    addView(noticeIcon, LinearLayout.LayoutParams(dp(22), dp(22)).apply { marginEnd = dp(12) })
                    addView(noticeSpin, LinearLayout.LayoutParams(dp(22), dp(22)).apply { marginEnd = dp(12) })
                    addView(noticeText)
                    setOnClickListener { ui.removeCallbacks(hideNotice); hideNotice.run() }
                }
                addView(noticeView, FrameLayout.LayoutParams(WRAP_CONTENT, WRAP_CONTENT, Gravity.BOTTOM or Gravity.CENTER_HORIZONTAL)
                    .apply { bottomMargin = dp(20); leftMargin = dp(20); rightMargin = dp(20) })
            }, LinearLayout.LayoutParams(MATCH_PARENT, 0, 1f))
            addView(transportBar)
            if (Build.VERSION.SDK_INT >= 30) setOnApplyWindowInsetsListener { v, ins ->
                val t = WindowInsets.Type.systemBars() or WindowInsets.Type.ime() or WindowInsets.Type.displayCutout()
                val i = ins.getInsets(t); v.setPadding(i.left, i.top, i.right, i.bottom); WindowInsets.CONSUMED
            }
        })

        showTab(savedInstanceState?.getInt("tab") ?: 0)
        setXfLabel(xfSec)
        updateLevelBtn()
        updateLiveBtn()
        updateTransport()
        renderFolders()
        loadOpening(); loadMustPlay(); loadAdmin(); loadBank(); loadStats()
        if (wide) renderQueue(JSONArray())
        logln("Ready. Bridge running: ${BridgeService.running}")
    }

    // ---- House palette (Lyrebird): violet-navy night, frosted glass, one mint accent ----
    private val BG_TOP = 0xFF1D1B45.toInt()
    private val BG_MID = 0xFF262A5C.toInt()
    private val BG_BOT = 0xFF2D2552.toInt()
    private val BAR = 0xFF211F4C.toInt()        // transport bar + system nav bar
    private val GLASS = 0x9E1B1A3D.toInt()      // card: rgba(27,26,61,.62)
    private val EDGE = 0x1AFFFFFF               // 1px white 10 % edge
    private val FILL = 0x14FFFFFF               // controls inside a card: white 8 %
    private val SELECTED = 0x29FFFFFF           // selected segment: white glass
    private val TEXT = 0xFFFFFFFF.toInt()
    private val BODY = 0xB3FFFFFF.toInt()       // white .70
    private val MUTED = 0x8CFFFFFF.toInt()      // white .55 (labels)
    private val OFF = 0x40FFFFFF                // white .25 (idle dot, empty track)
    private val ACCENT = 0xFF7CE0C3.toInt()     // mint: the one accent, for actions
    private val INK = 0xFF0C1F19.toInt()        // text on mint
    private val AMBER = 0xFFFFC765.toInt()      // needs attention
    private val RED = 0xFFFF453A.toInt()        // stop / cancel only
    private val RED_TEXT = 0xFFFF8A80.toInt()
    private val DIALOG = 0xFF24224F.toInt()
    private val OK_C = ACCENT
    private val WARN_C = AMBER
    private val BAD_C = RED
    private val MEDIUM: Typeface by lazy { Typeface.create("sans-serif-medium", Typeface.NORMAL) }

    private companion object { const val PRIMARY = 0; const val SECONDARY = 1; const val DANGER = 2 }

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()

    private fun rounded(color: Int, r: Int) = GradientDrawable().apply {
        setColor(color); cornerRadius = dp(r).toFloat()
    }

    /** Press feedback that keeps the shape of [bg] (ripple masked by the background). */
    private fun pressable(bg: GradientDrawable) = RippleDrawable(ColorStateList.valueOf(0x24FFFFFF), bg, null)

    /** Press feedback for transparent rows and text buttons. */
    private fun pressableClear(r: Int) = RippleDrawable(ColorStateList.valueOf(0x1FFFFFFF), null, rounded(0xFFFFFFFF.toInt(), r))

    private fun marginTop(v: Int) = LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT).apply { topMargin = dp(v) }

    private fun icon(res: Int, tint: Int) = ImageView(this).apply {
        setImageResource(res); imageTintList = ColorStateList.valueOf(tint)
    }

    private fun oneLine(s: String, size: Float, color: Int, tf: Typeface) = TextView(this).apply {
        text = s; textSize = size; setTextColor(color); typeface = tf
        maxLines = 1; ellipsize = TextUtils.TruncateAt.END
    }

    /** Frosted-glass card. Every card on both tabs is this one style; [label] is the small uppercase caption. */
    private fun card(label: String?, vararg children: View) = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL
        background = GradientDrawable().apply { setColor(GLASS); cornerRadius = dp(22).toFloat(); setStroke(1, EDGE) }
        setPadding(dp(16), dp(14), dp(16), dp(16))
        layoutParams = marginTop(8)
        if (label != null) addView(TextView(this@MainActivity).apply {
            text = label.uppercase(); textSize = 11f; letterSpacing = 0.06f; typeface = Typeface.DEFAULT_BOLD
            setTextColor(MUTED); setPadding(0, 0, 0, dp(8))
        })
        children.forEach { addView(it) }
    }

    private fun column(vararg cards: View) = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL
        setPadding(dp(16), 0, dp(16), dp(24))
        cards.forEach { addView(it) }
    }

    /** Tablet layout: two card columns side by side, gap only (no divider lines). */
    private fun twoColumns(left: List<View>, right: List<View>) = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL
        setPadding(dp(20), 0, dp(20), dp(24))
        addView(column(*left.toTypedArray()).apply { setPadding(0, 0, 0, 0) }, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
        addView(column(*right.toTypedArray()).apply { setPadding(0, 0, 0, 0) }, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f).apply { marginStart = dp(16) })
    }

    override fun onSaveInstanceState(out: Bundle) { super.onSaveInstanceState(out); out.putInt("tab", tab) }

    private fun scroller(content: View) = ScrollView(this).apply {
        isVerticalScrollBarEnabled = false
        addView(content)
    }

    private class Act(val view: LinearLayout, val icon: ImageView, val label: TextView) { var height: Int? = null; var compact = false }

    /** Icon + label button. PRIMARY = mint (the main action), SECONDARY = glass, DANGER = red (stop only). */
    private fun actionButton(iconRes: Int, text: String, style: Int, onTap: () -> Unit): Act {
        val v = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER
            setPadding(dp(14), 0, dp(14), 0)
            isClickable = true; isFocusable = true
            setOnClickListener { onTap() }
            layoutParams = marginTop(8)
        }
        val ic = ImageView(this)
        val lbl = TextView(this).apply { maxLines = 1; ellipsize = TextUtils.TruncateAt.END }
        v.addView(ic, LinearLayout.LayoutParams(dp(20), dp(20)).apply { marginEnd = dp(8) })
        v.addView(lbl)
        return Act(v, ic, lbl).also { paint(it, iconRes, text, style) }
    }

    private fun paint(a: Act, iconRes: Int, text: String, style: Int) {
        val fg = when (style) { PRIMARY -> INK; DANGER -> RED_TEXT; else -> TEXT }
        val bg = when (style) {
            PRIMARY -> rounded(ACCENT, 14)
            DANGER -> rounded(0x29FF453A, 14).apply { setStroke(dp(1), 0x59FF453A) }
            else -> rounded(FILL, 14)
        }
        a.view.background = pressable(bg)
        a.view.minimumHeight = dp(a.height ?: if (style == SECONDARY) 46 else 52)
        a.icon.setImageResource(iconRes); a.icon.imageTintList = ColorStateList.valueOf(fg)
        a.label.text = text; a.label.setTextColor(fg)
        a.label.textSize = if (a.compact) 13f else if (style == SECONDARY) 15f else 16f
        a.label.typeface = if (style == SECONDARY) MEDIUM else Typeface.DEFAULT_BOLD
    }

    private fun textButton(text: String, color: Int, onTap: () -> Unit) = TextView(this).apply {
        this.text = text; textSize = 15f; typeface = MEDIUM; setTextColor(color)
        gravity = Gravity.CENTER; minimumHeight = dp(46); setPadding(dp(14), 0, dp(14), 0)
        background = pressableClear(14); isClickable = true
        setOnClickListener { onTap() }
        layoutParams = marginTop(8)
    }

    private fun iconButton(res: Int, tint: Int, size: Int = 40, onTap: () -> Unit) = FrameLayout(this).apply {
        background = pressableClear(size / 2); isClickable = true
        setOnClickListener { onTap() }
        addView(icon(res, tint), FrameLayout.LayoutParams(dp(20), dp(20), Gravity.CENTER))
        layoutParams = LinearLayout.LayoutParams(dp(size), dp(size)).apply { marginStart = dp(8) }
    }

    private fun pairRow(main: View, side: View) = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
        layoutParams = marginTop(8)
        addView(main, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
        addView(side, LinearLayout.LayoutParams(WRAP_CONTENT, WRAP_CONTENT).apply { marginStart = dp(8) })
    }

    private fun rowTitle(s: String) = TextView(this).apply { text = s; textSize = 16f; setTextColor(TEXT); maxLines = 1 }

    /** iOS-style toggle drawn by hand: the stock track is painted at 30 % and reads as murky teal. */
    private fun houseSwitch(onChange: (Boolean) -> Unit) = Switch(this).apply {
        val states = arrayOf(intArrayOf(android.R.attr.state_checked), intArrayOf())
        trackDrawable = GradientDrawable().apply {
            shape = GradientDrawable.RECTANGLE; cornerRadius = dp(16).toFloat()
            color = ColorStateList(states, intArrayOf(ACCENT, OFF))
            setSize(dp(52), dp(32))
        }
        thumbDrawable = GradientDrawable().apply {
            shape = GradientDrawable.OVAL
            setColor(TEXT); setStroke(dp(3), 0x00000000)   // transparent ring insets the knob inside the track
            setSize(dp(32), dp(32))
        }
        trackTintList = null; thumbTintList = null
        showText = false
        setOnCheckedChangeListener { _, on -> if (!binding) onChange(on) }
    }

    private fun switchRow(title: String, sw: Switch) = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
        minimumHeight = dp(52); isClickable = true
        setOnClickListener { sw.toggle() }
        addView(rowTitle(title), LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
        addView(sw)
    }

    private fun segRow(title: String, seg: Segmented) = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
        minimumHeight = dp(52)
        addView(rowTitle(title), LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
        addView(seg.view, LinearLayout.LayoutParams(dp(if (seg.size == 2) 168 else seg.size * 66), WRAP_CONTENT).apply { marginStart = dp(12) })
    }

    private fun valueRow(title: String, value: TextView, onTap: (() -> Unit)?) = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
        minimumHeight = dp(52)
        addView(rowTitle(title), LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
        addView(value)
        if (onTap != null) {
            background = pressableClear(12); isClickable = true; setOnClickListener { onTap() }
            addView(icon(R.drawable.ic_chevron, MUTED), LinearLayout.LayoutParams(dp(20), dp(20)).apply { marginStart = dp(4) })
        }
    }

    private fun badge(text: String?, iconRes: Int?, fg: Int, bg: Int) = FrameLayout(this).apply {
        background = rounded(bg, 16)
        if (iconRes != null) addView(icon(iconRes, fg), FrameLayout.LayoutParams(dp(16), dp(16), Gravity.CENTER))
        else addView(TextView(this@MainActivity).apply {
            this.text = text; textSize = 13f; typeface = MEDIUM; setTextColor(fg); gravity = Gravity.CENTER
        }, FrameLayout.LayoutParams(MATCH_PARENT, MATCH_PARENT))
    }

    /** The one list row used everywhere (queue, opening slots, must-play, search results, folders):
     *  56dp, one-line title + one-line subtitle, optional leading badge and trailing control. */
    private fun itemRow(leading: View?, title: String, subtitle: String?, trailing: View?,
                        dim: Boolean = false, onTap: (() -> Unit)? = null) = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
        minimumHeight = dp(56)
        if (onTap != null) { background = pressableClear(12); isClickable = true; setOnClickListener { onTap() } }
        if (leading != null) addView(leading, LinearLayout.LayoutParams(dp(32), dp(32)).apply { marginEnd = dp(12) })
        addView(LinearLayout(this@MainActivity).apply {
            orientation = LinearLayout.VERTICAL
            addView(oneLine(title, 15f, if (dim) MUTED else TEXT, MEDIUM))
            if (!subtitle.isNullOrBlank()) addView(oneLine(subtitle, 13f, if (dim) MUTED else BODY, Typeface.DEFAULT)
                .apply { setPadding(0, dp(2), 0, 0) })
        }, LinearLayout.LayoutParams(0, WRAP_CONTENT, 1f))
        if (trailing != null) addView(trailing)
    }

    private fun styleField(e: EditText) = e.apply {
        setTextColor(TEXT); setHintTextColor(0x66FFFFFF); textSize = 15f
        background = rounded(FILL, 12)
        minimumHeight = dp(48)
        setPadding(dp(14), dp(12), dp(14), dp(12))
        importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_NO
        layoutParams = marginTop(8)
    }

    private fun field(initial: String, hintText: String?, uri: Boolean) = styleField(EditText(this)).apply {
        setText(initial)
        if (hintText != null) hint = hintText
        // No autocorrect/suggestions — a URL or API key must not be "helpfully" altered.
        inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS or
                    (if (uri) InputType.TYPE_TEXT_VARIATION_URI else 0)
        layoutParams = LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT)
    }

    private fun fieldLabel(s: String) = TextView(this).apply {
        text = s.uppercase(); textSize = 11f; letterSpacing = 0.06f; typeface = Typeface.DEFAULT_BOLD
        setTextColor(MUTED); setPadding(0, dp(12), 0, dp(6))
    }

    private fun searchField(hintText: String, onQuery: (String) -> Unit) = styleField(EditText(this)).apply {
        hint = hintText
        inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS
        imeOptions = EditorInfo.IME_ACTION_SEARCH
        setCompoundDrawablesRelativeWithIntrinsicBounds(R.drawable.ic_search, 0, 0, 0)
        compoundDrawablePadding = dp(10)
        compoundDrawableTintList = ColorStateList.valueOf(MUTED)
        setOnFocusChangeListener { v, has ->
            if (has) v.postDelayed({
                // Scroll whichever tab holds this field (the Song bank search lives on Live, not Setup).
                var p = v.parent
                while (p != null && p !is ScrollView) p = p.parent
                val sv = p as? ScrollView ?: return@postDelayed
                val r = android.graphics.Rect(); v.getDrawingRect(r)
                sv.offsetDescendantRectToMyCoords(v, r)
                sv.smoothScrollTo(0, r.top - dp(12))
            }, 300)
        }
        addTextChangedListener(object : android.text.TextWatcher {
            override fun afterTextChanged(s: android.text.Editable?) { onQuery(s?.toString()?.trim() ?: "") }
            override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
        })
    }

    /** Every popup gets the house look: navy, radius 28, mint action, quiet Cancel. */
    private fun AlertDialog.Builder.showStyled(): AlertDialog = show().also { d ->
        d.window?.setBackgroundDrawable(InsetDrawable(rounded(DIALOG, 28), dp(20)))
        d.getButton(AlertDialog.BUTTON_POSITIVE)?.setTextColor(ACCENT)
        d.getButton(AlertDialog.BUTTON_NEGATIVE)?.setTextColor(BODY)
        d.getButton(AlertDialog.BUTTON_NEUTRAL)?.setTextColor(BODY)
        listOf(AlertDialog.BUTTON_POSITIVE, AlertDialog.BUTTON_NEGATIVE, AlertDialog.BUTTON_NEUTRAL)
            .forEach { d.getButton(it)?.isAllCaps = false }   // sentence case, house style
    }

    private fun confirm(title: String, message: String?, action: String, danger: Boolean = false, onYes: () -> Unit) {
        val b = AlertDialog.Builder(this).setTitle(title)
            .setPositiveButton(action) { _, _ -> onYes() }.setNegativeButton("Cancel", null)
        if (message != null) b.setMessage(message)
        val d = b.showStyled()
        if (danger) d.getButton(AlertDialog.BUTTON_POSITIVE)?.setTextColor(RED_TEXT)
    }

    private fun hideKeyboard() {
        val v = currentFocus ?: return
        (getSystemService(Context.INPUT_METHOD_SERVICE) as InputMethodManager).hideSoftInputFromWindow(v.windowToken, 0)
        v.clearFocus()
    }

    /** Pill segmented control (Live | Setup, Chart | Journey, Often | Normal | Rare). Selected = white glass,
     *  like the house sidebar; mint stays reserved for actions. */
    private inner class Segmented(labels: List<String>, private val onPick: (Int) -> Unit) {
        val size = labels.size
        val view = LinearLayout(this@MainActivity).apply {
            orientation = LinearLayout.HORIZONTAL
            background = rounded(FILL, 12)
            setPadding(dp(3), dp(3), dp(3), dp(3))
        }
        private val items = labels.mapIndexed { i, s ->
            TextView(this@MainActivity).apply {
                text = s; textSize = 14f; gravity = Gravity.CENTER; typeface = MEDIUM
                maxLines = 1; setTextColor(BODY); isClickable = true
                setOnClickListener { if (i != selected) { select(i); onPick(i) } }
            }.also { view.addView(it, LinearLayout.LayoutParams(0, dp(34), 1f)) }
        }
        var selected = -1
            private set
        fun select(i: Int) {
            selected = i
            items.forEachIndexed { j, t ->
                t.background = if (j == i) rounded(SELECTED, 9) else null
                t.setTextColor(if (j == i) TEXT else BODY)
            }
        }
    }

    // ---- Music folders (SAF) ----
    private fun getFolders(): MutableSet<String> =
        getSharedPreferences("cfg", MODE_PRIVATE).getStringSet("folders", emptySet())!!.toMutableSet()

    private fun saveFolders(s: Set<String>) =
        getSharedPreferences("cfg", MODE_PRIVATE).edit().putStringSet("folders", s).apply()

    /** One row per folder, each with its own Remove button. */
    /** Folders on this tablet; the ticked one is what guests choose from (the server's active pool). */
    private fun renderFolders() {
        folderList.removeAllViews()
        val folders = getFolders().sortedBy { treeName(Uri.parse(it)) }
        fun choiceRow(title: String, pool: String, trailing: View?) {
            val on = adminPool == pool
            folderList.addView(itemRow(
                if (on) badge(null, R.drawable.ic_check, INK, ACCENT) else badge(null, R.drawable.ic_folder, BODY, FILL),
                title, if (on) "Guests choose from this" else null, trailing) {
                if (!on) { adminPool = pool; renderFolders(); adminSet(JSONObject().put("active_playlist", pool)) }
            })
        }
        for (f in folders) {
            val name = treeName(Uri.parse(f))
            choiceRow(name, name, iconButton(R.drawable.ic_close, MUTED) {
                saveFolders(getFolders().apply { remove(f) }); renderFolders(); logln("Removed $name")
            })
        }
        if (folders.size > 1) choiceRow("All of them", "__all__", null)
    }

    private fun treeName(uri: Uri) =
        (uri.lastPathSegment ?: "").substringAfterLast(':').substringAfterLast('/')

    // ---- Folder picker (SAF — reads the raw folder, so nothing depends on the media index) ----
    /** Ask which storage first, then open the document picker already scoped to that volume — so
     *  the SD card is one tap away instead of buried in the stock picker. */
    private fun addFolder() {
        val vols = try {
            getSystemService(StorageManager::class.java).storageVolumes
                .filter { it.state == Environment.MEDIA_MOUNTED }
        } catch (e: Exception) { emptyList<StorageVolume>() }
        if (Build.VERSION.SDK_INT < 29 || vols.size <= 1) { launchTreePicker(null); return }
        val names = vols.map { (it.getDescription(this) ?: "Storage") + if (it.isRemovable) " (SD card)" else "" }
        AlertDialog.Builder(this)
            .setTitle("Where's your music?")
            .setItems(names.toTypedArray()) { _, i -> launchTreePicker(vols[i]) }
            .showStyled()
    }

    private fun launchTreePicker(vol: StorageVolume?) {
        val intent = if (vol != null && Build.VERSION.SDK_INT >= 29) vol.createOpenDocumentTreeIntent()
                     else Intent(Intent.ACTION_OPEN_DOCUMENT_TREE)
        intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_GRANT_PERSISTABLE_URI_PERMISSION)
        try { startActivityForResult(intent, REQ_PICK_FOLDER) }
        catch (e: Exception) { logln("Couldn't open the folder picker: ${e.message}") }
    }

    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == REQ_PICK_FOLDER && resultCode == RESULT_OK) {
            val uri = data?.data ?: return
            try { contentResolver.takePersistableUriPermission(uri, Intent.FLAG_GRANT_READ_URI_PERMISSION) } catch (_: Exception) {}
            saveFolders(getFolders().apply { add(uri.toString()) })
            renderFolders()
            logln("Added folder: ${treeName(uri)}")
        }
    }

    /** Walk the chosen folder tree(s) and upload every audio file as the votable song list. Reads
     *  the actual directory (all files, sub-folders too) — independent of the media index, which
     *  is often incomplete on SD cards. Each song's reference is its SAF document URI. */
    private fun scanAndUpload() {
        val url = serverBase()
        val key = apiKeyPref()
        val folders = getFolders()
        if (url.isEmpty()) { logln("Set the server URL first."); return }
        if (folders.isEmpty()) { logln("Add a music folder first."); return }
        fun btn(t: String) = ui.post { paint(scanBtn, R.drawable.ic_upload, t, SECONDARY); scanBtn.view.isEnabled = t == "Scan and upload songs" }
        btn("Scanning…"); notice("Scanning your music…", busy = true); logln("Scanning ${folders.size} folder(s)…", show = false)
        Thread {
            try {
                val arr = JSONArray()
                for (f in folders) {
                    val tree = Uri.parse(f)
                    val rootId = DocumentsContract.getTreeDocumentId(tree)
                    scanNode(tree, rootId, docName(tree, rootId).ifEmpty { treeName(tree) }, arr)
                }
                btn("Uploading %,d songs…".format(arr.length())); notice("Uploading %,d songs…".format(arr.length()), busy = true)
                val body = JSONObject().put("songs", arr).toString().toByteArray()
                val conn = (URL("$url/api.php?a=catalogue").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 8000; readTimeout = 30000
                }
                conn.outputStream.use { it.write(body) }
                if (conn.responseCode in 200..299) {
                    val resp = conn.inputStream.bufferedReader().use { it.readText() }
                    logln("Server: $resp", show = false)
                    logln("%,d songs uploaded".format(JSONObject(resp).optInt("imported", arr.length())))
                    ui.post { loadAdmin() }
                } else logln("Upload failed (HTTP ${conn.responseCode})")
            } catch (e: Exception) {
                Log.i("PABRIDGE", "scan error", e)
                logln("Scan failed: ${e.message}")
            } finally { btn("Scan and upload songs") }
        }.start()
    }

    private fun scanNode(tree: Uri, docId: String, folder: String, out: JSONArray) {
        val children = DocumentsContract.buildChildDocumentsUriUsingTree(tree, docId)
        contentResolver.query(children, arrayOf(
            DocumentsContract.Document.COLUMN_DOCUMENT_ID,
            DocumentsContract.Document.COLUMN_DISPLAY_NAME,
            DocumentsContract.Document.COLUMN_MIME_TYPE), null, null, null)?.use { c ->
            while (c.moveToNext()) {
                val id = c.getString(0); val name = c.getString(1) ?: ""; val mime = c.getString(2) ?: ""
                if (name.startsWith(".")) continue   // skip hidden + macOS "._" AppleDouble junk
                if (mime == DocumentsContract.Document.MIME_TYPE_DIR) {
                    scanNode(tree, id, name, out)   // sub-folder becomes its own pool
                } else if (isAudio(name)) {
                    val (artist, title) = parseName(name)
                    out.put(JSONObject().put("folder", folder).put("title", title)
                        .put("artist", artist)
                        .put("pa_ref", DocumentsContract.buildDocumentUriUsingTree(tree, id).toString()))
                }
            }
        }
    }

    private fun docName(tree: Uri, docId: String): String {
        val u = DocumentsContract.buildDocumentUriUsingTree(tree, docId)
        contentResolver.query(u, arrayOf(DocumentsContract.Document.COLUMN_DISPLAY_NAME), null, null, null)?.use {
            if (it.moveToFirst()) return it.getString(0) ?: ""
        }
        return ""
    }

    private fun isAudio(name: String) =
        Regex("\\.(mp3|m4a|aac|flac|wav|ogg|opus)$", RegexOption.IGNORE_CASE).containsMatchIn(name)

    /** "Artist - Title (Year).mp3" -> (artist, title). Falls back to (blank, whole name). */
    private fun parseName(fileName: String): Pair<String, String> {
        var n = fileName.substringBeforeLast('.')
        n = n.replace(Regex("\\s*\\(\\d{4}\\)\\s*$"), "").trim()
        val idx = n.indexOf(" - ")
        return if (idx >= 0) n.substring(0, idx).trim() to n.substring(idx + 3).trim()
               else "" to n
    }

    // ---- small helpers for the new controls ----
    private fun cmd(c: String) = startService(Intent(this, BridgeService::class.java).putExtra("cmd", c))

    /** Server URL/key for network calls: use the SAVED value (source of truth) so a mistyped or
     *  autofill-corrupted URL field can't break scanning/admin. Falls back to the field on first run. */
    private fun serverBase(): String {
        val saved = getSharedPreferences("cfg", MODE_PRIVATE).getString("url", "")!!.trim()
        return (if (saved.isNotEmpty()) saved else urlField.text.toString().trim()).trimEnd('/')
    }
    private fun apiKeyPref(): String {
        val saved = getSharedPreferences("cfg", MODE_PRIVATE).getString("key", "")!!.trim()
        return if (saved.isNotEmpty()) saved else keyField.text.toString().trim()
    }

    private fun setXfLabel(sec: Int) {
        xfValue.text = if (sec == 0) "Off" else "$sec s"
    }

    private fun updateLevelBtn() {
        binding = true
        levelSwitch.isChecked = getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("levelVolume", true)
        binding = false
    }

    /** Poll the server for the live vote queue and render it. */
    private fun refreshQueue() {
        val url = serverBase()
        if (url.isEmpty()) return
        Thread {
            try {
                val d = JSONObject(URL("$url/api.php?a=queue").readText())
                val np = d.optJSONObject("now_playing")
                val q = d.optJSONArray("queue") ?: JSONArray()
                ui.post { renderNow(np, q.length()); renderQueue(q); loadArt(np?.optString("artwork")?.takeIf { it.isNotEmpty() }) }
            } catch (e: Exception) { /* leave last state */ }
        }.start()
    }

    /** Download + show the now-playing album artwork (cached by URL so it only fetches on change). */
    private fun loadArt(url: String?) {
        if (url == artUrl) return
        artUrl = url
        if (url.isNullOrEmpty()) { ui.post { art.setImageDrawable(null); artNote.visibility = View.VISIBLE }; return }
        Thread {
            try {
                val bmp = URL(url).openStream().use { BitmapFactory.decodeStream(it) }
                ui.post { if (url == artUrl) { art.setImageBitmap(bmp); artNote.visibility = View.GONE } }
            } catch (e: Exception) { /* leave placeholder */ }
        }.start()
    }

    // ---- Voting admin (server settings, key-protected) + traffic-light status ----
    private fun loadAdmin() {
        val url = serverBase()
        val key = apiKeyPref()
        if (url.isEmpty()) return
        Thread {
            try {
                val c = (URL("$url/api.php?a=admin_get").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 5000; readTimeout = 8000
                }
                val code = c.responseCode
                if (code == 401) {
                    ui.post { setLight(lightConn, lightConnLabel, BAD_C, "Connection", "The server rejected the API key (401). Check it in Setup, under Connection.", "Wrong key") }
                    return@Thread
                }
                if (code !in 200..299) {
                    ui.post { setLight(lightConn, lightConnLabel, BAD_C, "Connection", "The server responded HTTP $code. Check the server URL in Setup, under Connection.", "Server error") }
                    return@Thread
                }
                val d = JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                adminPaused = d.optInt("paused") == 1
                adminFill = d.optInt("fill_random") == 1
                adminMode = d.optString("queue_mode", "chart")
                adminPool = d.optString("active_playlist", "__all__")
                val pools = d.optJSONArray("pools") ?: JSONArray()
                adminPools = (0 until pools.length()).map { pools.getString(it) }
                val songsTotal = d.optInt("songs_total", -1)
                ui.post {
                    setLight(lightConn, lightConnLabel, OK_C, "Connection", "Connected, and the API key is accepted.")
                    when {
                        songsTotal > 0 -> setLight(lightSongs, lightSongsLabel, OK_C, "Songs", "$songsTotal songs are uploaded and ready.", "%,d songs".format(songsTotal))
                        pools.length() > 0 -> setLight(lightSongs, lightSongsLabel, OK_C, "Songs", "Songs are uploaded.")
                        else -> setLight(lightSongs, lightSongsLabel, BAD_C, "Songs", "No songs on the server yet. Going live will scan your folders and upload them.", "No songs")
                    }
                    binding = true
                    votingSwitch.isChecked = !adminPaused
                    fillSwitch.isChecked = adminFill
                    binding = false
                    modeSeg.select(if (adminMode == "journey") 1 else 0)
                    poolValue.text = if (adminPool == "__all__") "Everything" else adminPool
                    renderFolders()
                }
                // Analysis light (optional, non-blocking): how many songs still need BPM/key/energy
                try {
                    val a = JSONObject(httpGetKey("$url/api.php?a=analysis_pending&limit=1", key))
                    val pending = a.optInt("pending", -1)
                    ui.post {
                        when {
                            songsTotal <= 0 -> setLight(lightAnalysis, lightAnalysisLabel, OFF, "Analysis", "No songs uploaded yet.")
                            pending < 0 -> {}
                            pending == 0 -> setLight(lightAnalysis, lightAnalysisLabel, OK_C, "Analysis", "Every song has its tempo, key and energy.", "Analysed")
                            else -> setLight(lightAnalysis, lightAnalysisLabel, WARN_C, "Analysis", "$pending songs still need analysing. Playback works without it; Setup > Music > Analyse songs fills them in.", "$pending to go")
                        }
                    }
                } catch (_: Exception) { /* leave analysis light */ }
            } catch (e: Exception) {
                ui.post { setLight(lightConn, lightConnLabel, BAD_C, "Connection", whyOffline(e), "Offline") }
            }
        }.start()
    }

    private fun httpGetKey(u: String, key: String): String {
        val c = (URL(u).openConnection() as HttpURLConnection).apply {
            setRequestProperty("X-Api-Key", key); connectTimeout = 5000; readTimeout = 8000 }
        return c.inputStream.bufferedReader().use { it.readText() }
    }

    private fun adminSet(body: JSONObject) {
        val url = serverBase()
        val key = apiKeyPref()
        if (url.isEmpty()) { logln("Set the server URL first."); return }
        Thread {
            try {
                val c = (URL("$url/api.php?a=admin_set").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write(body.toString().toByteArray()) }
                if (c.responseCode in 200..299) { ui.post { logln("Saved"); loadAdmin() } }
                else ui.post { logln("Update failed (HTTP ${c.responseCode}).") }
            } catch (e: Exception) { ui.post { logln("Update failed: ${e.message}") } }
        }.start()
    }

    // ---- Tonight + Song bank ----
    /** Key-gated call to the server off the UI thread; [onOk] gets the JSON reply on the UI thread. */
    private fun api(action: String, body: JSONObject?, onOk: (JSONObject) -> Unit) {
        val url = serverBase(); val key = apiKeyPref()
        if (url.isEmpty() || key.isEmpty()) return
        Thread {
            try {
                val c = (URL("$url/api.php?a=$action").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 5000; readTimeout = 8000
                    if (body != null) { requestMethod = "POST"; setRequestProperty("Content-Type", "application/json"); doOutput = true }
                }
                if (body != null) c.outputStream.use { it.write(body.toString().toByteArray()) }
                if (c.responseCode in 200..299) {
                    val d = JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                    ui.post { onOk(d) }
                } else if (body != null) ui.post { logln("$action failed (HTTP ${c.responseCode})") }
            } catch (e: Exception) { if (body != null) ui.post { logln("$action failed: ${e.message}") } }
        }.start()
    }

    private fun loadStats() = api("stats", null) { d ->
        for ((k, v) in statValues) v.text = if (d.has(k)) "%,d".format(d.optInt(k)) else "–"
    }

    private fun loadBank() = api("bank_get", null) { d -> setBank(d.optJSONArray("songs")) }

    private fun setBank(arr: JSONArray?) {
        val list = mutableListOf<JSONObject>()
        if (arr != null) for (i in 0 until arr.length()) list.add(arr.getJSONObject(i))
        bankSongs = list
        // The offline autopilot must never pick a banked song either.
        getSharedPreferences("cfg", MODE_PRIVATE).edit()
            .putStringSet("heldRefs", list.map { it.optString("pa_ref") }.filter { it.isNotEmpty() }.toSet()).apply()
        renderBank()
    }

    private fun renderBank() {
        bankRows.removeAllViews()
        if (bankSongs.isEmpty()) bankRows.addView(oneLine("No songs in the bank yet", 15f, MUTED, MEDIUM).apply { setPadding(0, dp(4), 0, dp(8)) })
        for (s in bankSongs) {
            val id = s.optInt("id"); val title = s.optString("title"); val isNext = s.optBoolean("next")
            val lead = when {
                isNext -> badge(null, R.drawable.ic_play, INK, ACCENT)
                s.optBoolean("played") -> badge(null, R.drawable.ic_check, ACCENT, 0x337CE0C3)
                else -> badge(null, R.drawable.ic_star, MUTED, FILL)
            }
            val actions = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
                addView(textButton("Play now", ACCENT) {
                    confirm("Fade into \"$title\" now?", "The current song fades out and this one fades in.", "Play now") { playNext(id, now = true) }
                }.apply { layoutParams = LinearLayout.LayoutParams(WRAP_CONTENT, WRAP_CONTENT) })
                addView(iconButton(R.drawable.ic_close, MUTED, 44) {
                    confirm("Take \"$title\" out of the bank?", "Guests will be able to vote for it again.", "Remove") { bankSet(id, false) }
                })
            }
            val sub = if (isNext) "Plays next · tap to cancel" else s.optString("artist")
            bankRows.addView(itemRow(lead, title, sub, actions) {
                playNext(if (isNext) 0 else id, now = false)   // tap again to cancel
            })
        }
    }

    private fun searchBank(q: String) {
        val enc = java.net.URLEncoder.encode(q, "UTF-8")
        api("catalogue_search&q=$enc", null) { d ->
            val songs = d.optJSONArray("songs") ?: JSONArray()
            bankResults.removeAllViews()
            val already = bankSongs.map { it.optInt("id") }.toSet()
            var shown = 0
            for (i in 0 until songs.length()) {
                if (shown >= 6) break
                val s = songs.getJSONObject(i)
                if (s.optInt("id") in already) continue
                shown++
                bankResults.addView(itemRow(badge(null, R.drawable.ic_add, ACCENT, 0x337CE0C3), s.optString("title"), s.optString("artist"), null) {
                    hideKeyboard(); bankSet(s.optInt("id"), true)
                })
            }
        }
    }

    private fun bankSet(songId: Int, held: Boolean) = api("bank_set", JSONObject().put("song_id", songId).put("held", held)) { d ->
        if (held) { bankSearch.setText(""); bankResults.removeAllViews() }
        setBank(d.optJSONArray("songs"))
    }

    /** Queue [songId] as the very next song (0 cancels). With [now], fade into it straight away. */
    private fun playNext(songId: Int, now: Boolean) = api("play_next", JSONObject().put("song_id", songId)) { d ->
        setBank(d.optJSONArray("songs")); refreshQueue()
        val title = bankSongs.firstOrNull { it.optInt("id") == songId }?.optString("title") ?: ""
        when {
            songId == 0 -> logln("Cancelled the next song")
            now -> { cmd("play_now"); logln("Fading into \"$title\" now") }
            else -> logln("\"$title\" plays next")
        }
    }

    // ---- Opening songs ----
    private fun loadOpening() {
        val url = serverBase(); val key = apiKeyPref()
        if (url.isEmpty()) return
        Thread {
            try {
                val c = (URL("$url/api.php?a=opening_get").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 5000; readTimeout = 8000
                }
                val d = JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                val slots = d.optJSONObject("slots") ?: JSONObject()
                val map = mutableMapOf<Int, JSONObject>()
                for (n in 1..3) if (slots.has(n.toString())) map[n] = slots.getJSONObject(n.toString())
                ui.post { openingSlots = map; renderOpeningRows() }
            } catch (e: Exception) { /* offline — leave last state */ }
        }.start()
    }

    private fun renderOpeningRows() {
        openingRows.removeAllViews()
        for (slot in 1..3) {
            val s = openingSlots[slot]
            val played = s?.optBoolean("played") == true
            val lead = when {
                s == null -> badge("$slot", null, MUTED, FILL)
                played -> badge(null, R.drawable.ic_check, ACCENT, 0x337CE0C3)
                else -> badge("$slot", null, TEXT, FILL)
            }
            openingRows.addView(
                if (s == null) itemRow(lead, "Empty", null, null, dim = true)
                else itemRow(lead, s.optString("title"), s.optString("artist"),
                             iconButton(R.drawable.ic_close, MUTED) { clearOpeningSlot(slot) }, dim = played))
        }
    }

    private fun searchOpening(q: String) {
        val url = serverBase(); val key = apiKeyPref()
        if (url.isEmpty()) return
        Thread {
            try {
                val c = (URL("$url/api.php?a=catalogue_search&q=${java.net.URLEncoder.encode(q, "UTF-8")}").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 5000; readTimeout = 8000
                }
                val d = JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                val songs = d.optJSONArray("songs") ?: JSONArray()
                ui.post {
                    openingResults.removeAllViews()
                    val already = openingSlots.values.map { it.optInt("id") }.toSet()
                    var shown = 0
                    for (i in 0 until songs.length()) {
                        if (shown >= 6) break
                        val s = songs.getJSONObject(i)
                        if (s.optInt("id") in already) continue   // already an opening pick
                        shown++
                        openingResults.addView(itemRow(badge(null, R.drawable.ic_add, ACCENT, 0x337CE0C3), s.optString("title"), s.optString("artist"), null) {
                            hideKeyboard(); assignOpeningSlot(s.optInt("id"))
                        })
                    }
                }
            } catch (e: Exception) { /* keep last results */ }
        }.start()
    }

    private fun assignOpeningSlot(songId: Int) {
        val slot = (1..3).firstOrNull { it !in openingSlots }
        if (slot == null) { logln("All 3 opening slots are full — remove one first."); return }
        val url = serverBase(); val key = apiKeyPref()
        Thread {
            try {
                val c = (URL("$url/api.php?a=opening_set").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write("{\"song_id\":$songId,\"slot\":$slot}".toByteArray()) }
                if (c.responseCode in 200..299) ui.post {
                    openingSearch.setText(""); openingResults.removeAllViews(); loadOpening()
                }
            } catch (e: Exception) { ui.post { logln("Could not add opening song: ${e.message}") } }
        }.start()
    }

    private fun clearOpeningSlot(slot: Int) {
        val url = serverBase(); val key = apiKeyPref()
        Thread {
            try {
                val c = (URL("$url/api.php?a=opening_clear").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write("{\"slot\":$slot}".toByteArray()) }
                if (c.responseCode in 200..299) ui.post { loadOpening() }
            } catch (e: Exception) { ui.post { logln("Could not clear slot: ${e.message}") } }
        }.start()
    }

    /** Mark all 3 opening picks as unplayed again — for testing, or a real DJ redo (wrong trigger,
     *  a technical hiccup, wanting to replay the couple's dance). Leaves votes/everything else alone. */
    private fun resetOpening() {
        val url = serverBase(); val key = apiKeyPref()
        Thread {
            try {
                val c = (URL("$url/api.php?a=opening_reset").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write("{}".toByteArray()) }
                if (c.responseCode in 200..299) ui.post { logln("Opening songs reset — all 3 unplayed again."); loadOpening() }
                else ui.post { logln("Could not reset opening songs (HTTP ${c.responseCode}).") }
            } catch (e: Exception) { ui.post { logln("Could not reset opening songs: ${e.message}") } }
        }.start()
    }

    // ---- Must-play songs ----
    private fun loadMustPlay() {
        val url = serverBase(); val key = apiKeyPref()
        if (url.isEmpty()) return
        Thread {
            try {
                val c = (URL("$url/api.php?a=must_play_get").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 5000; readTimeout = 8000
                }
                val d = JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                val arr = d.optJSONArray("songs") ?: JSONArray()
                val list = (0 until arr.length()).map { arr.getJSONObject(it) }
                val everyN = d.optInt("every_n", 5)
                ui.post { mustPlaySongs = list; mustPlayEveryN = everyN; renderMustPlayRows() }
            } catch (e: Exception) { /* offline — leave last state */ }
        }.start()
    }

    private fun renderMustPlayRows() {
        mustPlayRows.removeAllViews()
        for (s in mustPlaySongs) {
            val played = s.optBoolean("played")
            val lead = if (played) badge(null, R.drawable.ic_check, ACCENT, 0x337CE0C3) else badge(null, R.drawable.ic_star, MUTED, FILL)
            mustPlayRows.addView(itemRow(lead, s.optString("title"), s.optString("artist"),
                iconButton(R.drawable.ic_close, MUTED) { removeMustPlay(s.optInt("id")) }, dim = played))
        }
        freqSeg.select(when { mustPlayEveryN <= 3 -> 0; mustPlayEveryN <= 5 -> 1; else -> 2 })
    }

    private fun searchMustPlay(q: String) {
        val url = serverBase(); val key = apiKeyPref()
        if (url.isEmpty()) return
        Thread {
            try {
                val c = (URL("$url/api.php?a=catalogue_search&q=${java.net.URLEncoder.encode(q, "UTF-8")}").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 5000; readTimeout = 8000
                }
                val d = JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                val songs = d.optJSONArray("songs") ?: JSONArray()
                ui.post {
                    mustPlayResults.removeAllViews()
                    val already = mustPlaySongs.map { it.optInt("id") }.toSet()
                    var shown = 0
                    for (i in 0 until songs.length()) {
                        if (shown >= 6) break
                        val s = songs.getJSONObject(i)
                        if (s.optInt("id") in already) continue
                        shown++
                        mustPlayResults.addView(itemRow(badge(null, R.drawable.ic_add, ACCENT, 0x337CE0C3), s.optString("title"), s.optString("artist"), null) {
                            hideKeyboard(); addMustPlay(s.optInt("id"))
                        })
                    }
                }
            } catch (e: Exception) { /* keep last results */ }
        }.start()
    }

    private fun addMustPlay(songId: Int) {
        val url = serverBase(); val key = apiKeyPref()
        Thread {
            try {
                val c = (URL("$url/api.php?a=must_play_add").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write("{\"song_id\":$songId}".toByteArray()) }
                if (c.responseCode in 200..299) ui.post {
                    mustPlaySearch.setText(""); mustPlayResults.removeAllViews(); loadMustPlay()
                }
            } catch (e: Exception) { ui.post { logln("Could not add must-play song: ${e.message}") } }
        }.start()
    }

    private fun removeMustPlay(songId: Int) {
        val url = serverBase(); val key = apiKeyPref()
        Thread {
            try {
                val c = (URL("$url/api.php?a=must_play_remove").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write("{\"song_id\":$songId}".toByteArray()) }
                if (c.responseCode in 200..299) ui.post { loadMustPlay() }
            } catch (e: Exception) { ui.post { logln("Could not remove must-play song: ${e.message}") } }
        }.start()
    }

    /** Bulk-tag every song in one folder as must-play — the fast path for a 20-50 song playlist. */
    private fun pickMustPlayPlaylist() {
        val labels = adminPools.toTypedArray()
        if (labels.isEmpty()) { logln("No folders found. Scan and upload your songs first."); return }
        AlertDialog.Builder(this)
            .setTitle("Add every song in")
            .setItems(labels) { _, i ->
                val url = serverBase(); val key = apiKeyPref(); val playlist = labels[i]
                Thread {
                    try {
                        val c = (URL("$url/api.php?a=must_play_tag_playlist").openConnection() as HttpURLConnection).apply {
                            requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                            setRequestProperty("Content-Type", "application/json")
                            doOutput = true; connectTimeout = 5000; readTimeout = 8000
                        }
                        c.outputStream.use { it.write("{\"playlist\":${JSONObject.quote(playlist)}}".toByteArray()) }
                        val d = JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                        ui.post { logln("Added ${d.optInt("tagged")} songs from \"$playlist\" as must-play."); loadMustPlay() }
                    } catch (e: Exception) { ui.post { logln("Could not add that folder: ${e.message}") } }
                }.start()
            }.showStyled()
    }

    private fun setMustPlayEveryN(n: Int) {
        adminSet(JSONObject().put("must_play_every_n", n))
        mustPlayEveryN = n
    }

    /** Make the very next claim a must-play pick, right now — works even before going live. */
    private fun forceMustPlay() {
        val url = serverBase(); val key = apiKeyPref()
        Thread {
            try {
                val c = (URL("$url/api.php?a=must_play_force").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write("{}".toByteArray()) }
                if (c.responseCode in 200..299) ui.post { cmd("play_now"); logln("Playing a must-play song now…") }
            } catch (e: Exception) { ui.post { logln("Could not trigger must-play: ${e.message}") } }
        }.start()
    }

    /** Mark the whole must-play pool unplayed again — testing, or a deliberate second pass later
     *  in a long reception. Leaves votes/everything else alone. */
    private fun resetMustPlay() {
        val url = serverBase(); val key = apiKeyPref()
        Thread {
            try {
                val c = (URL("$url/api.php?a=must_play_reset").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                    setRequestProperty("Content-Type", "application/json")
                    doOutput = true; connectTimeout = 5000; readTimeout = 8000
                }
                c.outputStream.use { it.write("{}".toByteArray()) }
                if (c.responseCode in 200..299) ui.post { logln("Must-play songs reset — the whole pool is unplayed again."); loadMustPlay() }
                else ui.post { logln("Could not reset must-play songs (HTTP ${c.responseCode}).") }
            } catch (e: Exception) { ui.post { logln("Could not reset must-play songs: ${e.message}") } }
        }.start()
    }

    private fun pickPool() {
        val labels = mutableListOf("Everything")
        val values = mutableListOf("__all__")
        adminPools.forEach { labels.add(it); values.add(it) }
        AlertDialog.Builder(this)
            .setTitle("Guests choose from")
            .setItems(labels.toTypedArray()) { _, i -> adminSet(JSONObject().put("active_playlist", values[i])) }
            .showStyled()
    }

    private fun confirmResetEvent() {
        confirm("Reset for a new event?", "Clears every vote and boost. Your music and settings stay.", "Reset", danger = true) {
            val url = serverBase(); val key = apiKeyPref()
            if (url.isEmpty()) { logln("Set the server URL first."); return@confirm }
            Thread {
                try {
                    val c = (URL("$url/api.php?a=admin_reset_event").openConnection() as HttpURLConnection).apply {
                        requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                        connectTimeout = 5000; readTimeout = 8000
                    }
                    val ok = c.responseCode in 200..299
                    ui.post {
                        if (ok) { logln("Event reset. Queue and boosts cleared."); loadAdmin(); refreshQueue() }
                        else logln("Reset failed (HTTP ${c.responseCode}).")
                    }
                } catch (e: Exception) { ui.post { logln("Reset failed: ${e.message}") } }
            }.start()
        }
    }

    private fun save() {
        getSharedPreferences("cfg", MODE_PRIVATE).edit()
            .putString("url", urlField.text.toString().trim())
            .putString("key", keyField.text.toString().trim())
            .apply()
        logln("Settings saved.")
    }

    /** Kick off (or resume) the whole-library BPM/key/energy analysis in the background service. */
    private fun startAnalysis() {
        save()
        val svc = Intent(this, BridgeService::class.java).putExtra("cmd", "analyze")
        if (Build.VERSION.SDK_INT >= 26) startForegroundService(svc) else startService(svc)
        paint(analyseBtn, R.drawable.ic_wave, "Analysing…", SECONDARY)
        notice("Analysing songs… keep the tablet plugged in", busy = true)
        logln("Analysing songs in the background. Keep the tablet plugged in.", show = false)
    }

    // ---- Traffic-light + status helpers ----
    private fun setLight(dot: View, label: TextView, color: Int, name: String, why: String, labelText: String? = null) {
        dot.background = rounded(color, 5)   // 10dp dot, 5dp radius = fully round
        label.text = labelText ?: (if (name == "Connection") "Server" else name)
        label.setTextColor(if (color == OFF) MUTED else TEXT)
        when (name) {
            "Connection" -> lightConnWhy = why; "Songs" -> lightSongsWhy = why
            "Analysis" -> lightAnalysisWhy = why; "Live" -> lightLiveWhy = why
        }
    }

    private fun setStatus(text: String, color: Int) { ui.post {
        statusMsg.text = text; statusMsg.setTextColor(color)
        statusMsg.visibility = if (text.isEmpty()) View.GONE else View.VISIBLE
    } }

    private fun explainLight(name: String, why: String) {
        AlertDialog.Builder(this).setTitle(name).setMessage(why).setPositiveButton("OK", null).showStyled()
    }

    private fun failLive(lightName: String, why: String, statusText: String, label: String) {
        ui.post {
            val pair = when (lightName) {
                "Connection" -> lightConn to lightConnLabel
                "Songs" -> lightSongs to lightSongsLabel
                else -> lightLive to lightLiveLabel
            }
            setLight(pair.first, pair.second, BAD_C, lightName, why, label)
            setStatus(statusText, RED_TEXT)
            logln(statusText)
            goingLive = false
            updateLiveBtn()
        }
    }

    /** One tap does it all: check the server + key, upload the song list if the server is empty,
     *  verify it landed, turn on gap-free auto-fill, then start playing. The traffic lights and the
     *  status line show exactly where it got to — green all the way, or a red with a plain reason. */
    private fun goLive() {
        val p = getSharedPreferences("cfg", MODE_PRIVATE)
        if (p.getBoolean("live", false)) { stopLive(); return }
        if (goingLive) return
        goingLive = true
        save()
        val url = serverBase(); val key = apiKeyPref()
        if (url.isEmpty() || key.isEmpty()) {
            failLive("Connection", "No server URL or API key saved. Enter them in Setup, under Connection, then tap Save.",
                     "Add the server URL and API key in Setup.", "No server"); return
        }
        p.edit().putBoolean("bandOn", false).apply()   // a fresh start always plays music
        setStatus("Checking the server…", WARN_C)
        setLight(lightConn, lightConnLabel, WARN_C, "Connection", "Checking…", "Checking")
        Thread {
            // 1) Connection + key
            val admin: JSONObject = try {
                val c = (URL("$url/api.php?a=admin_get").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 6000; readTimeout = 9000 }
                when (val code = c.responseCode) {
                    401 -> { failLive("Connection", "The server rejected the API key (401). Check it in Setup, under Connection.",
                                      "Wrong API key. Check it in Setup.", "Wrong key"); return@Thread }
                    in 200..299 -> JSONObject(c.inputStream.bufferedReader().use { it.readText() })
                    else -> { failLive("Connection", "The server responded HTTP $code. Check the server URL in Setup, under Connection.",
                                       "The server had an error (HTTP $code).", "Server error"); return@Thread }
                }
            } catch (e: Exception) {
                val why = whyOffline(e)
                failLive("Connection", why, why, "Offline"); return@Thread
            }
            ui.post { setLight(lightConn, lightConnLabel, OK_C, "Connection", "Connected, and the API key is accepted.") }

            // 2) Songs — upload the library if the server has none
            var songsTotal = admin.optInt("songs_total", -1)
            val pools = admin.optJSONArray("pools")?.length() ?: 0
            if (songsTotal <= 0 && pools == 0) {
                ui.post {
                    setStatus("Uploading your songs…", WARN_C)
                    setLight(lightSongs, lightSongsLabel, WARN_C, "Songs", "Uploading…", "Uploading")
                }
                if (getFolders().isEmpty()) {
                    failLive("Songs", "No music folders yet. Add one in Setup, under Music, then go live again.",
                             "Add a music folder in Setup first.", "No folders"); return@Thread
                }
                val uploaded = scanAndUploadBlocking(url, key)
                when {
                    uploaded < 0 -> { failLive("Songs", "Couldn't upload the song list. The activity log has the details.",
                                               "Song upload failed. See the log.", "Upload failed"); return@Thread }
                    uploaded == 0 -> { failLive("Songs", "Your music folders don't contain any audio files.",
                                                "No songs found in your folders.", "No songs"); return@Thread }
                    else -> songsTotal = uploaded
                }
            }
            val n = if (songsTotal > 0) songsTotal else 0
            ui.post { setLight(lightSongs, lightSongsLabel, OK_C, "Songs", "$n songs are uploaded and ready.", "%,d songs".format(n)) }

            // 3) Never a gap: auto-fill on so the music keeps going even with no votes
            runCatching { adminSetBlocking(url, key, "{\"fill_random\":1}") }

            // 4) Start playing
            getSharedPreferences("cfg", MODE_PRIVATE).edit().putBoolean("live", true).apply()
            ui.post {
                val svc = Intent(this, BridgeService::class.java)
                if (Build.VERSION.SDK_INT >= 26) startForegroundService(svc) else startService(svc)
                updateLiveBtn()
                setStatus("", OK_C)
                logln("Live. Everything checked out.")
                goingLive = false
                loadAdmin(); refreshQueue()
            }
        }.start()
    }

    private fun stopLive() {
        getSharedPreferences("cfg", MODE_PRIVATE).edit().putBoolean("live", false).putBoolean("bandOn", false).apply()
        stopService(Intent(this, BridgeService::class.java))
        logln("Stopped.")
        updateLiveBtn()
        setStatus("", MUTED)
        ui.postDelayed({ refreshQueue() }, 400)   // service gone: hide Now playing
    }

    /** Blocking scan of the picked folders + upload to a=catalogue. Returns imported count, 0 if no
     *  audio found, or -1 on error. Call off the main thread. */
    private fun scanAndUploadBlocking(url: String, key: String): Int {
        return try {
            val arr = JSONArray()
            for (f in getFolders()) {
                val tree = Uri.parse(f)
                val rootId = DocumentsContract.getTreeDocumentId(tree)
                scanNode(tree, rootId, docName(tree, rootId).ifEmpty { treeName(tree) }, arr)
            }
            if (arr.length() == 0) return 0
            ui.post { logln("Found ${arr.length()} songs. Uploading…") }
            val body = JSONObject().put("songs", arr).toString().toByteArray()
            val conn = (URL("$url/api.php?a=catalogue").openConnection() as HttpURLConnection).apply {
                requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
                setRequestProperty("Content-Type", "application/json")
                doOutput = true; connectTimeout = 8000; readTimeout = 60000
            }
            conn.outputStream.use { it.write(body) }
            if (conn.responseCode !in 200..299) {
                ui.post { logln("Upload failed (HTTP ${conn.responseCode}).") }; return -1
            }
            val resp = JSONObject(conn.inputStream.bufferedReader().use { it.readText() })
            val imported = resp.optInt("imported", arr.length())
            ui.post { logln("Server imported $imported songs.") }
            imported
        } catch (e: Exception) { ui.post { logln("Scan/upload error: ${e.message}") }; -1 }
    }

    private fun adminSetBlocking(url: String, key: String, json: String) {
        val c = (URL("$url/api.php?a=admin_set").openConnection() as HttpURLConnection).apply {
            requestMethod = "POST"; setRequestProperty("X-Api-Key", key)
            setRequestProperty("Content-Type", "application/json")
            doOutput = true; connectTimeout = 5000; readTimeout = 8000
        }
        c.outputStream.use { it.write(json.toByteArray()) }
        c.responseCode
    }

    // ---- Pre-flight "Test setup": prove the whole chain works before guests arrive ----
    private fun runPreflight() {
        if (getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("live", false)) {
            AlertDialog.Builder(this).setTitle("Stop the music first")
                .setMessage("The test plays a short, quiet clip.").setPositiveButton("OK", null).showStyled()
            return
        }
        setStatus("Testing…", WARN_C)
        val res = mutableListOf<Pair<Int, String>>()   // 0 fine, 1 check this, 2 problem
        Thread {
            val url = serverBase(); val key = apiKeyPref()
            var connOk = false
            try {
                val c = (URL("$url/api.php?a=admin_get").openConnection() as HttpURLConnection).apply {
                    setRequestProperty("X-Api-Key", key); connectTimeout = 6000; readTimeout = 9000 }
                val code = c.responseCode
                connOk = code in 200..299
                val songs = if (connOk) JSONObject(c.inputStream.bufferedReader().use { it.readText() }).optInt("songs_total", -1) else -1
                res.add(when {
                    connOk -> 0 to "%,d songs on the server".format(songs)
                    code == 401 -> 2 to "The server rejected the API key"
                    else -> 2 to "The server had an error (HTTP $code)"
                })
            } catch (e: Exception) { res.add(2 to whyOffline(e)) }

            val folders = getFolders()
            res.add(if (folders.isNotEmpty()) 0 to "${folders.size} music ${if (folders.size == 1) "folder" else "folders"}"
                    else 2 to "No music folders added")

            try {
                val bm = getSystemService(Context.BATTERY_SERVICE) as android.os.BatteryManager
                val pct = bm.getIntProperty(android.os.BatteryManager.BATTERY_PROPERTY_CAPACITY)
                res.add(when {
                    bm.isCharging -> 0 to "Battery $pct%, charging"
                    pct >= 50 -> 1 to "Battery $pct%, plug in for the event"
                    else -> 2 to "Battery $pct%, plug in now"
                })
            } catch (e: Exception) { res.add(1 to "Couldn't read the battery") }

            val uris = firstLocalAudioUris(2)
            if (uris.size < 2) {
                res.add(2 to "Can't read the music files")
                ui.post { finishPreflight(res) }
            } else ui.post {
                setStatus("Playing a quiet test…", WARN_C)
                testCrossfade(uris) { ok, _ ->
                    res.add(if (ok) 0 to "Playback and crossfade work" else 2 to "Playback failed")
                    finishPreflight(res)
                }
            }
        }.start()
    }

    private fun finishPreflight(res: List<Pair<Int, String>>) {
        val worst = res.maxOfOrNull { it.first } ?: 0
        setStatus(when (worst) { 0 -> ""; 1 -> "Setup test: one thing to check"; else -> "Setup test found a problem" },
                  if (worst == 2) RED_TEXT else WARN_C)
        val list = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setPadding(dp(24), dp(8), dp(24), 0)
            for ((state, text) in res) addView(LinearLayout(this@MainActivity).apply {
                orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL; minimumHeight = dp(40)
                val (ic, tint) = when (state) {
                    0 -> R.drawable.ic_check to ACCENT
                    1 -> R.drawable.ic_alert to AMBER
                    else -> R.drawable.ic_close to RED_TEXT
                }
                addView(icon(ic, tint), LinearLayout.LayoutParams(dp(20), dp(20)).apply { marginEnd = dp(12) })
                addView(TextView(this@MainActivity).apply { this.text = text; textSize = 15f; setTextColor(TEXT) })
            })
        }
        AlertDialog.Builder(this)
            .setTitle(when (worst) { 0 -> "Ready to go live"; 1 -> "Nearly ready"; else -> "Something needs fixing" })
            .setView(list).setPositiveButton("OK", null).showStyled()
    }

    /** Play two local clips through a throwaway CrossfadePlayer at low volume to prove real playback +
     *  crossfade work (SAF access -> decode -> fade), then restore the volume. Runs on the main thread. */
    private fun testCrossfade(uris: List<Uri>, done: (Boolean, String) -> Unit) {
        val am = getSystemService(Context.AUDIO_SERVICE) as android.media.AudioManager
        val stream = android.media.AudioManager.STREAM_MUSIC
        val savedVol = am.getStreamVolume(stream)
        val lowVol = (am.getStreamMaxVolume(stream) * 0.2f).toInt().coerceAtLeast(1)
        runCatching { am.setStreamVolume(stream, lowVol, 0) }
        val player = CrossfadePlayer(this)
        player.crossfadeMs = 2000; player.leadMs = 2000; player.leveling = false
        player.onIdle = {}; player.onNeedNext = {}
        var first = false; var second = false
        player.play(uris[0]) { first = true }
        ui.postDelayed({
            player.play(uris[1]) { second = true }
            ui.postDelayed({
                runCatching { player.stop() }
                runCatching { am.setStreamVolume(stream, savedVol, 0) }
                done(first && second, if (first && second) "" else "playback failed (first=$first second=$second)")
            }, 3000)
        }, 3000)
    }

    private fun firstLocalAudioUris(n: Int): List<Uri> {
        val out = ArrayList<Uri>()
        for (f in getFolders()) {
            if (out.size >= n) break
            try { collectSomeAudio(Uri.parse(f), DocumentsContract.getTreeDocumentId(Uri.parse(f)), n, out) }
            catch (_: Exception) {}
        }
        return out
    }
    private fun collectSomeAudio(tree: Uri, docId: String, n: Int, out: ArrayList<Uri>) {
        if (out.size >= n) return
        val children = DocumentsContract.buildChildDocumentsUriUsingTree(tree, docId)
        contentResolver.query(children, arrayOf(
            DocumentsContract.Document.COLUMN_DOCUMENT_ID,
            DocumentsContract.Document.COLUMN_DISPLAY_NAME,
            DocumentsContract.Document.COLUMN_MIME_TYPE), null, null, null)?.use { c ->
            while (c.moveToNext() && out.size < n) {
                val id = c.getString(0); val name = c.getString(1) ?: ""; val mime = c.getString(2) ?: ""
                if (name.startsWith(".")) continue
                if (mime == DocumentsContract.Document.MIME_TYPE_DIR) collectSomeAudio(tree, id, n, out)
                else if (isAudio(name)) out.add(DocumentsContract.buildDocumentUriUsingTree(tree, id))
            }
        }
    }

    private fun bandOn() = getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("bandOn", false)

    /** Plain-English reason the server can't be reached, instead of Android's "Unable to resolve host…". */
    private fun whyOffline(e: Exception): String {
        val airplane = android.provider.Settings.Global.getInt(contentResolver, android.provider.Settings.Global.AIRPLANE_MODE_ON, 0) == 1
        val cm = getSystemService(android.net.ConnectivityManager::class.java)
        val online = cm?.getNetworkCapabilities(cm.activeNetwork)
            ?.hasCapability(android.net.NetworkCapabilities.NET_CAPABILITY_INTERNET) == true
        return when {
            airplane -> "Airplane mode is on. Swipe down from the top of the screen, turn it off, then try again."
            !online -> "This tablet has no internet. Turn on Mobile data (or Wi-Fi), then try again."
            e is java.net.UnknownHostException -> "Can't find the server. Check the server address in Setup, under Connection."
            e is java.net.SocketTimeoutException -> "The server isn't answering. The signal may be weak. Try again in a moment."
            else -> "Couldn't reach the server (${e.message}). Check the internet and the server address in Setup."
        }
    }

    /** Band on: the music fades out and guests vote for the break. Break: the music comes straight back. */
    private fun toggleBand() {
        val on = !bandOn()
        getSharedPreferences("cfg", MODE_PRIVATE).edit().putBoolean("bandOn", on).apply()
        cmd("band")
        notice(if (on) "Band on. Music fading out, guests voting for the break" else "Break. Music starting")
        updateLiveBtn()
        ui.postDelayed({ refreshQueue() }, 400)
    }

    private fun updateLiveBtn() {
        val live = getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("live", false)
        if (live) paint(liveBtn, R.drawable.ic_stop, "Stop", DANGER) else paint(liveBtn, R.drawable.ic_play, "Go live", PRIMARY)
        testBtn.view.visibility = if (live) View.GONE else View.VISIBLE
        bandBtn.view.visibility = if (live) View.VISIBLE else View.GONE
        if (bandOn()) paint(bandBtn, R.drawable.ic_play, "Break: start the music", PRIMARY)
        else paint(bandBtn, R.drawable.ic_wave, "Band on: fade the music out", SECONDARY)
        if (live && bandOn()) setLight(lightLive, lightLiveLabel, WARN_C, "Band on", "The band's on. Music is off and guests are voting for the break. Tap Break to start the music.", "Band on")
        else if (live) setLight(lightLive, lightLiveLabel, OK_C, "Live", "Live: playing the crowd's votes, and filling quiet moments.", "Live")
        else setLight(lightLive, lightLiveLabel, OFF, "Live", "Not live. Tap Go live to start.", "Not live")
    }

    override fun onStart() {
        super.onStart()
        // Keep the button honest: if we think we're live but the service isn't running (the
        // process was killed), reset to not-live.
        val p = getSharedPreferences("cfg", MODE_PRIVATE)
        if (p.getBoolean("live", false) && !BridgeService.running) {
            p.edit().putBoolean("live", false).apply()
        }
        updateLiveBtn()
        val lf = IntentFilter(BridgeService.ACTION_LOG)
        if (Build.VERSION.SDK_INT >= 33) registerReceiver(logReceiver, lf, Context.RECEIVER_NOT_EXPORTED)
        else @Suppress("UnspecifiedRegisterReceiverFlag") registerReceiver(logReceiver, lf)
        ui.post(queuePoll)
        loadAdmin()
    }

    override fun onStop() {
        super.onStop()
        try { unregisterReceiver(logReceiver) } catch (_: Exception) {}
        ui.removeCallbacks(queuePoll)
    }

    /** Adds a line to the activity log (☰) and, unless [show] is false, flashes it in the banner. */
    private fun logln(s: String, show: Boolean = true) = runOnUiThread {
        val prev = log.text.toString().split("\n").take(40).joinToString("\n")
        log.text = "$s\n$prev"
        if (show) notice(s)
    }

    /** Bottom banner. [busy] shows a spinner and stays up until the next message; otherwise it fades
     *  after a few seconds. ponytail: error look picked by wording, fine for our own messages. */
    private fun notice(s: String, busy: Boolean = false) = runOnUiThread {
        if (!::noticeView.isInitialized) return@runOnUiThread
        val bad = Regex("(?i)fail|error|couldn|can't|cannot|rejected|first").containsMatchIn(s)
        noticeSpin.visibility = if (busy) View.VISIBLE else View.GONE
        noticeIcon.visibility = if (busy) View.GONE else View.VISIBLE
        noticeIcon.setImageResource(if (bad) R.drawable.ic_alert else R.drawable.ic_check)
        noticeIcon.imageTintList = ColorStateList.valueOf(if (bad) AMBER else ACCENT)
        noticeText.text = s
        ui.removeCallbacks(hideNotice)
        noticeView.animate().cancel()
        if (noticeView.visibility != View.VISIBLE) { noticeView.alpha = 0f; noticeView.visibility = View.VISIBLE }
        noticeView.animate().alpha(1f).setDuration(150)
        if (!busy) ui.postDelayed(hideNotice, if (bad) 6000 else 3000)
    }

    /** The activity log lives in its own menu (☰) instead of inline in the main screen. `log` keeps
     *  updating live even while this dialog is closed; re-parenting it here just makes it visible. */
    private fun showLogDialog() {
        val scroll = ScrollView(this).apply {
            setPadding(dp(24), dp(8), dp(24), 0)
            (log.parent as? ViewGroup)?.removeView(log)
            addView(log)
        }
        AlertDialog.Builder(this).setTitle("Activity log").setView(scroll).setPositiveButton("Close", null).showStyled()
    }

    // ---- Live tab rendering ----
    private fun showTab(i: Int) {
        tab = i
        tabSeg.select(i)
        liveScroll.visibility = if (i == 0) View.VISIBLE else View.GONE
        setupScroll.visibility = if (i == 1) View.VISIBLE else View.GONE
        syncTransport()
        hideKeyboard()
    }

    private fun onLiveTap() {
        if (getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("live", false))
            confirm("Stop the music?", null, "Stop", danger = true) { stopLive() }
        else goLive()
    }

    /** Now playing shows only while the bridge is running; Fade out / Last 10 s only while a song plays. */
    private fun renderNow(np: JSONObject?, waiting: Int) {
        active = getSharedPreferences("cfg", MODE_PRIVATE).getBoolean("live", false) || BridgeService.running
        val band = active && bandOn()
        somethingPlaying = active && np != null && !band
        nowCard.visibility = if (active) View.VISIBLE else View.GONE
        if (band) {
            nowTitle.text = "The band's on"
            nowArtist.text = "Voting for the break"; nowArtist.visibility = View.VISIBLE
        } else if (np == null) {
            nowTitle.text = "Waiting for the first song"; nowArtist.visibility = View.GONE
        } else {
            nowTitle.text = np.optString("title")
            nowArtist.text = np.optString("artist")
            nowArtist.visibility = if (np.optString("artist").isBlank()) View.GONE else View.VISIBLE
        }
        nowWaiting.text = "$waiting ${if (waiting == 1) "request" else "requests"} waiting"
        nowWaiting.visibility = if (waiting > 0) View.VISIBLE else View.GONE
        updateTransport()
    }

    private fun renderQueue(q: JSONArray) {
        queueList.removeAllViews()
        queueCard.visibility = if (q.length() > 0 || wide) View.VISIBLE else View.GONE
        if (q.length() == 0 && wide) queueList.addView(oneLine("No requests yet", 15f, MUTED, MEDIUM).apply { setPadding(0, dp(4), 0, dp(4)) })
        val shown = minOf(q.length(), 10)
        for (i in 0 until shown) {
            val s = q.getJSONObject(i)
            val v = s.optInt("votes")
            val votes = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
                if (s.optInt("boosts") > 0) addView(icon(R.drawable.ic_bolt, AMBER),
                    LinearLayout.LayoutParams(dp(16), dp(16)).apply { marginEnd = dp(4) })
                addView(oneLine(when { s.optBoolean("next") -> "Next"; v == 0 -> "Boosted"; else -> "$v ${if (v == 1) "vote" else "votes"}" },
                    13f, if (s.optBoolean("next")) ACCENT else BODY, MEDIUM))
                layoutParams = LinearLayout.LayoutParams(WRAP_CONTENT, WRAP_CONTENT).apply { marginStart = dp(8) }
            }
            queueList.addView(itemRow(badge("${i + 1}", null, BODY, FILL), s.optString("title"), s.optString("artist"), votes))
        }
        val more = q.length() - shown
        if (more > 0) queueList.addView(oneLine("$more more ${if (more == 1) "request" else "requests"}", 13f, MUTED, MEDIUM)
            .apply { setPadding(dp(44), dp(6), 0, dp(2)) })
    }

    private fun updateTransport() {
        if (!::playSkip.isInitialized) return
        if (active && bandOn()) paint(playSkip, R.drawable.ic_play, "Break", PRIMARY)
        else if (somethingPlaying) paint(playSkip, R.drawable.ic_skip, "Skip", PRIMARY)
        else paint(playSkip, R.drawable.ic_play, "Play", PRIMARY)
        fadeBtn.view.visibility = if (somethingPlaying) View.VISIBLE else View.GONE
        endBtn.view.visibility = if (somethingPlaying) View.VISIBLE else View.GONE
        syncTransport()
    }

    private fun syncTransport() {
        transportBar.visibility = if (tab == 0 && active) View.VISIBLE else View.GONE
    }
}
