# Rekonsiliasi PPG dan target KBM kelas 7–12

**Belum disahkan.** Enam kandidat tampak sejalan dengan cakupan juz dan kitab **setahun**. Itu belum membuktikan batas semester, ayat, halaman kitab, atau status hafalan baru. Jangan memasukkan hasil OCR ke target, rencana, atau data kemajuan.

Pembanding: [katalog sumber KMGT](../app/Support/KmgtSilabusTargets.php#L67-L224) di worktree saat ditelaah, bukan salinan basis data. [KbmTargets](../app/Services/KbmTargets.php#L15-L45) membedakan daftar materi PPG aktif dari [target aktif per semester](../app/Services/KbmTargets.php#L69-L75). Kecocokan judul tidak membuktikan bahwa materi atau rentang RPP sudah terbit.

## Peta pemeriksaan

Halaman dihitung dari 1 di penampil PDF, bukan nomor cetak. Judul kandidat h.1 dinormalisasi dari **Materi dan Target Pembinaan Generus**: Pra Remaja (SMP kelas 1–3), Remaja (SMA kelas 1–3). Kolom PDF merangkum petunjuk OCR lokal Windows.Data.Pdf dan Windows.Media.Ocr di memori, bukan transkripsi resmi. C1/C2 dst. adalah kelas seri KMGT untuk semester 1/2, bukan nomor kelas sekolah. B = bacaan, M = makna (juz).

| Kelas · kandidat | Petunjuk PDF | Katalog semester 1 → semester 2 | Selisih atau keputusan yang diperlukan |
|---|---|---|---|
| 7 · SMP 1 · `RDFfiiN` | h.1 B 12–14 lalu 15–17, tajwid dan hafalan; h.2 materi Quran 21–23, Sholah dan Adab; h.3 empat roda dan lima usaha | C1 B 12–14, M 21–22, Sholah → C2 B 15–17, M 22–23, Adab | Pembagian bacaan tampak jelas, tetapi h.2 belum memastikan pemisahan M di Saba 31/32. Cek juga ijtihad peraturan bernomor yang disebut khusus di C1. |
| 8 · SMP 2 · `izyl5O6` | h.1 B 18–20 lalu 21–23, mad dan qolqolah, Ayat Kursi; h.2 Quran 24–26, Sholatin Nawafil dan Da’awat; h.3 empat roda dan lima usaha | C3 B 18–20, M 24–25, Nawafil → C4 B 21–23, M 25–26, Dawat | Cek pemisahan M di Az Zuhruf 33/34. Kefahaman C3/C4 hanya menyebut pengulangan; pastikan daftar h.3 memang pengulangan, bukan tambahan. |
| 9 · SMP 3 · `rDywHvl` | h.1 B 24–26 lalu 27–29, makhorijul huruf dan waqof; h.2 Quran 27–30, Adillah dan Sifatil Jannati wan-Nar; h.3 lima pembinaan dan lima tahapan | C5 B 24–26, M 27–28, Adillah → C6 B 27–29, M 29–30, Sifati Janah Wannar | **Cek kesinambungan:** C4 mengakhiri B di Az Zumar 31, C5 memulai di ayat 1. C4 mengakhiri M di Adz Dzariyat 30, C5 mulai At-Tuur 1. Pastikan pengulangan dan bagian akhir Adz Dzariyat; nomor juz saja tidak cukup. |
| 10 · SMA 1 · `2SspQ9X` | h.1 Al-Baqoroh dengan beberapa rentang ayat; h.2 Quran 9–12 (angka 10/11 kurang jelas), Janaiz, Shoum, Imaroh; h.3 tiga syarat, lima tahapan, empat syarat dan empat sifat | D1 M 9–10, Janaiz + Soum → D2 M 11–12, Soum + Imaroh | Katalog hanya menyebut Al-Baqoroh pilihan. Salin batas dari gambar asli setelah diperiksa. Tentukan titik lanjut Soum yang muncul di kedua semester, bukan dua kali tamat. |
| 11 · SMA 2 · `xb73t8j` | h.1 Quran 13–16, Ahkam, Jihad, Manasik Jihad, Al-Mukminun dan Al-Kahfi; h.3 program kerja | D3 M 13–14, Ahkam + Jihad → D4 M 15–16, Jihad + Manasik wal Jihad | Cek nama dan batas kitab Jihad/Manasik. Katalog menyebut Al-Mukminun pilihan dan Al-Kahfi 1–10; angka Al-Mukminun di PDF mudah tertukar dengan huruf I. |
| 12 · SMA 3 · `gL7Cu6m` | h.1 Quran 17–20, Khutbah dan Haji; hafalan juz 30 dan Al-Mulk; h.3 tujuh fakta dan materi 30 poin | D5 M 17–18, Khutbah → D6 M 19–20, Haji | Hafalan sama di D5/D6; bedakan setoran dan pemeliharaan. Pastikan 30 poin hanya D6. Cek akhir M D6 di Al Ankabut 44 sebelum awal M C1 di ayat 46 jika kedua rentang dimaksudkan berurutan. |

## Sebelum menyetujui

1. Cocokkan edisi, jenjang dan sidik berkas. Buka halaman asli bersama penanggung jawab kurikulum. Verifikasi arti kolom materi Quran, batas ayat, ejaan kitab dan pembagian semester, terutama kelas 9. Untuk SMA cek juga instruksi katalog **bacaan sebelum makna**.
2. Cocokkan hafalan surat, dalil dan doa di h.1–2 serta kefahaman dan ibadah h.2–3. Periksa rincian akhlaq mulai h.4 dan kemandirian mulai h.8 terhadap [target umum C/D](../app/Support/KmgtSilabusTargets.php#L225-L303). Pastikan posisi tulis Arab/Pegon dan tajwid; istilah yang tidak terbaca bukan bukti materi tidak ada.
3. Catat keputusan per kelas, semester dan kategori: halaman PDF, batas yang disetujui, baru/ulang, serta pertahankan/revisi/tunda. Periksa target aktif dan halaman RPP terbit secara terpisah. Halaman silabus bukan halaman ajar kitab.

## Identitas berkas

Direktori lokal `storage/app/public/materi/pdf/` pada aplikasi sumber. Awalan nama mengacu ke satu PDF masing-masing.

| Kelas | Awalan | Halaman | SHA-256 |
|---|---|---:|---|
| 7 | RDFfiiN | 9 | `8E340D5F9F209F313DD6A850FB5F04C73CC3C31F5E0895ED0A5C198D681111A1` |
| 8 | izyl5O6 | 9 | `BF2AA26506DECA465C2C3C5DC69038BE7553965E8349C26A310AC8828605B5F8` |
| 9 | rDywHvl | 9 | `00AC09746F6F9EC9726C627F80B8DE878DB48ED137A3333BA939B318B7A103AC` |
| 10 | 2SspQ9X | 10 | `315D612DB68A3E20698183A368D1AB94FBDB0E09D286B108FD7B548A47DCEA61` |
| 11 | xb73t8j | 10 | `2251DEE29912A1BF4A4A0D81F7E54635FA30B259C286A69C5923FAE6A7572556` |
| 12 | gL7Cu6m | 10 | `E29C0B66E03469042DB8615DD7364013994E6D5EF27CA3E5C6930ADCC01018A5` |

## PDF pendukung

**Hanya `pAqWkSW` yang jelas menyebut SMP dan SMA di h.1.** Prioritaskan sebagai calon lampiran kemandirian dan kepemimpinan kelas 7–12. Enam berkas lain tampak sebagai materi karakter umum. Belum ada dasar untuk menggolongkannya sebagai silabus kelas lebih awal atau menetapkannya untuk kelas tertentu.

Pemeriksaan terbatas pada **h.1** tiap PDF dengan OCR WinRT lokal di memori. Petunjuk berikut bukan transkripsi resmi. Jumlah halaman adalah panjang berkas, bukan cakupan pemeriksaan.

| Awalan | Halaman | Petunjuk h.1 | Relevansi sementara |
|---|---:|---|---|
| `pAqWkSW` | 10 | Pramuka, Kemandirian dan Kepemimpinan; pendahuluan menyebut SMP dan SMA, bagian A tentang kepemimpinan muda | Calon lampiran SMP/SMA; belum pasti bagian dari target wajib atau bagaimana pembagian per kelas dan semester. |
| `JCFHkd0`, `PqUEhSQ` | 7 masing-masing | Pembinaan Karakter Generus – Akhlakul Karimah; orang tua | Pembanding akhlaq; jenjang belum jelas. |
| `VeByphL` | 4 | Pembinaan Karakter Generus – Kemandirian; keterampilan dan ekonomi | Pembanding kemandirian; sebutan remaja belum menentukan kelas. |
| `WCjfp7X`, `lq3WuqE` | 4 masing-masing | Pembinaan Karakter Generus – Alim Faqih; ilmu agama dan keimanan | Pembanding umum; belum menunjukkan rentang materi per kelas. |
| `vtea7OT` | 6 | Akhlaqul Karimah, Alim Faqih dan Mandiri; bagian I tentang akhlaq | Ikhtisar tiga tema; jenjang dan hubungan dengan berkas terpisah belum jelas. |

Kesamaan petunjuk h.1 dan jumlah halaman pada dua pasang berkas tidak membuktikan duplikasi. Sebelum memakai lampiran, konfirmasi edisi dan kedudukannya terhadap target umum C/D dengan penanggung jawab kurikulum.

**Nama berkas pendukung:**

- `pAqWkSWvGMUGlInyvb8B7VjKBCo92BUJdbA8Ljz3.pdf`

- `JCFHkd0qrqmdfK3ziLweoCQlfczCwqmIuGST26Gl.pdf`
- `PqUEhSQdxavU0RmnKAMbV6vjVYXc5Z0xJWlntZik.pdf`
- `VeByphL4YLN9rmOeeMHHrDC0Ge5CLBUl98PXDgwU.pdf`
- `WCjfp7X8WVvVtE8ZHiUVYIK0pN1vk5NutLUQTo7G.pdf`
- `lq3WuqEdkcEHbUb9wB4LMQpVk16YGrF8wXe6IKh5.pdf`
- `vtea7OTsPw4AMsqMx9Hmussg8VlOiyCcdPVAaKqq.pdf`
