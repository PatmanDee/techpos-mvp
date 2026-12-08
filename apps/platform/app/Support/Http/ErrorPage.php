<?php

namespace App\Support\Http;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser errors as the back office's own error page instead of Laravel's
 * default screens. API and JSON requests keep their problem documents
 * (ADR 0007), and a 500 keeps the detailed screen while debugging.
 *
 * The page gets its strings as props: a missing page never reaches the web
 * middleware, so the shared translations are not there.
 */
final class ErrorPage
{
    /** @var array<int, string> */
    private const array PAGES = [
        403 => 'forbidden',
        404 => 'not_found',
        500 => 'server_error',
        503 => 'unavailable',
    ];

    public static function respond(Response $response, Request $request): Response
    {
        if ($request->is('api', 'api/*') || $request->expectsJson()) {
            return $response;
        }

        $status = $response->getStatusCode();

        // An expired form goes back where it came from with a message.
        if ($status === 419) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('backoffice.errors.expired')]);

            return back();
        }

        $page = self::PAGES[$status] ?? null;

        // A crash keeps the detailed screen while debugging; maintenance does not.
        if ($page === null || ($status === 500 && (bool) config('app.debug'))) {
            return $response;
        }

        return Inertia::render('error', [
            'status' => $status,
            'title' => __("backoffice.errors.{$page}.title"),
            'message' => __("backoffice.errors.{$page}.message"),
            'home' => __('backoffice.errors.home'),
        ])->toResponse($request)->setStatusCode($status);
    }
}
