<?php

namespace App\Services;

use App\Models\MobileDeviceToken;
use App\Models\Siswa;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;

final class MobileAccount
{
    public function __construct(public readonly string $role, public readonly int $id)
    {
        if (! in_array($role, ['staff', 'siswa', 'ortu'], true) || $id < 1) {
            throw new \InvalidArgumentException('Invalid mobile account');
        }
    }

    public static function from(Request $request): self
    {
        $owner = $request->user();
        $token = $owner?->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->getKey(), 403);
        $role = self::roleOf($owner, $token);
        abort_unless($role, 403);
        return new self($role, $owner->getKey());
    }

    public static function roleOf(object $owner, PersonalAccessToken $token): ?string
    {
        if ($owner instanceof User && $owner->isActive() && $token->can('*')) {
            return 'staff';
        }
        if ($owner instanceof Siswa && $owner->canLogin() && $token->can('siswa') !== $token->can('ortu')) {
            return $token->can('ortu') ? 'ortu' : 'siswa';
        }
        return null;
    }

    public function ownerClass(): string
    {
        return $this->role === 'staff' ? User::class : Siswa::class;
    }

    public function scope(): array
    {
        return ['account_role' => $this->role, 'account_id' => $this->id];
    }

    public function devices()
    {
        return MobileDeviceToken::query()->where('owner_type', $this->ownerClass())
            ->where('owner_id', $this->id)->where('account_role', $this->role)
            ->whereNotNull('access_token_id')->whereNull('revoked_at');
    }

    public static function logout(Request $request): void
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $token->getKey(), 403);
        DB::transaction(function () use ($token) {
            $token->delete();
            if (Schema::hasColumn('mobile_device_tokens', 'access_token_id')) {
                MobileDeviceToken::where('access_token_id', $token->getKey())->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);
            }
        });
    }
}
