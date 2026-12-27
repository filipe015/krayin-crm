<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Webkul\Installer\Http\Middleware\CanInstall;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Who may tell us the client's address, host and scheme (X-Forwarded-*). Only the proxies listed in
        // TRUSTED_PROXIES (comma separated addresses or ranges, e.g. "172.16.0.0/12,10.0.0.0/8") are believed;
        // without it no proxy is, so a client cannot forge the host used in absolute links (password reset e-mail).
        if (filled(env('TRUSTED_PROXIES'))) {
            $middleware->trustProxies(at: array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES'))))));
        }

        // Outside local / tests, only the host of APP_URL is accepted in the Host header (exactly, no subdomains).
        $middleware->trustHosts(at: function () {
            $host = parse_url((string) config('app.url'), PHP_URL_HOST);

            return $host ? ['^'.preg_quote($host).'$'] : [];
        }, subdomains: false);

        $middleware->append(CanInstall::class);

        $middleware->encryptCookies(except: [
            'dark_mode',
        ]);

        $middleware->validateCsrfTokens(except: [
            'admin/mail/inbound-parse',
            'admin/web-forms/forms/*',
            'web-forms/forms/*',
        ]);

        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
