<?php

namespace App\Services;

use App\Models\PamongActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

final class AccountResetAudit
{
    private const ACTION = 'admin_account_password_reset';

    private function available(): bool
    {
        return Schema::hasColumns('pamong_activity_logs', [
            'id', 'user_id', 'action', 'module', 'description', 'metadata', 'ip_address', 'created_at', 'updated_at',
        ]);
    }

    // A student and parent share an ID, and staff IDs can overlap both.
    private function module(string $role, int $id): string
    {
        return "accounts:$role:$id";
    }

    /** Called inside the credential transaction. A failed audit must abort the reset. */
    public function record(User $actor, string $role, int $id, bool $verified): void
    {
        abort_unless($this->available(), 503, 'Riwayat reset tidak tersedia.');
        $entry = PamongActivityLog::log(
            $actor->getKey(), self::ACTION, 'Reset kata sandi akun', $this->module($role, $id),
            ['role' => $role, 'account_id' => $id, 'verified' => $verified]
        );
        abort_unless($entry->wasRecentlyCreated, 503);
    }

    /** Null distinguishes unavailable storage from a page without recorded resets. */
    public function histories(string $role, array $ids): ?array
    {
        if (! $this->available()) {
            return null;
        }
        $modules = [];
        foreach ($ids as $id) {
            $modules[$this->module($role, $id)] = $id;
        }
        $history = [];
        $entries = PamongActivityLog::query()->select(['id', 'user_id', 'module', 'created_at'])
            ->with('user:id,name')->where('action', self::ACTION)->whereIn('module', array_keys($modules))
            ->latest()->orderByDesc('id')->groupLimit(3, 'module')->get();
        foreach ($entries as $entry) {
            $id = $modules[$entry->module] ?? null;
            if ($id !== null && count($history[$id] ?? []) < 3) {
                $history[$id][] = [
                    'at' => $entry->created_at?->toISOString(),
                    'admin' => $entry->user?->name ?: 'Admin #'.$entry->user_id,
                ];
            }
        }

        return $history;
    }
}
