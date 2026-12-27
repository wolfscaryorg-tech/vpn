package com.zalovpn.app
import android.app.Activity
import android.content.Intent
import android.net.Uri
import android.os.Bundle
import android.widget.*

class SettingsActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val col = Ui.column(this)
        col.addView(Ui.title(this, "Settings"))
        val account = Ui.card(this)
        account.addView(Ui.title(this, "Account", 20f))
        account.addView(Ui.body(this, "Plan: sign in to see your plan\nPoints: sign in to see your balance\nRenewal: shown on your account page"))
        account.addView(Ui.button(this, "Open my account", true) { open("https://allcraftstudio.com/account.html") })
        account.addView(Ui.button(this, "Cancel your plan") { open("https://allcraftstudio.com/account.html#cancel") })
        col.addView(account)
        val conn = Ui.card(this)
        conn.addView(Ui.title(this, "Connection", 20f))
        conn.addView(toggle("Auto-connect on app start", "auto_connect"))
        conn.addView(toggle("Kill switch (coming soon)", "kill_switch"))
        conn.addView(toggle("Launch at login", "launch_at_login"))
        conn.addView(toggle("Notifications", "notifications", true))
        conn.addView(Ui.body(this, "Protocol: WireGuard (when servers launch)\nServer: Auto best or pick on the home screen"))
        col.addView(conn)
        val support = Ui.card(this)
        support.addView(Ui.title(this, "Support & follow", 20f))
        support.addView(Ui.button(this, "Email support@allcraftstudio.com") { open("mailto:support@allcraftstudio.com") })
        support.addView(Ui.button(this, "Instagram @allcraftstudio") { open("https://instagram.com/allcraftstudio") })
        support.addView(Ui.button(this, "X @allcraftstudio") { open("https://x.com/allcraftstudio") })
        support.addView(Ui.button(this, "Facebook AllCraft VPN") { open("https://facebook.com/profile.php?id=61597507685344") })
        support.addView(Ui.button(this, "YouTube @allcraftstudio") { open("https://youtube.com/@allcraftstudio") })
        col.addView(support)
        col.addView(Ui.body(this, "AllCraft VPN Android 0.1.0 — servers launching soon"))
        col.addView(Ui.button(this, "Sign out") { Prefs.clear(this); finish() })
        col.addView(Ui.button(this, "Back") { finish() })
        setContentView(Ui.scroll(this, col))
    }
    private fun toggle(label: String, key: String, def: Boolean = false) = Switch(this).apply {
        text = label; setTextColor(Ui.TEXT); textSize = 16f; setPadding(0, 18, 0, 18)
        isChecked = Prefs.getBool(this@SettingsActivity, key, def)
        setOnCheckedChangeListener { _, v -> Prefs.putBool(this@SettingsActivity, key, v) }
    }
    private fun open(url: String) { startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url))) }
}
