package app.lyrebird.jukebox

import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build

/** Thin wrapper over the Poweramp intent API (verified against build 855+). */
object Poweramp {
    const val PKG = "com.maxmpz.audioplayer"
    private const val ACTION_CMD = "com.maxmpz.audioplayer.API_COMMAND"
    private const val FILES_URI = "content://com.maxmpz.audioplayer.data/files/"

    const val TOGGLE_PLAY_PAUSE = 1
    const val RESUME = 3
    const val NEXT = 4
    const val PREVIOUS = 5
    const val REPEAT = 8
    const val SHUFFLE = 9
    const val OPEN_TO_PLAY = 20

    // RepeatMode.REPEAT_SONG: loop the current track. Poweramp never advances to a different
    // song on its own (no wandering to wrong folder tracks), but it ALWAYS has a next-track
    // (itself) so the crossfade engine stays alive. Our OPEN_TO_PLAY overrides to the next
    // voted song and crossfades into it. ShuffleMode.NONE stops any reordering.
    // (SINGLE_SONG=4 was tried but it pauses at end → no next-track → crossfade dies.)
    const val REPEAT_SONG = 3
    const val SHUFFLE_NONE = 0

    private const val API_RECEIVER = "com.maxmpz.audioplayer.player.PowerampAPIReceiver"

    /** Ask Poweramp to grant us read access to its content provider (one-off). */
    fun askDataPermission(ctx: Context) {
        try {
            ctx.sendBroadcast(
                Intent("com.maxmpz.audioplayer.ACTION_ASK_FOR_DATA_PERMISSION")
                    .setComponent(ComponentName(PKG, API_RECEIVER))
                    .putExtra("pak", ctx.packageName)
            )
        } catch (_: Exception) {}
    }

    fun build(ctx: Context): Int = try {
        val vc = ctx.packageManager.getPackageInfo(PKG, 0).longVersionCode.toInt()
        if (vc > 1000) vc / 1000 else vc
    } catch (e: Exception) { -1 }

    /** Play a specific library track by its files._id (crossfades if enabled in Poweramp). */
    fun openToPlay(ctx: Context, fileId: Long) = sendCmd(ctx, OPEN_TO_PLAY, Uri.parse(FILES_URI + fileId))

    /** Stop Poweramp from ever choosing its own next track: loop the current song instead of
     *  advancing through the folder. The bridge overrides with OPEN_TO_PLAY for each voted song
     *  and Poweramp crossfades into it (the looping current track keeps the crossfade engine live). */
    fun enforceNoAutoAdvance(ctx: Context) {
        sendCmd(ctx, REPEAT, extraName = "repeat", extraInt = REPEAT_SONG)
        sendCmd(ctx, SHUFFLE, extraName = "shuffle", extraInt = SHUFFLE_NONE)
    }

    fun sendCmd(ctx: Context, cmd: Int, data: Uri? = null, extraName: String? = null, extraInt: Int = 0) {
        val intent = Intent(ACTION_CMD).apply {
            putExtra("pak", ctx.packageName)
            putExtra("cmd", cmd)
            if (data != null) setData(data)
            if (extraName != null) putExtra(extraName, extraInt)
        }
        val b = build(ctx)
        if (b >= 855 || b == -1) {
            val ri = ctx.packageManager.queryBroadcastReceivers(Intent(ACTION_CMD), 0)
                .firstOrNull { it.activityInfo?.packageName == PKG }
            if (ri != null) intent.component = ComponentName(ri.activityInfo.packageName, ri.activityInfo.name)
            else intent.setPackage(PKG)
            ctx.sendBroadcast(intent)
        } else {
            intent.setPackage(PKG)
            if (Build.VERSION.SDK_INT >= 26) ctx.startForegroundService(intent) else ctx.startService(intent)
        }
    }
}
