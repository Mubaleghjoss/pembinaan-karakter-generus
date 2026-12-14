# Pengumuman Aplikasi — Laravel and Flutter contract

Extends [NOTIFICATIONS.md](NOTIFICATIONS.md); independent of the [domain event switch](NOTIFICATION_EVENTS.md). Admin web sidebar **Admin → Pengumuman Aplikasi** (`/admin/announcements`): save draft to preview, open a saved row to edit, publish immediately or schedule in WIB and inspect counts. The separate **Siaran Chat** link opens the existing `/admin-broadcast`; no chat copies, public chat attachments, old broadcasts or PWA messages are imported. Suggested Flutter entries: `/announcements` for all authenticated accounts, admin management under Admin only. This change implements Laravel, not Flutter screens.

## Transport

Prefix `/api/v1`; send `Accept: application/json`, `Authorization: Bearer <Sanctum PAT>` including file requests. JSON except multipart uploads and binary download success. MobileAccount rules as in NOTIFICATIONS.md; management additionally requires active admin User with staff token. Standard success 200; 401 unauthenticated, 403 role/token, 404 absent/outside audience/expired recipient resource, 409 not draft, 422 validation including empty audience at publish, 429 throttled, 503 inbox/schema unavailable. Web uses session and CSRF, never send PAT to external links.

## Recipient

* `GET /announcements?page=1&per_page=20&unread=1` (optional page 1..1000000, per_page 1..100, unread 0 default or 1). Published newest first, live snapshot only. Example:

```json
{"data":[{"id":8,"title":"Pertemuan","body":"Sabtu pagi","link":null,"priority":"important","published_at":"2026-10-12T01:00:00.000000Z","expires_at":null,"has_image":false,"has_pdf":true,"read_at":null}],"meta":{"current_page":1,"last_page":1,"total":1,"per_page":20,"unread_count":1}}
```

* `GET /announcements/8` → `{"data":<same object>}`. No read side effects. Date fields ISO UTC or null. Render title/body as text. Open optional HTTPS link only after explicit user action, externally, no auth headers. `GET /announcements/8/files/image` or `/files/pdf` (same prefix `/announcements/8`): authenticated attachment; don't forward credentials on redirects or store in public cache.
* `GET /announcements/unread-count` → `{"data":{"unread_count":1}}` across all live announcements for account. `POST /announcements/8/read` after opening or `POST /announcements/read-all`, empty body → `{"data":{"updated":1}}` (changed recipient rows, repeat 0). Also marks matching nondeleted inbox rows read. Reading/deleting the generic notification alone is **not** proof of reading the announcement. Generic inbox history remains after expiry. Notification IDs are not announcement IDs: refresh list on `/announcements` hints; clear account state on switch/logout.

## Admin

Base `/api/v1/admin/announcements`. `POST /preview` with `{"audience":{"type":"grade","role":"siswa","grade":"smp_7"}}` → `{"data":{"total":12,"roles":{"siswa":12}}}`. One audience per announcement:

* `{"type":"all"}` explicitly includes active staff and both student and parent accounts of active (not graduated) students. `{"type":"role","role":"staff"}` one mobile role: staff, siswa or ortu.
* `{"type":"individual","role":"ortu","target_id":42}` positive ID of User for staff, Siswa for siswa/ortu. Group filters require role siswa **or** ortu: `{"type":"pamong","role":"siswa","target_id":3}` active PamongSiswa assignments for pamong ID; `{"type":"kelompok","role":"ortu","target_id":4}` members of unarchived kelompok binaan ID; grade uses school_grade exactly `smp_7`, `smp_8`, `smp_9`, `sma_10`, `sma_11`, `sma_12`, `pranikah`. Preview is an estimate; membership fixed at publication, not dynamically revoked by later transfers. No push opt-in needed to receive announcement.

`POST /` create draft or `POST /8` replace draft fields:

```json
{"title":"Pertemuan","body":"Sabtu pagi","priority":"important","link":"https://example.org/info","audience":{"type":"individual","role":"ortu","target_id":42}}
```

Required title ≤120, body ≤10000, priority `normal` or `important` (display only), audience as above. Optional link ≤2048 HTTPS hostname without credentials/port, omitted clears. Multipart uses `audience[type]`, `audience[role]`, `audience[target_id]` or `audience[grade]`, optional binary `image` JPEG/PNG/WebP ≤4096 KiB and `pdf` PDF ≤10240 KiB, omitted files retained. Host upload limits may be lower. `GET /8/files/image` and `GET /8/files/pdf` available also for drafts and expired items to admins.

`POST /8/publish` with `{}` for now, or `{"publish_at":"2026-10-12T08:00","expires_at":"2026-10-13T18:00"}`. Both optional, **future WIB local minute** `YYYY-MM-DDTHH:mm`, expiry exclusive after publication. Immutable once submitted. `GET /8` and all three mutations return e.g.:

```json
{"data":{"id":8,"created_by":1,"title":"Pertemuan","body":"Sabtu pagi","link":"https://example.org/info","priority":"important","audience":{"type":"individual","role":"ortu","target_id":42},"publish_at":null,"published_at":null,"expires_at":null,"created_at":"2026-10-11T02:00:00.000000Z","updated_at":"2026-10-11T02:00:00.000000Z","state":"draft","has_image":false,"has_pdf":false}}
```

Form target_id may be a decimal string. States draft/scheduled/published/expired/missed. `GET /?page=1` standard Laravel paginator, top-level `data` array of these objects, `current_page`, `last_page`, `total`, `per_page` (20), links. `GET /8/stats` example:

```json
{"data":{"total":1,"read":1,"roles":[{"account_role":"ortu","recipients":1,"readers":1,"inbox":1,"inbox_read":1}],"deliveries":[{"account_role":"ortu","status":"sent","devices":2}]}}
```

Counts per account vs per device; absent buckets zero. Inbox includes tombstones. Status pending/sending/sent/skipped/revoked/failed. Sent means FCM accepted, not displayed.

## Staging and safety

After base migrations, review `database/migrations/2026_10_11_120000_create_mobile_announcements.php` on isolated staging. Requires `MOBILE_NOTIFICATIONS_ENABLED=true`, local private storage outside public root, normal route/config refresh and existing every-minute scheduler. No new cron. `notifications:announcements` processes unpublished schedules due in the current minute or preceding five minutes (inclusive WIB minute buckets), even on first enable. The state remains scheduled during grace; older unpublished schedules are missed. Expired announcements are never caught up. Membership is resolved when actually published, not at the requested minute. Use a new draft if intentionally resending. Scheduler lock, transaction row lock, unique snapshot and per-account event `announcement:8:published` protect against repeats. Generic inbox/push via MobileNotificationService after commit. FCM disabled means inbox only. Worker fails closed on missing announcement authorization, read or expiry before sending; cannot recall in-flight sends. No push retry for lost producer callbacks. Synchronous fanout can be costly. No automated retention, malware scan or orphan upload cleanup; restrict admin access and protect private storage. Don't drop metadata while deliveries remain.

Isolated tests: same guarded settings as NOTIFICATION_EVENTS.md, `php vendor/bin/phpunit --do-not-cache-result tests/Feature/AnnouncementTest.php tests/Feature/MobileDomainEventsTest.php`. No live FCM, production data or scheduler required.
