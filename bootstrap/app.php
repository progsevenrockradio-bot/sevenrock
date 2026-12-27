<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\TrackAdminAuditTrail;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TalentMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [
            \App\Http\Middleware\CheckPageCountdown::class,
        ]);
        $trustedProxiesEnv = env('TRUSTED_PROXIES');
        $trustedProxies = is_string($trustedProxiesEnv) && trim($trustedProxiesEnv) !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $trustedProxiesEnv))))
            : (env('APP_ENV') === 'production'
                ? [
                    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
                    '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
                    '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
                    '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
                    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
                    '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32', '127.0.0.1',
                ]
                : ['127.0.0.1']);
        $middleware->trustProxies(at: $trustedProxies);

        $csrfExcept = ['talentos/webhook/*'];
        if (in_array((string) env('APP_ENV', 'production'), ['local', 'testing'], true)) {
            $csrfExcept[] = 'dev/player-scenario/*';
        }
        $middleware->validateCsrfTokens(except: $csrfExcept);

        $middleware->alias([
            'admin' => RequireAdmin::class,
            'conductor' => \App\Http\Middleware\RequireConductor::class,
            'talent' => TalentMiddleware::class,
            'audit' => TrackAdminAuditTrail::class,
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
