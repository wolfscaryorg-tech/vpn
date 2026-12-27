package com.zalovpn.app
import android.content.Intent
import android.net.VpnService
import android.os.ParcelFileDescriptor

/**
 * Honest skeleton: with no live server config it refuses to establish a tunnel
 * instead of faking one. When servers launch, fetch a per-user WireGuardConfig
 * from the backend, then run the WireGuard tunnel over the TUN interface below
 * (e.g. wireguard-android Tunnel library) and keep this service in foreground.
 */
class AllCraftVpnService : VpnService() {
    private var tun: ParcelFileDescriptor? = null
    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val config: WireGuardConfig? = null // TODO: load from backend once servers are live
        if (config == null) { stopSelf(); return START_NOT_STICKY }
        tun = Builder().setSession("AllCraft VPN").addAddress(config.clientAddress, 32)
            .addRoute("0.0.0.0", 0).addDnsServer(config.dns).establish()
        // TODO: start WireGuard with config.endpoint / keys over tun.
        return START_STICKY
    }
    override fun onDestroy() { tun?.close(); tun = null; super.onDestroy() }
    override fun onRevoke() { stopSelf(); super.onRevoke() }
}
