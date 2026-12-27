<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminTotpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;

class TotpController extends Controller
{
    public function showSetup(Request $request, AdminTotpService $totp): View
    {
        /** @var User $user */
        $user = Auth::user();
        $secret = (string) $request->session()->get('admin_totp_pending_secret', '');
        if ($secret === '') {
            $secret = $totp->generateSecret();
            $request->session()->put('admin_totp_pending_secret', $secret);
        }

        return view('admin.totp.setup', [
            'user'         => $user,
            'secret'       => $secret,
            'otpAuthUri'   => $totp->getOtpAuthUri($user, $secret),
            'alreadySet'   => ! empty($user->totp_confirmed_at),
            'recoveryOnce' => $request->session()->pull('admin_totp_recovery_once'),
        ]);
    }

    public function confirmSetup(Request $request, AdminTotpService $totp): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:16'],
        ]);

        /** @var User $user */
        $user = Auth::user();
        $secret = (string) $request->session()->get('admin_totp_pending_secret', '');
        if ($secret === '' || ! $totp->verifyCode($secret, (string) $data['code'])) {
            return back()->withErrors(['code' => 'El código TOTP de 6 dígitos no es válido.']);
        }

        $recovery = $totp->generateRecoveryCodes();
        $user->forceFill([
            'totp_secret'       => Crypt::encryptString($secret),
            'totp_confirmed_at' => now(),
            'recovery_codes'    => json_encode($recovery['hashed']),
        ])->save();

        $request->session()->forget('admin_totp_pending_secret');
        $request->session()->put('admin_totp_verified_user_id', (int) $user->id);
        $request->session()->put('admin_totp_recovery_once', $recovery['plain']);

        return redirect()->route('admin.totp.setup')->with('status', 'Segundo factor TOTP activado. Guarda tus códigos de recuperación ahora; no volverán a mostrarse.');
    }

    public function showChallenge(Request $request, AdminTotpService $totp): View|RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        if ($totp->needsEnrollment($user)) {
            return redirect()->route('admin.totp.setup');
        }
        if ((int) $request->session()->get('admin_totp_verified_user_id') === (int) $user->id) {
            return redirect()->route('admin.dashboard');
        }

        return view('admin.totp.challenge', ['user' => $user]);
    }

    public function verifyChallenge(Request $request, AdminTotpService $totp): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        /** @var User $user */
        $user = Auth::user();
        if ($totp->needsEnrollment($user)) {
            return redirect()->route('admin.totp.setup');
        }

        $secret = $totp->decryptSecret($user);
        $input = trim((string) $data['code']);

        $ok = ($secret !== null && $totp->verifyCode($secret, $input))
            || $totp->consumeRecoveryCode($user, $input);

        if (! $ok) {
            return back()->withErrors(['code' => 'Código TOTP o de recuperación inválido.']);
        }

        $request->session()->put('admin_totp_verified_user_id', (int) $user->id);

        return redirect()->intended(route('admin.dashboard'));
    }
}
