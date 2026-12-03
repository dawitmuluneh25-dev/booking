#!/bin/bash
#
# Adopt the release layout on a host whose document root still serves code copied in place.
#
# deploy.sh switches releases by moving `current`. On a host that predates that scheme there is no
# `current` symlink and the document root holds a copy of index.php, so the first deploy would have
# to create the layout as a side effect of publishing a release — a shape change at the moment you
# least want one, mixed in with a code change. This script does the shape change on its own, and
# does nothing at all if the host is already adopted.
#
# What it changes:
#   - $APP_DIR/current                  a symlink to one complete release
#   - releases/<id>/.env, releases/<id>/var   links to the shared environment (same as deploy.sh)
#   - public_html/index.php             replaced by the constant entry point from entrypoint.php
#
# What it does NOT change: the database, .htaccess, published assets, the release tree, or any PHP
# file the application executes. The application served afterwards is the release named by
# `current`, which must be the release that was already being served.
#
#   adopt-current-layout.sh [--check] [<release-id>]
#
#   --check   report what would change and exit, changing nothing
#
# Exit codes: 0 adopted (or already adopted, or a clean --check), 1 refused, 2 usage.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
APP_DIR="${APP_DIR:-$(cd "$SCRIPT_DIR" && pwd)}"
RELEASES="$APP_DIR/releases"
PUBLIC_HTML="$APP_DIR/public_html"
CURRENT="$APP_DIR/current"

CHECK=0
ID=""

fail() {
    echo "FAILED: $*" >&2
    exit 1
}

stamp() {
    date -u +%Y%m%dT%H%M%SZ
}

for arg in "$@"; do
    case "$arg" in
        --check) CHECK=1 ;;
        -h|--help) sed -n '2,26p' "$0"; exit 0 ;;
        -*) echo "unknown option: $arg" >&2; exit 2 ;;
        *) ID="$arg" ;;
    esac
done

[ -f "$APP_DIR/.env" ] || fail "no .env at $APP_DIR — refusing to adopt a layout for an environment I cannot see"
[ -d "$PUBLIC_HTML" ] || fail "no document root at $PUBLIC_HTML"

# Already adopted is the normal state after the first run, so it is success rather than an error:
# a script that fails when re-run teaches people not to re-run it.
if [ -L "$CURRENT" ] && [ -f "$CURRENT/public/index.php" ]; then
    echo "already adopted: current -> $(readlink "$CURRENT")"
    exit 0
fi

# A release is usable as the served tree only if it can actually serve. Three things, and the third
# is the one that caught this script out on its first real host:
#
#   public/index.php   the entry point the document root forwards to
#   bin/console        the command surface smoke and the operators use
#   vendor/autoload.php  the runtime dependencies, without which every request is a fatal error
#
# The third was missing from the first version, and a release directory that carried only the first
# two was adopted as if it were servable. It was not: the tree served nothing but a stack trace
# behind the basic-auth challenge. Dependencies are installed per release by deploy.sh, so a release
# without vendor/ is an artifact that was extracted but never composed, not a release.
is_complete() {
    [ -f "$1/public/index.php" ] && [ -f "$1/bin/console" ] && [ -f "$1/vendor/autoload.php" ]
}

# `-prev` directories are snapshots the legacy copy-in-place script wrote *before* publishing, not
# releases: they hold whatever directories existed at the time and are restored by copying pieces
# back. They are the newest thing in the directory on a host that was just deployed, which is
# exactly why the first version of this script picked one. They are never the served tree.
for candidate in $(ls -1dt "$RELEASES"/*/ 2>/dev/null); do
    candidate="${candidate%/}"
    case "$(basename "$candidate")" in
        *-prev) echo "  skip: $(basename "$candidate") — legacy pre-release snapshot" >&2; continue ;;
    esac
    if is_complete "$candidate"; then
        if [ -z "$ID" ]; then ID="$(basename "$candidate")"; fi
        echo "  candidate: $(basename "$candidate") — complete" >&2
    else
        echo "  skip: $(basename "$candidate") — no vendor/autoload.php or entry point" >&2
    fi
done

[ -n "$ID" ] || fail "no servable release under $RELEASES — a release needs vendor/autoload.php, which deploy.sh installs per release. Adopt this host by deploying to it, not by lining up an artifact it cannot run."
RELEASE="$RELEASES/$ID"
is_complete "$RELEASE" || fail "$RELEASE cannot serve: needs public/index.php, bin/console and vendor/autoload.php"
[ -f "$SCRIPT_DIR/entrypoint.php" ] || fail "entrypoint.php is missing beside $0"

echo "adopt: $APP_DIR"
echo "  release:      $ID"
echo "  current:      $CURRENT -> $RELEASE"
echo "  entry point:  $PUBLIC_HTML/index.php from $SCRIPT_DIR/entrypoint.php"

if [ "$CHECK" -eq 1 ]; then
    echo "  --check: nothing changed"
    exit 0
fi

# The shared environment is linked, not copied, exactly as deploy.sh does it: one .env and one var/
# for every release, so a release can never drift into using its own stale secrets.
ln -sfn "$APP_DIR/.env" "$RELEASE/.env"
ln -sfn "$APP_DIR/var" "$RELEASE/var"
echo "  linked:       $RELEASE/.env -> $APP_DIR/.env, $RELEASE/var -> $APP_DIR/var"

# Keep the file being replaced. It is not served afterwards, but it is the only record of what the
# document root held before this script ran, and it costs a few kilobytes.
if [ -f "$PUBLIC_HTML/index.php" ] && [ ! -f "$PUBLIC_HTML/index.php.pre-adoption" ]; then
    cp -p "$PUBLIC_HTML/index.php" "$PUBLIC_HTML/index.php.pre-adoption-$(stamp)"
    echo "  kept:         public_html/index.php.pre-adoption-*"
fi

cp -f "$SCRIPT_DIR/entrypoint.php" "$PUBLIC_HTML/index.php"
echo "  published:    public_html/index.php is now the constant entry point"

ln -sfn "$RELEASE" "$CURRENT"

# Verify by reading back through the same path the web server will take, not by trusting what was
# just written. A symlink that dangles answers 503 with a message, which is safe but is not adopted.
[ -L "$CURRENT" ] || fail "$CURRENT is not a symlink after linking"
[ -f "$CURRENT/public/index.php" ] || fail "$CURRENT/public/index.php does not resolve"

PHP="${PHP:-/opt/alt/php83/usr/bin/php}"
if [ -x "$PHP" ]; then
    "$PHP" -l "$PUBLIC_HTML/index.php" >/dev/null || fail "the published entry point does not parse"
    echo "  syntax:       entry point parses ($PHP -l)"
fi

echo "  verified:     readlink current = $(readlink "$CURRENT")"
echo "  note:         the document root still answers 401 on staging until basic auth is satisfied;"
echo "                that challenge is the proof the docroot is alive, not a failure of this script."
echo "ADOPTED $ID"
