<?php

declare(strict_types=1);

namespace App\Http\Controllers\Talent;

use App\Http\Controllers\Controller;
use App\Models\Talent;
use App\Models\TalentReferral;
use App\Models\User;
use App\Mail\WelcomeTalentMail;
use App\Mail\TalentPendingApprovalMail;
use App\Support\TalentPlan;
use App\Services\TalentReferralService;
use App\Services\TurnstileService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class AuthController extends Controller
{
    public function showRegisterForm(): View
    {
        return view('talentos.auth.register', [
            'plans' => TalentPlan::definitions(),
        ]);
    }

    public function showRegister(): View
    {
        return $this->showRegisterForm();
    }
    public function register(Request $request): RedirectResponse
    {
        $rawBandName = trim((string) ($request->input('band_name') ?? $request->input('name', '')));
        $rawEmail = strtolower(trim((string) $request->input('email', '')));
        $request->merge([
            'band_name' => $rawBandName,
            'email'     => $rawEmail,
        ]);

        $validated = $request->validate([
            'band_name'            => ['required', 'string', 'max:255', Rule::unique('talents', 'band_name')],
            'email'                => ['required', 'email', 'max:255', Rule::unique('talents', 'email')],
            'password'             => ['required', 'string', 'min:8', 'confirmed'],
            'plan'                 => ['required', Rule::in(TalentPlan::keys())],
            'referral_code'        => ['nullable', 'string', 'max:32'],
            'country'              => ['nullable', 'string', 'max:100'],
            'contact_phone'        => ['nullable', 'string', 'max:50'],
            'terms'                => ['required', 'accepted'],
            'facebook_screenshot'  => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value instanceof \Illuminate\Http\UploadedFile) {
                    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
                    if (! in_array($value->getMimeType(), $allowedMimes, true)) {
                        $fail('La captura de Facebook debe ser una imagen JPG, PNG, WebP o PDF.');
                    }
                    if ($value->getSize() > 5120 * 1024) {
                        $fail('La captura de Facebook no puede superar los 5 MB.');
                    }
                } elseif (! is_string($value)) {
                    $fail('El formato de la captura no es válido.');
                }
            }],
            'instagram_screenshot' => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value instanceof \Illuminate\Http\UploadedFile) {
                    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
                    if (! in_array($value->getMimeType(), $allowedMimes, true)) {
                        $fail('La captura de Instagram debe ser una imagen JPG, PNG, WebP o PDF.');
                    }
                    if ($value->getSize() > 5120 * 1024) {
                        $fail('La captura de Instagram no puede superar los 5 MB.');
                    }
                } elseif (! is_string($value)) {
                    $fail('El formato de la captura no es válido.');
                }
            }],
        ], [
            'band_name.required' => 'El nombre de la banda es obligatorio.',
            'band_name.unique'   => 'Este nombre de banda ya está registrado en Seven Rock Radio. Por favor, elige otro nombre o contacta con soporte.',
            'email.required'     => 'El correo electrónico es obligatorio.',
            'email.unique'       => 'Este correo electrónico ya tiene una cuenta registrada.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
            'password.min'       => 'La contraseña debe tener al menos 8 caracteres.',
            'terms.required'     => 'Debes leer y aceptar los Términos y Condiciones y la Política de Privacidad para crear una cuenta.',
            'terms.accepted'     => 'Debes leer y aceptar los Términos y Condiciones y la Política de Privacidad para crear una cuenta.',
        ]);

        $bandName = $validated['band_name'];
        $referralCode = trim((string) ($validated['referral_code'] ?? ''));

        // Procesar capturas de verificación exclusivamente en el almacenamiento privado de R2
        $fileUploadService = app(\App\Services\FileUploadService::class);
        $targetDisk = 'r2_private';

        $hasScreenshotFiles = $request->hasFile('facebook_screenshot') || $request->hasFile('instagram_screenshot');
        if ($hasScreenshotFiles && ! $fileUploadService->isR2PrivateConfigured() && ! app()->environment('testing')) {
            return back()->withInput()->withErrors([
                'facebook_screenshot' => 'El almacenamiento privado R2 no está configurado explícitamente (R2_PRIVATE_BUCKET ausente).',
            ]);
        }

        $facebookScreenshot = null;
        if ($request->hasFile('facebook_screenshot')) {
            $upload = $fileUploadService->upload($request->file('facebook_screenshot'), 'talents/verification', $targetDisk);
            $facebookScreenshot = $upload['key'];
        } elseif ($request->filled('facebook_screenshot') && is_string($request->input('facebook_screenshot'))) {
            $facebookScreenshot = $request->input('facebook_screenshot');
        }

        $instagramScreenshot = null;
        if ($request->hasFile('instagram_screenshot')) {
            $upload = $fileUploadService->upload($request->file('instagram_screenshot'), 'talents/verification', $targetDisk);
            $instagramScreenshot = $upload['key'];
        } elseif ($request->filled('instagram_screenshot') && is_string($request->input('instagram_screenshot'))) {
            $instagramScreenshot = $request->input('instagram_screenshot');
        }

        $talent = DB::transaction(function () use ($validated, $bandName, $referralCode, $facebookScreenshot, $instagramScreenshot): Talent {
            $user = User::query()->firstOrCreate(
                ['email' => $validated['email']],
                [
                    'name'     => $bandName,
                    'password' => Hash::make($validated['password']),
                ]
            );

            $talent = Talent::query()->create([
                'user_id'              => $user->id,
                'band_name'            => $bandName,
                'email'                => $validated['email'],
                'password'             => $validated['password'],
                'plan'                 => $validated['plan'],
                'subscription_status'  => $validated['plan'] === 'free' ? 'pending' : 'inactive',
                'payment_customer_id'  => null,
                'payment_provider'     => null,
                'interacts'            => 0,
                'is_featured'          => false,
                'email_verified_at'    => null,
                'referred_by_code'     => $referralCode ?: null,
                'country'              => $validated['country'] ?? null,
                'contact_phone'        => $validated['contact_phone'] ?? null,
                'facebook_screenshot'  => $facebookScreenshot,
                'instagram_screenshot' => $instagramScreenshot,
                'terms_accepted_at'    => now(),
                'terms_version'        => 'v1_2026-11',
                'notification_preferences' => [
                    'terms_accepted_at' => now()->toIso8601String(),
                    'terms_version' => 'v1_2026-11',
                ],
            ]);

            $talent->subscriptions()->create([
                'plan'             => $validated['plan'],
                'amount'           => TalentPlan::amount($validated['plan']),
                'start_date'       => today(),
                'end_date'         => today()->addDays(Talent::FREE_DURATION_DAYS),
                'status'           => 'pending',
                'currency'         => 'EUR',
                'payment_provider' => 'manual',
            ]);

            return $talent;
        });

        // Registrar referido (pending hasta que el admin apruebe)
        if ($referralCode !== '') {
            app(TalentReferralService::class)->registerReferral($talent, $referralCode);

            // Si el código de referido fue válido, el nuevo talento recibe 60 días (45 + 15 bono)
            $isReferred = TalentReferral::query()->where('referred_talent_id', $talent->id)->exists();
            if ($isReferred && $validated['plan'] === 'free') {
                $talent->subscriptions()->latest()->first()?->update([
                    'end_date' => today()->addDays(Talent::FREE_DURATION_DAYS + Talent::REFERRAL_BONUS_DAYS),
                ]);
            }
        }

        Auth::guard('talent')->login($talent, true);
        $request->session()->regenerate();

        app(\App\Services\ModerationService::class)->registerIfRequired('talent_registration', [
            'subject_type'    => Talent::class,
            'subject_id'      => $talent->id,
            'title'           => "Registro de Talento: {$talent->band_name}",
            'summary'         => "Plan: {$talent->plan}" . ($referralCode ? " | Código referido: {$referralCode}" : ''),
            'submitter_name'  => $talent->band_name,
            'submitter_email' => $talent->email,
        ]);

        if (filled($talent->email)) {
            Mail::to($talent->email)->queue(new WelcomeTalentMail($talent));

            try {
                $talent->sendEmailVerificationNotification();
            } catch (Throwable $e) {
                Log::warning("AuthController@register: error enviando notificación de verificación de correo: " . $e->getMessage());
            }
        }

        // Tarea 1 / Regla 10: Enviar aviso al admin con enlaces de aprobación si cuenta con capturas
        $hasScreenshots = filled($talent->facebook_screenshot) || filled($talent->instagram_screenshot);
        if ($hasScreenshots) {
            try {
                Mail::to('prog.sevenrockradio@gmail.com')->send(new TalentPendingApprovalMail($talent));
            } catch (Throwable $e) {
                Log::error("AuthController@register: error enviando TalentPendingApprovalMail: " . $e->getMessage());
            }
        }

        return redirect()->route('talents.dashboard')->with('status', $validated['plan'] === 'free'
            ? 'Cuenta creada. Pendiente de aprobación por el equipo de Seven Rock Radio.'
            : 'Cuenta creada. Completa el pago para activar tu suscripción.');
    }

    public function showLoginForm(Request $request): View
    {
        if ($request->filled('redirect_to')) {
            session()->put('url.intended', $request->input('redirect_to'));
        }

        return view('talentos.auth.login');
    }

    public function showLogin(Request $request): View
    {
        return $this->showLoginForm($request);
    }

    public function login(Request $request, TurnstileService $turnstileService): RedirectResponse
    {
        $rawEmail = strtolower(trim((string) $request->input('email', '')));
        $request->merge(['email' => $rawEmail]);

        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $turnstileService->ensureValid($request, 'talent_login');

        if (! Auth::guard('talent')->attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors([
                'email' => 'Credenciales inválidas.',
            ])->onlyInput('email');
        }

        $request->session()->regenerate();

        if ($request->filled('redirect_to')) {
            $intended = (string) $request->input('redirect_to');
            if (str_starts_with($intended, '/') || parse_url($intended, PHP_URL_HOST) === $request->getHost()) {
                return redirect()->to($intended);
            }
        }

        return redirect()->intended(route('talents.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('talent')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('talents.login');
    }

    public function showForgotPasswordForm(): View
    {
        return view('talentos.auth.forgot-password');
    }

    public function sendResetLinkEmail(Request $request): RedirectResponse
    {
        $rawEmail = strtolower(trim((string) $request->input('email', '')));
        $request->merge(['email' => $rawEmail]);

        $request->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'El correo electrónico es obligatorio.',
            'email.email' => 'Introduce una dirección de correo válida.',
        ]);

        Password::broker('talents')->sendResetLink(
            $request->only('email')
        );

        // Previene enumeración de cuentas devolviendo mensaje idéntico siempre
        return back()->with('status', 'Si ese correo electrónico está registrado en nuestro sistema, recibirás un enlace para restablecer tu contraseña.');
    }

    public function showResetPasswordForm(Request $request, string $token): View
    {
        return view('talentos.auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email'),
        ]);
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $rawEmail = strtolower(trim((string) $request->input('email', '')));
        $request->merge(['email' => $rawEmail]);

        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'token.required' => 'El enlace de restablecimiento no contiene un token válido.',
            'email.required' => 'El correo electrónico es obligatorio.',
            'password.required' => 'La nueva contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
        ]);

        $status = Password::broker('talents')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (Talent $talent, string $password): void {
                $talent->forceFill([
                    'password' => $password,
                ])->setRememberToken(Str::random(60));

                $talent->save();

                if ($talent->user_id && ($user = $talent->user)) {
                    $user->forceFill([
                        'password' => Hash::make($password),
                    ])->save();
                }

                event(new PasswordReset($talent));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('talents.login')->with('status', 'Contraseña restablecida correctamente. Ya puedes iniciar sesión.');
        }

        return back()->withErrors(['email' => __($status)]);
    }
}
