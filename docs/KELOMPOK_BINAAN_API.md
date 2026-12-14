# Kelompok Binaan — API v1 (phase 1)

Routes: [`routes/api.php`](../routes/api.php). Admin endpoints use Sanctum and require an active `User` with role `admin`. Send `Authorization: Bearer …`, `Accept: application/json`, and `Content-Type: application/json` for JSON bodies.

Base: `/api/v1/admin/kelompok-binaan`. `{kelompok}` and `{siswa}` are numeric IDs.

| Method and path (relative to base) | Input | Success |
| --- | --- | --- |
| `GET /` | `status=active\|archived\|all` (default `active`), `q` (group name), pagination | `200`, groups |
| `POST /` | `{ "nama": "Binaan A", "pamong_id": 12 }` | `201`, group |
| `PATCH /{kelompok}` | `nama` and/or `pamong_id` | `200`, group |
| `POST /{kelompok}/archive` | none | `200`, group (idempotent; no unarchive in phase 1) |
| `GET /{kelompok}/anggota` | `q` (name/NIS), pagination | `200`, students |
| `PUT /{kelompok}/anggota` | `{ "siswa_id": 34 }` | `200`, `{ "siswa_id": 34, "kelompok_binaan_id": 1 }` in `data` |
| `DELETE /{kelompok}/anggota/{siswa}` | none | `200`, `{ "success": true }`; scoped to this group, idempotent |
| `GET /lookup/pamong` | `q` (name), pagination | `200`, `{id, name}` per active `teacher` (Pamong) |
| `GET /lookup/siswa` | `q` (name/NIS), pagination | `200`, active students with `kelompok_binaan_id` and `kelompok_binaan_nama` (both null if no active group) |

Group `data`: `{id, nama, pamong_id, pamong: {id, name, status}, archived_at, anggota_count}`. `archived_at` is an ISO-8601 timestamp or null. Student: `{id, nama, nis, school_grade}`. Names and `q` have a 120-character limit. Lists return `{success: true, data: [...], meta: {current_page, last_page, per_page, total}}`; `page` starts at 1, `per_page` defaults to 20 (1–50). Single successes wrap payload in `{success: true, data: ...}`. Errors: `401` unauthenticated; `403` unauthorized; `404` missing ID; `409` edit/assignment/removal against an archived group; `422` invalid payload/eligibility, with field errors under `errors`.

An active membership can move only with `confirmed:true`, `expected_group_id` and `target_pamong_id`; send `target_pamong_id` on additions too. Membership changes preserve prior intervals in `binaan_history`. A conflicting current `pamong_siswa` owner, stale transfer, or change of Pamong on a populated group returns 409. Remove the member explicitly before changing a conflicting primary assignment; never grant review access implicitly. Setting the same membership is idempotent. Archive immediately stops review access; assigned rows still appear in the archived group roster until moved. This is a current-roster store, not a membership audit log. Only active students can be assigned. A Pamong can own more than one group; each group has one primary Pamong. The primary's account must be active and role `teacher` when assigned and when reviewing. No legacy mappings are copied automatically.

## Existing Tugas PKG review API

Base: `/api/v1/pamong/verifikasi`. Active `admin` sees all checklist rows, including unassigned students; active `teacher` sees only students currently in one of their unarchived Kelompok Binaan. An empty scope gives an empty list and zero totals. Admin, not `pkg_manager` or `guru`, is the unrestricted reviewer. Existing review payload is preserved.

- `GET /`: optional `status=unverified` (default), `verified`, or `all`; `siswa_id`, `karakter_id`, `date_from`, `date_to`, `page`, `per_page` (1–50). Meta retains `scope` (`assigned`/`all`) and `terverifikasi`/`menunggu` scoped to the reviewer (not to list filters).
- `POST /{checklist}`: optional `notes` (max 500). Already verified returns `409 ALREADY_VERIFIED` without changing verifier or awarding points again.
- `POST /bulk`: `ids` (1–50 positive integer IDs, duplicates processed once) and optional `notes`. Returns `data.berhasil` (`{id,poin}`), `data.gagal` (`{id,alasan}`), and `meta.total_poin`. Out-of-scope and missing IDs are both skipped, with the same reason.
- `DELETE /{checklist}`: `reason` (5–500 chars). Only an admin or the original verifier who still owns the student's current group can undo verification. A newly assigned Pamong may see historical verification but cannot undo someone else's (`403 HISTORICAL_VERIFICATION`). Unverified rows return `409 NOT_VERIFIED`. Evidence is not deleted by undo.
- An existing checklist outside a Pamong's current scope returns `403 SISWA_NOT_ASSIGNED` on single actions; missing checklist IDs return `404`.

Transfers, group ownership changes and archive do not rewrite any task, checklist verifier, points, or attendance records. Admins should create and assign groups before expecting a Pamong queue to populate. Legacy `pamong_siswa`, `kelas_pamong`, school grade, chat groups and attendance permissions remain independent. Chat is out of scope.
