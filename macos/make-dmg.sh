#!/usr/bin/env bash
# Build the custom AllCraft VPN macOS installer: AllCraft-VPN.dmg
#
# Usage (on a Mac):
#   ./make-dmg.sh "/path/to/AllCraft VPN.app"
#   ./make-dmg.sh "/path/to/AllCraft VPN.app" "/path/to/output/AllCraft-VPN.dmg"
#
# The .app is copied into a staging folder as "AllCraft VPN.app" (the name
# customers see), then create-dmg packages it with the branded background,
# an Applications drop-link, and matching icon positions.
set -euo pipefail

cd "$(dirname "$0")"

APP_SRC="${1:-}"
OUT="${2:-$PWD/AllCraft-VPN.dmg}"
VOLNAME="AllCraft VPN"
APP_NAME="AllCraft VPN.app"

if [[ -z "$APP_SRC" ]]; then
  echo "Usage: ./make-dmg.sh \"/path/to/AllCraft VPN.app\" [output.dmg]" >&2
  exit 1
fi
if [[ ! -d "$APP_SRC" ]]; then
  echo "error: app not found: $APP_SRC" >&2
  echo "Pass the built .app bundle, e.g. ./make-dmg.sh ~/Desktop/'AllCraft VPN.app'" >&2
  exit 1
fi
if [[ "$(uname)" != "Darwin" ]]; then
  echo "error: DMGs can only be built on macOS (this is $(uname))." >&2
  exit 1
fi
if ! command -v create-dmg >/dev/null 2>&1; then
  echo "error: create-dmg is not installed. Install it once with:" >&2
  echo "  brew install create-dmg" >&2
  exit 1
fi

# 1. Regenerate the branded background (660x400 + 1320x800 @2x).
python3 generate_background.py

# 2. Stage the app under its customer-facing name.
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
cp -R "$APP_SRC" "$STAGE/$APP_NAME"

# 3. Optional volume icon: drop an AllCraftVPN.icns next to this script and it
#    is used automatically (see README.md for how to make one).
VOLICON_ARGS=()
if [[ -f "$PWD/AllCraftVPN.icns" ]]; then
  VOLICON_ARGS=(--volicon "$PWD/AllCraftVPN.icns")
fi

rm -f "$OUT"
create-dmg \
  --volname "$VOLNAME" \
  "${VOLICON_ARGS[@]}" \
  --background "$PWD/background.png" \
  --window-pos 200 120 \
  --window-size 660 400 \
  --icon-size 100 \
  --icon "$APP_NAME" 165 205 \
  --hide-extension "$APP_NAME" \
  --app-drop-link 495 205 \
  --no-internet-enable \
  "$OUT" \
  "$STAGE"

echo
echo "Done: $OUT"
echo "Test it: open \"$OUT\"  (drag AllCraft VPN onto Applications)"
echo "Unsigned app? Customers right-click the app -> Open the first time."
echo "See README.md for signing + notarization (Apple Developer, \$99/yr)."
