# Mobile notification targets (API v1)

## Tap contract

All paths below are relative to `/api/v1`. Use `Accept: application/json` and the **current** Sanctum bearer token. After login or a cold start, treat the push `notification_id` only as an untrusted positive decimal inbox key. Fetch `GET /notifications/{id}` even for an older or already-read notification; discard the result if the account changes in flight. Never navigate using a push URL, route, category, action, thread key or object key. Do not execute a write on tap. Use a closed switch on the authenticated response's `target.type` and require a positive integer `target.id`. Re-fetch destination content through its own authenticated API; fall back to the inbox for null, unknown, unavailable, denied or unsupported destinations. Never infer a recipient or switch accounts to find a notice.

- `GET /notifications/{id}` → `{"data":{"id":72,"category":"submission","title":"Pengajuan tugas baru","body":"Buka aplikasi untuk melihat informasi terbaru.","route":"/tasks","created_at":"2026-10-10T10:00:00+07:00","read_at":null,"target":{"type":"submission","id":19}}}`. No implicit read. Optional legacy fields: `announcement_id` (integer/null), `thread_key` (string/null). No event hash, group column, account or device identifiers.
- `GET /notifications?category=task&unread=1&page=1&per_page=20` → `data` array of the same items, descending inbox ID, `meta` = `unread_count` (account-wide), `total`, `current_page`, `last_page`, `per_page`. Filters optional; `page` 1–1000000, `per_page` 1–100. No age cutoff or first-page search for detail. Read separately with `POST /notifications/{id}/read`.
- Missing, deleted or another role/account's notice: 404. Invalid/expired bearer: 401; unsupported account/token: 403; invalid pagination: 422; inbox unavailable: 503. An existing notice with no safe destination remains readable with `target: null`. List and detail are private/no-store.

## Target types (ID is not the inbox ID)

|type|model key and client destination|
|---|---|
|`task`|Karakter.id, task publish/edit/deadline. Family `GET /tugas-pkg` item `id`; staff calendar/task overview only, not an admin edit permission.|
|`submission`|SiswaKarakterChecklist.id, pending. Staff `GET /pamong/verifikasi`, parent `GET /tugas-pkg/history`. Match row `id`, **not** `karakter_id`.|
|`verification`|Same checklist key for verification/undo. Family `GET /tugas-pkg/history` row `id`; use current state, not the title.|
|`attendance_schedule`|AttendanceSchedule.id, including clock and absence reminders. Open attendance/schedule overview. This is a recurring schedule, not a QR, a date-specific session ID or a Presensi ID.|
|`attendance_record`|Presensi.id from the parent's child/date and valid attendance status, first by ID; `GET /ortu/presensi`. Only live on that day.|
|`teaching_period`|TeacherSchedulePeriod.id, published with a qualifying assigned session. Teaching overview only; not an assignment, confirmation token or individual session.|
|`material`, `rpp`|Materi.id, `GET /materi/{id}`. `rpp` denotes an assigned journal schedule, **not** a journal or ScheduleReminder key.|
|`achievement`|KarakterLuhur.id from verified coverage snapshot; `GET /pencapaian-pkg` → `data.karakter_luhur.items[].id`, not nomor or student ID.|
|`streak`|SiswaPoint.id for this student; open `GET /gamifikasi/ringkasan` overview, no per-ID endpoint.|
|`announcement`|MobileAnnouncement.id; `GET /announcements/{id}`. Published/live with an existing account recipient.|
|`chat_pamong`, `chat_siswa`|Peer User.id or Siswa.id respectively. `GET /mobile/chat/messages?type=pamong&target_id={id}` or `type=siswa`. Latest 200 in ascending ID order.|
|`chat_group`|ChatGroup.id, not message ID. Use group endpoint below.|

No new schedule/teaching detail route. Do not fabricate an ID-specific URL or assume an item is on the first page of a destination list. Chat targets represent threads, not individual messages.

## Authorization and group history

`MobileAccount` requires a persisted Sanctum token: active staff User with `*`, or login-eligible Siswa with exactly one of `siswa` and `ortu`. Inbox lookup filters both role and owner ID plus `deleted_at IS NULL`. `mobile_domain_events.event_hash` links stored kind/subject/revision/expiry; current eligibility is shared with delayed delivery, independent of the producer toggle for reads. Cancels, missing metadata, expired/superseded events, deleted work, lost reviewer or journal assignment, declined teaching assignments without another qualifying session and missing active audience yield no target. Checklist history is distinct from availability for a new submission. Announcement visibility uses the existing published recipient snapshot and live dates. A target is never an access grant.

Chat requires `mobile-chat`, no parent access. Direct uses the active `pamong_siswa` pivot and active endpoints, not Kelompok Binaan review rights. The mobile API does not support same-side threads; unresolvable chat notices have no thread hint or delivery. Group history requires an active group and an explicit current membership in the correct identity column (other column null), including for admins. Rejoining limits history to the current join timestamp. Delivery rechecks chat eligibility and token binding. Existing per-thread mute settings remain `pamong:N`, `siswa:N`, `group:N`.

`GET /mobile/chat/groups/{id}/messages?page=1&per_page=30` → `{"data":[{"id":12,"message":"Hello","message_type":"text","sender_name":"Example","is_mine":false,"created_at":"2026-10-10T10:00:00+07:00"}],"meta":{"current_page":1,"last_page":1,"per_page":30,"total":1}}`. Same page bounds as inbox, default 30; newest ID first. Filtered to this group and messages at or after join before counting/paginating. No membership or inactive group: 404. No attachment URLs, paths, receipts, member lists, writes or mark-read; `attachment` is a placeholder type, text may be empty.

## FCM HTTP v1 and setup

Generic notification title `PKG`, body `Ada pemberitahuan baru. Buka aplikasi.`. Data strings: `notification_id`, `category`, `action=open_notification`, legacy allowlisted `route` (`/notifications` when previews hidden). Category is visible for foreground sound selection even with hidden previews. No domain IDs or private text. Android high priority, `android.notification`:

|category|channel_id|sound (raw basename)|
|---|---|---|
|chat|pkg_chat_v1|pkg_chat|
|task, submission|pkg_task_v1|pkg_task|
|verification, achievement|pkg_success_v1|pkg_success|
|attendance, reminder|pkg_reminder_v1|pkg_reminder|
|announcement, material (including teaching/RPP)|pkg_info_v1|pkg_info|
|unknown/legacy sender|pkg_aktivitas|default|

Ship the client first: bundle matching Android `res/raw` resources, create channels before receiving notifications, keep the old manifest default channel for older clients and use the same mapping for foreground display without duplicating system notifications. Android 8+ channel/user settings govern sound. Request notification permission as required. Register the device against the current access token after login.

**No new migration or backfill.** Apply normal Laravel migrations, including existing mobile device, inbox, domain event, announcement and `2026_10_12_190000_mobile_notification_thread` migrations. Older direct notices without a thread key cannot be reconstructed from one-way hashes. Enable `MOBILE_NOTIFICATIONS_ENABLED`, `MOBILE_DOMAIN_EVENTS` for producers; FCM optional (`FCM_ENABLED`, `FCM_PROJECT_ID`, server-only `FCM_CREDENTIALS` path). Keep credentials outside web root/source control. Run Laravel scheduler every minute for announcements, event timing and delivery. Tests: `MobileNotificationTest`, `MobileDomainEventsTest`, `AnnouncementTest`, `MobileChatFeatureTest` in isolated testing environment only (in-memory SQLite, no config cache, no live FCM).
