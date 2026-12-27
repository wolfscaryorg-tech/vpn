# AllCraft VPN — Android app

Kotlin app, dark/orange, Play auto-connect UI, server list, Settings
(account/plan/points, Cancel your plan, toggles, support, socials, sign out).

**Honest status:** servers are not live yet. Pressing Play says
"servers launching soon" — the app does not fake a VPN tunnel.
`AllCraftVpnService` is a real `VpnService` skeleton; plug a per-user
WireGuard config in when servers launch (see comments in the file).

## Build the APK (free, no Play Store needed)
1. Install Android Studio (free) from developer.android.com/studio.
2. Open this `android/` folder in Android Studio; let it sync/download the SDK.
3. Build > Build App Bundle(s) / APK(s) > Build APK(s).
4. The debug APK appears in `app/build/outputs/apk/debug/`.
   Rename it `allcraft-vpn.apk` and put it on the website at `downloads/allcraft-vpn.apk`
   so the Download button on allcraftstudio.com works.
5. Command line instead: `./gradlew assembleDebug` (needs JDK 17 + Android SDK 34,
   `local.properties` with `sdk.dir=...`). If `gradlew` is missing, run
   `gradle wrapper` once, or just use Android Studio which handles it.

## Let people download it for $0
Host the APK on allcraftstudio.com (or GitHub Releases) and link it from the site.
Users tap Download, allow "install from browser" once, open the app, sign in.
Google Play later: one-time $25 developer fee + 12 testers for 14 days (personal account).

## Before real release
- Sign with a release keystore (keep it backed up; losing it blocks updates).
- Wire account sign-in to the backend instead of opening account.html.
- Add the WireGuard tunnel + foreground notification; test kill switch.

## Free plan + ads
Free accounts: 1 device, Frankfurt/London only, 10 Mbps cap, ads.
Premium: all locations, full speed, no ads. The app must show an ad slot
only when the backend config response says `"tier":"free"` / `"ads":true`,
and an Upgrade button opening the Free vs Premium chart. No ad network is
signed up yet — placeholder only, do not add an ads SDK until Jude chooses
a network and privacy disclosure is updated.
