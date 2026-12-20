# KBM extensions — Flutter contract on top of KBM_OPERATIONS.md

Review additive `database/migrations/2026_12_20_040000_add_kbm_extensions.php` separately after migration 144 and before enabling code. No backfill. Keep application key and audit tables. Older code reads original publication only, so do not serve old card readers after publishing a correction. Rehearse MySQL DDL/locking separately. No external messaging or scheduled sends.

All paths relative to `/api/v1/kbm`, current Bearer token, `Accept: application/json`, JSON mutation bodies. 200 JSON unless specified. 401 expired/revoked, 403 role, 404 unavailable/out of scope, 409 stale or conflict (reload before retry), 422 validation, 429 throttle (new routes 30/min). Never persist private responses in shared storage; clear state on account switch/logout. Dates YYYY-MM-DD, today WIB. Opaque keys are 64 lowercase hex; IDs UUID strings. Ignore unknown fields.

## Display, including historical cards

Never print wire codes. Map `murojaah` (score count, detail action, reminder kind) → **Deres hafalan**, `hafalan_7`, `hafalan_30`, `hafalan_90` → **Deres hafalan (7 hari)**, **Deres hafalan (30 hari)**, **Deres hafalan (90 hari)**; `rotation` → Rotasi, `remedial` → Remedial. Apply to reports, room, progress, reminders, notifications and nested snapshot summaries. Replace old spelling in historical titles for presentation only. Do not rename fields, rewrite stored evidence, or infer labels by splitting underscores.

## Automatic in-app reminders

Call `GET /reminders` on opening/resuming KBM and after writes; optional `?student=<opaque>` limits to one visible learner. No month/period filter or pagination. Browser calendar and recap automatically show the same feed. Not a push, inbox record or background job. `{role:admin|guru|teacher|siswa|ortu,data:Reminder[]}` sorted by due date, empty list if none. Current report scope (Guru assigned non-declined sessions, Pamong with journal access and current binaan, self/linked family, admin all). Only ended mapped 2027 sessions, including deadlines rolling into 2028.

```text
Reminder = {student:opaque,name:string,grade:string,target:opaque,title:string,
  kind:rotation|remedial|murojaah|hafalan_7|hafalan_30|hafalan_90,label:string,
  due:Date,overdue:bool,lesson:uuid|null,date:Date|null,assessment:opaque|null,
  task:uuid|null,contacted:bool,action:contact|complete|null}
```

Due today if overdue=false, otherwise late. `task=null` means a read-only suggestion based on latest yearly evidence (7/14 days; lesson/date/assessment/action null, contacted false), independent of task completion. Non-null task means a persisted open task on latest assessment **within that lesson**; date is lesson date. A revision or clear supersedes that lesson's tasks, another lesson does not. Do not merge by target or suppress independent suggestions. `contacted` means Pamong recorded support, not completion. Enable only returned actions:

- `contact` (teacher/Pamong): `PUT /sessions/{lesson}/contact` with `{student,target,assessment,task}` echoed from reminder. Returns `{data:{contacted:true}}`. Records once per task after actual assistance. No message sent. No grading or completion authority.
- `complete` (Guru): existing `PUT /sessions/{lesson}/room` with same four fields plus `"action":"complete"`, unchanged room-write response. Refresh reminders on success.

## Versioned rapor

`GET /reports?period=semester&date=2027-01-04&student=<opaque>` (student optional for self/ortu) returns existing `data.rapor` for single eligible learner. Original draft/verify unchanged. Card adds `version:int` starting at 1; `id,status,summary` unchanged. Families only see latest verified, never draft/history/reason. Admin verified card also includes `correction:Card|null` (pending draft, no nested history) and `history:[{id:uuid,version:int,status:verified|superseded|draft,reason:string|null}]` oldest first, original reason null. Audit retains author, verifier and timestamps server-side. Version numbers count replaced drafts too.

1. Admin `POST /rapor` with `{"student":"<opaque>","date":"2027-01-04","action":"correct","id":"<correction.id else rapor.id>","reason":"<required 1–500 characters>"}`. Returns `{data:Card}` new draft from current evidence. Repeating with latest draft ID and reason supersedes pending draft. Never edits a publication. No client-supplied scores.
2. Review returned summary; explicit **Verifikasi dan terbitkan** `POST /rapor` with same student/date, `action:"verify"`, `id:<draft UUID>` and no reason. Returns `{data:Card}` verified. Changed evidence or stale ID → 409. Reload report after either action. No separate approver required.
3. `GET /reports?period=semester&date=2027-01-04&student=<opaque>&format=rapor&version=<verified UUID>` returns binary attachment `rapor.pdf` (`application/pdf`, private no-store), never a fallback to live results. Use UUID not version number. Current scope required; admin any verified history UUID, self/ortu only latest verified UUID; never drafts. Check status before saving/printing. `format=pdf|xlsx` remain live reports.
