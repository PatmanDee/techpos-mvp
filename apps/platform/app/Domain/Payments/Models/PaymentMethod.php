<?php

namespace App\Domain\Payments\Models;

use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Payments\PaymentMethodKey;
use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A payment method the business takes (PAY-01, PAY-05 to PAY-09,
 * ADR 0019): a built-in one (a key, no name) or the business's own (a name,
 * no key). Only cash gives change (ADR 0009); only electronic methods carry
 * a reference and fees. Changed in place and audited; the business's own
 * methods are archived, never deleted.
 *
 * @property string $id
 * @property string $business_id
 * @property PaymentMethodKey|null $key
 * @property string|null $name
 * @property bool $enabled
 * @property list<string> $currencies
 * @property bool $needs_reference
 * @property bool $checked ADR 0036: its payments are checked against the provider
 * @property int $position
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PaymentMethod extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['key', 'name', 'enabled', 'currencies', 'needs_reference', 'checked', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'key' => PaymentMethodKey::class,
            'enabled' => 'boolean',
            'currencies' => 'array',
            'needs_reference' => 'boolean',
            'checked' => 'boolean',
            'position' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function displayName(): string
    {
        return $this->key?->label() ?? $this->name ?? '';
    }

    /** Custom methods are always electronic: a non-cash payment recorded at the till. */
    public function kind(): TenderKind
    {
        return $this->key?->kind() ?? TenderKind::Electronic;
    }

    public function isCustom(): bool
    {
        return $this->key === null;
    }

    /** ADR 0009: only cash can be more than the balance and give change. */
    public function givesChange(): bool
    {
        return $this->kind() === TenderKind::Cash;
    }

    /** A slip, transfer or merchant-code reference; account and store credit name the customer instead. */
    public function takesReference(): bool
    {
        return $this->kind() === TenderKind::Electronic;
    }

    /** PAY-12, ADR 0009: fees apply to electronic tenders only. */
    public function hasFees(): bool
    {
        return $this->kind() === TenderKind::Electronic;
    }

    /** How the method is named in audit entries: its key, or its own name. */
    public function auditName(): string
    {
        return $this->key->value ?? $this->name ?? '';
    }
}
