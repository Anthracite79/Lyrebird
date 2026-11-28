package app.lyrebird.jukebox

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Build

/** If the phone reboots mid-event (crash, forced OS update, battery pull), nothing else brings the
 *  party back — normally a human has to notice, reopen the app, and tap GO LIVE again. This closes
 *  that gap: if the bridge was live when the phone went down, restart it right after boot with no
 *  one touching the phone. BOOT_COMPLETED receivers are explicitly exempt from Android's background
 *  foreground-service-start restrictions, so this works even though the app isn't in the foreground. */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent?) {
        if (intent?.action != Intent.ACTION_BOOT_COMPLETED) return
        val p = context.getSharedPreferences("cfg", Context.MODE_PRIVATE)
        if (!p.getBoolean("live", false)) return
        val svc = Intent(context, BridgeService::class.java)
        if (Build.VERSION.SDK_INT >= 26) context.startForegroundService(svc) else context.startService(svc)
    }
}
