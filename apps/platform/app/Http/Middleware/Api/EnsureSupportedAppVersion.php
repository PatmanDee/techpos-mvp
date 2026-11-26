<?php

namespace App\Http\Middleware\Api;

use App\Support\AppVersion;
use App\Support\Http\ProblemDetails;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR 0007: refuses API calls from app versions below the configured
 * minimum for their platform with 426 Upgrade Required.
 *
 * Requests without app headers (back office, health probes) pass. The
 * minimum version is a compatibility tool, not a security control.
 */
final class EnsureSupportedAppVersion
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $platform = $request->headers->get('X-App-Platform');
        $version = $request->headers->get('X-App-Version');

        if ($platform === null && $version === null) {
            return $next($request);
        }

        /** @var list<string> $platforms */
        $platforms = config('pos.app_versions.platforms', []);

        if (! is_string($platform) || ! in_array($platform, $platforms, true)
            || ! is_string($version) || ! AppVersion::isValid($version)) {
            return ProblemDetails::response(
                status: Response::HTTP_BAD_REQUEST,
                detail: __('problems.invalid_app_headers'),
                type: ProblemDetails::TYPE_BASE.'invalid-app-headers',
            );
        }

        $minimum = config("pos.app_versions.minimum.{$platform}");

        if (is_string($minimum) && AppVersion::parse($version)->isOlderThan(AppVersion::parse($minimum))) {
            return ProblemDetails::response(
                status: Response::HTTP_UPGRADE_REQUIRED,
                detail: __('problems.upgrade_required'),
                type: ProblemDetails::TYPE_BASE.'upgrade-required',
                extra: ['platform' => $platform, 'minimum_version' => $minimum],
            );
        }

        return $next($request);
    }
}
