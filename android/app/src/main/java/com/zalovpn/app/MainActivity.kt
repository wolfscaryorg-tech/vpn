package com.zalovpn.app
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.net.VpnService
import android.os.Bundle
import android.widget.*

class MainActivity : Activity() {
    private lateinit var status: TextView
    private var selected = "auto"
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        selected = Prefs.getString(this, "server", "auto")
        val col = Ui.column(this)
        col.addView(Ui.title(this, "AllCraft VPN"))
        col.addView(Ui.body(this, "Press Play and we pick your best server automatically."))
        col.addView(Ui.playButton(this) { connect() })
        status = Ui.body(this, "Not connected — servers launching soon", Ui.TEXT).apply { gravity = 1 }
        col.addView(status)
        val card = Ui.card(this)
        card.addView(Ui.title(this, "Server location", 20f))
        val group = RadioGroup(this)
        for (loc in Servers.locations) {
            val rb = RadioButton(this).apply {
                text = loc.label + if (loc.live) "" else "  (launching soon)"
                setTextColor(Ui.TEXT); isChecked = loc.id == selected
                setOnClickListener { selected = loc.id; Prefs.putString(this@MainActivity, "server", loc.id) }
            }
            group.addView(rb)
        }
        card.addView(group); col.addView(card)
        col.addView(Ui.button(this, "Account & plan") { openUrl("https://allcraftstudio.com/account.html") })
        col.addView(Ui.button(this, "Settings") { startActivity(Intent(this, SettingsActivity::class.java)) })
        setContentView(Ui.scroll(this, col))
        if (Prefs.getBool(this, "auto_connect")) status.text = "Auto-connect is on — servers launching soon"
    }
    private fun connect() {
        if (!Servers.anyLive) {
            status.text = "Servers launching soon — not connected yet"
            AlertDialog.Builder(this).setTitle("Servers launching soon")
                .setMessage("AllCraft VPN servers are not live yet, so there is no tunnel to connect to. We will not fake a connection. Your selected location is saved for launch.")
                .setPositiveButton("Got it", null).show()
            return
        }
        val prep = VpnService.prepare(this)
        if (prep != null) startActivityForResult(prep, 1) else startVpn()
    }
    @Deprecated("legacy") override fun onActivityResult(req: Int, res: Int, data: Intent?) {
        super.onActivityResult(req, res, data)
        if (req == 1 && res == RESULT_OK) startVpn()
    }
    private fun startVpn() { startService(Intent(this, AllCraftVpnService::class.java).putExtra("server", selected)) }
    fun openUrl(url: String) { startActivity(Intent(Intent.ACTION_VIEW, android.net.Uri.parse(url))) }
}
