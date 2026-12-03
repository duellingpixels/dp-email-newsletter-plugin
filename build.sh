#!/bin/sh
set -euo pipefail

PLUGIN_SLUG="dp-email-newsletter"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_ROOT="$SCRIPT_DIR"
DIST_DIR="$PROJECT_ROOT/dist"
MAIN_FILE="$PROJECT_ROOT/${PLUGIN_SLUG}.php"

BUMP=false
if [ "${1-}" = "--bump" ]; then
  BUMP=true
fi

bump_version() {
  if [ ! -f "$MAIN_FILE" ]; then
    echo "Main plugin file not found: $MAIN_FILE" >&2
    exit 1
  fi
  # Extract current version from header using PHP for portability
  CURRENT_VER=$(php -r '
    $f=$argv[1];
    $s=file_get_contents($f);
    if(preg_match("/\n\s*\*\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+)/",$s,$m)){
      echo $m[1];
    }
  ' "$MAIN_FILE")
  if [ -z "$CURRENT_VER" ]; then
    echo "Could not detect current version from header" >&2
    exit 1
  fi
  IFS='.' read -r MAJOR MINOR PATCH <<EOF
$CURRENT_VER
EOF
  NEW_PATCH=$((PATCH + 1))
  NEW_VER="$MAJOR.$MINOR.$NEW_PATCH"

  # Persist header and constants via PHP
  TMP_PHP=$(mktemp)
  cat > "$TMP_PHP" <<'PHP'
<?php
$f=$argv[1]; $v=$argv[2]; $s=file_get_contents($f);
$s=preg_replace_callback('/^(\s*\*\s*Version:\s*)[0-9]+\.[0-9]+\.[0-9]+/m',function($m)use($v){return $m[1].$v;},$s,1);
$s=preg_replace("/define\('DPEMAIL_WP_VERSION',\s*'[0-9]+\.[0-9]+\.[0-9]+'\)/","define('DPEMAIL_WP_VERSION', '$v')",$s,1);
$s=preg_replace("/define\('DPEMAIL_WP_MIGRATION_VERSION',\s*'[0-9]+\.[0-9]+\.[0-9]+'\)/","define('DPEMAIL_WP_MIGRATION_VERSION', '$v')",$s,1);
file_put_contents($f,$s);
PHP
  php "$TMP_PHP" "$MAIN_FILE" "$NEW_VER"
  rm -f "$TMP_PHP"

  echo "Version bumped: $CURRENT_VER -> $NEW_VER"
}

rm -rf "$DIST_DIR"
mkdir -p "$DIST_DIR/$PLUGIN_SLUG"

if $BUMP; then
  bump_version
fi

# Prefer wp dist-archive if wp-cli is available
if command -v wp >/dev/null 2>&1; then
  (cd "$PROJECT_ROOT/.." && wp dist-archive "$PLUGIN_SLUG" "$DIST_DIR/${PLUGIN_SLUG}.zip" >/dev/null)
  echo "Built ZIP via wp dist-archive: $DIST_DIR/${PLUGIN_SLUG}.zip"
  exit 0
fi

# Fallback to rsync + zip using .distignore
if [ -f "$PROJECT_ROOT/.distignore" ]; then
  rsync -a --exclude-from="$PROJECT_ROOT/.distignore" "$PROJECT_ROOT/" "$DIST_DIR/$PLUGIN_SLUG/"
else
  rsync -a "$PROJECT_ROOT/" "$DIST_DIR/$PLUGIN_SLUG/"
fi

(cd "$DIST_DIR" && zip -rq "${PLUGIN_SLUG}.zip" "$PLUGIN_SLUG")

echo "Built ZIP: $DIST_DIR/${PLUGIN_SLUG}.zip"
