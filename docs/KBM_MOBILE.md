# KBM mobile 2027 — /api/v1

JSON with Accept: application/json, Content-Type: application/json, Authorization: Bearer <token> except login. No cookies. Use existing POST /login {"username":"...","password":"..."} (username, email, or for Guru exact 10–15 digit phone, ambiguous matches rejected), response {"user":{"id":1,"username":"...","email":"...","role":"guru","permissions":[],"must_change_password":false},"token":"...","expires_at":"..."}. GET /me returns user. Guru only: if must_change_password=true allow only password change and logout plus me; POST /change-password {"current_password":"...","new_password":"...","new_password_confirmation":"..."} different, min 8, portal defaults. Success 200 message, clear local token, sign in again (all tokens revoked). POST /logout. POST /refresh only after password change requirement cleared, returns token and expires_at. Guru must have linked active profile; no device tokens, chat, web bridge, dashboard or other staff calls. Staff roles admin, teacher (Pamong with RPP journals view + active binaan), guru. Existing /siswa/login token for active student only, not ortu. Do not infer access from profile IDs or display roles.

## P1 dynamic rooms and immutable draft revisions (Flutter)

This extension takes precedence over the legacy two-room examples below. No new migration. Use existing admin POST `/kbm/drafts` and GET `/kbm/drafts/{id}`. In Blade enter one scope and one partition separated by whitespace per line in **Rombel per hari atau pos**; save each new review URL.

```json
{"semester":2,"start_time":"19:30","groups":{"default":"7+8+9,10+11+12","monday":"7,8,9,10,11,12","tuesday:hadits":"7+8,9,10+11,12","2027-01-05:other":"7+8+9+10+11+12"}}
```

`groups` is optional; omitted means legacy SMP/SMA. Each rule is a complete partition of 7–12 exactly once (comma separates rooms, plus joins grades; no spaces in values). Keys unique. First match wins: included date:pos, date, weekday:pos, weekday, default:pos, default. Weekdays monday/tuesday/friday, pos quran/hadits/other. Same minute map across parallel rooms; default or date override always totals 90. New months only for changed room layouts. Existing months require exact legacy matches as below. Exclude already started dates in new months for dynamic/manual plans.

**Do not hardcode two rooms, three positions per row, or 90 minutes per row.** When partitions match all evening each group gets one 90-minute session. When they differ, all three positions become consecutive sessions in quran → hadits → other order; each row has one position with actual start/end and minutes. E.g. `{"rombel":"k7-8","grades":["smp_7","smp_8"],"start_time":"20:00","end_time":"20:30","positions":[{"pos":"hadits","minutes":30,"review_grades":[]}]}`. `rombel` is a label (`smp`, `sma`, or `k` plus ascending grade numbers joined by hyphens), not an authorization key. Use `grades` (private: exact intersection with current scope; shared: public group composition only). Legacy clients must be checked before enabling dynamic publication. Key by session UUID after publication, not date/rombel. Each block has its own journal, room, delivery, assessment and start/end gates; presence stays one per learner per date across all blocks. Only submit positions actually returned. Planned grade-minutes = sum of returned position minutes × visible grades. Never sum parallel rooms as elapsed time. History follows visible learner/target across changing groups. Staff handover follows preceding linked date for each visible grade/pos only.

**Draft operations** (admin only). POST `/kbm/drafts` with just `{"from_draft":"<draft UUID>"}` to regenerate with original settings and all overrides. Optionally add either or both edits below. Do not echo the preview or supply new settings with `from_draft`. Every success creates a NEW UUID; old drafts remain independently publishable subject to normal checks, so confirm the latest reviewed UUID only. No in-place edits, no published source. For changed semester, partitions, time, exclusions or catalog selections start a fresh plan instead (no automatic lock transfer).

```json
{"from_draft":"<draft UUID>","pin":{"slot":"2027-01-04@19:30@k7","teacher":"<teachers[].key>"},"move":{"piece":"<targets[].piece>","date":"2027-01-05"}}
```

- Preview `sessions[]` adds `editable`, `slot`, `teacher_key` (nullable), `grades`. Copy slot verbatim. Admin `teachers[]` contains `key`, public `name`, `levels`, `nights`, monthly `limit` (profile fields may be null); candidates, **not** guaranteed available. Pin current key to lock or choose another to replace. `teacher:null` releases. Cross-level groups require both levels. Pins reserve monthly capacity before automatic selection; an infeasible pin blocks publication, never silently falls back. Existing monthly limits count assignments (even short blocks), not hours. Conservative whole-evening external conflict checks. No headcount/venue capacity model, competency solver, or automatic room merging.
- Mapped preview targets have opaque `piece` identifying an original dated portion, distinct from competency `key`. Move to another included date, preserving grade, pos, part and fraction; same date locks. `date:null` releases to auto allocation. Locked targets show `locked_from` (original date). Multiple portions may land on one date; review pacing manually. No cross-grade/pos transfer, resizing or automatic workload redistribution. Optional `pins` and `moves` maps echo active overrides keyed by slot/piece (empty may serialize as `[]`).
- 422 for stale portions/slots, excluded dates, invalid groups or fixed dates; 409 published parent or stale publication. No manual changes in existing TeacherPlanning months or after evening start. Rebuild on publish; new gaps block. Legacy TeacherPlanning assign/swap reject linked sessions. Confirmation/decline workflows unchanged. No new shared write rights. Existing drafts without these fields retain legacy partitions; regenerate older pre-three-pos drafts before editing.

## All four roles

### Three-pos contract (Flutter and web clients, same bearer API)

Apply additive `database/migrations/2026_12_20_020000_add_kbm_rooms.php` only after separate review, after the base migration. No seeding or backfill. Regenerate old drafts. Old links and unlinked slots still appear with `positions: []`; no room/progress (404). Existing private sessions and own journals below retain their scopes. Clients calling `/api/v1` must use an authorized bearer session, not cookies or a shared admin token. The server-rendered Blade portal is separate: dashboard links open `/guru/kbm` (Guru), `/kbm` (Admin/Pamong) or `/siswa/kbm/jadwal` (Siswa) using existing web login, session guards and CSRF. These routes share KBM domain operations directly, not API HTTP calls. Sign out of other portals before switching; ambiguous multi-guard sessions are rejected. No browser KBM bearer credentials are created. Admin: open `/kbm/rencana`, enter one holiday per line and optionally one `YYYY-MM-DD 40 25 25` override per line, save the preview URL and confirm only after review. PPG selections in the form follow catalog order. Browser route tests: `tests/Feature/KbmWebTest.php`.

**Shared only** GET `/kbm/schedule?month=2027-01` (optional month). All four authorized roles see both groups; no learner data, private targets, notes, journal or permission implied. For example:

```json
{"role":"guru","data":[{"id":"904e75e2-d9a0-4748-8bf5-420668a08f03","date":"2027-01-04","semester":2,"rombel":"smp","start_time":"19:30","end_time":"21:00","teacher":"Ali","positions":[{"pos":"quran","minutes":30},{"pos":"hadits","minutes":30},{"pos":"other","minutes":30}]}]}
```

Use the existing private `/kbm/sessions` list to open a session. Never assume a shared ID grants access. Do not cache across account changes.

**Admin** POST `/kbm/drafts` example (regenerate to change defaults or a date, both groups):

```json
{"semester":2,"start_time":"19:30","minutes":{"quran":40,"hadits":25,"other":25},"overrides":[{"date":"2027-01-04","minutes":{"quran":30,"hadits":30,"other":30}}],"excluded_dates":["2027-01-01"]}
```

Default 30/30/30; each supplied map has all three positive integers totaling 90. Dates unique and included. To classify an optional PPG item, include `"materials":{"smp_7":["<catalog-id>"]},"material_pos":{"<catalog-id>":"hadits"}` in the body. No title guessing. Without explicit mapping the selected reference has `pos:null,key:null` in flat targets, not a competency or evidence of coverage. Preview and private session `positions` objects also have `review_grades` (array of grade codes; render review/practice for those grades). Example private target:

```json
{"grade":"smp_7","category":"makna_al_hadits","title":"Makna Hadits Kitab Adab","unit":"Makna Hadits Kitab Adab","pos":"hadits","key":"<opaque 64 hex>","part":1,"portion":[0,30,2280]}
```

`portion` = [start, end, denominator] within a source part, not literal page/verse numbers. Use (end-start)/denominator, not number of appearances. Key identifies grade and source target/item; part identifies segment or page. Count a competency once per student, not per part. A missing mapped target is review only, never a placeholder grade.

**Assigned non-declined Guru only**, GET `/kbm/sessions/{id}/room` and PUT same URL from start WIB. Exactly one action per PUT. Individual examples (replace placeholders with returned strings):

```json
{"action":"delivery","grade":"smp_7","pos":"quran","percent":50,"notes":"Latihan","handover":"Lanjutkan bacaan"}
```
```json
{"action":"presence","student":"<student>","status":"hadir"}
```
```json
{"action":"assessment","student":"<student>","target":"<key>","verified":true,"rating":4}
```

200 `{"data":<validated request object>}`; refresh GET after writes. Delivery replaces that grade/pos only (0–100 integer %, omitted notes/handover clear them, each max 2000, encrypted). Review time may be recorded but has no assessment target. Presence creates one verified daily `presensi` for today WIB only, status hadir/terlambat/izin/sakit/alpha; 409 if existing, including QR/manual, never overwrites. No separate KBM attendance, points or streak award. Assessment uses explicit selection and verification per learner per mapped target, integer 1–5, `null` to clear while retaining history. Do not prefill scores, auto-submit a class, or retry blindly (each accepted assessment appends). Server checks current active group, exact grade, lesson and target. No attendance inference or writes to self-checklists. Keep reflection in the own journal endpoint.

**Read-only** GET `/kbm/sessions/{id}/progress` for siswa (self), teacher (current active binaan only), admin (rombel recap). Same data shape as room, `can_write:false`; notes, handover and `previous` omitted for siswa and teacher. GET room response abbreviated (positions, targets and deliveries arrays shortened):

```json
{"data":{"can_write":true,"positions":[{"pos":"quran","minutes":30,"review_grades":["smp_8"]}],"targets":[],"deliveries":[{"grade":"smp_7","pos":"quran","percent":50,"notes":"Latihan","handover":"Lanjutkan bacaan"}],"previous":[{"grade":"smp_7","pos":"quran","handover":"Ulangi"}],"students":[{"student":"<student>","name":"A","grade":"smp_7","presence":null,"ratings":[{"target":"<key>","rating":4,"history":[{"lesson":"904e75e2-d9a0-4748-8bf5-420668a08f03","rating":4,"at":"2027-01-04T20:05:00+07:00"}]}]}],"metrics":{"planned_grade_minutes":270,"reported_grade_minutes":30,"delivered_grade_minutes":15,"possible":1,"assessed":1,"coverage":1,"mastery_mean":4}}}
```

`previous` = handovers only from preceding published linked date for this group. Session-level metrics only. Grade-minutes are parallel, never add them as classroom duration; 270 planned = three grades × 90, not 270 elapsed. Null delivery means not reported, zero means explicitly not delivered. `possible` counts distinct scheduled student/key pairs in scope, `assessed` latest non-null ratings (cleared pairs excluded), `coverage` assessed/possible or null, `mastery_mean` average latest 1–5 among assessed only or null. History oldest entry first across visible linked 2027 meetings through this date for this target and learner (Guru only where assigned); `lesson` identifies the meeting. Current `rating` and metrics use only this lesson, never carried forward. Join ratings to `targets[].key`. Current roster, not historical enrollment. Do not sum session counts as unique semester mastery.

GET /kbm/sessions?month=2027-01 (optional YYYY-MM, default all of 2027), GET /kbm/sessions/{id} (data object instead of list). Example abbreviated list:

```json
{"role":"siswa","data":[{"id":"904e75e2-d9a0-4748-8bf5-420668a08f03","date":"2027-01-01","semester":2,"rombel":"smp","start_time":"19:30","end_time":"21:00","teacher":"Ali","targets":[{"grade":"smp_7","category":"tajwid","title":"Tajwid","unit":"Mad"}],"can_submit":false,"journal":null}]}
```

Times WIB. Published, scheduled 2027 SMP/SMA TeacherPlanning sessions with a non-declined main appear even before KBM planning, under the same role/grade filters. This includes extra meetings outside the default nights or excluded dates. Before linking, `targets: []`, `journal: null`, `can_submit: false` even after end time; journal PUT returns 404. No GET backfill. IDs for these sessions are keyed opaque UUIDs, stable through linking (app-key rotation can change unlinked IDs). Detail resolves the UUID within the caller's authorized year; no paging yet. Linked lessons retain normal access rules even if a main subsequently declines. Targets may be [] (review/practice). PUT /kbm/sessions/{id}/journal from end time onwards; creates or replaces own entry. Response 200 {"data":{"reflection":"..."}} (same fields as request, same as non-null journal on session). Send only keys for server role:

- siswa: {"reflection":"..."}
- guru: {"realization_status":"terlaksana","notes":"...","obstacles":"...","follow_up":"..."} status terlaksana/sebagian/tidak_terlaksana; obstacles and follow_up optional
- teacher: {"observation":"..."}
- admin: {"evaluation":"..."}

Plain text 1–2000 chars (existing API sanitizer strips markup and entity-escapes special characters). No owner/role/id fields. No other people's journals returned; owner is the authenticated principal, not a client argument. Entries encrypted with app key. Changing accounts must clear local state. Keep server `can_submit` authoritative; reload at end time. Teacher display name nullable on decline. This is not the RPP review queue: no grading, sharing, notifications or cross-role review.

Students need active status and exact current `school_grade` in the six codes below, not archived `kelas_id`, target override or estimated age. A session is shared across a rombel, but students get only their own grade units. Pamong need `rpp_journals` menu and `view` plus current active `pamong_siswa` assignments; only those grades shown. No group widening. Unknown grade/no assignments → empty list, detail 404. Guru sees only non-declined assignments of own active linked profile, all units of that session. Admin sees all. No API lookup by raw lesson/teacher/student database IDs.

## Admin

GET /kbm/catalog returns {"data":[{"id":"...","title":"...","start_page":1,"end_page":20}]} active exact PPG folder materials; page bounds null when unavailable. POST /kbm/drafts with {"semester":2,"start_time":"19:30","excluded_dates":["2027-01-01"],"materials":{"smp_7":["..."]}}. Only semester and start_time required. Optional materials map: ordered opaque catalog IDs per grade (smp_7,smp_8,smp_9,sma_10,sma_11,sma_12), supplements structured targets. Exclusions within selected half. GET /kbm/drafts/{id} returns same as creation (200). Example abbreviated:

```json
{"data":{"id":"...","semester":2,"start_time":"19:30","excluded_dates":[],"status":"draft","publishable":false,"gaps":["2027-01-01 smp: guru"],"sessions":[{"date":"2027-01-01","semester":2,"rombel":"smp","start_time":"19:30","end_time":"21:00","teacher":null,"targets":[]}]}}
```

POST /kbm/drafts/{id}/publish {"confirm":true} after review → 200 {"data":{"id":"...","status":"published"}}. Regenerate on changes, never publish gaps. Preview rows have no session id. KBM IDs always opaque strings. Save returned draft UUID to reopen; a new POST always creates a separate snapshot. Response also echoes `materials` when supplied. Draft generation limited to 10/minute. No partial publish or overwrite. Preview is historical; `publishable` indicates snapshot completeness only. Server rebuilds before publication; conflicts require review and a fresh draft.

### Usage and release checks

1. Only after separate approval, review additive migration `database/migrations/2026_12_20_010000_create_kbm_tables.php` against the target engine and schema (including teacher planning, portal, RPP, grade assignments and Sanctum). No legacy data backfill or account provisioning. Keep staging isolated. Production credentials work only if the corresponding local account/hash, role and linked active profile already exist; never route staging auth to production or copy credentials. Old wildcard Guru tokens also have the restricted route allowlist. Use a clean login request without a stale Authorization header. Guru password changes and role changes revoke tokens. New Guru tokens have `kbm:guru` only, 7-day issuance subject to server expiry policy.
2. Generate separately for semester **2 Jan–Jun** then **1 Jul–Dec**. `start_time` HH:mm 18:00–22:29 WIB (night availability, no midnight crossing), 90 minutes. Monday/Tuesday/Friday, two parallel groups smp/sma. Supply all holidays as unique YYYY-MM-DD strings for that half; no holiday feed. Verify gaps and review dates manually. No main teacher → blocking gap. Availability checks use active eligible profiles, main eligibility, nights, rombels, priorities and monthly cap; deterministic greedy load balancing, not an optimal solver. No backup auto-assigned. Review free-text constraints and competencies manually; unlinked willing profiles may teach but cannot sign in without an existing linked account. Follow the existing-month workflow below. Check active dated RPP teacher bookings and overlapping TeacherPlanning assignments. Review external calendars separately. Never race other planning writers or manually reassign KBM rows through legacy web workflows.
3. Verify active `materi_targets` per grade and semester (including all-semester rows), ordered by sort_order then id. Each nonempty newline/semicolon description segment is a unit, else title. No inferred syllabus, PDF parsing, root renaming or automatic seeding. Folder materials lack reliable grade/semester: explicitly select actual PPG catalog items per grade in `materials` to append in selection order. Only exact unique active PPG root and active descendants, no PKG or legacy aliases. Published RPP page ranges become individual page units (inclusive, max 5001 pages per item); otherwise one title. Up to 100 selections/grade, no duplicates per grade, stay below 12000 combined units. KMGT `Sumber:` lines are metadata, not units. Explicit bacaan_makna_al_quran/makna_al_quran and makna_al_hadits are sequential by cumulative pos minutes, other known categories rotate (including tajwid and hafalan); unknown categories block publication. Sparse mapped other activities cycle in portions; dense lists use rounded cumulative boundaries. Missing units show explicit review. Null-semester sources are eligible in both drafts; do not count as two distinct source competencies. Published units are snapshots, not updated by later catalog edits.
4. Review complete preview, then confirm once. Publication writes normal TeacherPlanning periods, sessions and locked main assignments **only for missing months**, plus UUID lesson links atomically. KBM does not invoke the normal publication notification workflow. Rehearse in isolation with `tests/Feature/KbmMobileTest.php` fixtures; no real accounts or deployment required.

### Existing schedule workflow

- Inspect TeacherPlanning first. Match the published time exactly (HH:mm and HH:mm:00 equivalent; nonzero seconds matter). Each included date needs one scheduled SMP and one SMA session in its own published month, each with one eligible non-declined main. Pending or confirmed is accepted; willingness comes from the active profile, main role, group and night, not an inference from manual placement. Review pending confirmations yourself. No reassignment, fallback, merge, new backups, period updates, or edits to notes, materials, locks, confirmations or other manual roles.
- Existing drafts (even empty) are never auto-published. Missing, mismatched, cancelled, double-booked or unsuitable slots produce date/group gaps. Resolve them separately in TeacherPlanning and regenerate. Exclude dates only when both groups should skip them. Entirely excluded months need nothing. Extra classes including Pranikah don't block merely by existing. Active non-declined duties including backups count once toward monthly load, even on excluded days. At the cap an existing main is valid; above it is not. Any other overlapping duty or active dated RPP booking via source_payload.teacher_user_id blocks the main; adjacent intervals do not. Recurrence expansion, free-text availability, and unrelated backup suitability aren't verified.
- Preview saves only a draft. Confirm rebuilds and checks session, period, assignment and profile identity, desired times and distributed units. Regenerate older snapshots after upgrading. For matching sessions only `kbm_lessons` links are inserted with frozen targets; no copied session or TeacherPlanning notification. One publication per term, no subsequent fill-in of excluded slots. The KBM schema must exist even for pre-plan reads. Legacy changes after publication are not synchronized with frozen units. Coordinate other writers; the SQLite tests don't simulate MySQL locking or concurrent web edits.

Errors: login 401/403/423/429 error string; protected 401 missing/revoked/expired, 403 unauthorized, 404 unknown or out of scope, 409 premature/stale/conflict/gaps (message), 422 {"success":false,"error":"Validation failed","errors":{"start_time":["..."]}}, 429 throttle. On 401 clear credentials and local cached personal data. Never cache journals across accounts.

## P1/P2 reports and follow-up — Flutter contract

`GET /api/v1/kbm/reports?period=month&date=2027-01-04` with existing Bearer token and Accept: application/json. Required `period=day|week|month|semester|year`, `date=YYYY-MM-DD` in 2027 (WIB, inclusive bounds, Monday–Sunday clipped to 2027, Jan–Jun semester 2 / Jul–Dec semester 1). Optional `grade` exact grade code; `student` opaque lowercase 64 hex from `students[].student` or room (also narrows teaching and duties to that grade). Omit both for all visible. No role or child ID parameter. For single learner drill-down repeat same filters plus `student`. No paging. Optional `format=pdf|xlsx` instead returns 200 binary attachment kbm.pdf (application/pdf) or kbm.xlsx (application/vnd.openxmlformats-officedocument.spreadsheetml.sheet); use byte response, check HTTP status before saving, protect private downloads. Errors as above, including 404 for valid but unavailable student/grade in selected period, 422 invalid filters, 429 throttle (30/minute). Never cache across sign-out or account changes.

200 JSON shape (notation: `+` means merge fields at same object level, `?` nullable, `[]` list, `num` int or double, Date is YYYY-MM-DD; fields always present):

```text
{role: admin|guru|teacher|siswa|ortu, data: {
 from:Date, to:Date, as_of:Date, unmapped:int,
 metrics:Teaching + Scores,
 grades:({grade:string} + Teaching + Scores)[],
 groups:({group:string,grade:string,pos:quran|hadits|other} + Teaching)[],
 duties:{teacher:string,name:string?,minutes:num,hours:num}[],
 students:({student:string,name:string,grade:string} + Scores)[],
 details:{target:string,title:string,pos:quran|hadits|other,first:Date,last:Date,rating:int?,rated:Date?,action:rotation|remedial|murojaah,due:Date,overdue:bool}[]
}}
Teaching = {planned_grade_minutes:num,reported_grade_minutes:num,delivered_grade_minutes:num?}
Scores = {possible:int,assessed:int,unassessed:int,coverage:num?,mastery_mean:num?,rotation:int,remedial:int,murojaah:int,overdue:int}
```

### Optional live semester context

`GET /api/v1/kbm/reports?period=semester&date=2027-01-04&student=<opaque roster key>` adds `data.verified_context` only for explicit selection by admin or the eligible siswa/ortu account for that learner. Omitted for guru/pamong, exports and other selections. Never included in rapor, grades or mastery. All fields nullable integers; null = unavailable (including before term starts), zero = observed count or signed net zero. Current verification state, activity dates from `from` through `as_of` inclusive:

- `quran_days`: distinct verified Tracer Quran reading dates, not cumulative progress or pages.
- `task_days`: distinct verified PKG task/day pairs, excluding deleted work. Earliest verified row by ID wins per pair.
- `linked_characters`: distinct active catalog numbers 1–29 via those winners’ submission snapshots only. Not additional tasks.
- `net_task_points`: signed character ledger postings dated within the same window for those winners, excluding period resets. Null without postings. Not a period balance; later reversals outside the window are not included.

Curriculum provenance: `app/Support/KmgtSilabusTargets.php` contains KMGT C/D source notes and explicit grade/semester units. These are not PPG PDF pagination. No curriculum PDFs found in this checkout. Retain the title as reference where published RPP page bounds are absent; require operator-confirmed source edition, boundaries and position before finer mapping. Do not convert scheduling portions into page, verse or hadith ranges.

Same private scope as sessions, plus **report only** for active linked child via existing `/api/v1/ortu/login` ortu token. No parent room, journal, schedule or write access. Pamong current active binaan and permission only, siswa self, Guru non-declined assignments only, admin all. No notes or attendance inference. Empty scope returns empty lists and zero counts. `duties` only admin (all) and Guru (own); scheduled union of non-declined intervals per opaque teacher including backups and unlinked visible slots, hours rounded to 2 places, not proof of attendance. `unmapped` counts visible slots without position minutes; excluded from teaching and scores. Teaching includes future plans, group is dynamic rombel label (not permission), sum only visible grade/position minutes. Reported includes explicit zero, delivered is weighted by percent, null when no reports. No extrapolation to specific units.

Scores count distinct current student/competency pairs on mapped **ended** lessons within selection, not parts or appearances. Latest visible assessment in schedule order then append ID; null clear removes score, no event leaves previous intact. Coverage = assessed/possible (0–1), mean only assessed (1–5); null for empty denominator. `details` only when exactly one student returned; first/last scheduled ended dates, rated = session date of last event including clear. Read-only suggestions, not official thresholds or notifications: null → rotation in 7 days from first or clear, 1–2 → remedial in 7 days, 3–5 → murojaah in 14 days from rated. Counts include all rotation/remedial and only due murojaah. Overdue overlaps actions when due < as_of (earlier of today WIB and period end). Historical periods use current revisions, not immutable snapshots. Choose year for cumulative visible follow-up; shorter periods do not carry earlier evidence. Browser paths `/kbm/rekap`, `/guru/kbm/rekap`, `/siswa/kbm/rekap`, `/ortu/kbm/rekap` default to month. No new migration.
