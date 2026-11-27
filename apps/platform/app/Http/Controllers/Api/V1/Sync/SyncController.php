<?php

namespace App\Http\Controllers\Api\V1\Sync;

use App\Domain\Devices\Models\Device;
use App\Domain\Licensing\Entitlements;
use App\Domain\Sync\Actions\ProcessUpload;
use App\Domain\Sync\SyncTokens;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Sync\SyncUploadRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 9.2 and 9.3: PowerSync tokens and device uploads (ADR 0012).
 */
class SyncController extends Controller
{
    /**
     * Upload device writes.
     *
     * Always answers 200 once the batch is processed, listing the ids stored
     * (`acked`) and every item with a reason (`flagged`): a sale stored with
     * a flag, or an item refused. The device then clears the whole batch.
     * Repeating an idempotency key returns the original result.
     */
    public function upload(SyncUploadRequest $request, ProcessUpload $process): JsonResponse
    {
        return response()->json($process->handle($this->device($request), $request->uploadItems())->toArray());
    }

    /**
     * Get a short-lived PowerSync token for this device.
     *
     * Refused with 403 (type `licence-suspended`) while the business's
     * licence is suspended: the till keeps selling offline and its uploads
     * are still accepted (ADR 0016).
     */
    public function token(Request $request, SyncTokens $tokens, Entitlements $entitlements): JsonResponse
    {
        $device = $this->device($request);
        $entitlements->ensureNotSuspended($device->business_id);

        ['token' => $token, 'expires_at' => $expires] = $tokens->issue($device);

        return response()->json([
            'token' => $token,
            'expires_at' => $expires->toIso8601ZuluString(),
            'endpoint' => config('pos.sync.powersync_url'),
        ]);
    }

    /**
     * The public keys PowerSync uses to check sync tokens.
     *
     * @unauthenticated
     */
    public function jwks(SyncTokens $tokens): JsonResponse
    {
        return response()->json($tokens->jwks())->header('Cache-Control', 'public, max-age=300');
    }

    private function device(Request $request): Device
    {
        $device = Auth::guard('sanctum')->user();

        abort_unless($device instanceof Device, 401);

        return $device;
    }
}
