package app.lyrebird.jukebox

import android.content.Context
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.net.NetworkRequest
import android.util.Log

/**
 * Lets Jukebox reach the internet over mobile data while the tablet sits on the CQ mixer's
 * own Wi-Fi (which has no internet), so CQ-MixPad and Jukebox can run side by side.
 *
 * Rule: if the tablet's default network has no working internet (not VALIDATED) and a mobile
 * data network is up, bind this whole process to mobile data; otherwise use the normal default.
 * bindProcessToNetwork covers every URL.openConnection/openStream in the app, so no call site changes.
 * ponytail: holds a mobile-data request for the app's lifetime (radio stays warm);
 * release it when the default is validated if battery ever matters.
 */
object Net {
    private const val TAG = "JukeboxNet"
    private var cm: ConnectivityManager? = null
    private var cell: Network? = null
    private var defaultValidated = true
    private var bound: Network? = null

    @Synchronized fun init(ctx: Context) {
        if (cm != null) return
        val c = ctx.applicationContext.getSystemService(ConnectivityManager::class.java) ?: return
        cm = c
        val cellReq = NetworkRequest.Builder()
            .addCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
            .addTransportType(NetworkCapabilities.TRANSPORT_CELLULAR).build()
        c.requestNetwork(cellReq, object : ConnectivityManager.NetworkCallback() {
            override fun onAvailable(n: Network) { cell = n; update() }
            override fun onLost(n: Network) { if (cell == n) cell = null; update() }
        })
        c.registerDefaultNetworkCallback(object : ConnectivityManager.NetworkCallback() {
            override fun onCapabilitiesChanged(n: Network, caps: NetworkCapabilities) {
                defaultValidated = caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED); update()
            }
            override fun onLost(n: Network) { defaultValidated = false; update() }
        })
    }

    @Synchronized private fun update() {
        val target = if (!defaultValidated) cell else null
        if (target == bound) return
        cm?.bindProcessToNetwork(target)
        bound = target
        Log.i(TAG, if (target != null) "Internet via mobile data (Wi-Fi has none)" else "Internet via default network")
    }
}
