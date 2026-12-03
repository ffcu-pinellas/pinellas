#!/usr/bin/env bash
#
# Build one Android app variant (member-ffu, member-csb, admin-universal).
#
#   bash mobile/build.sh mobile/variants/member-ffu.json
#
# Requires: Node 18+, JDK 21, Android SDK (platform 36 + build-tools 36), and
# `npm install` already run in the affected project.
set -euo pipefail

VARIANT_FILE="${1:?usage: mobile/build.sh <variant.json>}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VARIANT_ABS="$(cd "$(dirname "$VARIANT_FILE")" && pwd)/$(basename "$VARIANT_FILE")"

cd "$ROOT"

node mobile/scripts/apply-variant.mjs "$VARIANT_ABS"

PROJECT_DIR="$(node -e "const fs=require('fs');const v=JSON.parse(fs.readFileSync(process.argv[1],'utf8'));process.stdout.write(v.projectDir||'.')" "$VARIANT_ABS")"
OUTPUT_NAME="$(node -e "const fs=require('fs');const v=JSON.parse(fs.readFileSync(process.argv[1],'utf8'));process.stdout.write(v.output||'app.apk')" "$VARIANT_ABS")"

echo "==> Building $OUTPUT_NAME from $PROJECT_DIR"

cd "$ROOT/$PROJECT_DIR"
npx cap sync android

cd android
chmod +x gradlew

# Retry once on transient dependency-download failures (e.g. Maven Central 429).
if ! ./gradlew assembleDebug --no-daemon --stacktrace; then
    echo "==> Gradle failed; retrying in 30s (transient dependency download?)"
    sleep 30
    ./gradlew assembleDebug --no-daemon --stacktrace
fi

mkdir -p "$ROOT/dist"
cp "app/build/outputs/apk/debug/app-debug.apk" "$ROOT/dist/$OUTPUT_NAME"

echo "==> Done: $ROOT/dist/$OUTPUT_NAME"
