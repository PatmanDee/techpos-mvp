<?php

namespace App\Http\Middleware\Api;

use App\Domain\Devices\Actions\RecoverDevice;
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
 *
 * With the parameter "recover" (the upload route only) a retired till may
 * also call, with the short-lived token RecoverDevice gave it (ADR 0025
 * slice 19).
 */
final class EnsureActiveDevice
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?string $also = null): Response
    {
        $device = Auth::guard('sanctum')->user();

        if (! $device instanceof Device || ! ($device->isActive() || ($also === RecoverDevice::ABILITY && $device->tokenCan(RecoverDevice::ABILITY)))) {
            throw new AuthenticationException(__('This device is not registered or has been deactivated.'));
        }

        Context::add('device_id', $device->id);

        return $next($request);
    }
}
