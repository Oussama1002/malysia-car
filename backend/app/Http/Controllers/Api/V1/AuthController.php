<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(LoginRequest $request): \Illuminate\Http\JsonResponse
    {
        $email = $request->string('email')->toString();
        $device = $request->input('device_name', 'spa');
        $user = User::query()->where('email', $email)->first();

        if (! $user || ! Hash::check($request->string('password')->toString(), $user->getAuthPassword())) {
            $this->logAttempt($request, $user?->id, $email, false, 'invalid_credentials');
            AuditLogger::record(
                action: 'login_failed',
                module: 'auth',
                label: 'Échec de connexion',
                request: $request,
                legal: true,
            );
            throw ValidationException::withMessages([
                'email' => ['Identifiants invalides.'],
            ]);
        }
        if (Schema::hasColumn('users', 'status') && ($user->status ?? 'active') !== 'active') {
            $this->logAttempt($request, $user->id, $email, false, 'account_'.$user->status);
            AuditLogger::record(
                action: 'login_failed',
                module: 'auth',
                label: 'Échec de connexion',
                request: $request,
                legal: true,
            );
            throw ValidationException::withMessages([
                'email' => ['Compte désactivé. Contactez un administrateur.'],
            ]);
        }

        // Mobile sign-ins for gated roles (COMPTABLE / ASSISTANT) require an
        // admin to validate the attempt before a token is issued. Web clients
        // send device_name starting with 'driveflow-' (or legacy 'spa'); the
        // Flutter app sends 'android-mobile' / 'ios-mobile'. Anything that
        // contains 'mobile' is a mobile client; the rest is web.
        $user->load(['roles', 'branches']);
        $userRoleCodes = $user->roles->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
        $isAdmin = in_array('ADMIN', $userRoleCodes, true) || ($user->role ?? null) === 'ADMIN';
        $isMobile = str_contains(strtolower($device), 'mobile');
        $gatedRole = $isMobile && ! empty(array_intersect(
            $userRoleCodes,
            MobileLoginApprovalController::GATED_ROLES
        ));
        $outOfWindow = ! $isAdmin && $this->outsideLoginWindow($user);

        if ($gatedRole || $outOfWindow) {
            $reason = $outOfWindow ? 'off_hours' : null;
            $pending = MobileLoginApprovalController::createPending($user, $request, $reason);
            $this->logAttempt($request, $user->id, $email, false, 'pending_admin_approval');

            return ApiResponse::success([
                'pending' => true,
                'request_id' => $pending->id,
                'expires_at' => $pending->expires_at->toIso8601String(),
                'reason' => $reason,
            ], null, null, 202);
        }

        $token = $user->createToken($device, ['*'])->plainTextToken;

        if (Schema::hasColumn('users', 'last_login_at')) {
            $user->last_login_at = now();
            $user->save();
        }
        $this->logAttempt($request, $user->id, $email, true);
        AuditLogger::record(
            action: 'login',
            user: $user,
            module: 'auth',
            label: 'Connexion utilisateur',
            request: $request,
        );

        return ApiResponse::success([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => (new UserResource($user))->resolve($request),
            'permissions' => $user->permissionCodes(),
        ]);
    }

    public function logout(Request $request): \Illuminate\Http\JsonResponse
    {
        $user = $request->user();
        if ($user && $user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        }

        AuditLogger::record(
            action: 'logout',
            user: $request->user(),
            module: 'auth',
            label: 'Déconnexion',
            request: $request,
        );

        return ApiResponse::message('Logged out', 200);
    }

    public function me(Request $request): \Illuminate\Http\JsonResponse
    {
        $u = $request->user();
        $u->load(['roles', 'branches']);

        return ApiResponse::success([
            'user' => (new UserResource($u))->resolve($request),
            'permissions' => $u->permissionCodes(),
        ]);
    }

    public function updateAvatar(Request $request): \Illuminate\Http\JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $data = $request->validate([
            'avatar' => ['required', 'file', 'image', 'max:2048'],
        ]);

        $file = $data['avatar'];
        $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg'));
        $path = 'avatars/'.$user->id.'/'.Str::uuid().'.'.$ext;
        Storage::disk('public')->put($path, file_get_contents($file->getRealPath()));
        $publicUrl = Storage::disk('public')->url($path);

        if (Schema::hasColumn('users', 'avatar_path')) {
            $user->avatar_path = $publicUrl;
        } elseif (Schema::hasColumn('users', 'avatar')) {
            $user->avatar = $publicUrl;
        }
        $user->save();
        $user->load(['roles', 'branches']);

        return ApiResponse::success([
            'user' => (new UserResource($user))->resolve($request),
        ]);
    }

    /**
     * True when the user has a login window configured and "now" is outside
     * [login_window_start, login_window_end]. Supports windows that cross
     * midnight (end < start → the allowed range wraps around). Returns false
     * when either column is missing / unset, i.e. no restriction.
     */
    private function outsideLoginWindow(User $user): bool
    {
        if (! Schema::hasColumn('users', 'login_window_start') || ! Schema::hasColumn('users', 'login_window_end')) {
            return false;
        }
        $start = $user->getAttribute('login_window_start');
        $end = $user->getAttribute('login_window_end');
        if (! $start || ! $end) {
            return false;
        }
        $toMinutes = function (mixed $v): ?int {
            if (! $v) return null;
            if (! preg_match('/(\d{2}):(\d{2})/', (string) $v, $m)) return null;
            return (int) $m[1] * 60 + (int) $m[2];
        };
        $s = $toMinutes($start);
        $e = $toMinutes($end);
        if ($s === null || $e === null) return false;
        if ($s === $e) return false;
        // The admin saves the window in the company's local time (Morocco),
        // but the Laravel app runs in UTC. Pull the configured timezone from
        // the branding settings (falls back to Africa/Casablanca) and compare
        // the user's window against "now" in THAT zone, otherwise an 08:00-
        // 18:00 window stays "inside" at 18:30 local because UTC says 17:30.
        $branding = \App\Models\CompanySetting::getAll('branding', $user->company_id ?? null);
        $tz = (string) ($branding['timezone'] ?? 'Africa/Casablanca');
        if ($tz === '') {
            $tz = 'Africa/Casablanca';
        }
        try {
            $now = \Carbon\Carbon::now($tz);
        } catch (\Throwable) {
            $now = \Carbon\Carbon::now('Africa/Casablanca');
        }
        $m = (int) $now->format('H') * 60 + (int) $now->format('i');
        return $s < $e
            ? ($m < $s || $m >= $e)        // same-day window
            : ($m >= $e && $m < $s);       // wraps past midnight
    }

    private function logAttempt(Request $request, ?string $userId, string $email, bool $success, ?string $reason = null): void
    {
        if (! Schema::hasTable('login_history')) {
            return;
        }
        try {
            DB::table('login_history')->insert([
                'user_id' => $userId,
                'email' => $email,
                'success' => $success ? 1 : 0,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 500),
                'device_name' => substr((string) $request->input('device_name', 'spa'), 0, 100),
                'failure_reason' => $reason,
                'attempted_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Don't break auth if audit fails.
        }
    }
}
