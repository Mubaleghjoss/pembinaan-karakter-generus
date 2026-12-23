<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AdminAccountsController;
use App\Http\Controllers\Api\AdminBinaanPamongController;
use App\Http\Controllers\Api\AdminKelompokBinaanController;
use App\Http\Controllers\Api\AdminMateriController;
use App\Http\Controllers\Api\BinaanPamongController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FaceAttendanceController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\GamifikasiController;
use App\Http\Controllers\Api\KarakterLuhurController;
use App\Http\Controllers\Api\KbmController;
use App\Http\Controllers\Api\KelasController;
use App\Http\Controllers\Api\KelasSekolahController;
use App\Http\Controllers\Api\MateriController;
use App\Http\Controllers\Api\MobileChatController;
use App\Http\Controllers\Api\MobileDeviceTokenController;
use App\Http\Controllers\Api\MobileNotificationTestController;
use App\Http\Controllers\Api\MobileServerFeaturesController;
use App\Http\Controllers\Api\MobileWebBridgeController;
use App\Http\Controllers\Api\OrtuMonitoringController;
use App\Http\Controllers\Api\PamongVerifikasiController;
use App\Http\Controllers\Api\PencapaianPkgController;
use App\Http\Controllers\Api\PresensiController;
use App\Http\Controllers\Api\QuranReadingController;
use App\Http\Controllers\Api\SiswaAuthController;
use App\Http\Controllers\Api\SiswaController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\TugasPkgController;
use App\Http\Controllers\Api\TugasPkgMasterController;
use App\Http\Controllers\KarakterController;
use App\Http\Middleware\ValidateSyncKey;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Public routes
Route::prefix('v1')->group(function () {
    // Authentication routes with rate limiting
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware(['throttle:auth']);

    // QR code scanning (public for mobile app) with rate limiting
    Route::post('/presensi/scan-qr', [PresensiController::class, 'scanQr'])
        ->middleware(['throttle:qr-scan']);

    // Face scan is authenticated and scoped again to the token subject in the
    // controller; a descriptor must never identify another account.
    Route::post('/presensi-wajah/scan', [FaceAttendanceController::class, 'scan'])
        ->middleware(['auth:sanctum', 'throttle:face-scan']);

    // Public read-only Class endpoints to avoid 401 for listing/detail/statistics
    Route::get('/kelas', [KelasController::class, 'index']);
    Route::get('/kelas/stats', [KelasController::class, 'stats']);
    Route::get('/kelas/statistics', [KelasController::class, 'statistics']);
    Route::get('/kelas/tingkat-options', [KelasController::class, 'tingkatOptions']);
    Route::get('/kelas/{kelas}', [KelasController::class, 'show']);

    // Login siswa & orang tua (token Sanctum untuk aplikasi mobile).
    Route::post('/siswa/login', [SiswaAuthController::class, 'loginSiswa'])
        ->middleware(['throttle:auth']);
    Route::post('/ortu/login', [SiswaAuthController::class, 'loginOrtu'])
        ->middleware(['throttle:auth']);

    // 29 Karakter Luhur — materi bacaan publik, tidak memuat data pribadi.
    Route::get('/karakter-luhur', [KarakterLuhurController::class, 'index']);
    Route::get('/karakter-luhur/{slug}', [KarakterLuhurController::class, 'show']);
});

// Protected routes
Route::prefix('v1')->middleware(['auth:sanctum'])->group(function () {
    Route::prefix('kbm')->middleware('throttle:60,1,kbm-ops:')->group(function () {
        Route::get('availability', [\App\Http\Controllers\Api\MobileAvailabilityController::class, 'show']);
        Route::patch('availability', [\App\Http\Controllers\Api\MobileAvailabilityController::class, 'update']);
        Route::put('assignments/{id}/response', [\App\Http\Controllers\Api\MobileDutyController::class, 'respond'])->whereNumber('id');
        Route::get('replacements', [\App\Http\Controllers\Api\MobileDutyController::class, 'index']);
        Route::post('replacements', [\App\Http\Controllers\Api\MobileDutyController::class, 'store']);
        Route::get('revisions', [\App\Http\Controllers\Api\MobileRevisionController::class, 'index']);
        Route::post('revisions', [\App\Http\Controllers\Api\MobileRevisionController::class, 'store']);
        Route::get('periods', [\App\Http\Controllers\Api\MobilePeriodController::class, 'index']);
        Route::post('periods', [\App\Http\Controllers\Api\MobilePeriodController::class, 'generate'])->middleware('throttle:10,1,kbm-generate:');
        Route::post('periods/{id}/publish', [\App\Http\Controllers\Api\MobilePeriodController::class, 'publish'])->whereUuid('id');
        Route::get('activities', [\App\Http\Controllers\Api\MobileActivityController::class, 'index']);
        Route::post('activities', [\App\Http\Controllers\Api\MobileActivityController::class, 'store']);
        Route::patch('activities/{id}', [\App\Http\Controllers\Api\MobileActivityController::class, 'update'])->whereUuid('id');
        Route::get('inbox', [\App\Http\Controllers\Api\MobileKbmInboxController::class, 'index']);
    });
    Route::prefix('kbm')->controller(KbmController::class)->group(function () {
        Route::get('reports', 'reports')->middleware('throttle:30,1');
        Route::post('rapor', 'rapor')->middleware('throttle:30,1');
        Route::get('reminders','reminders')->middleware('throttle:30,1');
        Route::put('sessions/{id}/contact','contact')->whereUuid('id')->middleware('throttle:30,1');
        Route::match(['get','put'], 'sessions/{id}/duty', 'duty')->whereUuid('id');
        Route::get('attendance', 'attendance')->middleware('throttle:60,1');
        Route::put('attendance/{id}', 'attendanceSubmit')->whereUuid('id')->middleware('throttle:30,1');
        Route::put('attendance/corrections/{id}', 'attendanceReview')->whereUuid('id')->middleware('throttle:30,1');
        Route::get('schedule', 'schedule');
        Route::get('sessions/{id?}', 'sessions')->whereUuid('id');
        Route::match(['get', 'put'], 'sessions/{id}/room', 'room')->whereUuid('id');
        Route::get('sessions/{id}/progress', 'progress')->whereUuid('id');
        Route::put('sessions/{id}/journal', 'journal')->whereUuid('id');
        Route::get('catalog', 'catalog');
        Route::get('drafts', 'drafts')->middleware('throttle:30,1');
        Route::post('drafts', 'generate')->middleware('throttle:10,1');
        Route::get('drafts/{id}', 'preview')->whereUuid('id');
        Route::post('drafts/{id}/publish', 'publish')->whereUuid('id');
    });

    // Native face profile management; scan is also authenticated above.
    Route::get('/presensi-wajah/profile', [FaceAttendanceController::class, 'profile']);
    Route::post('/presensi-wajah/enroll', [FaceAttendanceController::class, 'enroll'])
        ->middleware(['throttle:face-enroll']);

    // Authentication
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/account/profile', [\App\Http\Controllers\Api\MobileSelfProfileController::class, 'show']);
    Route::patch('/account/profile', [\App\Http\Controllers\Api\MobileSelfProfileController::class, 'update'])
        ->middleware('throttle:20,1,self-profile:');
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);

    // Student management (requires admin or teacher permissions)
    Route::middleware(['role.permission:manage_students,view_students'])->group(function () {
        Route::get('/siswa', [SiswaController::class, 'index']);
        Route::get('/siswa/statistics', [SiswaController::class, 'statistics']);
        Route::get('/siswa/{siswa}', [SiswaController::class, 'show']);
        Route::get('/siswa/{siswa}/qr-code', [SiswaController::class, 'qrCode']);
    });

    Route::middleware(['role.permission:manage_students'])->group(function () {
        Route::post('/siswa', [SiswaController::class, 'store']);
        Route::put('/siswa/{siswa}', [SiswaController::class, 'update']);
        Route::delete('/siswa/{siswa}', [SiswaController::class, 'destroy']);
        Route::post('/siswa/{siswa}/generate-qr', [SiswaController::class, 'generateQr'])
            ->middleware(['throttle:qr-generate']);
    });

    // Class management (requires admin or teacher permissions)
    // Only write operations remain protected; read-only routes moved to public group.
    Route::middleware(['role.permission:manage_students'])->group(function () {
        Route::post('/kelas', [KelasController::class, 'store']);
        Route::put('/kelas/{kelas}', [KelasController::class, 'update']);
        Route::delete('/kelas/{kelas}', [KelasController::class, 'destroy']);
    });

    // ── Sumber data AKTIF pengganti /kelas yang deprecated ───────────────
    // Binaan Pamong (pivot pamong_siswa) dan Kelas Sekolah (siswa.school_grade).
    // Scope legacy via Siswa::scopeForUser; independent of Kelompok Binaan task review.
    Route::middleware(['role.permission:manage_students,view_students'])->group(function () {
        Route::get('/binaan-pamong', [BinaanPamongController::class, 'index']);
        Route::get('/binaan-pamong/{pamong}/siswa', [BinaanPamongController::class, 'siswa']);
        Route::get('/kelas-sekolah', [KelasSekolahController::class, 'index']);
        Route::get('/kelas-sekolah/{kode}/siswa', [KelasSekolahController::class, 'siswa']);
    });

    // Editing the existing Binaan Pamong roster; controller requires an active admin User.
    Route::prefix('admin/binaan-pamong')->controller(AdminBinaanPamongController::class)->group(function () {
        Route::get('/lookup/pamong', 'pamong');
        Route::get('/{pamong}/lookup/siswa', 'siswa')->whereNumber('pamong');
        Route::patch('/{pamong}/siswa', 'update')->whereNumber('pamong');
    });

    // Attendance management
    Route::middleware(['role.permission:manage_attendance,view_attendance'])->group(function () {
        Route::get('/presensi', [PresensiController::class, 'index']);
        Route::get('/presensi/statistics', [PresensiController::class, 'statistics']);
    });

    // Manual entry, schedule and picker share the manual create permission.
    Route::post('/presensi', [PresensiController::class, 'store']);
    Route::get('/presensi/active-schedule', [PresensiController::class, 'activeSchedule']);
    Route::get('/presensi/manual-students', [PresensiController::class, 'manualStudents']);

    Route::middleware(['role.permission:manage_attendance'])->group(function () {
        Route::put('/presensi/{presensi}', [PresensiController::class, 'update']);
        Route::post('/presensi/{presensi}/verify', [PresensiController::class, 'verify']);
    });

    // Dashboard Stats
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
    Route::get('/dashboard/recent-activities', [DashboardController::class, 'recentActivities']);

    // Kalender read-only lintas peran. Cakupan data selalu ditentukan server.
    Route::get('/calendar/events', [CalendarController::class, 'events']);

    // ── Akun siswa / orang tua (token Sanctum milik model Siswa) ──────────
    Route::get('/siswa-account/me', [SiswaAuthController::class, 'me']);
    Route::post('/siswa-account/logout', [SiswaAuthController::class, 'logout']);

    // Materi (read-only untuk mobile; pembuatan materi tetap di web admin)
    Route::get('/materi', [MateriController::class, 'index']);
    Route::get('/materi/folders', [MateriController::class, 'folders']);
    Route::get('/materi/{materi}', [MateriController::class, 'show']);

    Route::get('/admin/teacher-profiles', [\App\Http\Controllers\Api\MobileTeacherAccountsController::class, 'index']);
    Route::post('/admin/teacher-profiles', [\App\Http\Controllers\Api\MobileTeacherAccountsController::class, 'store'])
        ->middleware('throttle:10,1,teacher-accounts:');
    Route::prefix('admin')->controller(AdminAccountsController::class)->group(function () {
        Route::get('capabilities', 'capabilities');
        Route::prefix('accounts/{role}')->where(['role' => 'pamong|siswa|ortu|guru', 'id' => '[0-9]+'])->group(function () {
            Route::get('/', 'index');
            Route::patch('{id}', 'rename')->where('role', 'pamong|siswa|ortu')->middleware('throttle:30,1,account-rename:');
            Route::post('{id}/reset-password', 'resetPassword')->middleware('throttle:10,1,account-reset:');
            Route::post('{id}/reset-verified', 'resetVerified')->middleware('throttle:10,1,account-reset:');
            Route::post('{id}/set-password', 'setPassword')->middleware('throttle:10,1,account-set-password:');
        });
    });

    // Pengelolaan materi khusus admin aktif; otorisasi diperiksa controller.
    Route::post('/admin/materi/{materi}/pdf', [AdminMateriController::class, 'replacePdf'])->whereNumber('materi');
    Route::get('/admin/materi/folders', [AdminMateriController::class, 'folders']);
    Route::post('/admin/materi/folders', [AdminMateriController::class, 'storeFolder']);
    Route::put('/admin/materi/folders/{folder}', [AdminMateriController::class, 'updateFolder']);
    Route::delete('/admin/materi/folders/{folder}', [AdminMateriController::class, 'destroyFolder']);
    // Keep the web materi.* route names available for RPP forms and redirects.
    Route::name('api.admin.')->group(function () {
        Route::apiResource('/admin/materi', AdminMateriController::class);
    });

    // Doa tersedia bagi pengguna masuk; perubahan hanya untuk admin aktif.
    Route::apiResource('doa', \App\Http\Controllers\Api\DoaController::class);

    // Master tugas PKG: controller requires an active admin User.
    Route::get('/admin/tugas-pkg/master', [TugasPkgMasterController::class, 'index']);
    Route::post('/admin/tugas-pkg/master', [TugasPkgMasterController::class, 'store']);
    Route::match(['put', 'patch'], '/admin/tugas-pkg/master/{karakter}', [TugasPkgMasterController::class, 'update']);
    Route::patch('/admin/tugas-pkg/master/{karakter}/details', [TugasPkgMasterController::class, 'editDetails']);

    // Pencapaian pribadi: cakupan diambil dari akun siswa/ortu, bukan parameter.
    Route::get('/pencapaian-pkg', PencapaianPkgController::class);

    // Tugas PKG (siswa mengerjakan, ortu berkomentar)
    Route::get('/tugas-pkg', [TugasPkgController::class, 'index']);
    Route::get('/tugas-pkg/summary', [TugasPkgController::class, 'summary']);
    Route::get('/tugas-pkg/history', [TugasPkgController::class, 'history']);
    Route::post('/tugas-pkg/{karakter}/submit', [TugasPkgController::class, 'submit']);
    Route::post('/tugas-pkg/checklist/{checklist}/comment', [TugasPkgController::class, 'comment']);

    // Kelompok Binaan — all routes require an active admin User.
    Route::prefix('admin/kelompok-binaan')->controller(AdminKelompokBinaanController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('/lookup/pamong', 'pamong');
        Route::get('/lookup/siswa', 'siswa');
        Route::patch('/{kelompok}', 'update')->whereNumber('kelompok');
        Route::post('/{kelompok}/archive', 'archive')->whereNumber('kelompok');
        Route::get('/{kelompok}/anggota', 'members')->whereNumber('kelompok');
        Route::put('/{kelompok}/anggota', 'assign')->whereNumber('kelompok');
        Route::delete('/{kelompok}/anggota/{siswa}', 'remove')->whereNumber(['kelompok', 'siswa']);
    });

    // Verifikasi tugas PKG: active admin or current primary pamong only.
    Route::get('/pamong/verifikasi', [PamongVerifikasiController::class, 'index']);
    Route::post('/pamong/verifikasi/bulk', [PamongVerifikasiController::class, 'bulkVerify']);
    Route::post('/pamong/verifikasi/{checklist}', [PamongVerifikasiController::class, 'verify']);
    Route::delete('/pamong/verifikasi/{checklist}', [PamongVerifikasiController::class, 'unverify']);

    // Monitoring orang tua (token model Siswa: ability 'ortu' atau 'siswa').
    Route::get('/ortu/ringkasan', [OrtuMonitoringController::class, 'ringkasan']);
    Route::get('/ortu/presensi', [OrtuMonitoringController::class, 'presensi']);
    Route::get('/ortu/tugas', [OrtuMonitoringController::class, 'tugas']);
    Route::get('/ortu/quran', [OrtuMonitoringController::class, 'quran']);

    // Tracer bacaan Quran (entri manual; alur lembar + scan tetap di web)
    Route::get('/quran/entries', [QuranReadingController::class, 'index']);
    Route::get('/quran/progress', [QuranReadingController::class, 'progress']);
    Route::get('/quran/surahs', [QuranReadingController::class, 'surahs']);
    Route::post('/quran/entries', [QuranReadingController::class, 'store']);
    Route::delete('/quran/entries/{entry}', [QuranReadingController::class, 'destroy']);
    Route::post('/quran/barcode/identify', [QuranReadingController::class, 'identifyBarcode']);
    Route::post('/quran/barcode/store', [QuranReadingController::class, 'storeBarcode']);

    // Gamifikasi (token model Siswa: siswa bermain, ortu memantau).
    // Poin TIDAK dihitung di sini — endpoint ini membaca point_transactions
    // yang sudah ditulis alur tugas PKG (source 'character') dan presensi
    // (source 'attendance'), plus game (source 'game').
    Route::get('/gamifikasi/ringkasan', [GamifikasiController::class, 'ringkasan']);
    Route::get('/gamifikasi/leaderboard', [GamifikasiController::class, 'leaderboard']);
    Route::get('/gamifikasi/history', [GamifikasiController::class, 'history']);
    Route::get('/gamifikasi/badges', [GamifikasiController::class, 'badges']);

    // Game karakter (kunci jawaban di cache server, bukan dikirim ke klien).
    Route::get('/game/info', [GameController::class, 'info']);
    Route::post('/game/solo/mulai', [GameController::class, 'mulaiSolo']);
    Route::post('/game/solo/submit', [GameController::class, 'submitSolo']);
    Route::get('/game/arcade/kata', [GameController::class, 'arcadeKata']);
    Route::post('/game/arcade/skor', [GameController::class, 'simpanSkorArcade']);
    Route::get('/game/arcade/leaderboard', [GameController::class, 'arcadeLeaderboard']);

    Route::name('mobile.announcements.')->group(__DIR__.'/announcements.php');
    Route::prefix('announcements')->controller(\App\Http\Controllers\AnnouncementController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/unread-count', 'unread');
        Route::post('/read-all', 'read');
        Route::get('/{id}', 'detail')->whereNumber('id');
        Route::post('/{id}/read', 'read')->whereNumber('id');
        Route::get('/{id}/files/{kind}', 'file')->whereNumber('id')->whereIn('kind', ['image', 'pdf']);
    });

    Route::get('/notifications/context/{type}/{id}', \App\Http\Controllers\Api\MobileScheduleContextController::class)
        ->whereIn('type', ['attendance_record', 'attendance_schedule', 'teaching_period', 'rpp'])
        ->where('id', '[1-9][0-9]{0,18}');

    Route::prefix('notifications')->controller(\App\Http\Controllers\Api\MobileNotificationController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/unread-count', 'unread');
        Route::post('/read-all', 'read');
        Route::post('/{id}/read', 'read')->whereNumber('id');
        Route::delete('/{id}', 'destroy')->whereNumber('id');
        Route::match(['GET', 'PUT', 'PATCH'], '/preferences', 'preferences');
        Route::get('/{id}', 'show')->whereNumber('id');
    });

    // FCM device token. Token hanya boleh dikelola oleh pemilik sesi.
    Route::post('/mobile/device-token', [MobileDeviceTokenController::class, 'store'])
        ->middleware('throttle:api');
    Route::delete('/mobile/device-token', [MobileDeviceTokenController::class, 'destroy'])
        ->middleware('throttle:api');

    // Local-only FCM smoke test; controller rejects non-local environments.
    Route::post('/mobile/notification-test', [MobileNotificationTestController::class, 'send'])
        ->middleware('throttle:api');

    Route::middleware('abilities:mobile-chat')->group(function () {
        Route::get('/mobile/chat/contacts', [MobileChatController::class, 'contacts']);
        Route::get('/mobile/chat/messages', [MobileChatController::class, 'messages']);
        Route::get('/mobile/chat/groups/{id}/messages', [MobileChatController::class, 'groupMessages'])->whereNumber('id');
        Route::post('/mobile/chat/messages/read', [MobileChatController::class, 'markRead']);
        Route::post('/mobile/chat/messages', [MobileChatController::class, 'send']);
    });

    // Dashboard mobile untuk 10 fitur server tambahan. Semua angka/item dibaca
    // dari database Laravel, bukan data statis di aplikasi.
    Route::get('/mobile/fitur-server', [MobileServerFeaturesController::class, 'index']);

    // Jembatan sesi web sekali pakai: menukar token Sanctum dengan URL
    // berumur pendek supaya halaman server ber-sesi (chat, biometrik, jurnal
    // RPP, lembar Quran lanjutan) bisa dibuka WebView aplikasi. Target
    // dibatasi allowlist MobileServerFeaturesController::webTargets().
    Route::post('/mobile/web-bridge', [MobileWebBridgeController::class, 'issue'])
        ->middleware(['throttle:auth']);
});

// Karakter API (web session auth)
Route::middleware('web')->group(function () {
    Route::get('/karakter', [KarakterController::class, 'index']);
});

// Sync/Export API (protected by sync key)
Route::prefix('sync')->middleware([ValidateSyncKey::class])->group(function () {
    Route::get('/export', [SyncController::class, 'export']);
    Route::get('/media', [SyncController::class, 'media']);
    Route::get('/media-status', [SyncController::class, 'mediaStatus']);
    Route::get('/ping', [SyncController::class, 'ping']);
});

/*
|--------------------------------------------------------------------------
| Rate Limiting Configuration
|--------------------------------------------------------------------------
|
| Rate limiters are configured in bootstrap/app.php:
| - 'api': 60 requests/minute (default)
| - 'qr-scan': configurable via config/qrcode.php (default: 30/min)
| - 'qr-generate': configurable via config/qrcode.php (default: 10/min)
| - 'auth': 5 requests/minute for login attempts
|
*/
