#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
if ! command -v flutter >/dev/null 2>&1; then
  flutter_sdk="$(mktemp -d)"
  trap 'rm -rf -- "$flutter_sdk"' EXIT
  git clone --depth 1 --branch 3.44.0 https://github.com/flutter/flutter.git "$flutter_sdk"
  export PATH="$flutter_sdk/bin:$PATH"
fi

flutter config --no-analytics
flutter pub get --enforce-lockfile
flutter build web --release --no-pub --dart-define="ERP_API_URL=${ERP_API_URL:-}"
