package com.zalovpn.app

data class ServerLocation(val id: String, val label: String, val live: Boolean = false)

/** Servers are not live yet. Flip live=true only when a real WireGuard endpoint exists. */
object Servers {
    val locations = listOf(
        ServerLocation("auto", "Auto best (recommended)"),
        ServerLocation("frankfurt", "Germany — Frankfurt"),
        ServerLocation("london", "United Kingdom — London"),
        ServerLocation("telaviv", "Israel — Tel Aviv"),
        ServerLocation("newjersey", "United States — New Jersey"),
        ServerLocation("losangeles", "United States — Los Angeles"),
        ServerLocation("singapore", "Singapore")
    )
    val anyLive get() = locations.any { it.live }
}

/** Plug a real WireGuard config in here later (endpoint, keys from the backend per-user). */
data class WireGuardConfig(
    val endpoint: String, val serverPublicKey: String,
    val clientPrivateKey: String, val clientAddress: String, val dns: String = "1.1.1.1"
)
