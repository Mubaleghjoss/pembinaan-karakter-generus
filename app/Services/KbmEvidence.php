<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class KbmEvidence
{
    public function save(array $input, array $base, array $target, string $date): void
    {
        $pair = ['lesson_id'=>$base['lesson_id'],'siswa_id'=>$base['siswa_id'],'target'=>$target['key']];
        if ($input['action'] === 'assessment') {
            $rubric = $input['rubric'] ?? null;
            if ($rubric && ($input['rating'] !== (int) round(array_sum($rubric)/3))) {
                throw ValidationException::withMessages(['rubric'=>'Nilai harus sama dengan rata-rata rubrik dibulatkan.']);
            }
            $id = DB::table('kbm_assessments')->insertGetId($base + ['target'=>$target['key'],'rating'=>$input['rating'],
                'rubric'=>$rubric ? json_encode(array_map('intval',$rubric), JSON_THROW_ON_ERROR) : null]);
            if ($input['rating'] === null) {
                return;
            }
            $tasks = $input['rating'] < 3 ? ['remedial'=>7] : [];
            if (in_array($target['category'], ['hafalan','hafalan_dalil','hafalan_surat'],true)) {
                $tasks += ['hafalan_7'=>7,'hafalan_30'=>30,'hafalan_90'=>90];
            }
        } else {
            $latest = DB::table('kbm_assessments')->where($pair)->latest('id')->lockForUpdate()->first();
            abort_unless($latest?->rating && self::key($latest->id) === $input['assessment'],409,'Penilaian sudah berubah.');
            $id = $latest->id;
            if ($input['action'] === 'complete') {
                abort_unless(DB::table('kbm_followups')->where('assessment_id',$id)->where('id',$input['task'])
                    ->whereNull('completed_at')->update(['completed_at'=>now(),'completed_by'=>$base['guru_id']]),409,'Tugas tidak aktif.');
                return;
            }
            abort_if(DB::table('kbm_followups')->where('assessment_id',$id)->where('kind','remedial')->exists(),409,'Remedial sudah ada.');
            $tasks = ['remedial'=>7];
        }
        foreach ($tasks as $kind=>$days) {
            DB::table('kbm_followups')->insert(['id'=>(string)Str::uuid(),'assessment_id'=>$id,'kind'=>$kind,
                'due'=>CarbonImmutable::parse($date)->addDays($days)->toDateString(),'created_by'=>$base['guru_id']]);
        }
    }

    public static function key(int $id): string
    {
        return hash_hmac('sha256','kbm:assessment:'.$id,app('encrypter')->getKey());
    }

    public function tasks(array $ids)
    {
        return DB::table('kbm_followups')->whereIntegerInRaw('assessment_id',$ids)->orderBy('due')->orderBy('kind')->get()
            ->groupBy('assessment_id')->map(fn ($items) => $items->map(fn ($t) => [
                'id'=>$t->id,'kind'=>$t->kind,'due'=>$t->due,'done'=>$t->completed_at !== null,
            ])->all());
    }

    public function card(array $report, int $student, bool $admin, ?array $change = null): ?array
    {
        $key = ['siswa_id'=>$student,'term'=>$report['from']];
        $query = DB::table('kbm_rapor')->where($key);
        $row = (clone $query)->when($change, fn ($q) => $q->lockForUpdate())->first();
        $summary = ['from'=>$report['from'],'to'=>$report['to'],'student'=>$report['students'][0],'details'=>$report['details']];
        if ($row?->verified_at) {
            return $this->versions($row, $summary, $admin, $change);
        }
        if ($change) {
            abort_if($change['action'] === 'correct' || !$summary['details'],409,'Belum ada rapor terverifikasi atau sesi selesai.');
            if ($change['action'] === 'draft') {
                // SQLite's limited update changes the selected columns to rowid.
                // Keep the builder used to read the complete replacement card intact.
                (clone $query)->updateOrInsert($key,['id'=>(string)Str::uuid(),'snapshot'=>Crypt::encrypt($summary),
                    'created_at'=>now(),'created_by'=>$change['actor']]);
            } else {
                abort_unless($row && $row->id === $change['id'] && Crypt::decrypt($row->snapshot) == $summary,409,'Bukti berubah. Susun ulang draf.');
                $query->update(['verified_at'=>now(),'verified_by'=>$change['actor']]);
            }
            $row = $query->first();
        }
        if (!$row || (!$admin && !$row->verified_at)) {
            return null;
        }
        return $row->verified_at ? $this->versions($row, $summary, $admin, null)
            : ['id'=>$row->id,'status'=>'draft','version'=>1,'summary'=>Crypt::decrypt($row->snapshot)];
    }

    // The caller serializes writes on the learner and original card. Never update a publication.
    private function versions(object $original, array $summary, bool $admin, ?array $change): array
    {
        $query = DB::table('kbm_rapor_versions')->where('original_id', $original->id);
        $history = (clone $query)->orderBy('id')->get();
        $latest = $history->last();
        if ($change) {
            abort_unless($summary['details'] && ($latest?->uuid ?? $original->id) === ($change['id'] ?? null), 409, 'Muat ulang versi rapor.');
            if ($change['action'] === 'correct') {
                $query->insert(['uuid'=>(string) Str::uuid(), 'original_id'=>$original->id, 'previous_id'=>$change['id'],
                    'reason'=>Crypt::encryptString($change['reason']), 'snapshot'=>Crypt::encrypt($summary),
                    'created_by'=>$change['actor'], 'created_at'=>now()]);
            } else {
                abort_unless($change['action'] === 'verify' && $latest && !$latest->verified_at
                    && Crypt::decrypt($latest->snapshot) == $summary, 409, 'Rapor terkunci atau bukti berubah. Susun koreksi baru.');
                $query->where('uuid', $latest->uuid)->whereNull('verified_at')->update(['verified_at'=>now(),'verified_by'=>$change['actor']]);
            }
            $current = $this->versions($original, $summary, true, null);
            return $current['correction'] ?? $current;
        }
        $published = $history->last(fn ($v) => $v->verified_at !== null);
        $card = ['id'=>$published?->uuid ?? $original->id,'status'=>'verified',
            'version'=>$published ? $history->search($published, true) + 2 : 1,
            'summary'=>Crypt::decrypt($published?->snapshot ?? $original->snapshot)];
        if ($admin) {
            $card['history'] = [['id'=>$original->id,'version'=>1,'status'=>'verified','reason'=>null]];
            foreach ($history as $i=>$v) {
                $card['history'][] = ['id'=>$v->uuid,'version'=>$i+2,'reason'=>Crypt::decryptString($v->reason),
                    'status'=>$v->verified_at ? 'verified' : ($v === $latest ? 'draft' : 'superseded')];
            }
            $card['correction'] = $latest && !$latest->verified_at
                ? ['id'=>$latest->uuid,'version'=>$history->count()+1,'status'=>'draft','summary'=>Crypt::decrypt($latest->snapshot)] : null;
        }
        return $card;
    }

    public static function displayCard(?array $card): ?array
    {
        if ($card === null) {
            return null;
        }
        foreach ($card['summary']['details'] ?? [] as $index=>$detail) {
            $card['summary']['details'][$index]['title'] = self::display($detail['title']);
        }
        if (isset($card['correction'])) {
            $card['correction'] = self::displayCard($card['correction']);
        }
        return $card;
    }

    /** Normalize historical display copy only, never keys or persisted snapshots. */
    public static function display(string $text): string
    {
        $text = preg_replace('/(?<![a-z0-9])(?:m[ou]r[oa]a?ja[\x27’‘`ʼʻʿ-]?a?h?|deres\s+hafalan)(?:[ _\t]+hafalan)*(?![a-z0-9])/iu',
            'Deres hafalan', $text) ?? $text;
        $text = preg_replace_callback('/\b(?:deres\s+)?hafalan(?:_|\s+(?=(?:7|30|90)\s+hari\b))(7|30|90)(?:\s+hari)?\b/iu',
            fn ($match) => self::label('hafalan_'.$match[1]), $text) ?? $text;
        return preg_replace('/(?:Deres hafalan[ \t]+)+Deres hafalan/', 'Deres hafalan', $text) ?? $text;
    }

    public static function label(string $code): string
    {
        return match ($code) {
            'rotation'=>'Rotasi', 'remedial'=>'Remedial', 'murojaah'=>'Deres hafalan',
            'hafalan_7'=>'Deres hafalan (7 hari)', 'hafalan_30'=>'Deres hafalan (30 hari)',
            'hafalan_90'=>'Deres hafalan (90 hari)', default=>'Tindak lanjut',
        };
    }
}
