#!/bin/bash
#
# Deploy a release beside the document root, on the host.
#
# The document root on this account is fixed at public_html, so the application lives in the
# domain directory and only public/ is published. This script extracts the artifact into
# releases/<id>, prepares it there, and then makes it live by moving a single symlink. Nothing
# is deleted from the running tree, so the previous release is intact and a rollback is the
# same one-line move in the other direction.
#
# It runs ON THE SERVER, not on a workstation: the host has PHP CLI and Composer, and
# SSH is closed, so commands are issued through the control panel's Terminal.
#
#   deploy.sh <release-id> <artifact.zip> <sha256>
#   deploy.sh --rollback <release-id>
#
# Expected layout:
#   /home/hakimevx/domains/<domain>/                 APP_DIR
#   /home/hakimevx/domains/<domain>/.env                       environment (shared)
#   /home/hakimevx/domains/<domain>/var/                       logs, backups, private uploads (shared)
#   /home/hakimevx/domains/<domain>/current -> releases/<id>   the release being served
#   /home/hakimevx/domains/<domain>/releases/<id>/             extracted artifact (self-contained)
#   /home/hakimevx/domains/<domain>/public_html/               published document root
#
# The third argument is the checksum the build published alongside the artifact. It is required,
# not optional: a check that can be skipped is a check that will be, and an artifact that arrives
# truncated or swapped serves a 500 to patients rather than a message to the operator.
#
# Order matters. The backup runs before anything is mutated, the release gates run before the
# schema moves, migrations run before the symlink moves, and the symlink moves before smoke. Every
# one of those is a point at which the previous release is still the one being served.
#
# Smoke checks read STAGING_AUTH_USER / STAGING_AUTH_PASS from the environment when set,
# because staging sits behind HTTP basic auth. Production needs no credential.
#
# Rehearsal (staging, before the first production use of this script):
#   1. Build an artifact, corrupt one byte, and run it with the correct checksum -> the script
#      must stop at "verify artifact" and leave `current` untouched.
#   2. Deploy a release whose migration fails (add a migration with invalid SQL in a throwaway
#      build) -> the script must stop at "migrate" with the previous release still served.
#   3. Deploy a good release, then `deploy.sh --rollback <previous-id>` -> smoke must pass on the
#      old release and `readlink current` must name it.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"

# Failure and timestamps first: the path resolution below has to be able to refuse, and a refusal that
# reports "command not found" is not a refusal.
fail() { echo "FAILED: $*" >&2; exit 1; }

stamp() { date -u +%Y-%m-%dT%H:%M:%SZ; }

# The domain directory this script deploys to.
#
# It used to default to one specific domain's full path, and on 4 December that default did real
# damage: a copy placed on the production domain deployed to *staging* — extracted the release under
# staging/releases, took a backup of the staging database, assessed the staging gates, and printed
# "not met for staging" to an operator standing in the production directory. It failed safe only
# because the gates stopped it; with the gates met it would have published to staging and reported
# success while production still served the old site.
#
# The first repair derived the directory from this file's own location. That was right in the
# repository — deploy/deploy.sh, one level under the application — and wrong on every host that keeps
# a copy in the domain root beside .env: there it named the *parent* of the domain directory and
# refused with "no .env at /home/hakimevx/domains", which is how it failed on 4 December the second
# time. Both layouts are legitimate, so neither is assumed. The directory that holds .env is the one
# to deploy to, because .env is the file the deploy cannot proceed without; the search is stated
# rather than guessed, and a directory with neither is refused by name.
#
# APP_DIR stays overridable because the self-test supplies a throwaway host, but the default no longer
# names anyone's environment.
if [ -n "${APP_DIR:-}" ]; then
    [ -d "$APP_DIR" ] || fail "APP_DIR=$APP_DIR is not a directory"
    APP_DIR="$(cd "$APP_DIR" && pwd)"
elif [ -f "$SCRIPT_DIR/.env" ]; then
    APP_DIR="$SCRIPT_DIR"
elif [ -f "$SCRIPT_DIR/../.env" ]; then
    APP_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
else
    fail "no .env in $SCRIPT_DIR or $(cd "$SCRIPT_DIR/.." 2>/dev/null && pwd) — this script deploys the directory that holds the environment file, and neither does"
fi

PHP="${PHP:-/opt/alt/php83/usr/bin/php}"
COMPOSER="${COMPOSER:-/usr/local/bin/composer}"
# No default. It comes from APP_URL in the environment being deployed to, so the URL under test is
# the URL the application was built for. An explicit URL (the self-test's) is taken as given.
URL="${URL:-}"
URL_GIVEN="${URL:+yes}"
KEEP_RELEASES="${KEEP_RELEASES:-5}"

RELEASES="$APP_DIR/releases"
PUBLIC_HTML="$APP_DIR/public_html"
CURRENT="$APP_DIR/current"
LOG="$APP_DIR/var/logs/deployments.log"

smoke() {
    local path="$1" expect="$2" auth=() code
    if [ -n "${STAGING_AUTH_USER:-}" ]; then auth=(-u "${STAGING_AUTH_USER}:${STAGING_AUTH_PASS:-}"); fi
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "${auth[@]}" "$URL$path")
    if [ "$code" != "$expect" ]; then
        echo "  smoke $path expected $expect, got $code"
        return 1
    fi
    echo "  smoke $path $code"
    return 0
}

# The console of whatever is serving right now. Before this scheme existed the code sat directly
# in APP_DIR, and that fallback is what lets the first release take a backup of its own database.
live_console() {
    if [ -f "$CURRENT/bin/console" ]; then
        printf '%s\n' "$CURRENT/bin/console"
        return 0
    fi
    if [ -f "$APP_DIR/bin/console" ]; then
        printf '%s\n' "$APP_DIR/bin/console"
        return 0
    fi
    fail "no console to run: neither current/bin/console nor bin/console exists"
}

# Shared state is linked into the release rather than copied, so every release reads the one
# .env and writes to the one var/. Copying them would let a release keep its own stale secrets.
link_environment() {
    local dir="$1"
    ln -sfn "$APP_DIR/.env" "$dir/.env"
    ln -sfn "$APP_DIR/var" "$dir/var"
}

# The URL comes from the environment being deployed to, and is then checked against the directory this
# script sits in. The check is not decoration: the damage on 4 December was a script that inferred one
# fact (where to deploy) and was told another (what to smoke), and nothing compared the two. The same
# mistake in the other direction — a copy of this file on the wrong domain — is what it catches.
#
# An explicitly supplied URL is taken as given, because the self-test runs against a throwaway host it
# names itself. Everything else is read from the environment, and refused when it does not agree with
# where the script is standing.
resolve_url() {
    [ -n "$URL" ] && return 0

    [ -f "$APP_DIR/.env" ] || fail "no .env at $APP_DIR — nothing to read APP_URL from"

    URL=$(sed -n 's/^APP_URL=//p' "$APP_DIR/.env" | head -1 | tr -d '"' | tr -d "'" | tr -d ' ')

    case "$URL" in
        https://?*) ;;
        '') fail "APP_URL is empty in $APP_DIR/.env — smoke would have nothing to test" ;;
        *) fail "APP_URL is $URL, not https — refusing to deploy a release and then smoke it over plain http" ;;
    esac

    HOST=${URL#https://}
    HOST=${HOST%%/*}
    DOMAIN=$(basename "$APP_DIR")

    [ "$HOST" = "$DOMAIN" ] || [ "$HOST" = "www.$DOMAIN" ] || fail \
        "this script is in $APP_DIR but APP_URL names $HOST — refusing to deploy a release to one domain while smoking another"

    return 0
}

# The gate answer a deployment must satisfy is the answer for the environment it deploys *to*.
#
# Before this, the script asked the production question everywhere, so a staging host could never
# deploy once any gate was unmet — including the credential gate, which staging is allowed to run
# with when a signed acceptance record says so. Asking the production question on staging did not
# make staging safer; it made the rehearsal of the deploy path impossible, which is the opposite.
#
# The environment comes from the release's own .env, because that is the file the application reads
# and therefore the one that decides what it refuses. DEPLOY_TARGET overrides it for a deliberate
# test. An unknown APP_ENV is a refusal rather than a guess.
deploy_target() {
    local env_value

    if [ -n "${DEPLOY_TARGET:-}" ]; then
        printf '%s\n' "$DEPLOY_TARGET"
        return 0
    fi

    env_value=$(sed -n 's/^APP_ENV=//p' "$APP_DIR/.env" | head -1 | tr -d '"' | tr -d "'" | tr -d ' ')

    case "$env_value" in
        production) printf 'production\n' ;;
        staging) printf 'staging\n' ;;
        '') fail "APP_ENV is unset in $APP_DIR/.env and DEPLOY_TARGET was not given" ;;
        *) fail "APP_ENV=$env_value has no release-gate target; pass DEPLOY_TARGET explicitly" ;;
    esac
}

# The document root's entry point. Constant across releases, and deliberately so: it is the file
# that makes the symlink the switch. It carries its own failure mode, because a document root that
# points at nothing must say so rather than emit a blank 200.
#
# The file is published from entrypoint.php beside this script, not from a heredoc, because
# adopt-current-layout.sh publishes the same file. Two copies of this text would be two things to
# keep in step, and the one that fell behind would be the one nobody was looking at.
publish_entry_point() {
    [ -f "$SCRIPT_DIR/entrypoint.php" ] || fail "entrypoint.php is missing beside $0"
    cp -f "$SCRIPT_DIR/entrypoint.php" "$PUBLIC_HTML/index.php"
    # cp keeps the source's mode, and a copy fetched with curl is 600. A document-root file the web
    # server cannot read is an outage that looks like a wrong URL — the same lesson the htpasswd file
    # taught on staging, where 640 made every credential fail. Set the mode here rather than trusting
    # whatever mode the file arrived with.
    chmod 644 "$PUBLIC_HTML/index.php"
    return 0
}

rollback() {
    local id="$1"
    local target="$RELEASES/$id"

    [ -d "$target" ] || fail "no release at $target"
    [ -f "$target/public/index.php" ] || fail "$target is not a complete release"

    local previous
    previous=$(readlink "$CURRENT" || true)

    ln -sfn "$target" "$CURRENT"
    echo "  current: ${previous:-none} -> $target"

    RC=0
    smoke / 200 || RC=1
    smoke /healthz 200 || RC=1

    printf '%s rollback id=%s operator=%s result=%s\n' \
        "$(stamp)" "$id" "${USER:-unknown}" "$([ $RC -eq 0 ] && echo ok || echo smoke-failed)" >> "$LOG"

    echo "NOTE: schema changes are not reversed. If this release applied a coordinated or"
    echo "      irreversible migration, restore the pre-deployment dump as well."

    if [ $RC -ne 0 ]; then
        fail "smoke failed after rolling back to $id"
    fi

    echo "ROLLBACK $id OK"
    exit 0
}

[ $# -ge 1 ] || fail "usage: deploy.sh <release-id> <artifact.zip> <sha256> | deploy.sh --rollback <release-id>"
if [ "$1" = "--rollback" ]; then
    [ $# -eq 2 ] || fail "usage: deploy.sh --rollback <release-id>"
    resolve_url
    rollback "$2"
fi

[ $# -eq 3 ] || fail "usage: deploy.sh <release-id> <artifact.zip> <sha256>"

ID="$1"
ZIP="$2"
EXPECTED=$(printf '%s' "$3" | tr 'A-F' 'a-f')

printf '%s' "$ID" | grep -Eq '^[A-Za-z0-9._-]+$' || fail "release id may only contain letters, digits, dot, underscore and hyphen"

[ -f "$ZIP" ] || fail "artifact not found: $ZIP"
[ -f "$APP_DIR/.env" ] || fail "no .env at $APP_DIR — refusing to deploy blind"

resolve_url

# Printed because the failure this replaces was silent about it: the operator believed they were
# deploying production and the script was working on staging. Two lines make that impossible to miss.
echo "  app    $APP_DIR"
echo "  url    $URL"

mkdir -p "$RELEASES" "$APP_DIR/var/logs" "$APP_DIR/var/backups" "$APP_DIR/var/cache" "$APP_DIR/var/private-uploads" "$PUBLIC_HTML"

echo "== 1/9 verify artifact"
SUM=$(sha256sum "$ZIP" | cut -d' ' -f1)
echo "  artifact $SUM  $(basename "$ZIP")"
echo "  expected $EXPECTED"
[ "$SUM" = "$EXPECTED" ] || fail "checksum mismatch: the artifact on this host is not the one the build published"

echo "== 2/9 extract to releases/$ID"
rm -rf "${RELEASES:?}/$ID"
mkdir -p "$RELEASES/$ID"
unzip -q -o "$ZIP" -d "$RELEASES/$ID" || fail "unzip"
[ -f "$RELEASES/$ID/public/index.php" ] || fail "artifact has no public/index.php"
[ -f "$RELEASES/$ID/bin/console" ] || fail "artifact has no bin/console"

echo "== 3/9 compose dependencies (no dev packages)"
( cd "$RELEASES/$ID" && "$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress )
[ -f "$RELEASES/$ID/vendor/autoload.php" ] || fail "vendor/autoload.php missing"
chmod +x "$RELEASES/$ID/bin/console"

echo "== 4/9 link the shared environment"
link_environment "$RELEASES/$ID"

echo "== 5/9 back up the database (encrypted)"
# Resolved into a variable first. In the command position this read "$(live_console)", so the refusal
# ran in a subshell and vanished: the deploy carried on with an empty path, and the interpreter was
# invoked with no command at all. On this host that printed a backup line for a backup that never
# happened. A console that cannot be found stops the deploy.
CONSOLE=$(live_console) || exit 1
if ! "$PHP" "$CONSOLE" db:backup --require-encryption; then
    fail "the pre-deployment backup did not complete — nothing has been changed"
fi

echo "== 6/9 release gates and configuration"
TARGET=$(deploy_target)
echo "  gates for target: $TARGET"
"$PHP" "$RELEASES/$ID/bin/console" release:gates --target="$TARGET" || fail "release:gates is not met for $TARGET (§3.3: no single gate authorises a release)"
"$PHP" "$RELEASES/$ID/bin/console" config:check || fail "config:check rejected this environment"

echo "== 7/9 migrate"
( cd "$RELEASES/$ID" && "$PHP" bin/console migrate ) || fail "migration failed; the previous release is still serving"
( cd "$RELEASES/$ID" && "$PHP" bin/console migrate:status ) | awk '
    NR > 1 && NF >= 4 && ($3 != "yes" || $4 != "ok") {
        print "  not applied or drifted: " $0
        bad = 1
    }
    END { exit bad }' || fail "migrations are not all applied"

echo "== 8/9 publish"
# Assets first, entry point last. The entry point is what makes the new release reachable, so it
# is written after everything it depends on is in place.
mkdir -p "$PUBLIC_HTML"
HTKEEP=$(mktemp)
if [ -f "$PUBLIC_HTML/.htaccess" ]; then cp -f "$PUBLIC_HTML/.htaccess" "$HTKEEP"; fi
rm -f "$PUBLIC_HTML/index.html"
cp -R "$RELEASES/$ID/public/." "$PUBLIC_HTML/"
if [ -s "$HTKEEP" ]; then cp -f "$HTKEEP" "$PUBLIC_HTML/.htaccess"; fi
rm -f "$HTKEEP"

# The document root is owned by the environment, not by the release: staging carries basic auth
# and noindex, production does not. Only index.php is overwritten, and only with the stub.
publish_entry_point

PREVIOUS=$(readlink "$CURRENT" || true)
ln -sfn "$RELEASES/$ID" "$CURRENT"
echo "  current: ${PREVIOUS:-none} -> $(readlink "$CURRENT")"

echo "== 9/9 permissions and smoke"
chmod 750 "$APP_DIR/var/private-uploads" "$APP_DIR/var/backups" "$APP_DIR/var/logs"
chmod 640 "$APP_DIR/.env"

RC=0
smoke / 200 || RC=1
smoke /healthz 200 || RC=1
smoke /login 200 || RC=1
smoke /admin 403 || RC=1

printf '%s deploy id=%s sha256=%s operator=%s result=%s\n' \
    "$(stamp)" "$ID" "$SUM" "${USER:-unknown}" "$([ $RC -eq 0 ] && echo ok || echo smoke-failed)" >> "$LOG"

# Keep the newest N releases. The one being served is never a candidate, whatever the count.
ls -1dt "$RELEASES"/* 2>/dev/null | while read -r old; do
    [ "$old" = "$(readlink "$CURRENT")" ] && continue
    printf '%s\n' "$old"
done | tail -n +$((KEEP_RELEASES + 1)) | while read -r old; do rm -rf "$old"; done

if [ $RC -ne 0 ]; then
    if [ -n "${PREVIOUS:-}" ]; then
        echo "SMOKE FAILED — the release is live but unhealthy. Roll back with: deploy.sh --rollback $(basename "$PREVIOUS")"
    else
        echo "SMOKE FAILED — the release is live but unhealthy, and there is no previous release to return to."
    fi
    exit 1
fi

echo "RELEASE $ID OK"
