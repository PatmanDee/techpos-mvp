<?php

namespace App\Http\Middleware\Api;

use App\Domain\Devices\Models\Device;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes for POS devices: the caller must be an active registered device.
 * Adds device_id to the log context (structured logs). The business context
 * was already set when the device token was found.
 */
final class EnsureActiveDevice
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $device = Auth::guard('sanctum')->user();

        if (! $device instanceof Device || ! $device->isActive()) {
            throw new AuthenticationException(__('This device is not registered or has been deactivated.'));
        }

        Context::add('device_id', $device->id);

        return $next($request);
    }
}
