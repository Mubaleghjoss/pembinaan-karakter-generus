<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{
    private const MANUAL_ATTENDANCE_BINAAN = 'mobile:manual_attendance:create:binaan';

    private const MANUAL_ATTENDANCE_ALL_STUDENTS = 'mobile:manual_attendance:create:all_students';
    /**
     * Login user and create token
     */
    public function login(Request $request): JsonResponse
    {
        $key = 'login.'.$request->ip();

        // Rate limiting
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            return response()->json([
                'error' => 'Too many login attempts. Please try again in '.$seconds.' seconds.',
            ], 429);
        }

        $validator = Validator::make($request->all(), [
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        return DB::transaction(fn () => $this->loginLocked($request, $key), 3);
    }

    private function loginLocked(Request $request, string $key): JsonResponse
    {
        $matches = User::where('username', $request->username)
            ->orWhere('email', $request->username)
            ->when(preg_match('/^[0-9]{10,15}$/D', $request->username), fn ($query) => $query->orWhere(
                fn ($phone) => $phone->where('phone', $request->username)->whereHas('role', fn ($role) => $role->where('name', User::ROLE_GURU))
            ))
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        $user = $matches->count() === 1 ? $matches->first() : null;

        if (! $user || ! Hash::check($request->password, $user->password)) {
            RateLimiter::hit($key, 300); // 5 minutes lockout

            // Record failed attempt
            if ($user) {
                $user->recordFailedLogin($request->ip());
            }

            return response()->json([
                'error' => 'Invalid credentials',
            ], 401);
        }

        // Check if account is locked
        if ($user->isLocked()) {
            return response()->json([
                'error' => 'Account is temporarily locked due to multiple failed login attempts',
            ], 423);
        }

        // Check if account is active
        if (! $user->isActive() || ($user->isGuru() && ! $user->teacherProfile?->is_active)) {
            return response()->json([
                'error' => 'Account is inactive',
            ], 403);
        }

        // Clear rate limiting on successful login
        RateLimiter::clear($key);

        // Record successful login
        $user->recordLogin($request->ip());

        // Create token
        $token = $user->createToken('auth-token', $user->isGuru() ? ['kbm:guru'] : ['*'], Carbon::now()->addDays(7))->plainTextToken;

        return response()->json([
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->role->name ?? null,
                'permissions' => $user->isGuru() ? [] : $this->mobilePermissions($user),
                'must_change_password' => (bool) $user->must_change_password,
            ],
            'token' => $token,
            'expires_at' => Carbon::now()->addDays(7)->toISOString(),
        ]);
    }

    /**
     * Logout user (revoke token)
     */
    public function logout(Request $request): JsonResponse
    {
        \App\Services\MobileAccount::logout($request);

        return response()->json([
            'message' => 'Successfully logged out',
        ]);
    }

    /**
     * Get authenticated user
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role->name ?? null,
                'permissions' => $user->isGuru() ? [] : $this->mobilePermissions($user),
                'must_change_password' => (bool) $user->must_change_password,
                'last_login_at' => $user->last_login_at,
            ],
        ]);
    }

    private function mobilePermissions(User $user): array
    {
        // Reserved capability markers are derived, never trusted from stored role permissions.
        $permissions = array_values(array_diff($user->getAllPermissions(), [
            self::MANUAL_ATTENDANCE_BINAAN,
            self::MANUAL_ATTENDANCE_ALL_STUDENTS,
        ]));

        if ($user->canCreateApiManualAttendance()) {
            $permissions[] = $user->canAccessAllManualAttendanceStudents()
                ? self::MANUAL_ATTENDANCE_ALL_STUDENTS
                : self::MANUAL_ATTENDANCE_BINAAN;
        }

        return $permissions;
    }

    /**
     * Refresh token
     */
    public function refresh(Request $request): JsonResponse
    {
        return DB::transaction(fn () => $this->refreshLocked($request), 3);
    }

    private function refreshLocked(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $user = User::query()->lockForUpdate()->findOrFail($actor->getKey());
        abort_unless($user->isActive() && $user->role_id === $actor->role_id, 403);
        abort_if($user->isGuru() && ($user->must_change_password || ! $user->teacherProfile?->is_active || $user->isLocked()), 403);
        $tokenId = $actor->currentAccessToken()->id ?? null;
        abort_unless($tokenId !== null && $user->tokens()->whereKey($tokenId)->delete() === 1, 401);

        // Create new token
        $token = $user->createToken('auth-token', $user->isGuru() ? ['kbm:guru'] : ['*'], Carbon::now()->addDays(7))->plainTextToken;

        return response()->json([
            'token' => $token,
            'expires_at' => Carbon::now()->addDays(7)->toISOString(),
        ]);
    }

    /**
     * Change password
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password' => $request->user() instanceof User && $request->user()->isGuru()
                ? ['required', 'string', 'min:8', 'confirmed', 'different:current_password', \Illuminate\Validation\Rules\Password::defaults()]
                : 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        return DB::transaction(fn () => $this->changeLocked($request), 3);
    }

    private function changeLocked(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $user = User::query()->lockForUpdate()->findOrFail($actor->getKey());
        abort_unless($user->role_id === $actor->role_id && $user->tokens()->whereKey($actor->currentAccessToken()->id ?? null)->exists(), 401);
        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'error' => 'Current password is incorrect',
            ], 400);
        }

        if ($user->isGuru()) {
            $user->update(['password' => Hash::make($request->new_password), 'must_change_password' => false, 'password_changed_at' => now()]);
            $user->tokens()->delete();
            return response()->json(['message' => 'Password changed successfully']);
        }

        $user->update([
            'password' => Hash::make($request->new_password),
        ]);

        // Revoke all tokens except current
        $currentToken = $request->user()->currentAccessToken();
        $user->tokens()->where('id', '!=', $currentToken->id)->delete();

        return response()->json([
            'message' => 'Password changed successfully',
        ]);
    }
}
