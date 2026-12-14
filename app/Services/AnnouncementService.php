<?php

namespace App\Services;

use App\Models\MobileAnnouncement as Announcement;
use App\Models\PamongSiswa;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AnnouncementService
{
    public const TARGETS = 'mobile_announcement_recipients';

    public function __construct(private MobileNotificationService $inbox) {}

    public function ready(): bool
    {
        return Schema::hasTable('mobile_announcements') && Schema::hasTable(self::TARGETS) && $this->inbox->ready();
    }

    private function queries(array $a): iterable
    {
        $roles = $a['type'] === 'all' ? ['staff', 'siswa', 'ortu'] : [$a['role']];
        foreach ($roles as $role) {
            $query = $role === 'staff' ? User::where('status', 'active') : Siswa::active();
            yield $role => match ($a['type']) {
                'all', 'role' => $query,
                'individual' => $query->whereKey($a['target_id']),
                'grade' => $query->where('school_grade', $a['grade']),
                'pamong' => $query->whereIn('id', PamongSiswa::active()->where('pamong_id', $a['target_id'])->select('siswa_id')),
                'kelompok' => $query->whereIn('id', DB::table('kelompok_binaan_anggota as m')
                    ->join('kelompok_binaan as k', 'k.id', '=', 'm.kelompok_binaan_id')
                    ->whereNull('k.archived_at')->where('k.id', $a['target_id'])->select('m.siswa_id')),
            };
        }
    }

    public function preview(array $audience): array
    {
        $counts = [];
        foreach ($this->queries($audience) as $role => $query) {
            $counts[$role] = $query->count();
        }
        return ['total' => array_sum($counts), 'roles' => $counts];
    }

    public function tick(): void
    {
        if (!$this->ready()) return;
        $minute = Announcement::publicationFloor();
        Announcement::whereNull('published_at')->whereBetween('publish_at', [$minute, now()])
            ->eachById(fn ($item) => $this->publish($item->id, $minute));
    }

    public function publish(int $id, $minute): void
    {
        DB::transaction(function () use ($id, $minute) {
            $item = Announcement::lockForUpdate()->findOrFail($id);
            if ($item->published_at || !$item->publish_at || $item->publish_at < $minute || $item->publish_at > now()
                || ($item->expires_at && $item->expires_at <= now())) return;

            foreach ($this->queries($item->audience) as $role => $query) {
                $query->select('id')->chunkById(200, function ($rows) use ($id, $role) {
                    DB::table(self::TARGETS)->insert($rows->map(fn ($row) => [
                        'announcement_id' => $id, 'account_role' => $role, 'account_id' => $row->id,
                    ])->all());
                });
            }
            $key = "announcement:$id:published";
            $item->update(['published_at' => now(), 'event_hash' => hash('sha256', $key)]);
            DB::afterCommit(function () use ($id, $key) {
                if (!Announcement::live()->whereKey($id)->exists()) return;
                $accounts = DB::table(self::TARGETS)->where('announcement_id', $id)->lazyById(100)
                    ->map(fn ($r) => [$r->account_role, $r->account_id]);
                $this->inbox->enqueueMany($accounts, $key, 'announcement', 'Pengumuman baru', 'Buka aplikasi untuk membaca pengumuman.', '/announcements');
            });
        });
    }

    public function visible(MobileAccount $account)
    {
        return Announcement::live()->join(self::TARGETS, 'announcement_id', '=', 'mobile_announcements.id')
            ->where($account->scope())->select('mobile_announcements.*', 'read_at');
    }

    public function mayDeliver(object $item): bool
    {
        return $this->visible(new MobileAccount($item->account_role, $item->account_id))
            ->whereNull('read_at')->where('event_hash', $item->event_hash)->exists();
    }

    public function stats(Announcement $item): array
    {
        $base = DB::table(self::TARGETS.' as r')->where('r.announcement_id', $item->id)
            ->leftJoin(MobileNotificationService::INBOX.' as n', fn ($join) => $join
                ->on('r.account_role', '=', 'n.account_role')->on('r.account_id', '=', 'n.account_id')
                ->where('n.event_hash', '=', $item->event_hash ?? '-'));
        $roles = (clone $base)->groupBy('r.account_role')->selectRaw('r.account_role, count(*) as recipients, count(r.read_at) as readers, count(n.id) as inbox, count(n.read_at) as inbox_read')->get();
        $devices = $base->join(MobileNotificationService::QUEUE.' as d', 'n.id', '=', 'd.notification_id')
            ->groupBy('r.account_role', 'd.status')->selectRaw('r.account_role, d.status, count(*) as devices')->get();
        return ['total' => $roles->sum('recipients'), 'read' => $roles->sum('readers'), 'roles' => $roles, 'deliveries' => $devices];
    }
}
