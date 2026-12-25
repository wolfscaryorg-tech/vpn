package com.zalovpn.app
import android.app.Activity
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.view.Gravity
import android.widget.*

object Ui {
    val BG = Color.parseColor("#111215"); val PANEL = Color.parseColor("#1B1C20")
    val ORANGE = Color.parseColor("#FF922B"); val TEXT = Color.parseColor("#F5F5F6")
    val MUTED = Color.parseColor("#A4A6AD")
    fun column(a: Activity): LinearLayout = LinearLayout(a).apply {
        orientation = LinearLayout.VERTICAL; setBackgroundColor(BG); setPadding(48, 56, 48, 56)
    }
    fun scroll(a: Activity, inner: LinearLayout) = ScrollView(a).apply { setBackgroundColor(BG); addView(inner) }
    fun title(a: Activity, t: String, size: Float = 30f) = TextView(a).apply {
        text = t; textSize = size; setTextColor(TEXT); typeface = Typeface.DEFAULT_BOLD
    }
    fun body(a: Activity, t: String, color: Int = MUTED) = TextView(a).apply {
        text = t; textSize = 15f; setTextColor(color); setPadding(0, 12, 0, 12)
    }
    fun card(a: Activity): LinearLayout = LinearLayout(a).apply {
        orientation = LinearLayout.VERTICAL; setPadding(40, 32, 40, 32)
        background = GradientDrawable().apply { setColor(PANEL); cornerRadius = 36f }
        layoutParams = LinearLayout.LayoutParams(-1, -2).apply { topMargin = 28 }
    }
    fun button(a: Activity, t: String, primary: Boolean = false, onClick: () -> Unit) = Button(a).apply {
        text = t; textSize = 16f; isAllCaps = false
        setTextColor(if (primary) Color.parseColor("#211105") else TEXT)
        background = GradientDrawable().apply {
            setColor(if (primary) ORANGE else PANEL); cornerRadius = 28f
            if (!primary) setStroke(2, Color.parseColor("#3A3B42"))
        }
        layoutParams = LinearLayout.LayoutParams(-1, -2).apply { topMargin = 20 }
        setOnClickListener { onClick() }
    }
    fun playButton(a: Activity, onClick: () -> Unit) = Button(a).apply {
        text = "\u25B6"; textSize = 44f; setTextColor(Color.parseColor("#211105"))
        background = GradientDrawable().apply { shape = GradientDrawable.OVAL; setColor(ORANGE) }
        layoutParams = LinearLayout.LayoutParams(320, 320).apply {
            gravity = Gravity.CENTER_HORIZONTAL; topMargin = 56; bottomMargin = 24
        }
        contentDescription = "Auto-connect to best server"
        setOnClickListener { onClick() }
    }
}
