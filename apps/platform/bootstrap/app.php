<?php

use App\Http\Middleware\Api\AssignRequestContext;
use App\Http\Middleware\Api\EnsureSupportedAppVersion;
use App\Http\Middleware\EnsureBusinessIsChosen;
use App\Http\Middleware\EnsureLicenceAllowsChanges;
use App\Http\Middleware\EnsureOwnerHasTwoFactor;
use App\Http\Middleware\EnsurePasswordIsChosen;
use App\Http\Middleware\EnsurePhoneIsVerified;
use App\Http\Middleware\EnsurePlatformOperator;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetTenantContext;
use App\Support\Http\ErrorPage;
use App\Support\Http\ProblemDetails;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestContext::class);

        $middleware->api(prepend: [
            EnsureSupportedAppVersion::class,
        ]);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            SetTenantContext::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Route-model binding reads tenant models, so the business must be
        // known first; otherwise every bound model is "not found" (ADR 0014).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SetTenantContext::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsurePlatformOperator::class);

        $middleware->alias([
            'phone.verified' => EnsurePhoneIsVerified::class,
            'business' => EnsureBusinessIsChosen::class,
            'owner.2fa' => EnsureOwnerHasTwoFactor::class,
            'password.chosen' => EnsurePasswordIsChosen::class,
            'platform.operator' => EnsurePlatformOperator::class,
            'licence.writable' => EnsureLicenceAllowsChanges::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // ADR 0007: API errors are RFC 9457 problem documents.
        $exceptions->render(
            fn (Throwable $e, Request $request) => $request->is('api', 'api/*')
                ? ProblemDetails::fromThrowable($e, (bool) config('app.debug'))
                : null,
        );

        // Browser errors use the back office's own error page.
        $exceptions->respond(
            fn (Response $response, Throwable $e, Request $request): Response => ErrorPage::respond($response, $request),
        );
    })->create();
