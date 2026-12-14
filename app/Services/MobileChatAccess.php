<?php

namespace App\Services;

use App\Models\{ChatGroupMember, PamongSiswa};

final class MobileChatAccess
{
    public static function memberships(MobileAccount $account, array $groups): array
    {
        if ($account->role === 'ortu' || !$groups) return [];
        $staff = $account->role === 'staff';
        return ChatGroupMember::whereIn('chat_group_id', $groups)
            ->where($staff ? 'user_id' : 'siswa_id', $account->id)
            ->whereNull($staff ? 'siswa_id' : 'user_id')
            ->where('joined_at', '<=', now())
            ->whereHas('group', fn ($q) => $q->where('is_active', true))
            ->orderBy('joined_at')->get()->keyBy('chat_group_id')->all();
    }

    public static function assigned(int $student, int $staff): bool
    {
        return PamongSiswa::active()->where('siswa_id', $student)->where('pamong_id', $staff)
            ->whereHas('pamong', fn ($q) => $q->where('status', 'active'))
            ->whereHas('siswa', fn ($q) => $q->where('is_active', true)->whereIn('status', ['active', 'graduated']))->exists();
    }

    public static function target(MobileAccount $account, object $notice, ?array $memberships = null): ?array
    {
        if ($notice->group_id) {
            $id = (int) $notice->group_id;
            $memberships ??= self::memberships($account, [$id]);
            $member = $memberships[$id] ?? null;
            return $member && $member->joined_at->lte($notice->created_at) ? ['type' => 'chat_group', 'id' => $id] : null;
        }
        if (!preg_match('/\A(pamong|siswa):([1-9][0-9]{0,18})\z/', $notice->thread_key ?? '', $match)
            || !($id = filter_var($match[2], FILTER_VALIDATE_INT))) return null;
        $allowed = match ($account->role) {
            'siswa' => $match[1] === 'pamong' && self::assigned($account->id, $id),
            'staff' => $match[1] === 'siswa' && self::assigned($id, $account->id),
            default => false,
        };
        return $allowed ? ['type' => 'chat_'.$match[1], 'id' => $id] : null;
    }
}
