<?php

namespace App\Services;

use App\Models\User;
use DirectoryIterator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class TeacherAccountReset
{
    /** Caller holds the user and role locks. Never flash the mobile credential. */
    public function reset(User $account): string
    {
        abort_unless($account->isGuru(), 404);

        // Match TeacherPlanningController's initial-password alphabet and reset policy.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < 12; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $this->applyHash($account, Hash::make($password));

        return $password;
    }

    /** Caller holds the user and role locks. */
    public function applyHash(User $account, string $hash): void
    {
        abort_unless($account->isGuru(), 404);
        $account->setRememberToken(Str::random(60));
        // Saving through Eloquent invokes User's Guru token-revocation hook.
        $saved = $account->forceFill([
            'password' => $hash,
            'plain_password' => null,
            'must_change_password' => true,
            'password_changed_at' => null,
            'failed_login_attempts' => 0,
            'locked_until' => null,
        ])->save();
        abort_unless($saved, 500);
        $this->revokeSessions($account);
    }

    private function revokeSessions(User $account): void
    {
        $driver = config('session.driver');
        if ($driver === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $account->getKey())->delete();
            return;
        }
        if ($driver === 'array' && app()->runningUnitTests()) {
            return;
        }
        // Do not report a successful reset for a store we cannot invalidate.
        abort_unless($driver === 'file', 503);

        // The default file store has no user index. Inspect only the web guard,
        // not siswa/ortu identifiers which may share the same numeric ID.
        $key = Auth::guard('web')->getName();
        $handler = app('session')->driver()->getHandler();
        foreach (new DirectoryIterator(config('session.files')) as $file) {
            $id = $file->getFilename();
            if (! preg_match('/\A[a-zA-Z0-9]{40}\z/', $id) || $file->isLink() || ! $file->isFile()) {
                continue;
            }
            $payload = $handler->read($id);
            if (! $payload) {
                continue;
            }
            if (config('session.encrypt')) {
                $payload = Crypt::decrypt($payload);
            }
            $data = config('session.serialization') === 'json'
                ? json_decode($payload, true)
                : unserialize($payload, ['allowed_classes' => false]);
            if ((string) ($data[$key] ?? '') === (string) $account->getKey()) {
                $handler->destroy($id);
                abort_if($handler->read($id), 503);
            }
        }
    }
}
