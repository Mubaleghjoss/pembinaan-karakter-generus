<?php

use App\Services\QuranReadingScanService;
use App\Services\TaskPwaNotificationService;
use App\Services\TeacherSchedulePwaNotificationService;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Artisan;
use App\Services\MobileDeliveryWorker;
use App\Services\MobileDomainEvents;
use App\Services\AnnouncementService;
use App\Services\KbmReminderDigest;

if (config('kbm.scheduled_reminders') === true) {
    Schedule::call(fn () => app(KbmReminderDigest::class)->tick())
        ->name('kbm-in-app')->timezone('Asia/Jakarta')->dailyAt('06:00');
}

Artisan::command('notifications:announcements', function () {
    app(AnnouncementService::class)->tick();
});
Schedule::call(fn () => app(AnnouncementService::class)->tick())
    ->name('mobile-announcements')->everyMinute()->withoutOverlapping(10);

Artisan::command('notifications:events', function () {
    app(MobileDomainEvents::class)->tick();
});

Schedule::call(fn () => app(MobileDomainEvents::class)->tick())
    ->name('mobile-domain-events')->everyMinute()->withoutOverlapping(10);

Artisan::command('notifications:deliver {--limit=50}', function () {
    $this->info('Processed: '.app(MobileDeliveryWorker::class)->run((int) $this->option('limit')));
});

Schedule::call(fn () => app(MobileDeliveryWorker::class)->run())
    ->name('mobile-notifications')->everyMinute()->withoutOverlapping(5);

/**
 * Catatan hosting: proc_open (dan exec/shell_exec) DIMATIKAN di hosting ini.
 * Karena itu Schedule::command() — yang menjalankan artisan lewat sub-proses —
 * selalu gagal ("Process class relies on proc_open") dan membanjiri log.
 *
 * Solusi: pakai Schedule::call() yang menjalankan logika langsung dalam proses
 * PHP yang sama (tanpa sub-proses), sehingga scheduler tetap berjalan.
 */

Schedule::call(function () {
    app(TaskPwaNotificationService::class)->notifyStudentsWithPendingTasks();
})->name('pwa-notify-pending-tasks')
    ->everyFiveMinutes()
    ->between('05:00', '21:00')
    ->withoutOverlapping();

Schedule::call(function () {
    app(TeacherSchedulePwaNotificationService::class)->notifyDue();
})->name('pwa-notify-teacher-schedules')
    ->everyFiveMinutes()
    ->between('05:00', '21:00')
    ->withoutOverlapping();

Schedule::call(function () {
    app(QuranReadingScanService::class)->cleanup();
})->name('quran-scans-cleanup')
    ->hourly()
    ->withoutOverlapping();
