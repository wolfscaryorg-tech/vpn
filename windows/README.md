# AllCraft VPN — Windows app

Electron scaffold mirroring the Android app: Play auto-connect UI, server list,
Settings (account/plan/points, Cancel your plan, toggles, support, socials,
version, sign out). **Servers are not live yet** — Play honestly says
"servers launching soon" and does not fake a tunnel. No installer is included;
build it on a Windows PC (or CI) as below.

## Run / build (on Windows)
1. Install Node.js LTS from nodejs.org.
2. In this `windows/` folder: `npm install`
3. Run it: `npm start`
4. Build the installer: `npm run dist` — output in `dist/` (NSIS `.exe`).
   Rename to `allcraft-vpn-setup.exe`, host it on allcraftstudio.com at
   `downloads/allcraft-vpn-setup.exe` so the site Download button works.
5. Unsigned installers trigger SmartScreen ("More info > Run anyway").
   Code-signing certificate removes that later, when revenue justifies it.

## Before real release
- Bundle a WireGuard tunnel (wireguard-windows / wireguard-go) + service.
- Wire sign-in to the backend; auto-update via electron-updater.

## Free plan + ads
Free accounts: 1 device, Frankfurt/London only, 10 Mbps cap, ads.
Premium: all locations, full speed, no ads. Show an ad slot only when the
backend config response says `"tier":"free"` / `"ads":true`, with an
Upgrade button opening the Free vs Premium chart. No ad network is signed
up yet — placeholder only until Jude chooses one.
