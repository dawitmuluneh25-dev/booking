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
#   deploy.sh --bootstrap <release-id> <artifact.zip> <sha256>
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
# Two stages changed on 10 December after the first production release, and both changed because the
# deploy reported OK over a site that was partly broken:
#
#   * stage 8 installs the document-root rules from deploy/htaccess.<target> in the artifact, keeping the
#     file it replaces in var/backups. It used to preserve whatever .htaccess the host already had,
#     which made the production redirect map a manual step — and manual steps are not repeated
#     (TD-BLD-03).
#   * stage 9 smokes the twelve published URLs, not only the four this script's author chose. Five of
#     the seven legacy paths were 404 at the moment `RELEASE … OK` was printed (TD-DEP-02).
#
# A third change followed the same day: stage 9 used to accept a `301` and stop, so two legacy paths
# redirected correctly into a 404 and the deploy stayed green. It now follows each hop and asserts the
# destination (TD-DEP-03).
#
# Stage 1 also prints the artifact's `RELEASE` stamp, so a release can be traced to a commit. An
# artifact without one still deploys, and says that it cannot be traced (TD-BLD-02).
#
# --bootstrap serves the one case that order cannot: an environment with no schema yet. Stage 6 asks
# for the release gates, and several of them read tables the migrations create, so a host that has
# never migrated answers "open" — correctly — and the deploy refuses. A first deploy can therefore
# never satisfy the gate it must pass, and the workaround people reach for is to migrate by hand from
# a hand-extracted directory, which is exactly how staging came to serve code and schema that
# disagreed by ten migrations for two weeks.
#
# Bootstrap breaks that circle without weakening anything: verify, extract, compose, link, migrate,
# report. It moves no symlink, writes no entry point, publishes no asset and closes no gate. The
# deploy that follows it is an ordinary one and is refused exactly as before while a gate is unmet.
# A host that already serves a release is refused, because migrating a serving host outside the gate
# is the drift above rather than a bootstrap; deploy-rehearsal.md §6.2 is the repair for that host.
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

# One HTTP status, with the staging credential when one is set.
status_of() {
    if [ -n "${STAGING_AUTH_USER:-}" ]; then
        curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
            -u "${STAGING_AUTH_USER}:${STAGING_AUTH_PASS:-}" "$URL$1"
    else
        curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$URL$1"
    fi
}

# Every published URL, and where each one has to end up.
#
# A row is "path accepted[,accepted] follow follow-accepted[,follow-accepted]", where `follow` is `-`
# when the URL is not a redirect. The first version of this stopped at the 301, and on 10 December that
# was not enough: two legacy paths redirected correctly to `/services/fnac` and
# `/services/abscess_drainage`, both of which were 404, and the deploy reported OK. A redirect that
# points at nothing is worse than a missing redirect, because it is cached — so the check follows the
# hop and asserts the destination, not the intent (TD-DEP-03).
#
# `/referrers` follows to `/my-referrals`, which answers 403 to an anonymous caller and 200 to a
# signed-in one. Both are correct; 404 is not. `/how-it-works` and `/contact` leave the host, so they
# carry no follow target — the redirect is the whole assertion.
#
# `/sitemap.xml` and `/robots.txt` belong in this list and are deliberately absent for now: they were 404
# for four days while nothing noticed (TD-SEO-01), and the release that adds them was withdrawn on
# 10 December because it failed the suite. Probing them before they exist would fail every deploy for a
# reason the deploy cannot fix. They go back in the same commit that brings the two files back.
smoke_public() {
    local path codes follow fcodes code fcode accepted faccepted failed=0
    while read -r path codes follow fcodes; do
        [ -n "${path:-}" ] || continue

        code=$(status_of "$path")

        accepted=no
        case ",$codes," in *",$code,"*) accepted=yes ;; esac

        if [ "$accepted" = yes ]; then
            echo "  smoke $path $code"
            if [ "$code" = "404" ]; then
                echo "        gate 1 has not published this page; content:publish is what serves it"
            fi
        else
            echo "  smoke $path expected $codes, got $code"
            failed=1
            continue
        fi

        if [ -n "${follow:-}" ] && [ "$follow" != "-" ]; then
            fcode=$(status_of "$follow")
            faccepted=no
            case ",${fcodes:-200}," in *",$fcode,"*) faccepted=yes ;; esac

            if [ "$faccepted" = yes ]; then
                echo "  smoke $path -> $follow $fcode"
            else
                echo "  smoke $path -> $follow expected ${fcodes:-200}, got $fcode"
                echo "        the redirect is correct and its destination is not: a cached 301 into a 404"
                failed=1
            fi
        fi
    done <<EOF
$PUBLIC_URLS
EOF
    return $failed
}

# Whether the release lets the platform name itself and its exact patch level.
#
# Reported, not enforced, and the distinction is deliberate. `Header always unset X-Powered-By` in the
# rules stage 8 installs is one of two fixes; the other is `expose_php = Off` in the panel's PHP
# options, which no artifact can set. A deploy that failed on a host setting it cannot change would be
# red for a reason the operator can only fix elsewhere, and the honest thing is to name it and let the
# deploy succeed. A deploy that said nothing is how the disclosure survived every release so far
# (TD-SEC-02).
header_disclosure() {
    local path probe leaked=0
    for path in / /login /healthz; do
        probe=$(curl -sI --max-time 20 "$URL$path" 2>/dev/null | tr -d '\r')
        if printf '%s' "$probe" | grep -qi '^x-powered-by:'; then
            echo "  header $path still sends X-Powered-By"
            leaked=1
        fi
    done

    if [ "$leaked" -eq 1 ]; then
        echo "        set expose_php = Off in the panel's PHP options for this domain: the rules unset"
        echo "        the header, so the SAPI is emitting it after them (TD-SEC-02). Not a deploy failure."
    else
        echo "  header X-Powered-By absent on /, /login and /healthz"
    fi

    return 0
}

# The URLs the public was given, and what each must answer.
#
# The four probes in stage 9 are the paths whoever wrote this script chose: `/`, `/healthz`, `/login`,
# `/admin`. On 10 December all four answered as expected while five of the site's own sitemap URLs
# returned 404, because `deploy/` was not in the artifact and the redirect map therefore could not be
# installed. The release printed OK over a site whose printed referral cards were broken. A harness
# that tests what its author thought of is a harness that cannot catch an omission, which is the only
# kind of failure that matters here.
#
# So the set below is the published URL list, not a sample of it. A row is
# "path accepted[,accepted] follow follow-accepted[,follow-accepted]", described above.
#
# `/privacy` and `/booking-policy` accept 404 because gate 1 decides whether content is published and
# a staging host may legitimately deploy before it is; the 404 is reported with the reason rather than
# hidden, because the alternative — failing a deploy over unpublished content — teaches operators to
# ignore a red smoke.
#
# **Redirect destinations do not get that allowance, and the asymmetry is deliberate.** A policy page
# nobody has been given a link to is a gap; a printed and indexed URL that redirects into a 404 is a
# defect, and it is the one that produced this check. `/services/fnac` and `/services/abscess_drainage`
# must answer 200 or the deploy is red — which means the three approved service pages have to be
# published before this deploy can pass stage 9. That is the point: the check now fails on the fault it
# was written for, and the remedy is `content:publish`, not a weaker expectation.
#
# `/sitemap.xml` and `/robots.txt` take no allowance either, for a different reason: they are the crawl
# surface itself. A robots.txt that 404s is no crawl policy at all, and a sitemap that 404s is a document
# search engines have been told to read and cannot. Neither depends on gate 1 — one is a file the release
# ships, the other is generated from the same `servable()` call the services index uses — so a 404 here is
# the code being wrong, never content being unpublished.
PUBLIC_URLS='
/ 200 - -
/privacy 200,404 - -
/booking-policy 200,404 - -
/sitemap.xml 200 - -
/robots.txt 200 - -
/request 301 /request-account 200
/referrers 301 /my-referrals 200,403
/procedures 301 /services 200
/procedures/biopsy-fnac 301 /services/fnac 200
/procedures/abscess-drainage 301 /services/abscess_drainage 200
/how-it-works 301 - -
/contact 301 - -
'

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

# Whether anything is serving from here, asked without dying when the answer is no. live_console
# refuses when there is no console, which is right for a deploy and wrong for the question "is this
# the first release on this host?" — a fresh environment has no console to run and nothing to protect.
has_live_console() {
    [ -f "$CURRENT/bin/console" ] || [ -f "$APP_DIR/bin/console" ]
}

# One key from the shared environment, quoted or not. Used only by the diagnostic below, which needs
# the database's address rather than the application's opinion of it.
env_value() {
    sed -n "s/^$1=//p" "$APP_DIR/.env" | head -1 | tr -d '"' | tr -d "'" | tr -d ' '
}

# How many tables this environment's database already has, or nothing when that cannot be established.
#
# Stage 5 used to decide whether a backup was needed by looking for a `bin/console` on disk
# (`has_live_console`). That is a filesystem question asked about a database, and it answers wrongly in
# exactly the case it exists for: a host whose release directory was wiped, or whose `current` symlink
# was removed, while the database behind it is full of patients' referrals. `--bootstrap` would then
# skip the backup and the run creates a schema over data it never copied.
#
# So the question is put to the database. A schema with no tables has nothing to protect; a schema with
# any tables must be copied before anything touches it, whatever the document root looks like.
#
# When no `mysql` client exists the caller falls back to the old test, and says that it did: a weaker
# answer stated out loud is worth more than a silent one, and the harness runs against stubs that have
# no database at all.
database_table_count() {
    command -v mysql >/dev/null 2>&1 || return 1

    local host port name user password
    host=$(env_value DB_HOST); port=$(env_value DB_PORT)
    name=$(env_value DB_NAME); user=$(env_value DB_USER); password=$(env_value DB_PASSWORD)

    [ -n "$host" ] && [ -n "$name" ] && [ -n "$user" ] || return 1

    # The password is passed in MYSQL_PWD rather than on the command line, where every process on the
    # host can read it from `ps`. This runs as the deploying user on a shared panel host.
    MYSQL_PWD="$password" mysql \
        --batch --skip-column-names \
        --host="$host" --port="${port:-3306}" --user="$user" \
        --execute="SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$name'" \
        2>/dev/null | head -1 | tr -dc '0-9'
}

# A console that reaches this environment's database, for the backup at stage 5. Normally the live
# one. On the first publish after a bootstrap nothing is serving yet, so the release being deployed is
# the only code that exists and is asked instead — it is already linked to the shared .env, so it is
# talking to the same database the schema was created in.
#
# Refusing there would have made the first publish impossible on a host that had just been prepared
# for it, which is the same deadlock --bootstrap exists to remove, one stage later.
console_for_backup() {
    if has_live_console; then
        live_console
        return 0
    fi
    if [ -f "$RELEASES/$ID/bin/console" ]; then
        printf '%s\n' "$RELEASES/$ID/bin/console"
        return 0
    fi
    fail "no console to run: nothing serves from $APP_DIR and releases/$ID/bin/console is missing"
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

# The document root's rewrite rules, installed from the release instead of inherited from the host.
#
# Until this existed the rules were environment-owned in the worst sense: `deploy.sh` preserved
# whatever `.htaccess` was already in `public_html` and the artifact did not carry the production
# file, so the map was copied onto the host by hand at cutover. That worked once. On the next deploy
# the rules would stay (they are preserved, after all) but any change to them would not arrive, and a
# host that was ever published without the manual step served 404 on seven URLs — which is exactly
# what happened on 10 December.
#
# Three refusals, each for a failure that costs a site rather than a run:
#
#   * the artifact ships no file for this target — say so by name, keep what is installed, and do not
#     pretend the rules are current. An older artifact stays deployable.
#   * the shipped file names an `AuthUserFile` this host does not have — install nothing. On staging
#     that file is what makes every credential fail, and a deploy that breaks sign-in to refresh a
#     redirect map has traded a small problem for a larger one.
#   * `SKIP_HTACCESS=1` — someone is deliberately managing the file by hand.
#
# The previous file is kept under var/backups with a timestamp, because the one thing worse than not
# installing new rules is installing them with no way back.
install_document_root_rules() {
    local target="$1"
    local shipped="$RELEASES/$ID/deploy/htaccess.$target"
    local installed="$PUBLIC_HTML/.htaccess"
    local authpath backup

    if [ "${SKIP_HTACCESS:-0}" = "1" ]; then
        echo "  .htaccess SKIP_HTACCESS=1 — public_html keeps the rules it has"
        return 0
    fi

    if [ ! -f "$shipped" ]; then
        echo "  .htaccess this artifact carries no deploy/htaccess.$target"
        echo "            keeping the installed file; the redirect map is not verified by this deploy"
        return 0
    fi

    authpath=$(sed -n 's/^[[:space:]]*AuthUserFile[[:space:]]\{1,\}//p' "$shipped" | head -1 | tr -d '"' | tr -d "'")
    if [ -n "$authpath" ] && [ ! -f "$authpath" ]; then
        echo "  .htaccess deploy/htaccess.$target needs $authpath, which does not exist here"
        echo "            keeping the installed file: installing it would fail every request"
        return 0
    fi

    if [ -f "$installed" ] && cmp -s "$shipped" "$installed"; then
        echo "  .htaccess public_html already matches deploy/htaccess.$target"
        return 0
    fi

    if [ -f "$installed" ]; then
        backup="$APP_DIR/var/backups/htaccess-$(date -u +%Y%m%dT%H%M%SZ).bak"
        cp -f "$installed" "$backup"
        chmod 640 "$backup"
        echo "  .htaccess previous file kept at var/backups/$(basename "$backup")"
    fi

    cp -f "$shipped" "$installed"
    chmod 644 "$installed"
    echo "  .htaccess installed deploy/htaccess.$target"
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

# --bootstrap is a mode, not a fourth argument: it changes what stages 5 to 7 do and stops before
# anything is published. It is parsed before the rollback branch so the two can never be combined.
BOOTSTRAP=0
if [ "${1:-}" = "--bootstrap" ]; then
    BOOTSTRAP=1
    shift
fi

[ $# -ge 1 ] || fail "usage: deploy.sh <release-id> <artifact.zip> <sha256> | deploy.sh --bootstrap <release-id> <artifact.zip> <sha256> | deploy.sh --rollback <release-id>"
if [ "$1" = "--rollback" ]; then
    [ $# -eq 2 ] || fail "usage: deploy.sh --rollback <release-id>"
    if [ "$BOOTSTRAP" -eq 1 ]; then
        fail "--bootstrap and --rollback are different errands; ask for one"
    fi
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

# Refused before anything is created, not after. A host that already serves a release has a schema
# the migrations have already been applied to; bringing it forward outside the gates is the repair
# described in deploy-rehearsal.md §6.2, and calling it a bootstrap would hide that it is a repair.
if [ "$BOOTSTRAP" -eq 1 ] && { [ -e "$CURRENT" ] || [ -L "$CURRENT" ]; }; then
    fail "this host already serves $(basename "$(readlink "$CURRENT" 2>/dev/null || printf '%s' "$CURRENT")") — bootstrap prepares an environment that serves nothing. A serving host whose schema is behind is brought forward with migrate from the extracted release (deploy-rehearsal.md §6.2), because that changes the schema under code that is already answering requests"
fi

mkdir -p "$RELEASES" "$APP_DIR/var/logs" "$APP_DIR/var/backups" "$APP_DIR/var/cache" "$APP_DIR/var/private-uploads" "$PUBLIC_HTML"

echo "== 1/9 verify artifact"
SUM=$(sha256sum "$ZIP" | cut -d' ' -f1)
echo "  artifact $SUM  $(basename "$ZIP")"
echo "  expected $EXPECTED"
[ "$SUM" = "$EXPECTED" ] || fail "checksum mismatch: the artifact on this host is not the one the build published"

# What this artifact is, not only what it weighs.
#
# A checksum proves the bytes arrived intact. It says nothing about which commit produced them, and on
# 10 December the artifact that went live had been assembled by hand on the host from an older zip and
# a file fetched from GitHub — a fact that existed only in a conversation. The build writes `RELEASE`
# (commit, release id, environment, build time, dirty flag); this prints it before anything is
# extracted, and says so plainly when it is missing rather than implying provenance it does not have.
PROVENANCE=$(unzip -p "$ZIP" RELEASE 2>/dev/null || true)
if [ -n "$PROVENANCE" ]; then
    echo "  built  $(printf '%s' "$PROVENANCE" | tr '\n' ' ' | sed 's/  */ /g; s/ $//')"
else
    echo "  built  no RELEASE file — this artifact cannot be traced to a commit (TD-BLD-02)"
fi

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
# The question is "does this database hold a schema?", asked of the database where possible (TD-DEP-01).
# Nothing serving is not evidence of nothing to lose.
TABLES=$(database_table_count || true)
if [ -z "${TABLES:-}" ]; then
    echo "  the table count could not be read (no mysql client, or the credentials were refused):"
    echo "  falling back to whether a console exists, which is the weaker question this stage used to ask"
    if has_live_console; then TABLES=unknown-serving; else TABLES=unknown-nothing-serving; fi
fi

if [ "$TABLES" = "0" ] || { [ "$TABLES" = "unknown-nothing-serving" ] && [ "$BOOTSTRAP" -eq 1 ]; }; then
    # No tables anywhere: there is no data behind a schema to protect, and asking for a backup of a
    # database the next stage is about to create would stop the one run that can create it.
    echo "  the database holds 0 tables: there is no schema to protect before the first one exists"
    echo "  take an encrypted backup as the first act after this run, before the first publish"
else
    case "$TABLES" in
        ''|unknown-*) ;;
        *) echo "  the database already holds $TABLES table(s): a backup is taken whatever serves" ;;
    esac
    # Resolved into a variable first. In the command position this read "$(live_console)", so the refusal
    # ran in a subshell and vanished: the deploy carried on with an empty path, and the interpreter was
    # invoked with no command at all. On this host that printed a backup line for a backup that never
    # happened. A console that cannot be found stops the deploy.
    CONSOLE=$(console_for_backup) || exit 1
    if ! "$PHP" "$CONSOLE" db:backup --require-encryption; then
        fail "the pre-deployment backup did not complete — nothing has been changed"
    fi
fi

echo "== 6/9 release gates and configuration"
TARGET=$(deploy_target)
echo "  gates for target: $TARGET"
if [ "$BOOTSTRAP" -eq 1 ]; then
    # Not a skip: a deferral with a stated reason and a place it is honoured. The gates are reported
    # at the end of this run, once the tables they read exist. Stated here as well as in the header
    # because this is the line an operator reads when they wonder whether they just bypassed a gate.
    echo "  bootstrap: the gates are not asked here — several of them read tables the migrations"
    echo "  create, so asking now is what makes a first deploy impossible. They are reported after"
    echo "  the migration, and the deploy that publishes this release is refused while any is unmet."
    "$PHP" "$RELEASES/$ID/bin/console" config:check || fail "config:check rejected this environment"
else
    "$PHP" "$RELEASES/$ID/bin/console" release:gates --target="$TARGET" || fail "release:gates is not met for $TARGET (§3.3: no single gate authorises a release)"
    "$PHP" "$RELEASES/$ID/bin/console" config:check || fail "config:check rejected this environment"
fi

echo "== 7/9 migrate"
( cd "$RELEASES/$ID" && "$PHP" bin/console migrate ) || fail "migration failed; the previous release is still serving"
( cd "$RELEASES/$ID" && "$PHP" bin/console migrate:status ) | awk '
    NR > 1 && NF >= 4 && ($3 != "yes" || $4 != "ok") {
        print "  not applied or drifted: " $0
        bad = 1
    }
    END { exit bad }' || fail "migrations are not all applied"

if [ "$BOOTSTRAP" -eq 1 ]; then
    echo "== bootstrap: schema prepared, nothing published"
    # Reported, not enforced, and reported here rather than at stage 6 because the tables now exist:
    # a gate that answers "no such table" would be a schema gap dressed as an unmet gate. `|| true`
    # because an unmet gate is the expected result of a first bootstrap, not a failure of the run.
    "$PHP" "$RELEASES/$ID/bin/console" release:gates --target="$TARGET" || true

    printf '%s bootstrap id=%s sha256=%s operator=%s result=ok\n' \
        "$(stamp)" "$ID" "$SUM" "${USER:-unknown}" >> "$LOG"

    echo
    echo "BOOTSTRAP $ID OK — the environment is prepared; nothing is being served yet."
    echo "  schema   migrated, and migrate:status verified every migration applied"
    echo "  release  releases/$ID extracted, dependencies composed, .env and var linked"
    echo "  gates    reported above; publishing is refused while any of them is unmet"
    echo
    echo "Next, in this order:"
    echo "  1. take an encrypted backup now that a schema exists:"
    echo "     $PHP $RELEASES/$ID/bin/console db:backup --require-encryption"
    echo "  2. complete the attestations the gate report above names"
    echo "  3. publish with the ordinary deploy, which re-checks everything and is the only path"
    echo "     that moves current:"
    echo "     deploy.sh $ID $(basename "$ZIP") $SUM"
    exit 0
fi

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

# The preserved file above is the last resort, not the answer: the release ships the rules for this
# target, and installing them here is what makes the redirect map part of a deploy instead of a step
# somebody remembers. Ordered after the copy so the shipped file cannot be overwritten by public/'s.
install_document_root_rules "$TARGET"

# The entry point is the one document-root file the release always overwrites, and only with the stub:
# it is what makes the symlink the switch. The rules are installed above, from deploy/htaccess.<target>.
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

# Then the site the public actually visits. The four above answer for the application; these answer
# for the URLs that were indexed before it existed, and they are the ones a build exclusion breaks.
smoke_public || RC=1

# And what the responses say about the platform. Reported rather than asserted: half the remedy is a
# panel setting this script cannot reach, so a red deploy would be the wrong signal (TD-SEC-02).
header_disclosure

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
