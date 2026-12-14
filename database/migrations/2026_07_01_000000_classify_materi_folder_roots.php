<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TARGET_NAMES = [
        'RPP TARGET GENERUS SMP SMA',
        'TARGET MATERI GENERUS SMP SMA',
    ];

    // Retain the historical name for installations that already recorded it.
    // Skip before ledger insertion; also fail closed on direct calls/older runners.
    public function shouldRun(): bool
    {
        return false;
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
            throw new \RuntimeException('Materi classification is disabled for additive releases.');
        }

        if (! Schema::hasTable('materi_folders') || ! Schema::hasColumn('materi_folders', 'parent_id')) {
            throw new \RuntimeException('The materi_folders hierarchy must exist before classification.');
        }

        DB::transaction(function () {
            $folders = DB::table('materi_folders')->lockForUpdate()->get(['id', 'parent_id', 'name'])->keyBy('id');
            $roots = $folders->whereNull('parent_id');
            $pkgRoots = $roots->filter(fn ($folder) => $folder->name === 'PKG');
            $ppgRoots = $roots->filter(fn ($folder) => in_array($folder->name, ['PPG', 'MATERI PPG'], true));
            if ($pkgRoots->count() !== 1 || $ppgRoots->count() !== 1) {
                throw new \RuntimeException('Expected exactly one PKG root and one PPG root before classification.');
            }
            $pkg = $pkgRoots->first();
            $ppg = $ppgRoots->first();
            if ($ppg->name !== 'PPG') {
                // Keep the existing root ID and use the canonical name recognized by the app.
                DB::table('materi_folders')->where('id', $ppg->id)->update([
                    'name' => 'PPG',
                    'updated_at' => now(),
                ]);
            }

            // The target may already be below PKG. Move only outermost matching
            // subtrees; nested matches travel with their ancestor.
            foreach ($folders as $target) {
                if (! self::isTarget($target->name)) {
                    continue;
                }
                $seen = [(int) $target->id => true];
                $parentId = $target->parent_id;
                $covered = false;
                while ($parentId !== null) {
                    $id = (int) $parentId;
                    if (isset($seen[$id]) || ! isset($folders[$id])) {
                        throw new \RuntimeException('Invalid folder ancestry; classification aborted.');
                    }
                    $seen[$id] = true;
                    $parent = $folders[$id];
                    if ($id === (int) $ppg->id || self::isTarget($parent->name)) {
                        $covered = true;
                        break;
                    }
                    $parentId = $parent->parent_id;
                }
                if (! $covered) {
                    DB::table('materi_folders')->where('id', $target->id)->update([
                        'parent_id' => $ppg->id,
                        'updated_at' => now(),
                    ]);
                }
            }
            $roots = DB::table('materi_folders')->whereNull('parent_id')->whereNotIn('id', [$pkg->id, $ppg->id])->get();
            foreach ($roots as $root) {
                DB::table('materi_folders')->where('id', $root->id)->update([
                    'parent_id' => $pkg->id,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    private static function isTarget(string $name): bool
    {
        return in_array(strtoupper(trim($name)), self::TARGET_NAMES, true);
    }

    // Classification is intentionally irreversible: restoring old parents would require
    // recording their identities and could overwrite subsequent administrator changes.
    public function down(): void {}
};
