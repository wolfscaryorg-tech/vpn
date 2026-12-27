package com.zalovpn.app
import android.content.Context
object Prefs {
    private fun p(c: Context) = c.getSharedPreferences("allcraft", Context.MODE_PRIVATE)
    fun getBool(c: Context, k: String, d: Boolean = false) = p(c).getBoolean(k, d)
    fun putBool(c: Context, k: String, v: Boolean) = p(c).edit().putBoolean(k, v).apply()
    fun getString(c: Context, k: String, d: String) = p(c).getString(k, d) ?: d
    fun putString(c: Context, k: String, v: String) = p(c).edit().putString(k, v).apply()
    fun clear(c: Context) = p(c).edit().clear().apply()
}
