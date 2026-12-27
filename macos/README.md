# AllCraft VPN — custom macOS installer (DMG)

A branded installer window for the Mac app: dark/orange AllCraft VPN design,
"Drag AllCraft VPN to Applications" with an arrow, app icon on the left,
Applications folder on the right. Volume name: **AllCraft VPN**.
Output file: **AllCraft-VPN.dmg**.

> The repo only contains the old compiled `vpn/VPN-Pro-macOS-arm64.dmg`
> (no Mac app source), so this folder is the installer *setup*. The final
> DMG is built on Jude's Mac from his built `.app` — a DMG cannot be built
> on Linux/Windows.

## Files

| File | What it is |
|---|---|
| `generate_background.py` | Draws the installer background (Pillow). Writes `background.png` 660×400 and `background@2x.png` 1320×800. `--preview` also writes `installer-preview.png` with mock icons (preview only, never ship it as the background). |
| `make-dmg.sh` | One command: regenerates the background, stages the app as `AllCraft VPN.app`, builds `AllCraft-VPN.dmg` with create-dmg. |
| `AllCraftVPN.icns` | Optional volume icon. If present next to the script, it is used automatically. |

Window layout (must stay in sync between the two files):
window 660×400, icon size 100, app icon center (165, 205),
Applications drop-link center (495, 205).

## Build it (on the Mac, ~2 minutes)

One-time setup:

```bash
brew install create-dmg
python3 -m pip install Pillow
```

Every build (point it at the freshly built app — Xcode/Electron output):

```bash
cd macos
chmod +x make-dmg.sh   # once, if needed
./make-dmg.sh "/path/to/AllCraft VPN.app"
# optional custom output path:
./make-dmg.sh "/path/to/AllCraft VPN.app" ~/Desktop/AllCraft-VPN.dmg
```

Then test: `open AllCraft-VPN.dmg`, drag **AllCraft VPN** onto **Applications**,
launch it from Applications. Upload `AllCraft-VPN.dmg` to the site's
`downloads/` folder when hosting is live.

Notes:

- The script copies the app as `AllCraft VPN.app` whatever its current name
  is, so the old "VPN Pro" name never reaches customers. Also set the
  app's own display name / bundle name to AllCraft VPN in the app project.
- Apple Silicon vs Intel: build the app universal (or ship the arm64
  build and say "Apple Silicon" on the download page, like now).

## Optional: volume icon (.icns)

From a square PNG logo (1024×1024 works best):

```bash
mkdir AllCraftVPN.iconset
for size in 16 32 64 128 256 512; do
  sips -z $size $size logo.png --out AllCraftVPN.iconset/icon_${size}x${size}.png
  sips -z $((size*2)) $((size*2)) logo.png --out AllCraftVPN.iconset/icon_${size}x${size}@2x.png
done
iconutil -c icns AllCraftVPN.iconset -o AllCraftVPN.icns
```

Leave `AllCraftVPN.icns` in this folder and re-run `./make-dmg.sh`.

## Signing & notarization — read this before launch

- **Unsigned (free, current state):** the DMG works, but macOS Gatekeeper
  warns "cannot be opened because the developer cannot be verified."
  Customers must **right-click (Control-click) the app → Open → Open**
  the first time. Put that line on the download page (it already says
  right-click if asked). Fine for beta; it scares some customers.
- **Signed + notarized (proper launch):** needs the **Apple Developer
  Program, $99/year** (same membership as the iPhone App Store app).
  With it: sign the app with a Developer ID certificate, build the DMG
  with this script, then notarize and staple:

  ```bash
  codesign --deep --force --options runtime \
    --sign "Developer ID Application: YOUR NAME (TEAMID)" "AllCraft VPN.app"
  ./make-dmg.sh "AllCraft VPN.app"
  xcrun notarytool submit AllCraft-VPN.dmg --apple-id you@example.com \
    --team-id TEAMID --password <app-specific-password> --wait
  xcrun stapler staple AllCraft-VPN.dmg
  ```

  After that, customers just double-click — no warnings. Never put the
  Apple ID password or app-specific password in this repo or in chat.
