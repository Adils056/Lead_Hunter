<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\PrivateAppHeaders::class);
        // SaaS: every web/API request works for one tenant (the logged-in user's, else the default)
        $middleware->web(append: [\App\Http\Middleware\SetTenantContext::class]);
        $middleware->api(append: [\App\Http\Middleware\SetTenantContext::class]);
        // ... and it must run BEFORE route-model binding, or {lead}, {company}, {member} are looked up in the wrong business
        $middleware->prependToPriorityList(before: \Illuminate\Routing\Middleware\SubstituteBindings::class, prepend: \App\Http\Middleware\SetTenantContext::class);
        $middleware->validateCsrfTokens(except: [
            'unsubscribe', // RFC 8058 one-click POST from mailbox providers
            'webhooks/*',
            'api/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
