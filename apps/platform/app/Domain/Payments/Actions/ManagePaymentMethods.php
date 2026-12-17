<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Payments\Data\PaymentMethodSettings;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentCurrencies;
use App\Domain\Payments\PaymentMethodKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PAY-01, PAY-05 to PAY-09, ADR 0019: the payment methods of the current
 * business. Built-in methods are turned on or off and given currencies and
 * a reference, never renamed or archived. The business's own methods are
 * added, renamed and archived. Only electronic methods ask for a reference,
 * and at least one method stays on. Every change is audited.
 */
final readonly class ManagePaymentMethods
{
    public function __construct(
        private Audit $audit,
        private PaymentCurrencies $currencies,
    ) {}

    /**
     * The built-in methods, for a business being created; its currencies
     * must exist first.
     */
    public function seed(): void
    {
        $every = $this->currencies->accepted();
        $sale = $this->currencies->sale();

        foreach (PaymentMethodKey::cases() as $position => $key) {
            PaymentMethod::query()->create([
                'key' => $key,
                'enabled' => $key->enabledByDefault(),
                'currencies' => $key->takesEveryCurrencyByDefault() ? $every : $sale,
                'needs_reference' => $key->needsReferenceByDefault(),
                'checked' => $key->checkedByDefault(),
                'position' => $position,
            ]);
        }
    }

    public function create(PaymentMethodSettings $settings): PaymentMethod
    {
        $name = $this->name($settings->name);
        $currencies = $this->checkedCurrencies($settings->currencies);

        return DB::transaction(function () use ($name, $currencies, $settings): PaymentMethod {
            $last = PaymentMethod::query()->max('position');
            $method = PaymentMethod::query()->create([
                'name' => $name,
                'enabled' => true,
                'currencies' => $currencies,
                'needs_reference' => $settings->needsReference,
                'checked' => $settings->checked ?? false,
                'position' => is_int($last) ? $last + 1 : 0,
            ]);

            $this->audit->record('payment_method.created', $method, after: [
                'name' => $name,
                'currencies' => $currencies,
                'needs_reference' => $settings->needsReference,
            ]);

            return $method;
        });
    }

    public function update(PaymentMethod $method, PaymentMethodSettings $settings): PaymentMethod
    {
        $wanted = [
            'enabled' => $settings->enabled,
            'currencies' => $this->checkedCurrencies($settings->currencies),
            'needs_reference' => $method->takesReference() && $settings->needsReference,
            'checked' => $method->takesReference() && ($settings->checked ?? $method->checked),
        ];

        if ($method->isCustom()) {
            $wanted = ['name' => $this->name($settings->name, $method), ...$wanted];
        }

        return DB::transaction(function () use ($method, $wanted): PaymentMethod {
            if (! $wanted['enabled'] && $method->enabled) {
                $this->keepOneOn($method, 'enabled');
            }

            $before = [];
            $after = [];

            foreach ($wanted as $field => $value) {
                if ($method->getAttribute($field) !== $value) {
                    $before[$field] = $method->getAttribute($field);
                    $after[$field] = $value;
                }
            }

            if ($after === []) {
                return $method;
            }

            $method->forceFill($after)->save();
            $this->audit->record('payment_method.updated', $method, before: $before, after: $after);

            return $method;
        });
    }

    public function archive(PaymentMethod $method): PaymentMethod
    {
        if (! $method->isCustom()) {
            throw ValidationException::withMessages(['method' => __('Built-in payment methods are turned off, not archived.')]);
        }

        if ($method->archived_at !== null) {
            return $method;
        }

        return DB::transaction(function () use ($method): PaymentMethod {
            if ($method->enabled) {
                $this->keepOneOn($method, 'method');
            }

            $method->forceFill(['archived_at' => now()])->save();
            $this->audit->record('payment_method.archived', $method, after: ['name' => $method->name]);

            return $method;
        });
    }

    public function restore(PaymentMethod $method): PaymentMethod
    {
        if ($method->archived_at === null) {
            return $method;
        }

        return DB::transaction(function () use ($method): PaymentMethod {
            $method->forceFill(['archived_at' => null])->save();
            $this->audit->record('payment_method.restored', $method, after: ['name' => $method->name]);

            return $method;
        });
    }

    /**
     * A name unique among the business's own methods whatever the case, and
     * not a built-in method's name.
     */
    private function name(?string $name, ?PaymentMethod $except = null): string
    {
        $name = trim((string) $name);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Enter a name for the payment method.')]);
        }

        $builtIn = in_array(mb_strtolower($name), array_map(mb_strtolower(...), PaymentMethodKey::labels()), true)
            || PaymentMethodKey::tryFrom(mb_strtolower($name)) !== null;

        $taken = $builtIn || PaymentMethod::query()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('A payment method is already called :name.', ['name' => $name])]);
        }

        return $name;
    }

    /**
     * @param  list<string>  $currencies
     * @return list<string>
     */
    private function checkedCurrencies(array $currencies): array
    {
        $accepted = $this->currencies->accepted();

        if ($currencies === [] || array_diff($currencies, $accepted) !== []) {
            throw ValidationException::withMessages(['currencies' => __('Choose one or more of the currencies you accept.')]);
        }

        return $this->currencies->ordered($currencies);
    }

    /**
     * Refuses to turn off or archive the last method that is on, with the
     * business row locked so two changes at once cannot both pass.
     */
    private function keepOneOn(PaymentMethod $method, string $field): void
    {
        DB::table('businesses')->where('id', $method->business_id)->lockForUpdate()->first();

        $othersOn = PaymentMethod::query()
            ->whereKeyNot($method->id)
            ->where('enabled', true)
            ->whereNull('archived_at')
            ->exists();

        if (! $othersOn) {
            throw ValidationException::withMessages([$field => __('Keep at least one payment method on, so the tills can take payment.')]);
        }
    }
}
