<?php

namespace App\Services;

use App\Models\Siswa;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class DeskEventRecap
{
    public const LABELS = ['hadir'=>'Hadir', 'terlambat'=>'Terlambat', 'izin'=>'Izin', 'sakit'=>'Sakit', 'alfa'=>'Alfa'];
    private const GROUPS = [
        'siswa'=>['Generus','student_ids','desk_attendance_entries','siswa_id'],
        'pamong'=>['Pamong','pamong_ids','desk_pamong_entries','user_id'],
    ];

    // Only current targets, across all revisions of this rule. Never synthesize daily records.
    private function statuses(array $event, array $group): array
    {
        [, $key, $table, $column] = $group;
        $targets = array_fill_keys($event[$key], $event['closed'] ? 'absent' : 'pending');
        if (!$targets) {
            return [];
        }
        $entries = DB::table($table)->where('rule_id', $event['rule']->id)->pluck('status', $column)->all();
        return array_intersect_key($entries, $targets) + $targets;
    }

    public function summary(array $event): array
    {
        $result = [];
        foreach (self::GROUPS as $group) {
            $statuses = $this->statuses($event, $group);
            $counts = array_count_values($statuses);
            $counts['alfa'] = ($counts['alfa'] ?? 0) + ($counts['absent'] ?? 0);
            $result[$group[0]] = ['Target'=>count($statuses)];
            foreach (self::LABELS + ['pending'=>'Belum', 'absent'=>'Alfa otomatis'] as $key=>$label) {
                $result[$group[0]][$label] = $counts[$key] ?? 0;
            }
        }
        return $result;
    }

    public function listing(iterable $events, User $actor): array
    {
        $items = $unique = [];
        foreach ($events as $event) {
            if (!$event['enabled'] || (!$actor->isAdmin() && empty($event['officers'][$actor->id]))) {
                continue;
            }
            foreach (self::GROUPS as $kind=>$group) {
                foreach ($this->statuses($event, $group) as $id=>$status) {
                    if (in_array($status, ['hadir','terlambat'], true)) {
                        $unique[$kind][$id] = true;
                    }
                }
            }
            $items[] = self::card($event);
        }
        usort($items, fn ($a,$b) => $a['start'] <=> $b['start']);
        return ['items'=>$items,'students'=>count($unique['siswa'] ?? []),'mentors'=>count($unique['pamong'] ?? [])];
    }

    public static function card(array $event): array
    {
        return ['params'=>array_intersect_key($event, ['source'=>1,'id'=>1]), 'title'=>$event['title'],
            'date'=>$event['date'], 'start'=>$event['start']->format('H:i'), 'live'=>$event['live'],
            'state'=>$event['closed'] ? 'Ditutup' : ($event['live'] ? 'Dibuka' : 'Belum dibuka'),
            'until'=>$event['live'] ? $event['close']->format('H:i') : null];
    }

    private function names(string $kind, array $ids)
    {
        $student = $kind === 'siswa';
        return ($student ? Siswa::query() : User::query())->whereIntegerInRaw('id', $ids)
            ->select('id', ($student ? 'nama' : 'name').' as label')->orderBy('label')->orderBy('id');
    }

    public function participants(array $event, string $kind, string $search, int $page): LengthAwarePaginator
    {
        $statuses = $this->statuses($event, self::GROUPS[$kind]);
        $people = $this->names($kind, array_keys($statuses))
            ->when($search !== '', fn ($q) => $q->where($kind === 'siswa' ? 'nama' : 'name', 'like', '%'.$search.'%'))
            ->toBase()->paginate(20, ['*'], 'page', $page);
        return $people->through(fn ($row) => ['id'=>$row->id, 'name'=>$row->label, 'status'=>$statuses[$row->id]]);
    }

    public function tables(array $event): array
    {
        $tables = [];
        foreach (self::GROUPS as $kind=>$group) {
            $statuses = $this->statuses($event, $group);
            $rows = [];
            foreach ($this->names($kind, array_keys($statuses))->toBase()->get() as $row) {
                $status = $statuses[$row->id];
                $rows[] = ['cells'=>[(string) $row->label, self::LABELS[$status] ?? ($status === 'absent' ? 'Alfa otomatis' : 'Belum')]];
            }
            $tables[] = ['title'=>$group[0], 'summary'=>$event['title'].' · '.$event['start']->format('H:i').' WIB',
                'head'=>['Nama','Status'], 'rows'=>$rows];
        }
        return $tables;
    }
}
