<?php

namespace App\Domain\Credit\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Import\CsvFile;
use App\Domain\Credit\CreditTerms;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Http\Requests\Business\WalletAdjustRequest;
use App\Support\Translation;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * CRD-07, MIG-07, ADR 0033 part 10: opening balances from the paper credit
 * book as a CSV file, read like the product import (ADR 0022). Columns:
 * Phone and Owed, and optionally Name (for the reader), Date (the book's,
 * today when empty), Currency, Limit and Days to pay. Customers are found
 * by mobile number in the current business; a customer without credit
 * needs a Limit, which turns it on in the row's currency (the business's
 * main one when empty). Every row is checked first; unless every row is
 * good nothing is saved and each bad row is named. Each balance is saved by
 * SetOpeningBalance and each change of terms by UpdateCreditSettings, so
 * the form's rules and audit entries hold, with one summary entry.
 */
final readonly class ImportOpeningBalances
{
    public const int MAX_ROWS = 2000;

    private const string ZONE = 'Africa/Harare';

    private const array COLUMNS = ['phone', 'name', 'owed', 'date', 'currency', 'limit', 'days to pay'];

    public function __construct(
        private UpdateCreditSettings $settings,
        private SetOpeningBalance $opening,
        private Audit $audit,
        private TenantContext $tenant,
    ) {}

    /**
     * Returns how many balances were brought in.
     *
     * @throws ValidationException
     */
    public function handle(CsvFile $file, ?string $membershipId): int
    {
        $rows = $this->check($file);

        return DB::transaction(function () use ($rows, $membershipId): int {
            $turnedOn = 0;

            foreach ($rows as $row) {
                if ($row['terms'] !== null) {
                    $turnedOn += $row['customer']->credit_currency === null ? 1 : 0;
                    $this->settings->handle($row['customer'], $row['terms'], $membershipId);
                    $row['customer']->refresh();
                }

                $this->opening->handle($row['customer'], $row['owed'], $row['on'], $membershipId);
            }

            $business = Business::query()->findOrFail($this->tenant->requireBusinessId());
            $this->audit->record('credit.opening_imported', $business, after: ['rows' => count($rows), 'credit_turned_on' => $turnedOn]);

            return count($rows);
        });
    }

    /**
     * @return list<array{customer: Customer, owed: string, on: string, terms: CreditTerms|null}>
     *
     * @throws ValidationException
     */
    private function check(CsvFile $file): array
    {
        $columns = [];

        foreach ($file->header as $index => $title) {
            $name = mb_strtolower((string) preg_replace('/\s+/', ' ', trim($title)));

            if (! in_array($name, self::COLUMNS, true)) {
                throw ValidationException::withMessages(['file' => Translation::line('backoffice.credit.import.errors.unknown_column', ['column' => $title])]);
            }

            $columns[$name] = $index;
        }

        if (! isset($columns['phone'], $columns['owed'])) {
            throw ValidationException::withMessages(['file' => Translation::line('backoffice.credit.import.errors.columns')]);
        }

        if ($file->rows === []) {
            throw ValidationException::withMessages(['file' => Translation::line('backoffice.credit.import.errors.empty')]);
        }

        if (count($file->rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => Translation::line('backoffice.credit.import.errors.too_many', ['max' => self::MAX_ROWS])]);
        }

        $business = Business::query()->findOrFail($this->tenant->requireBusinessId());
        $currencies = WalletAdjustRequest::currencies();
        $today = CarbonImmutable::now(self::ZONE)->toDateString();
        $seen = [];
        $rows = [];
        $errors = [];

        foreach ($file->rows as $row) {
            $cell = fn (string $column): string => isset($columns[$column]) ? ($row['cells'][$columns[$column]] ?? '') : '';
            $result = $this->row($cell, $seen, $row['line'], $business, $currencies, $today);

            if (is_string($result)) {
                $errors['rows.'.$row['line']] = $result;
            } else {
                $rows[] = $result;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * One row, checked: what to save, or the row's error.
     *
     * @param  \Closure(string): string  $cell
     * @param  array<string, int>  $seen  The first row of each customer.
     * @param  list<string>  $currencies
     * @return array{customer: Customer, owed: string, on: string, terms: CreditTerms|null}|string
     */
    private function row(\Closure $cell, array &$seen, int $line, Business $business, array $currencies, string $today): array|string
    {
        try {
            $phone = PhoneNumber::parse($cell('phone'))->e164;
        } catch (InvalidArgumentException|ValidationException) {
            return self::error($line, 'phone');
        }

        $customer = Customer::query()->where('phone', $phone)->whereNull('erased_at')->whereNull('merged_into_id')->first();

        if ($customer === null) {
            return self::error($line, 'no_customer');
        }

        if (isset($seen[$customer->id])) {
            return self::error($line, 'repeated', ['row' => $seen[$customer->id]]);
        }

        $seen[$customer->id] = $line;
        $owed = $cell('owed');

        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $owed) !== 1 || BigDecimal::of($owed)->isZero()) {
            return self::error($line, 'owed');
        }

        $on = $cell('date') === '' ? $today : $cell('date');
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $on, self::ZONE);

        if ($date === null || $date->toDateString() !== $on || $on > $today) {
            return self::error($line, 'date');
        }

        $currency = mb_strtoupper($cell('currency'));

        if ($customer->credit_currency !== null && $currency !== '' && $currency !== $customer->credit_currency) {
            return self::error($line, 'currency_account', ['name' => $customer->name, 'currency' => $customer->credit_currency]);
        }

        $currency = $customer->credit_currency ?? ($currency === '' ? $business->base_currency : $currency);

        if (! in_array($currency, $currencies, true)) {
            return self::error($line, 'currency');
        }

        $limit = $cell('limit');
        $days = $cell('days to pay');

        if ($limit === '' && $customer->credit_currency === null) {
            return self::error($line, 'limit_needed', ['name' => $customer->name]);
        }

        if ($limit !== '' && preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $limit) !== 1) {
            return self::error($line, 'limit');
        }

        if ($days !== '' && (preg_match('/^\d{1,3}$/D', $days) !== 1 || (int) $days > 365)) {
            return self::error($line, 'days');
        }

        if (AccountEntry::query()->where('source_type', 'opening')->where('source_line_id', $customer->id)->exists()) {
            return self::error($line, 'opening_twice', ['name' => $customer->name]);
        }

        return [
            'customer' => $customer,
            'owed' => $owed,
            'on' => $on,
            'terms' => $limit === '' ? null : new CreditTerms(Money::of($limit, $currency), $days === '' ? ($customer->credit_terms_days ?? 30) : (int) $days),
        ];
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    private static function error(int $line, string $key, array $replace = []): string
    {
        return Translation::line('backoffice.credit.import.errors.row', [
            'line' => $line,
            'error' => Translation::line('backoffice.credit.import.errors.'.$key, $replace),
        ]);
    }
}
