<?php

namespace App\Http\Middleware\Api;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every API request a request id and puts it, with the client app
 * platform and version, into the log context so every log line can be
 * traced. business_id and device_id are added once tenancy and devices
 * exist (Stage 2).
 *
 * Runs globally (so it also covers 404s for unknown API routes) but only
 * acts on /api paths.
 */
final class AssignRequestContext
{
    public const string HEADER = 'X-Request-Id';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api', 'api/*')) {
            return $next($request);
        }

        $requestId = $this->requestIdFrom($request);

        Context::add('request_id', $requestId);

        foreach (['app_platform' => 'X-App-Platform', 'app_version' => 'X-App-Version'] as $key => $header) {
            $value = $request->headers->get($header);

            if (is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,32}$/D', $value) === 1) {
                Context::add($key, $value);
            }
        }

        $response = $next($request);
        $response->headers->set(self::HEADER, $requestId);

        return $response;
    }

    private function requestIdFrom(Request $request): string
    {
        $given = $request->headers->get(self::HEADER);

        // Accept a client id only if it cannot break or forge log lines.
        if (is_string($given) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $given) === 1) {
            return $given;
        }

        return (string) Str::uuid7();
    }
}
