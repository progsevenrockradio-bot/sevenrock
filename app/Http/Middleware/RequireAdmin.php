<?php

namespace App\Http\Middleware;

use App\Services\AdminTotpService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->route('admin.login');
        }

        $user = Auth::user();
        if (! $user || ! method_exists($user, 'hasAdminAccess') || ! $user->hasAdminAccess()) {
            abort(403);
        }

        if (! $request->routeIs('admin.totp.*', 'admin.logout')) {
            $totp = app(AdminTotpService::class);
            if ($totp->needsEnrollment($user)) {
                return redirect()->route('admin.totp.setup');
            }
            if ($totp->hasValidEnrolledTotp($user) && (int) $request->session()->get('admin_totp_verified_user_id') !== (int) $user->id) {
                return redirect()->route('admin.totp.challenge');
            }
        }

        return $next($request);
    }
}