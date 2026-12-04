#!/bin/bash
#
# R-06's cases and the first-deploy bootstrap, run against stubs, on any machine with bash.
#
# The rehearsal on staging proves the deployment path against the real host. This proves the same
# control flow without a host, so a change that reorders the steps — publishing before migrating,
# moving `current` before smoke — is a red build rather than a discovery during a release. The two
# are not substitutes: this one cannot tell you that the site came back, only that the script
# refuses where it claims to refuse.
#
# Stubs stand in for php, composer and curl. They are scripted, not simulated: php answers the four
# commands deploy.sh calls, composer creates the vendor tree the script checks for, curl returns the
# status code the case wants. Nothing here touches a network or a database.
#
#   deploy/tests/rehearsal-selftest.sh
#
# Exit 0 when every case behaves as documented, 1 otherwise.

set -uo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"

# The harness runs from two places: `deploy/tests/` in this repository, and flat beside the scripts
# on a host (deploy.sh, adopt-current-layout.sh and this file in the same directory). It resolves the
# scripts by looking for them rather than by assuming a depth — the first version assumed the
# repository layout, and run on the host it cheerfully reported 22 failures for scripts it never
# found, which is worse than not running at all.
if [ -n "${DEPLOY_DIR:-}" ]; then
    DEPLOY_DIR="$(cd "$DEPLOY_DIR" && pwd)"
elif [ -f "$HERE/../deploy.sh" ]; then
    DEPLOY_DIR="$(cd "$HERE/.." && pwd)"
elif [ -f "$HERE/deploy.sh" ]; then
    DEPLOY_DIR="$HERE"
else
    echo "cannot find deploy.sh beside this script or one level up; set DEPLOY_DIR" >&2
    exit 1
fi
WORK="$(mktemp -d "${TMPDIR:-/tmp}/deploy-selftest.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0

ok() {
    PASS=$((PASS + 1))
    printf '  ok    %s\n' "$1"
}

bad() {
    FAIL=$((FAIL + 1))
    printf '  FAIL  %s\n' "$1"
    printf '        %s\n' "${2:-}"
}

expect_eq() {
    if [ "$1" = "$2" ]; then ok "$3"; else bad "$3" "expected [$2], got [$1]"; fi
}

expect_contains() {
    case "$1" in
        *"$2"*) ok "$3" ;;
        *) bad "$3" "expected output to contain [$2]; got: $(printf '%s' "$1" | tr '\n' '|')" ;;
    esac
}

# ---------------------------------------------------------------- stubs

STUBS="$WORK/stubs"
mkdir -p "$STUBS"

cat > "$STUBS/php" <<'STUB'
#!/bin/bash
# php stub: answers the commands deploy.sh runs, with the outcome named by STUB_* variables.

# deploy.sh runs composer through the interpreter — "$PHP" "$COMPOSER" install — because on shared
# hosting the binary is not on PATH. Without this delegation the stub swallowed that call, exited 0,
# and every case stopped at "vendor/autoload.php missing": the harness was red for a reason that had
# nothing to do with the script it exists to test.
if [ "${1:-}" = "${COMPOSER:-}" ]; then
    shift
    exec composer "$@"
fi

for arg in "$@"; do
    case "$arg" in
        release:gates)
            if [ "${STUB_GATES:-pass}" = "pass" ]; then echo "All seven gates are met."; exit 0; fi
            echo "1 of 7 gates are not met."; exit 1 ;;
        config:check) exit 0 ;;
        migrate:status) printf 'Migration\tName\tApplied\tState\n0048\texample\tyes\tok\n'; exit 0 ;;
        migrate)
            if [ "${STUB_MIGRATE:-pass}" = "fail" ]; then echo "SQLSTATE[42000]: syntax error"; exit 1; fi
            echo "migrated"; exit 0 ;;
        db:backup) echo "backup written"; exit 0 ;;
        -l|--lint) exit 0 ;;
    esac
done
exit 0
STUB

cat > "$STUBS/composer" <<'STUB'
#!/bin/bash
# composer stub: the only thing deploy.sh checks afterwards is vendor/autoload.php.
[ -f composer.json ] || { echo "composer stub: no composer.json in $(pwd)" >&2; exit 1; }
mkdir -p vendor && printf '<?php // stub\n' > vendor/autoload.php
exit 0
STUB

cat > "$STUBS/curl" <<'STUB'
#!/bin/bash
# curl stub: prints the status code, like curl -w '%{http_code}'.
#
# Per path, because the four smoke probes do not share an answer: /admin is expected to be 403 and
# returning 200 for it is exactly the failure the probe exists to catch. Returning 200 for everything
# made a correct deploy look unhealthy, which is why this case could never pass.
if [ -n "${STUB_SMOKE_CODE:-}" ]; then
    printf '%s' "$STUB_SMOKE_CODE"
    exit 0
fi

case "$*" in
    */admin) printf '403' ;;
    *) printf '200' ;;
esac
exit 0
STUB

chmod +x "$STUBS"/*
export PATH="$STUBS:$PATH"
export PHP="$STUBS/php" COMPOSER="$STUBS/composer"
export URL="https://staging.example.test"

# ---------------------------------------------------------------- fixtures

# Builds a throwaway host: shared .env and var/, one complete release already serving, a document
# root with the pre-adoption copy of index.php, and one good artifact.
new_host() {
    local host="$1"

    mkdir -p "$host/var/logs" "$host/public_html" "$host/releases/20260101-000000/public" \
        "$host/releases/20260101-000000/bin" "$host/releases/20260101-000000/vendor" \
        "$host/releases/20260101-000001-nopkg/public" "$host/releases/20260101-000001-nopkg/bin"

    printf 'APP_ENV=staging\nAPP_NAME=selftest\n' > "$host/.env"
    printf '<?php // pre-adoption entry point\n' > "$host/public_html/index.php"
    printf 'BASIC\n' > "$host/public_html/.htaccess"
    printf '<?php // release entry point\n' > "$host/releases/20260101-000000/public/index.php"
    printf '#!/bin/sh\n' > "$host/releases/20260101-000000/bin/console"
    # vendor/autoload.php is part of what makes a directory a release, not an optimisation: adoption
    # refuses to point `current` at a tree that would fatal on every request. This fixture did not
    # carry it, so it described a host that could not exist — and case 0 went red on 4 December when
    # that rule was added to adopt-current-layout.sh (`is_complete`).
    printf '<?php // composed dependencies\n' > "$host/releases/20260101-000000/vendor/autoload.php"

    # The same directory without it: extracted, never composed. Adoption must skip it by name rather
    # than pick it because it is newer.
    printf '<?php // release entry point\n' > "$host/releases/20260101-000001-nopkg/public/index.php"
    printf '#!/bin/sh\n' > "$host/releases/20260101-000001-nopkg/bin/console"

    # A release artifact: public/index.php and bin/console are the two things deploy.sh insists on.
    local src="$host/.artifact"
    mkdir -p "$src/public" "$src/bin"
    printf '<?php // new release\n' > "$src/public/index.php"
    printf '#!/bin/sh\n' > "$src/bin/console"
    printf '{"name":"selftest/selftest"}\n' > "$src/composer.json"

    # Either archiver will do; neither being present is a failure of the harness rather than a
    # silent skip, because a harness that quietly does nothing is worse than no harness.
    if command -v zip >/dev/null 2>&1; then
        ( cd "$src" && zip -qr "$host/artifact.zip" . )
    elif command -v python3 >/dev/null 2>&1; then
        ( cd "$src" && python3 -m zipfile -c "$host/artifact.zip" public bin composer.json )
    else
        echo "this harness needs zip or python3 to build an artifact" >&2
        exit 1
    fi

    cp "$host/artifact.zip" "$host/artifact-corrupt.zip"
    printf 'x' | dd of="$host/artifact-corrupt.zip" bs=1 seek=40 count=1 conv=notrunc 2>/dev/null
}

sha_of() {
    sha256sum "$1" | cut -d' ' -f1
}

run_deploy() {
    local host="$1"
    shift
    APP_DIR="$host" bash "$DEPLOY_DIR/deploy.sh" "$@" 2>&1
}

current_of() {
    readlink "$1/current" 2>/dev/null || printf 'none'
}

# ---------------------------------------------------------------- case 0: adoption

echo "case 0 — adopt the release layout on a host that serves code in place"

H="$WORK/host0"
new_host "$H"

OUT=$(APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" --check 2>&1)
expect_contains "$OUT" "--check: nothing changed" "check mode reports and changes nothing"
expect_eq "$(current_of "$H")" "none" "--check did not create the symlink"

OUT=$(APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" 2>&1)
expect_contains "$OUT" "skip: 20260101-000001-nopkg" "a directory without vendor/autoload.php is skipped by name, not adopted for being newest"
expect_contains "$OUT" "ADOPTED 20260101-000000" "adoption names the release it adopted"
expect_eq "$(current_of "$H")" "$H/releases/20260101-000000" "current points at the existing release"
if cmp -s "$H/public_html/index.php" "$DEPLOY_DIR/entrypoint.php"; then
    ok "the published entry point is entrypoint.php byte for byte"
else
    bad "the published entry point is entrypoint.php byte for byte" "files differ"
fi
if [ -f "$H/releases/20260101-000000/.env" ] && [ -L "$H/releases/20260101-000000/.env" ]; then
    ok "the release links the shared .env rather than copying it"
else
    bad "the release links the shared .env rather than copying it" "missing or not a symlink"
fi
ls "$H/public_html"/index.php.pre-adoption-* >/dev/null 2>&1 &&
    ok "the replaced entry point is kept" || bad "the replaced entry point is kept" "no backup written"

OUT=$(APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" 2>&1)
expect_contains "$OUT" "already adopted" "a second run is a no-op, not a failure"

# ---------------------------------------------------------------- case 1

echo "case 1 — a corrupted artifact with the published checksum stops before anything is published"

H="$WORK/host1"
new_host "$H"
APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" >/dev/null 2>&1
BEFORE=$(current_of "$H")

OUT=$(run_deploy "$H" 20260202-000000 "$H/artifact-corrupt.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "checksum mismatch" "case 1 refuses on the checksum"
expect_eq "$(current_of "$H")" "$BEFORE" "case 1 leaves current untouched"
if [ -d "$H/releases/20260202-000000" ]; then
    bad "case 1 did not extract a release" "releases/20260202-000000 was created"
else
    ok "case 1 did not extract a release"
fi

# ---------------------------------------------------------------- case 2

echo "case 2 — a release whose migration fails stops at migrate and keeps serving the previous one"

H="$WORK/host2"
new_host "$H"
APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" >/dev/null 2>&1
BEFORE=$(current_of "$H")

OUT=$(STUB_MIGRATE=fail run_deploy "$H" 20260202-000001 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "migration failed; the previous release is still serving" "case 2 refuses at migrate"
expect_eq "$(current_of "$H")" "$BEFORE" "case 2 leaves current untouched"

# ---------------------------------------------------------------- case 3

echo "case 3 — a release that passes everything goes live, and rollback returns to the previous one"

H="$WORK/host3"
new_host "$H"
APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" >/dev/null 2>&1
ORIGINAL=$(current_of "$H")

OUT=$(run_deploy "$H" 20260202-000002 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "RELEASE 20260202-000002 OK" "case 3 publishes the release"
expect_eq "$(current_of "$H")" "$H/releases/20260202-000002" "the symlink moved to the new release"
expect_contains "$OUT" "current: $ORIGINAL -> $H/releases/20260202-000002" "the move is printed with both ends"

OUT=$(run_deploy "$H" --rollback 20260101-000000)
expect_contains "$OUT" "ROLLBACK 20260101-000000 OK" "case 3 rolls back to the previous release"
expect_eq "$(current_of "$H")" "$H/releases/20260101-000000" "the symlink is back on the previous release"
expect_contains "$OUT" "schema changes are not reversed" "rollback says what it does not undo"

OUT=$(run_deploy "$H" --rollback 29991231-000000)
expect_contains "$OUT" "no release at" "rollback refuses a release that does not exist"

# ---------------------------------------------------------------- case 4

echo "case 4 — unmet release gates stop the deploy before the schema moves"

H="$WORK/host4"
new_host "$H"
APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" >/dev/null 2>&1
BEFORE=$(current_of "$H")

OUT=$(STUB_GATES=fail run_deploy "$H" 20260202-000003 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "release:gates is not met for staging" "case 4 refuses on the gates, naming the target"
expect_eq "$(current_of "$H")" "$BEFORE" "case 4 leaves current untouched"

# The gate question must be the one for the environment being deployed to, and production must not
# be reachable by leaving DEPLOY_TARGET unset on a staging host.
OUT=$(DEPLOY_TARGET=production STUB_GATES=fail run_deploy "$H" 20260202-000004 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "release:gates is not met for production" "an explicit target is honoured"

printf 'APP_ENV=qa\n' > "$H/.env"
OUT=$(run_deploy "$H" 20260202-000005 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "has no release-gate target" "an unknown APP_ENV is refused rather than guessed"

# ---------------------------------------------------------------- case 5

echo "case 5 — a smoke failure is reported with the rollback instruction and leaves a log line"

H="$WORK/host5"
new_host "$H"
APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" >/dev/null 2>&1

OUT=$(STUB_SMOKE_CODE=500 run_deploy "$H" 20260202-000006 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "SMOKE FAILED" "case 5 reports the failure"
expect_contains "$OUT" "deploy.sh --rollback 20260101-000000" "case 5 names the release to return to"
expect_contains "$(cat "$H/var/logs/deployments.log" 2>/dev/null)" "result=smoke-failed" "case 5 records the failure"

# ---------------------------------------------------------------- case 6

echo "case 6 — the script finds the directory it deploys to instead of assuming where it is"

# Two layouts are legitimate and this covered neither: the repository keeps deploy.sh one level under
# the application, and a host keeps a copy in the domain root beside .env. The 4 December default named
# a specific domain; the first repair named $SCRIPT_DIR/.. and then refused on the host with
# "no .env at /home/hakimevx/domains" — the parent of the domain, not the domain. Both are asserted
# here, plus the refusal when neither directory holds an environment file.

# (a) the host layout: deploy.sh beside .env and public_html, as a copy lands on a domain
H="$WORK/host6-home"
new_host "$H"
cp "$DEPLOY_DIR/deploy.sh" "$DEPLOY_DIR/entrypoint.php" "$H/"
chmod 600 "$H/entrypoint.php"          # what `curl -o` leaves behind, and cp preserves it

OUT=$(bash "$H/deploy.sh" 20260202-000007 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")" 2>&1)
expect_contains "$OUT" "  app    $H" "a script in the domain root deploys that domain, not its parent"
expect_contains "$OUT" "RELEASE 20260202-000007 OK" "and completes against it"
expect_eq "$(stat -c '%a' "$H/public_html/index.php")" "644" \
    "the published entry point is readable even when entrypoint.php arrived as 600"

# (b) the repository layout: deploy.sh one level under the directory that holds .env
H2="$WORK/host6-repo/app"
new_host "$H2"
mkdir -p "$H2/deploy"
cp "$DEPLOY_DIR/deploy.sh" "$DEPLOY_DIR/entrypoint.php" "$H2/deploy/"

OUT=$(bash "$H2/deploy/deploy.sh" 20260202-000008 "$H2/artifact.zip" "$(sha_of "$H2/artifact.zip")" 2>&1)
expect_contains "$OUT" "  app    $H2" "a script one level down deploys the directory above it"
expect_contains "$OUT" "RELEASE 20260202-000008 OK" "and completes against it"

# (c) neither directory holds an environment file: refused, by name, naming where it looked
H3="$WORK/host6-none"
mkdir -p "$H3/deploy"
cp "$DEPLOY_DIR/deploy.sh" "$H3/deploy/"

OUT=$(bash "$H3/deploy/deploy.sh" 20260202-000009 "$H3/artifact.zip" deadbeef 2>&1)
expect_contains "$OUT" "no .env in" "a directory with no environment file is refused"
expect_contains "$OUT" "$H3" "and the refusal names where it looked"

# ---------------------------------------------------------------- case 7

echo "case 7 — a host with no schema is prepared without asking a gate it cannot yet answer"

# The deadlock this covers: stage 6 asks release:gates, several gates read tables the migrations
# create, so a host that has never migrated answers "open" and the deploy refuses — and no first
# deploy can ever pass the check that gates it. Bootstrap migrates and stops. The two properties
# worth asserting are the ones that make it safe: it publishes nothing, and it does not weaken the
# deploy that follows.
H="$WORK/host7"
new_host "$H"
cp "$H/public_html/index.php" "$H/docroot-before"

OUT=$(run_deploy "$H" --bootstrap 20260202-000010 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")

expect_contains "$OUT" "the gates are not asked here" "bootstrap says the gates were deferred, and why"
expect_contains "$OUT" "BOOTSTRAP 20260202-000010 OK" "bootstrap completes"
expect_contains "$OUT" "nothing is being served yet" "bootstrap says it published nothing"
expect_eq "$(current_of "$H")" "none" "bootstrap did not move current"
if [ -d "$H/releases/20260202-000010" ]; then
    ok "bootstrap extracted the release it prepared"
else
    bad "bootstrap extracted the release it prepared" "no releases/20260202-000010"
fi
if cmp -s "$H/public_html/index.php" "$H/docroot-before"; then
    ok "bootstrap left the document root alone"
else
    bad "bootstrap left the document root alone" "index.php changed"
fi
expect_contains "$(cat "$H/var/logs/deployments.log" 2>/dev/null)" "bootstrap id=20260202-000010" \
    "bootstrap records what it did, in the same log as a deploy"

OUT=$(STUB_GATES=fail run_deploy "$H" 20260202-000010 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "backup written" "the first publish backs up the schema the bootstrap created, through the release's own console"
expect_contains "$OUT" "release:gates is not met for staging" "the deploy after a bootstrap still refuses an unmet gate"
expect_eq "$(current_of "$H")" "none" "and it still publishes nothing"

# A host that already serves a release has a schema the migrations have run against. Bringing it
# forward is a repair with its own procedure, not a bootstrap, and saying so is cheaper than letting
# an operator discover the difference on a live host.
H="$WORK/host7-serving"
new_host "$H"
APP_DIR="$H" bash "$DEPLOY_DIR/adopt-current-layout.sh" >/dev/null 2>&1

OUT=$(run_deploy "$H" --bootstrap 20260202-000011 "$H/artifact.zip" "$(sha_of "$H/artifact.zip")")
expect_contains "$OUT" "already serves" "bootstrap refuses a host that already serves a release"
expect_eq "$(current_of "$H")" "$H/releases/20260101-000000" "and leaves what is serving untouched"

# ---------------------------------------------------------------- summary

echo
echo "passed: $PASS   failed: $FAIL"

if [ "$FAIL" -ne 0 ]; then
    exit 1
fi

exit 0
