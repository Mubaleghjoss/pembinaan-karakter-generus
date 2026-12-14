# Mobile notifications (Laravel + Flutter)

## Staging activation

Use only isolated staging with dummy accounts, private storage, dedicated caches and outbound blocked. No production registrations or credentials. See [release gates](ADMIN_ADDITIVE_RELEASE.md): after all six base migrations and separate approval, stop writers and scheduler, restore-test backups and inspect each path with `--pretend` first. Start with `MOBILE_NOTIFICATIONS_ENABLED=false`, `MOBILE_DOMAIN_EVENTS=false`, `FCM_ENABLED=false`, `STUDENT_IDENTITY_REVIEWED=false`; leave FCM project and credentials unset. Run from the verified staging release root, checking DDL, unchanged old values and ledger after **each** command; never run an unrestricted migrate.

```sh
php artisan migrate --force --path=database/migrations/2026_10_11_090000_create_mobile_notification_inbox.php
php artisan migrate --force --path=database/migrations/2026_10_11_110000_create_mobile_domain_events.php
php artisan migrate --force --path=database/migrations/2026_10_11_120000_create_mobile_announcements.php
php artisan migrate --force --path=database/migrations/2026_10_12_190000_mobile_notification_thread.php
```

The first migration binds devices. It adds nullable role/session bindings and creates `mobile_notifications`, `mobile_notification_preferences`, `mobile_notification_deliveries`. Old device records **cannot receive** until re-registered: inferring ortu from a Siswa model is unsafe. Keep APP_KEY stable for encrypted tokens. Back up before changes; down drops notification data.

* `MOBILE_NOTIFICATIONS_ENABLED=true` (default): inbox and worker available after migration. False or missing schema: producers/worker no-op, notification endpoints 503. Device registration requires binding columns independently.
* `FCM_ENABLED=false` (default): inbox only. No new deliveries and no sending. Previously pending rows pause and can resume when re-enabled; review stale pending rows before enabling. For an approved staging smoke test enable FCM HTTP v1, grant only messaging send access, set `FCM_PROJECT_ID`, `FCM_CREDENTIALS` (absolute readable Google service-account JSON outside web root/repo), and `FCM_ENABLED=true`. Refresh cached config/routes and restart long-lived processes through the normal staging process. Never ship or log service credentials or device tokens. Use staging app identifiers and Android channel `pkg_aktivitas`; request OS notification permission separately.
* Run `php artisan notifications:deliver --limit=50` manually or Laravel scheduler every minute (`php artisan schedule:run` via existing cron; note this also runs other scheduled tasks). In-process scheduled callback, no child process/queue daemon needed. Shared cache lock recommended. Batches 1–200, default 50, stop claiming after 40 seconds. Monitor age/count by status and sanitized warning logs. Verify with dummy staff/siswa/ortu accounts, including role switch and opt-out before considering rollout.

* `MOBILE_DOMAIN_EVENTS=false` (default) gates observed domain writes and timed events, **not** chat or announcements. Enable only after reviewing schedules, audiences and the current and previous five WIB minute buckets including minute −5. Existing tasks/schedules due in that window can notify immediately. Announcements have the same grace window; older unpublished schedules are missed, not bulk published. No general history scan or creation of deliveries for old inbox rows. Before restarting check pending **and sending** rows including expired leases: there is no universal queue TTL. Block push activation on any unaudited backlog or legacy direct chat jobs lacking thread keys.

### Staging smoke and recovery

After schema checks, enable inbox only, refresh staging caches and reload PHP/long-lived processes. Run commands individually on dummy staging only (ticks are real, not dry runs). Repeat config refresh after each flag change. Verify route verbs and named callbacks. Only enable domain events for intentional dummy due-window checks; keep FCM off.

```sh
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan route:list --path=api/v1
php artisan schedule:list
php artisan notifications:announcements
php artisan notifications:events
php artisan notifications:deliver --limit=50
```

One scheduler only (example installation paths); callbacks `mobile-announcements`, `mobile-domain-events`, `mobile-notifications` every minute with overlap locks 10/10/5 minutes. Requires shared atomic cache locks. Review unrelated PWA sends and Quran scan cleanup before enabling cron; do not run on shared data.

```cron
* * * * * cd /srv/pkgenerus-staging/current && /usr/bin/php artisan schedule:run
```

Use actual staging login flows, not impersonation. POST `/api/v1/login` (username/password) for active admin and ordinary staff, `/api/v1/siswa/login` (nis/password) and `/api/v1/ortu/login` (username/password) for the same child, using initialized dummy credentials. Keep PATs in memory only. Verify device POST/DELETE with synthetic token, rebind across roles and logout (old PAT denied); check 401 anonymous, 403 wrong admin role and 404 foreign detail/read/file. Send direct messages both ways and group as another member; mute, refresh and unmute, verify inbox still updates, settings isolated and no deliveries with FCM off. Check pagination, unread badge, read/read-all, delete. Admin preview one individual, create/edit a private PDF draft, publish, verify matching recipient only, read stats and expiry. Schedule another for next minute; tick twice and verify one recipient notice. Verify old missed schedules stay missed, no historical delivery on registration. Use fake transport tests for delivery; no live provider required.

Rollback: stop scheduler and writers, set all three mobile flags false, rebuild config and reload processes; stop device registration separately (flag independent). Preserve private files, APP_KEY, schema and ledger. Do not run down. Revert only to a compatible build; pre-binding token writers can leave stale bindings, so block them and require reviewed re-registration before push. Inspect partial DDL, missed publications and queued jobs before restart. Published/read data and in-flight sends cannot be undone by flags.

## HTTP contract

All requests: `Authorization: Bearer <Sanctum PAT>`, `Accept: application/json`, JSON bodies. No client-supplied recipient. Active User with staff wildcard or login-eligible Siswa token with exactly one of `siswa`/`ortu`. Separate inboxes/preferences even with identical numeric IDs. Normal Laravel 401 unauthorized, 403 unsuitable token/account, 404 missing/deleted/other account, 422 validation, 429 throttle, 503 unavailable. Success 200. Base `/api/v1/notifications`:

* `GET /` newest ID first. Optional query `page` 1..1000000, `per_page` 1..100 (20), `category` one key below, `unread=1` only unread (`0` all). Example `{"data":[{"id":7,"category":"chat","title":"Pesan baru","body":"Buka aplikasi untuk membaca pesan.","route":"/chat","created_at":"2026-10-11T09:00:00+07:00","read_at":null}],"meta":{"current_page":1,"last_page":1,"per_page":20,"total":1,"unread_count":1}}`. ISO-8601 dates. Total filtered, unread_count account-wide. Refresh page 1 on resume, dedupe IDs across pages.
* `GET /unread-count` → `{"data":{"unread_count":1}}`.
* `POST /{id}/read` or `POST /read-all`, no body → `{"data":{"updated":1}}` (0 if already read). Inbox read state independent of chat read receipts.
* `DELETE /{id}` → `{"data":{"deleted":true}}`. Redacts text; keeps tombstone for idempotency.
* `GET /preferences`, `PATCH /preferences` or `PUT /preferences` → `{"data":{...settings}}`. Write partial settings directly (without `data`); omitted values retained including nested categories. Defaults:

```json
{"push_enabled":true,"hide_preview":true,"direct_push":true,"group_push":true,"muted_threads":[],"quiet_start":null,"quiet_end":null,"categories":{"chat":true,"task":true,"submission":true,"verification":true,"attendance":true,"reminder":true,"announcement":true,"material":true,"achievement":true}}
```

Flutter uses GET `/notifications` (not GET by ID), GET/PATCH `/notifications/preferences` under `/api/v1`. For chat use returned `thread_key` (`pamong:N`, `siswa:N`, `group:N`); PATCH `{"thread":"group:7","muted":true}` or false, not a replacement array. Maximum 500 distinct keys per account. Suppresses push at enqueue and delivery, not inbox. Old direct keys remain NULL (no per-thread mute); groups derive from group ID. For live announcements use `announcement_id` with GET `/announcements/{id}`; GET `/announcements`, POST `/{id}/read` and `/read-all` under that collection. Admin `/admin/announcements`: GET list/detail, POST create and **POST** `/{id}` to edit (JSON or multipart), POST `/preview`, POST `/{id}/publish`, GET `/{id}/stats`; both collections GET `/{id}/files/{image|pdf}` with bearer. Inbox read alone does not mark announcement read; expired announcements may leave generic inbox entries.

Quiet hours: distinct paired `HH:mm` Asia/Jakarta, start inclusive/end exclusive, overnight allowed, both null clears. During quiet time delivery waits for end. Category/master off suppresses push, not inbox. Push text **always** generic; hide_preview additionally masks destination. No names, excerpts, event keys or subject IDs in push. FCM `data` strings only `notification_id`, `route`. Treat push as an invalidation hint, not authorization. Refresh current authenticated inbox and match ID before navigation; unknown/unavailable route → `/notifications`; never open arbitrary URLs or bypass feature access checks. Clear local inbox and badge on account switch/logout.

Device endpoint `/api/v1/mobile/device-token`: `POST {"token":"...","platform":"android","app_version":"1.0"}` (token 20..4096, android/ios, app_version optional max 50) → `{"success":true,"data":{"id":1,"platform":"android","registered":true}}`. Register on authenticated startup, FCM rotation, PAT refresh and account change. One binding per token hash, most recent registration wins. `DELETE {"token":"..."}` before rotation/logout → `{"success":true,"message":"..."}`; session-scoped and idempotent. `POST /api/v1/logout` or `/api/v1/siswa-account/logout` revokes current PAT and associated devices only. Expired/deleted PAT cannot deliver even without explicit logout.

## Producer contract

Resolve `app(\App\Services\MobileNotificationService::class)`. Exact public entry points:

```php
enqueue(string $role, int $id, string $eventKey, string $category, string $title, string $body, string $route = '/notifications'): void
enqueueMany(iterable $accounts, string $eventKey, string $category, string $title, string $body, string $route = '/notifications', ?int $groupId = null, ?string $thread = null): void
```

`$accounts` yields tuples `['staff', $userId]`, `['siswa', $siswaId]`, `['ortu', $siswaId]`. Positive integer IDs; groupId reserved for chat membership checks. Resolve **authorized audience server-side**, explicitly decide whether to include parents. No global blast by default. Call within default DB transaction or after successful mutation, not during GET. Supply repeatable stable keys namespaced by producer and occurrence, e.g. `task:42:published:3`, `submission:123:created`, `verification:123:revision:2`, `attendance:77:recorded`, `reminder:task:42:2026-10-11`, `announcement:8:published`, `material:9:published`, `achievement:badge:17:earned:4`. One SHA-256 key per account, first write wins even after deletion. Category keys exactly as above. Nonblank title ≤120 characters, body ≤500, plain text, minimize personal data. Routes allowlist `/notifications`, `/chat`, `/tasks`, `/attendance`, `/announcements`, `/materials`, `/achievements` only; agree client support first. Invalid payload throws. Example:

```php
$inbox->enqueueMany([['siswa', $id], ['ortu', $id]], "task:$taskId:published", 'task', 'Tugas baru', 'Buka aplikasi.', '/tasks');
```

Chat model created hooks cover API/web direct rows and active group members except sender. Pamong raw bulk insert calls service explicitly. No second send in controllers. Siswa-addressed messages are not mirrored to ortu; web parent-originated rows use the existing student sender identity. No message text copied. See [domain event producers](NOTIFICATION_EVENTS.md) and [admin announcements, stats and Flutter API](NOTIFICATION_ANNOUNCEMENTS.md); existing browser PWA flows are separate. Reserve category `announcement` for the announcement service: worker requires live recipient metadata.

## Delivery guarantees and tests

After commit (immediate outside transaction), recipients streamed in chunks of 100 and checked for account eligibility. Each inbox insert and its eligible device rows commit together; no network in producer. Large fan-out still costs synchronous DB time: partition very large audiences in the producer. Post-commit callback is not a transactional outbox with the source: process failure or enqueue failure can lose events; replay same stable keys for recovery. Logs omit content. No automatic pruning; plan retention for terminal deliveries and dedupe tombstones.

Worker rechecks unread/nondeleted, settings, group membership/activity where applicable, account eligibility, PAT role/expiry, device ownership/session and revocation. Domain-specific access remains producer and destination responsibility. Leases reclaim after 3 min. At most five attempts, retry intervals 1/2/4/8 min. Terminal statuses sent/skipped/revoked/failed. Only typed FCM UNREGISTERED 404 revokes a matching unchanged device; other errors retry without revocation. Delivery at least once under ambiguous HTTP outcomes; in-flight sends cannot be recalled. Deduplicate by notification ID. Do not treat provider acceptance as proof of display.

`tests/Feature/MobileNotificationTest.php` requires testing, dummy 32-byte APP_KEY, uncached config, DB_CONNECTION=sqlite DB_DATABASE=:memory: and no DB URL, array session/cache, null logging. Run only that file via PHPUnit with `--do-not-cache-result`; harness bypasses normal env file, fakes FCM and HTTP, refuses other DB configurations. Real FCM service refuses testing environment.
