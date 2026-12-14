# API v1 — Pencapaian PKG pribadi

## GET `/api/v1/pencapaian-pkg`

Send `Accept: application/json` and the existing Sanctum bearer token from `/api/v1/siswa/login` or `/api/v1/ortu/login`. The route takes no parameters. The student identity is always the `Siswa` that owns the token. An `ortu` token is already issued for one child; the endpoint does not discover siblings or accept a child selector. Any `siswa_id`/`child_id` query values are ignored. No token returns `401`; a staff/admin token, inactive student account, or token without an explicit student/parent scope returns `403`. The `200` response uses `Cache-Control: private, no-store`.

The response is `{ "success": true, "data": { "siswa_id": ..., "presensi": {...}, "karakter_luhur": {...} } }`.

| Field | Meaning |
| --- | --- |
| `data.presensi.label` | `Presensi tercatat sepanjang waktu` |
| `data.presensi.cakupan` | `seluruh_catatan_presensi` |
| `data.presensi.total_tercatat`, `status_tercatat` | All of the student's recorded `presensi` rows, without a date cutoff. Status keys: `hadir`, `terlambat`, `izin`, `sakit`, `alpha`, `lainnya`. |
| `data.presensi.total_terverifikasi`, `status_terverifikasi` | The same counts restricted to rows with `is_verified = true`. Verification does not identify the type of event. |
| `data.karakter_luhur.total_karakter` | Available canonical catalog rows numbered 1–29; not a hardcoded total. Missing rows are not fabricated. |
| `data.karakter_luhur.karakter_terpetakan` | Catalog rows with at least one explicitly linked master task. |
| `data.karakter_luhur.karakter_dengan_pengajuan_terverifikasi` | Catalog rows with at least one verified submission by the student. This is evidence coverage, not a mastery rating. |
| `data.karakter_luhur.items` | Catalog rows ordered by `nomor`, then `id`, including inactive canonical rows for historical reporting. Each has `id`, `nomor`, `slug`, `nama`, nullable `kategori`, `tugas_terpetakan`, `pengajuan_terverifikasi`, and `pengajuan_menunggu_verifikasi`. |

`presensi` has one record per student/date and no reliable historical session or roster join. The endpoint does not infer PKG events from dates or verification flags, compute a rate, or treat missing dates as absences.

Character totals count distinct, non-deleted checklist IDs across explicitly linked tasks. `verified_at IS NOT NULL` means verified; null means pending. Unmapped tasks do not count even if the name matches a catalog entry. Counts use the **current** approved master mapping, including inactive tasks: explicitly linking or changing a master can reclassify that master's existing submissions; there is no inferred mapping, backfill, or historical mapping timeline. Zero with no mapped task means no attribution, not a failed achievement.

## Admin master mapping

- `GET /api/v1/admin/tugas-pkg/master`: each master row includes nullable `karakter_luhur_id`.
- `POST /api/v1/admin/tugas-pkg/master`: existing create payload accepts optional `karakter_luhur_id`.
- `PATCH` or `PUT /api/v1/admin/tugas-pkg/master/{karakter}`: link-only update. Use `{ "karakter_luhur_id": 123 }` to set, `{ "karakter_luhur_id": null }` to clear, or omit the field to leave unchanged. `123` is the **catalog ID**, not `nomor`; it must identify an existing row numbered 1–29, otherwise `422`. Only active admins may write it. Successful writes return `{ "data": { ... } }` (`201` on create, `200` on update).
- The existing web create/update handlers accept the same field for active admins using their existing form payload. No Blade or Android UI changes are included.
- The additive migration leaves existing task mappings null. Deleting a catalog row clears its task links without deleting those tasks.

## Isolated tests

`tests/Feature/PencapaianPkgApiTest.php` and `tests/Feature/TugasPkgMasterApiTest.php` use the PHPUnit SQLite `:memory:` database. Run from the Laravel root with `E:/hermes/tools/php82/php.exe vendor/bin/phpunit --do-not-cache-result --filter 'PencapaianPkgApiTest|TugasPkgMasterApiTest'` with `APP_ENV=testing`, `DB_CONNECTION=sqlite`, and `DB_DATABASE=:memory:`.
