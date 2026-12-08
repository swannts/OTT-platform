<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Support\Rbac\ExplicitPermission;
use Closure;
use Illuminate\Http\Request;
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
            $token = $user->currentAccessToken();
            if ($token && ! $token->can('mfa:verified')) {
                return response()->json([
                    'message' => 'Staff MFA verification is required for this session.',
                    'mfa_required' => true,
                ], 403);
            }
        }

        if (!ExplicitPermission::allows($user, $permission)) {
            return response()->json(['message' => 'This action is unauthorized.'], 403);
        }

        return $next($request);
    }
}
