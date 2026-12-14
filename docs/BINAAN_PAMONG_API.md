# Data Binaan Pamong — Flutter admin contract

Edit the existing **Data Binaan Pamong** screen. These routes read and modify `pamong_siswa`, not Kelompok Binaan. At most one current Pamong is allowed. A non-archived Kelompok Binaan must have the same Pamong when both mappings exist. Apply the additive `2026_10_10_000001_create_binaan_history` migration and deploy the server and rebuilt web assets before updating clients. This API does not grant or revoke Tugas PKG verification access.

Use `Authorization: Bearer <Sanctum token>` and `Accept: application/json` on all requests, plus `Content-Type: application/json` for PATCH. The editor requires an active staff `User` with the admin role. A Pamong or Guru (even with student-management permission), an inactive admin, or a student/parent token receives 403. No token or an invalid token receives 401.

## Lookups (HTTP 200)

- `GET /api/v1/admin/binaan-pamong/lookup/pamong`: list active Pamong (`User::ROLE_TEACHER`), including those with no roster. `search` matches name or username. Ordered by name then ID.
- `GET /api/v1/admin/binaan-pamong/{pamong_id}/lookup/siswa`: list active Generus (`status=active` and `is_active=true`) across school classes, including students who already have other mentors. `search` matches name or NIS. Ordered by name then ID. `is_assigned` is true only if the selected Pamong has a current assignment for this student. A missing, inactive, or non-Pamong target returns 422 under `errors.pamong_id`.

Both accept optional `search` (max 120 characters), `page` (integer ≥ 1, default 1), and `per_page` (integer 1–50, default 20). Responses:

```json
{"success":true,"data":[{"pamong_id":12,"nama":"Pamong A","username":"pamong-a","jumlah_binaan":0}],"meta":{"current_page":1,"last_page":1,"per_page":20,"total":1}}
```

```json
{"success":true,"data":[{"id":87,"nama":"Generus A","nis":"00087","school_grade":"sd_1","is_assigned":false}],"meta":{"current_page":1,"last_page":1,"per_page":20,"total":1}}
```

`meta.total` counts matching rows, not all unfiltered rows. Empty results return `data: []`. `school_grade` is a stored code or `null`. `jumlah_binaan` counts current pivot rows, matching the existing index; it can include assignments to students hidden from the active-only editor.

## Update one pair (HTTP 200)

`PATCH /api/v1/admin/binaan-pamong/{pamong_id}/siswa`

```json
{"siswa_id":87,"operation":"add"}
```

Use `add` only for unowned students, `end` to end the selected mentorship, or `move` after confirmation. The student lookup supports `filter=all|unassigned|here|other|conflict` and returns `owners` (all current id/name pairs), `group_owner` and `conflict`. To resolve a duplicate, select the intended Pamong, check every owner, then confirm e.g. `{"siswa_id":87,"operation":"move","expected_pamong_ids":[12,19],"confirmed":true}`. All other active assignments end atomically. A 409 requires reloading, never retrying automatically. If the group Pamong disagrees, explicitly remove the group membership first or select its Pamong. No owner is chosen automatically. Send one request per explicitly changed pair, never a roster or the accumulated selection from search results. Both IDs must refer to eligible active records; 422 reports field errors for `pamong_id`, `siswa_id`, or `operation`.

```json
{"success":true,"data":{"pamong_id":12,"siswa_id":87,"is_assigned":true,"changed":true}}
```

`is_assigned` is the resulting state for that pair. Repeating `add` for an active pair or `end` for an already-ended/missing pair returns 200 with `changed:false`. Ending stamps `ended_at` and `ended_by`, without deleting. Reopening an ended pair archives its prior interval and actor in `binaan_history` and starts a new interval on the same unique pair. Read-only requests and migrations never rewrite existing conflicts.

## Flutter integration

Keep the existing `GET /api/v1/binaan-pamong` and `GET /api/v1/binaan-pamong/{pamong_id}/siswa` for display, with their existing permissions and payloads. Use the admin Pamong lookup to start editing even if the existing index does not show that Pamong yet. Use the student lookup to render add/end actions. Update the selected row from the PATCH response and refresh the visible roster/count after success; do not treat a filtered page or an empty response as the full roster. After ending the last assignment, the existing index may no longer list that Pamong; the editor lookup still does.

Handle errors by status: 401 prompts sign-in, 403 hides/disables editing, 422 reads `errors` (field → list of messages) and refreshes stale selections when needed. A nonnumeric route ID does not match and returns 404. Example 422: `{"success":false,"error":"Validation failed","errors":{"siswa_id":["Pilih Generus aktif."]}}`.
