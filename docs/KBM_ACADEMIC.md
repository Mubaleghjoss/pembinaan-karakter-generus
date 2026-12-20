# KBM 2027 — kontrak tambahan web dan mobile

Basis `/api/v1/kbm`. Hak akses, token, endpoint, aturan terbit dan bentuk nilai lama tetap. Semua properti tambahan opsional untuk pembaca. Tidak ada migrasi baru untuk fitur ini; migrasi KBM dan ekstensi sebelumnya tetap diperlukan.

## Ruang per rombel (admin)

- `POST /drafts`: bersama pengaturan biasa, boleh kirim `rooms: [{"name":"Aula Barat","capacity":30},{"name":"Timur","capacity":20}]`. Daftar lokal draf, maksimal 60 nama unik setelah normalisasi spasi dan kapitalisasi, 1–60 karakter, kapasitas 1–1000. `capacity` lama tetap membatasi setiap ruang, nilai efektif = minimum kedua batas. Tanpa inventaris perilaku lama tetap berlaku.
- `data.sessions[]`: `slot` adalah kunci buram untuk satu rombel dan blok waktu. Dengan inventaris, tampilkan `headcount`, `room: {name,capacity}` (efektif) atau null, `gaps` tingkat rencana dan `publishable`. Ruang sesi tetap yang telah diisi harus cocok dengan inventaris; bentrok dengan lokasi sesi terjadwal yang beririsan diperiksa. Kunci diprioritaskan, lalu rombel terbesar mengambil ruang terkecil yang cukup. Ruang dapat dipakai ulang pada blok berurutan. `merge_with` hanya saran jika guru kurang, bukan perubahan otomatis.
- `POST /drafts` dengan `{"from_draft":"<id>","room":{"slot":"<slot editable>","name":"Timur"}}` menghasilkan draf baru. Kirim `name:null` untuk lepas kunci; `room_locks` memetakan slot ke nama. Nama asing, slot tidak cocok, sesi tetap, atau kunci ganda ditolak (422). Kekurangan kapasitas/ruang menghalangi penerbitan. Buat rencana baru untuk inventaris berbeda.
- `POST /drafts/{id}/publish` dengan `confirm:true` memeriksa ulang snapshot, termasuk jumlah siswa dan konflik (409 bila berubah). Penempatan tersimpan di snapshot dan indeks internal `settings.published_rooms` per UUID pelajaran. Sesi guru baru mengisi `location`; sesi lama tidak ditulis ulang. `GET /sessions`, detail dan jadwal bersama menampilkan `room` bila tersedia, bukan daftar inventaris atau jumlah siswa. Ini rencana saat terbit, bukan sistem reservasi lintas aplikasi.

## Rujukan tanpa PDF terverifikasi

Tidak ada target atau nomor resmi yang dibuat dari perkiraan. Admin boleh melengkapi **target yang sudah ada** pada pratinjau (kemunculan pertama), bukan menambah kompetensi. Gunakan `POST /drafts` dengan `from_draft` dan `reference:{target:<targets[].key>,value:{type,source,context,from,to}}`. `value:null` menghapus. `source` = judul sumber resmi/edisi (1–160 karakter), `context` = nama surat/kitab/buku (1–100), `type` = `ayat`, `hadits`, atau `bab`, `from` dan `to` bilangan bulat positif inklusif berurutan (maksimum 999999, ayat 286). Hadits bukan untuk domain Quran/tajwid, ayat bukan untuk domain hadits. Nilai salah atau target tak dikenal: 422. Maksimum 600 rujukan per rencana.

`references` dipetakan menurut kunci target. `targets[].reference` dan detail laporan terkait memuat objek tersebut dengan `status:manual`. Tampilkan sebagai masukan manual **belum diverifikasi**, bukan bukti resmi; validasi struktur tidak memeriksa kebenaran teks, jumlah ayat surat tertentu atau isi PDF. Tidak ada nomor bawaan, interpolasi, atau pembagian rentang antarpertemuan. Seluruh porsi target memakai rujukan sama. `portion` tetap bobot waktu, bukan halaman/ayat. Materi tanpa kunci tetap referensi tanpa nilai.

## Penilaian

`targets[].rubric_guide` pada pratinjau, sesi dan ruang, serta `details[].rubric_guide` pada laporan individu baru berisi `domain` (`quran`, `tajwid`, `hadits`, `hafalan`, `practice`, `other`) dan `criteria` berisi label lokal menurut kunci `accuracy`, `fluency`, `independence`. Gunakan kunci, bukan urutan JSON. Panduan pengamatan, bukan standar resmi atau ambang kelulusan. Jika tidak ada panduan historis, gunakan Ketepatan/Kelancaran/Kemandirian. Jangan nilai materi tanpa kunci.

`PUT /sessions/{id}/room`: `action:assessment`, `student`, `target`, `verified:true`, `rubric:{accuracy,fluency,independence}` (masing-masing 1–5), `rating` = pembulatan rata-rata tiga aspek. Nilai tunggal lama tetap didukung. `murojaah` tetap kode mesin; untuk tampilan gunakan **Deres hafalan** atau label respons. Snapshot terverifikasi lama tidak diubah. Draf lama yang tak lagi cocok dengan bukti harus disusun ulang sebelum verifikasi.
