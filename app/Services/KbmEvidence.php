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
        if ($change) {
            abort_if($row?->verified_at || !$summary['details'],409,'Rapor terkunci atau belum ada sesi selesai.');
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
        return ['id'=>$row->id,'status'=>$row->verified_at ? 'verified' : 'draft','summary'=>Crypt::decrypt($row->snapshot)];
    }
}
