<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Support\Rbac\ExplicitPermission;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/** Permission middleware that bypasses Gate::before role shortcuts. */
class RequireExplicitPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($permission === 'admin.access'
            && ! $request->is('api/admin/security/mfa/*')
            && (string) Setting::get('admin_mfa_enforced', '0') === '1') {
            if (! Schema::hasTable('admin_session_mfa_verifications') || ! Schema::hasTable('admin_mfa_enrollments')) {
                return response()->json([
                    'message' => 'Staff MFA enforcement is enabled but MFA verification storage is unavailable.',
                    'mfa_required' => true,
                ], 503);
            }

            $token = $user->currentAccessToken();
            $tokenId = $token && isset($token->id) ? (int) $token->id : null;
            $sessionId = $request->hasSession() ? $request->session()->getId() : null;

            $mfaVerified = ($tokenId !== null || $sessionId !== null) && DB::table('admin_session_mfa_verifications')
                ->where('user_id', $user->getKey())
                ->where('expires_at', '>', now('UTC'))
                ->where(function ($q) use ($tokenId, $sessionId): void {
                    if ($tokenId !== null) {
                        $q->where('token_id', $tokenId);
                    }
                    if ($sessionId !== null) {
                        $tokenId !== null ? $q->orWhere('session_id', $sessionId) : $q->where('session_id', $sessionId);
                    }
                })
                ->exists();

            if (! $mfaVerified) {
                $enrolled = DB::table('admin_mfa_enrollments')
                    ->where('user_id', $user->getKey())
                    ->whereNotNull('enrolled_at')
                    ->exists();

                return response()->json([
                    'message' => $enrolled
                        ? 'Staff MFA verification is required for this session.'
                        : 'Staff MFA enrollment is required before accessing administrative endpoints.',
                    'mfa_required' => true,
                    'mfa_enrolled' => $enrolled,
                ], 403);
            }
        }

        if (!ExplicitPermission::allows($user, $permission)) {
            return response()->json(['message' => 'This action is unauthorized.'], 403);
        }

        return $next($request);
    }
}
