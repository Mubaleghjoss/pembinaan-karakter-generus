#!/usr/bin/env bash
# Focused guardrails for staging deploy safety; run without a staging host.
set -euo pipefail

script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/deploy-staging.sh"

[ -x "$script" ] || { echo "deploy-staging.sh must be executable" >&2; exit 1; }
bash -n "$script"

grep -Fq 'flock -n 9' "$script"
grep -Fq 'validate_release_source' "$script"
grep -Fq 'ensure_runtime_group_write_access' "$script"
grep -Fq 'runtime_paths_are_group_writable' "$script"
grep -Fq 'sudo -n /usr/local/sbin/pkgenerus-staging-admin fix-permissions' "$script"
if grep -Fq 'command -v pkgenerus-staging-admin' "$script"; then
    echo "staging deploy must use the approved absolute permission helper via sudo -n" >&2
    exit 1
fi
grep -Fq "the release was not activated" "$script"
if grep -Eq '(^|[[:space:];])chgrp([[:space:];]|$)' "$script"; then
    echo "staging deploy must not change runtime file groups as the deploy user" >&2
    exit 1
fi

permission_line="$(grep -nF 'ensure_runtime_group_write_access' "$script" | tail -n 1 | cut -d: -f1)"
activation_line="$(grep -nF 'ln -sfn "$release_dir" "$APP_ROOT/current.next"' "$script" | cut -d: -f1)"
[ "$permission_line" -lt "$activation_line" ] || {
    echo "runtime permission repair must complete before release activation" >&2
    exit 1
}

cache_line="$(grep -nF '(umask 0077; php artisan config:cache)' "$script" | cut -d: -f1)"
acl_line="$(grep -nF 'Unexpected config cache ACL.' "$script" | cut -d: -f1)"
push_line="$(grep -nF 'php artisan staging:verify-webpush' "$script" | cut -d: -f1)"
[ "$permission_line" -lt "$cache_line" ] && [ "$cache_line" -lt "$acl_line" ] && \
    [ "$acl_line" -lt "$push_line" ] && [ "$push_line" -lt "$activation_line" ] || exit 1
grep -Fq 'chmod 0640 "$config_file"' "$script"
grep -Fq 'u::rw-,u:www-data:r--,g::---,m::r--,o::---' "$script"
grep -Fq 'WEBPUSH_BLOCKED=YES' "$script"

# A new --activate process must reset 077 even when no extraction occurs.
line_of() { grep -nF "$1" "$script" | cut -d: -f1; }
mask_line="$(grep -nx 'umask 022' "$script" | cut -d: -f1)"
[ "$mask_line" -lt "$(line_of 'release_sha="${1:-}"')" ]
[ "$(grep -cE '(^|[ (])umask [0-9]' "$script")" -eq 3 ]
grep -Fq '(umask 0007; php artisan view:cache)' "$script"
[ "$(line_of 'Broad permission repair refused:')" -lt "$(line_of 'sudo -n /usr/local/sbin/pkgenerus-staging-admin')" ]
grep -Fq 'if [ -n "$cached" ] || [ -L "$CURRENT_LINK" ]' "$script"
grep -Fq 'runtime_dir="$SHARED_DIR/storage"' "$script"
[ "$(line_of 'Unsafe staging runtime directory:')" -lt "$(line_of 'Cannot inspect shared storage.')" ]
if grep -Eq 'artisan (optimize:clear|cache:clear)' "$script"; then exit 1; fi
grep -Fq 'find -P "$tree" ! -path "$config_file"' "$script"
grep -Fq 'u::rwX,u:www-data:rX,g::---,m::rX,o::---' "$script"
[ "$(line_of 'php artisan view:cache')" -lt "$(line_of 'Cannot grant www-data release access.')" ]
[ "$(line_of 'Cannot grant www-data release access.')" -lt "$acl_line" ]
[ "$(line_of 'php artisan view:cache')" -lt "$(line_of 'Blade ACL verification failed.')" ]
[ "$(line_of 'BLADE_ACCESS_VERIFIED=')" -lt "$activation_line" ]
grep -Fq 'setfacl -P -m u:www-data:r-- "$view"' "$script"
for guard in '($config["fcm"]["enabled"] ?? null) === false' 'Staging identity or FCM suppression unverified.' \
    'vendor/autoload.php public/index.php public/build/manifest.json' 'Missing www-data read ACL:' \
    'node scripts/vps/verify-vite-manifest-assets.mjs' 'No built CSS asset found.' 'No built JavaScript asset found.'; do
    [ "$(line_of "$guard")" -lt "$activation_line" ] || exit 1
done
probe_line="$(line_of 'for endpoint in sessions schedule reports reminders drafts sessions/00000000-0000-4000-8000-000000000000/duty; do')"
[ "$activation_line" -lt "$probe_line" ]
[ "$probe_line" -lt "$(line_of 'retained_inactive=0')" ]
grep -Fq '401) ;;' "$script"
if grep -Eq '(^|[[:space:]])(systemctl|service|reload|restart|chmod -R|setfacl -R)([[:space:]]|$)' "$script"; then exit 1; fi
grep -Fq 'current.next' "$script"
grep -Fq 'smoke_url "$STAGING_URL/up" "200"' "$script"
grep -Fq 'smoke_url "$STAGING_URL/login" "200 302"' "$script"
grep -Fq 'smoke_url "$STAGING_URL/tracer-bacaan-quran" "200 302"' "$script"
grep -Fq 'No built CSS asset found.' "$script"
grep -Fq 'No built JavaScript asset found.' "$script"
grep -Fq 'No public storage image found; storage image smoke check skipped.' "$script"
grep -Fq '[ "$candidate_real" = "$current_release" ]' "$script"

if grep -Eq 'artisan[[:space:]]+(migrate|migrate:|db:|schema:)' "$script"; then
    echo "staging deploy must not run database commands" >&2
    exit 1
fi

# An omitted or mistaken action must stop before checking host paths.
sha=0000000000000000000000000000000000000000
if result="$(bash "$script" "$sha" 2>&1)" || [[ "$result" != *'Usage:'* ]]; then exit 1; fi
if result="$(bash "$script" "$sha" --prepare-typo 2>&1)" || [[ "$result" != *'Unknown deployment action.'* ]]; then exit 1; fi
source_only_line="$(grep -nF 'STATUS=SOURCE_PREPARED_ONLY' "$script" | cut -d: -f1)"
shared_line="$(grep -nF 'mkdir -p "$SHARED_DIR/storage/$directory"' "$script" | cut -d: -f1)"
[ "$source_only_line" -lt "$shared_line" ] && [ "$shared_line" -lt "$activation_line" ] || exit 1

# Exercise the exact archive pathspec without touching a release, DB or storage.
grep -Fq "':(exclude)storage' ':(exclude)public/storage'" "$script"
grep -Fq 'Unexpected tracked runtime path:' "$script"
grep -Fq 'Release storage is unsafe.' "$script"
cd "$(dirname "$script")/../.."
entries="$(git archive HEAD -- . ':(exclude)storage' ':(exclude)public/storage' | tar -tf -)"
if grep -Eq '^(public/)?storage(/|$)' <<<"$entries"; then
    echo 'runtime storage found in release archive' >&2
    exit 1
fi
for required in artisan composer.lock package-lock.json public/index.php scripts/vps/verify-vite-manifest-assets.mjs; do
    grep -Fxq "$required" <<<"$entries"
done

echo "deploy-staging static checks passed"
