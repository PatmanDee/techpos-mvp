<?php

namespace App\Http\Controllers\Api\V1\Devices;

use App\Domain\Devices\Actions\DeactivateDevice;
use App\Domain\Devices\Actions\ListRegistrationOptions;
use App\Domain\Devices\Actions\RecoverDevice;
use App\Domain\Devices\Actions\RegisterDevice;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Actions\VerifyActingPin;
use App\Domain\Identity\OneTimeCodes\IssueOneTimeCode;
use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\TooManyCodeRequests;
use App\Domain\Identity\Permission;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\Models\Business;
use App\Features\RefundToWallet;
use App\Features\TillCredit;
use App\Features\TillCustomers;
use App\Features\TillExchange;
use App\Features\TillExpenses;
use App\Features\TillOpenTickets;
use App\Features\TillShifts;
use App\Features\TillStock;
use App\Features\TillStockCount;
use App\Features\TillTicketMerge;
use App\Features\TillWallet;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Devices\RegisterDeviceRequest;
use App\Http\Resources\Api\V1\DeviceResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Pennant\Feature;

/**
 * DEV-01 to DEV-03: registering, identifying and deactivating POS devices.
 */
class DeviceController extends Controller
{
    /**
     * Sign a POS device in once and bind it to a store.
     *
     * Returns the device token (shown once) and the receipt prefix.
     *
     * @unauthenticated
     */
    public function register(RegisterDeviceRequest $request, RegisterDevice $register): JsonResponse
    {
        ['device' => $device, 'token' => $token] = $register->handle($request->toData());

        /** @var Business $business */
        $business = Business::query()->findOrFail($device->business_id);

        return response()->json([
            'device' => new DeviceResource($device),
            'business' => ['id' => $business->id, 'name' => $business->name],
            'token' => $token,
        ], Response::HTTP_CREATED);
    }

    /**
     * The businesses, stores and counters a person may bind a new device to,
     * and which second factor registering will need.
     *
     * @unauthenticated
     */
    public function options(Request $request, ListRegistrationOptions $options): JsonResponse
    {
        $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        return response()->json($options->handle(
            $request->string('phone')->value(),
            $request->string('password')->value(),
        ));
    }

    /**
     * Send a new-device code by WhatsApp/SMS, for people without an
     * authenticator app. Always answers 202 so it reveals nothing about
     * which numbers have accounts.
     *
     * @unauthenticated
     */
    public function requestCode(Request $request, IssueOneTimeCode $issue): Response
    {
        $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $input = $request->string('phone')->value();

        if (PhoneNumber::isValid($input)) {
            $phone = PhoneNumber::parse($input);
            $hasAccount = User::query()->where('phone', $phone->e164)->whereNotNull('password')->exists();

            if ($hasAccount) {
                try {
                    $issue->handle($phone, OneTimeCodePurpose::NewDevice);
                } catch (TooManyCodeRequests) {
                    // Same answer as for unknown numbers.
                }
            }
        }

        return response()->noContent(Response::HTTP_ACCEPTED);
    }

    /**
     * The calling device and its business.
     */
    public function show(Request $request, Entitlements $entitlements): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        /** @var Business $business */
        $business = Business::query()->findOrFail($device->business_id);
        $inventory = $entitlements->has($business->id, Module::Inventory);

        return response()->json([
            'device' => new DeviceResource($device->load('store')),
            'business' => ['id' => $business->id, 'name' => $business->name],
            // Pennant flags the till needs offline; it keeps the last answer (ADR 0026).
            'features' => [
                'refund_to_wallet' => Feature::for($business)->active(RefundToWallet::class),
                // ADR 0027 part 8: the Stock tab, with the Inventory module.
                'till_stock' => $inventory && Feature::for($business)->active(TillStock::class),
                // ADR 0029 part 4b: counting stock on the till, with the Inventory module.
                'till_stock_count' => $inventory && Feature::for($business)->active(TillStockCount::class),
                // ADR 0026 part 9: exchanges on the till (RET-04).
                'till_exchange' => Feature::for($business)->active(TillExchange::class),
                // ADR 0030: open tickets on the till (TKT-01 to TKT-03).
                'till_open_tickets' => Feature::for($business)->active(TillOpenTickets::class),
                // ADR 0030 part 6b: merging and splitting tickets on the till (TKT-02).
                'till_ticket_merge' => Feature::for($business)->active(TillTicketMerge::class),
                // ADR 0031: finding, adding and attaching customers on the till (CUS-01 to CUS-04).
                'till_customers' => Feature::for($business)->active(TillCustomers::class),
                // ADR 0032, ADR 0025 slice 15: store credit on the till (WAL-01 to WAL-04).
                'till_wallet' => Feature::for($business)->active(TillWallet::class),
                // ADR 0033, ADR 0025 slice 16: the credit book on the till (CRD-01 to CRD-03).
                'till_credit' => Feature::for($business)->active(TillCredit::class),
                // ADR 0034, ADR 0025 slice 17: shifts and cash-up on the till (SHF-01 to SHF-10).
                'till_shifts' => Feature::for($business)->active(TillShifts::class),
                // ADR 0035, ADR 0025 slice 18: expenses paid from the till (SHF-03).
                'till_expenses' => Feature::for($business)->active(TillExpenses::class),
            ],
            // Stock levels and the negative-stock check (POS-09) need the Inventory module.
            'modules' => ['inventory' => $inventory],
        ]);
    }

    /**
     * Remotely deactivate a device (DEV-02). Needs the PIN of someone allowed
     * to manage devices.
     */
    public function deactivate(Request $request, Device $device, VerifyActingPin $verifyPin, DeactivateDevice $deactivate): JsonResponse
    {
        $request->validate([
            'membership_id' => ['required', 'uuid'],
            'pin' => ['required', 'string', 'size:4'],
        ]);

        $actor = $verifyPin->handle(
            $request->string('membership_id')->value(),
            $request->string('pin')->value(),
            Permission::ManageDevices,
        );

        $device = $deactivate->handle($actor, $device);

        return response()->json(['device' => new DeviceResource($device->load('store'))]);
    }

    /**
     * Let a retired device send what it still holds (DEV-02, ADR 0006).
     *
     * Returns a token that can only upload, for an hour. The device stays
     * retired, and its sales are flagged `device_retired`.
     *
     * @unauthenticated
     */
    public function recover(Request $request, string $device, RecoverDevice $recover): JsonResponse
    {
        $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:64'],
            'business_id' => ['required', 'uuid'],
        ]);

        ['token' => $token, 'expires_at' => $expires] = $recover->handle(
            businessId: $request->string('business_id')->value(),
            deviceId: $device,
            phone: $request->string('phone')->value(),
            password: $request->string('password')->value(),
            code: $request->string('code')->value(),
        );

        return response()->json(['token' => $token, 'expires_at' => $expires->toIso8601ZuluString()]);
    }
}
