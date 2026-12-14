<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MobileDeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\MobileAccount;
use Illuminate\Support\Facades\Schema;

class MobileDeviceTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'platform' => ['required', 'in:android,ios'],
            'app_version' => ['nullable', 'string', 'max:50'],
        ]);

        $account = MobileAccount::from($request);
        abort_unless(Schema::hasColumn('mobile_device_tokens', 'access_token_id'), 503);
        $owner = $request->user();
        $hash = hash('sha256', $data['token']);
        $attributes = [
            'account_role' => $account->role,
            'access_token_id' => $owner->currentAccessToken()->getKey(),
            'owner_type' => $owner::class,
            'owner_id' => $owner->getKey(),
            'token' => $data['token'],
            'platform' => $data['platform'],
            'app_version' => $data['app_version'] ?? null,
            'last_seen_at' => now(),
            'revoked_at' => null,
        ];
        // Dirty checking compares decrypted values. Upsert fresh ciphertext even when
        // the same session re-registers, fencing a concurrent UNREGISTERED response.
        $registration = new MobileDeviceToken(['token_hash' => $hash] + $attributes);
        MobileDeviceToken::upsert([$registration->getAttributes()], ['token_hash'], array_keys($attributes));
        $device = $account->devices()->where('token_hash', $hash)
            ->where('access_token_id', $attributes['access_token_id'])->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $device->id,
                'platform' => $device->platform,
                'registered' => true,
            ],
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
        ]);

        $account = MobileAccount::from($request);
        abort_unless(Schema::hasColumn('mobile_device_tokens', 'access_token_id'), 503);
        $account->devices()->where('access_token_id', $request->user()->currentAccessToken()->getKey())
            ->where('token_hash', hash('sha256', $data['token']))
            ->update(['revoked_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Perangkat berhasil dicabut.',
        ]);
    }
}
