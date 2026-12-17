<?php

namespace App\Domain\Payments\Models;

use App\Domain\Credit\Models\AccountPayment;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Payments\CheckResult;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Tenancy\BelongsToBusiness;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * An electronic payment whose method is checked (PAY-10, ADR 0036), from a
 * sale or on a customer's account, with the decision in force. Read only:
 * it is a query over sale_tenders and account_payments, not a table.
 *
 * - The time is the sale's own, so a late sync does not move it.
 * - `reused`: another payment by the same method, in a sale that was not
 *   voided, has the same reference. References are compared in capitals
 *   without spaces or punctuation.
 * - Exchange credit moves no money and is not electronic, so it is not here.
 *
 * @property string $id
 * @property string $business_id
 * @property string $tender_type sale | account
 * @property string|null $receipt_number Null for a payment on account
 * @property string|null $shift_id
 * @property string|null $store_id
 * @property string|null $member_id Who took it
 * @property string $payment_method_id
 * @property string $method
 * @property string $currency
 * @property int $amount_minor
 * @property string|null $reference
 * @property string|null $reference_key
 * @property Carbon $occurred_at
 * @property bool $voided
 * @property bool $reused
 * @property CheckResult|null $result Null: unverified
 * @property string|null $check_id
 */
class CheckedTender extends Model
{
    use BelongsToBusiness;

    public const string SALE = 'sale';

    public const string ACCOUNT = 'account';

    private const string REFERENCE_KEY = "nullif(upper(regexp_replace(t.reference, '[^A-Za-z0-9]', '', 'g')), '')";

    protected $table = 'checked_tenders';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected static function booted(): void
    {
        static::saving(fn () => throw new LogicException('Checked tenders are read only.'));
    }

    /**
     * Every checked payment of the current business.
     *
     * @return Builder<self>
     */
    public static function list(): Builder
    {
        $sales = SaleTender::query()
            ->join('sales', 'sales.id', '=', 'sale_tenders.sale_id')
            ->join('payment_methods', fn (JoinClause $join) => self::methodOf($join, 'sale_tenders'))
            ->where('sale_tenders.kind', TenderKind::Electronic->value)
            ->selectRaw('sale_tenders.id, sale_tenders.business_id, ? as tender_type, sales.receipt_number, sales.shift_id, sales.store_id,
                sales.cashier_membership_id as member_id, payment_methods.id as payment_method_id, sale_tenders.method, sale_tenders.currency,
                sale_tenders.amount_minor, sale_tenders.reference, sales.device_created_at as occurred_at,
                exists (select 1 from sale_voids where sale_voids.sale_id = sales.id) as voided', [self::SALE]);

        $account = AccountPayment::query()
            ->join('payment_methods', fn (JoinClause $join) => self::methodOf($join, 'account_payments'))
            ->selectRaw('account_payments.id, account_payments.business_id, ? as tender_type, null as receipt_number, account_payments.shift_id, account_payments.store_id,
                account_payments.membership_id as member_id, payment_methods.id as payment_method_id, account_payments.method, account_payments.currency,
                account_payments.amount_minor, account_payments.reference, account_payments.occurred_at, false as voided', [self::ACCOUNT]);

        $keyed = DB::query()->fromSub($sales->toBase()->unionAll($account->toBase()), 't')
            ->leftJoin('payment_check_states as s', fn (JoinClause $join) => $join->on('s.tender_type', '=', 't.tender_type')->on('s.tender_id', '=', 't.id'))
            ->selectRaw('t.*, s.result, s.check_id, '.self::REFERENCE_KEY.' as reference_key');

        $flagged = DB::query()->fromSub($keyed, 'k')
            ->selectRaw('k.*, (reference_key is not null and not voided
                and count(*) filter (where not voided) over (partition by payment_method_id, reference_key) > 1) as reused');

        return self::query()->fromSub($flagged, 'checked_tenders');
    }

    /**
     * The tender's method, if it is checked: by its id, else by its
     * built-in key, as CheckReferences finds it.
     */
    private static function methodOf(JoinClause $join, string $table): void
    {
        $join->where('payment_methods.checked', true)->where(fn (QueryBuilder $by) => $by
            ->whereColumn('payment_methods.id', $table.'.payment_method_id')
            ->orWhere(fn (QueryBuilder $key) => $key
                ->whereColumn('payment_methods.key', $table.'.method')
                ->whereNotExists(fn (QueryBuilder $known) => $known->selectRaw('1')->from('payment_methods as known')
                    ->whereColumn('known.id', $table.'.payment_method_id'))));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'occurred_at' => 'datetime',
            'voided' => 'boolean',
            'reused' => 'boolean',
            'result' => CheckResult::class,
        ];
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount_minor, $this->currency);
    }
}
