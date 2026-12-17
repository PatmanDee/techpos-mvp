<?php

namespace App\Http\Requests\Business\Payments;

use App\Domain\Payments\Models\PaymentCheck;
use App\Support\Translation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * ADR 0036: every decision on a payment needs a reason; undoing one also
 * names the decision the person was looking at.
 */
class DecidePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', PaymentCheck::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
            'check' => $this->routeIs('business.payment-checks.undo') ? ['required', 'uuid'] : ['exclude'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $changed = Translation::line('backoffice.payment_checks.errors.changed');

        return [
            'reason.required' => Translation::line('backoffice.payment_checks.errors.reason'),
            'reason.max' => Translation::line('backoffice.payment_checks.errors.reason_long'),
            'check.required' => $changed,
            'check.uuid' => $changed,
        ];
    }

    public function reason(): string
    {
        return $this->string('reason')->trim()->value();
    }
}
