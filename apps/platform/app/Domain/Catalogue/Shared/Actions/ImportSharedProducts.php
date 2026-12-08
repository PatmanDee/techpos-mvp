<?php

namespace App\Domain\Catalogue\Shared\Actions;

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Import\CsvFile;
use App\Domain\Catalogue\Shared\Models\SharedProduct;
use App\Domain\Catalogue\Shared\SharedProductSource;
use App\Domain\Catalogue\Shared\SharedProductStatus;
use App\Domain\Platform\PlatformAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * MIG-01, ADR 0023: operators load entries from a CSV (gathered at demos,
 * from distributors or their own scanning). Columns `Barcode` and `Name`,
 * optionally `Brand`, `Size` and `Category`, in any case and order.
 *
 * - A new barcode is added and published; an existing entry takes the
 *   row's name and every other filled cell (an empty cell leaves it).
 * - A row is refused when its barcode is not a manufacturer's GS1 number,
 *   it has no name, a cell is too long, the barcode is on an earlier row,
 *   or the barcode was rejected (publish it on its page first).
 * - Good rows are saved, bad rows reported; one audit entry, none when
 *   nothing was saved.
 */
final readonly class ImportSharedProducts
{
    public const array COLUMNS = ['barcode', 'name', 'brand', 'size', 'category'];

    private const array LIMITS = ['name' => 128, 'brand' => 64, 'size' => 32, 'category' => 64];

    public function __construct(private PlatformAudit $audit) {}

    /**
     * @return array{added: int, changed: int, unchanged: int, errors: list<array{row: int, barcode: string, message: string}>}
     */
    public function handle(User $operator, string $fileName, string $contents): array
    {
        $csv = CsvFile::read($contents);
        $columns = $this->columns($csv->header);
        $max = config()->integer('pos.shared_catalogue.import_max_rows');

        if (count($csv->rows) > $max) {
            throw ValidationException::withMessages(['file' => __('A file can have up to :max rows. Split it into smaller files.', ['max' => number_format($max)])]);
        }

        $result = ['added' => 0, 'changed' => 0, 'unchanged' => 0, 'errors' => []];

        DB::transaction(function () use ($operator, $csv, $columns, &$result, $fileName): void {
            /** @var array<string, int> $seen */
            $seen = [];

            foreach ($csv->rows as $row) {
                $cells = [];

                foreach ($columns as $index => $column) {
                    $cells[$column] = $row['cells'][$index] ?? '';
                }

                $barcode = $cells['barcode'] ?? '';
                $error = $this->check($cells, $seen);

                if ($error !== null) {
                    $result['errors'][] = ['row' => $row['line'], 'barcode' => $barcode, 'message' => $error];

                    continue;
                }

                $seen[$barcode] = $row['line'];
                $entry = SharedProduct::query()->where('barcode', $barcode)->lockForUpdate()->first();

                if ($entry?->status === SharedProductStatus::Rejected) {
                    $result['errors'][] = ['row' => $row['line'], 'barcode' => $barcode, 'message' => __('This barcode was rejected. Publish it on its page first.')];

                    continue;
                }

                $creating = $entry === null;
                $entry ??= new SharedProduct(['barcode' => $barcode, 'source' => SharedProductSource::Operator, 'status' => SharedProductStatus::Published]);
                $entry->name = $cells['name'] ?? '';

                foreach (['brand' => 'brand', 'size' => 'size', 'category' => 'category_name'] as $column => $attribute) {
                    if (($cells[$column] ?? '') !== '') {
                        $entry->setAttribute($attribute, $cells[$column]);
                    }
                }

                if (! $creating && ! $entry->isDirty()) {
                    $result['unchanged']++;

                    continue;
                }

                $entry->forceFill(['reviewed_by_user_id' => $operator->id, 'reviewed_at' => now()])->save();
                $result[$creating ? 'added' : 'changed']++;
            }

            if ($result['added'] + $result['changed'] > 0) {
                $this->audit->record($operator, 'catalogue.imported', after: [
                    'file' => $fileName,
                    'rows' => count($csv->rows),
                    'added' => $result['added'],
                    'changed' => $result['changed'],
                    'unchanged' => $result['unchanged'],
                    'errors' => count($result['errors']),
                ]);
            }
        });

        return $result;
    }

    /**
     * The column each position holds.
     *
     * @param  list<string>  $header
     * @return array<int, string>
     */
    private function columns(array $header): array
    {
        $columns = [];

        foreach ($header as $index => $title) {
            $column = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $title)));

            if (! in_array($column, self::COLUMNS, true)) {
                throw ValidationException::withMessages(['file' => __('Unknown column ":column". The columns are Barcode, Name, Brand, Size and Category.', ['column' => $title])]);
            }

            if (in_array($column, $columns, true)) {
                throw ValidationException::withMessages(['file' => __('The column ":column" is there twice.', ['column' => $title])]);
            }

            $columns[$index] = $column;
        }

        if (! in_array('barcode', $columns, true) || ! in_array('name', $columns, true)) {
            throw ValidationException::withMessages(['file' => __('The file needs a Barcode and a Name column.')]);
        }

        return $columns;
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, int>  $seen
     */
    private function check(array $cells, array $seen): ?string
    {
        $barcode = $cells['barcode'] ?? '';

        if (! Barcode::isShareable($barcode)) {
            return __('Not a manufacturer\'s barcode: check the digits. Shop and scale codes are not shared.');
        }

        if (isset($seen[$barcode])) {
            return __('This barcode is already on row :row.', ['row' => $seen[$barcode]]);
        }

        if (($cells['name'] ?? '') === '') {
            return __('A name is needed.');
        }

        foreach (self::LIMITS as $column => $limit) {
            if (mb_strlen($cells[$column] ?? '') > $limit) {
                return __('The :column can be up to :max characters.', ['column' => __(ucfirst($column)), 'max' => $limit]);
            }
        }

        return null;
    }
}
