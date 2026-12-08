<?php

namespace App\Domain\Catalogue\Shared;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * What operators see of businesses' suggestions in the console (MIG-01,
 * ADR 0023). Read with the query builder, not the tenant model: the console
 * belongs to no business, and row-level security's operator policy is what
 * lets these rows be read. Never used in a business's request.
 */
final class SuggestionReview
{
    /**
     * Barcodes suggested that have no entry yet, most businesses first.
     *
     * @return LengthAwarePaginator<int, array{barcode: string, businesses: int, names: list<array{name: string, businesses: int}>}>
     */
    public function waiting(int $perPage): LengthAwarePaginator
    {
        $page = DB::table('catalogue_suggestions as s')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('catalogue_products as p')->whereColumn('p.barcode', 's.barcode'))
            ->groupBy('s.barcode')
            ->selectRaw('s.barcode, count(*)::integer as businesses')
            ->orderByDesc('businesses')
            ->orderByRaw('max(s.updated_at) desc')
            ->orderBy('s.barcode')
            ->paginate($perPage)
            ->withQueryString();

        /** @var list<string> $barcodes */
        $barcodes = [];

        foreach ($page->items() as $row) {
            $barcodes[] = self::text($row, 'barcode');
        }

        $names = $this->namesOf($barcodes);

        return $page->through(fn (mixed $row): array => [
            'barcode' => self::text($row, 'barcode'),
            'businesses' => self::number($row, 'businesses'),
            'names' => $names[self::text($row, 'barcode')] ?? [],
        ]);
    }

    public function waitingCount(): int
    {
        return DB::table('catalogue_suggestions as s')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('catalogue_products as p')->whereColumn('p.barcode', 's.barcode'))
            ->distinct()
            ->count('s.barcode');
    }

    /**
     * The names suggested for a barcode, grouped by their key, most
     * businesses first, each shown as most recently given.
     *
     * @return list<array{name: string, businesses: int}>
     */
    public function names(string $barcode): array
    {
        return $this->namesOf([$barcode])[$barcode] ?? [];
    }

    /**
     * Each business's suggestion for a barcode, with the business.
     *
     * @return list<array{business: array{id: string, name: string}, name: string, category_name: string|null, updated_at: string}>
     */
    public function forBarcode(string $barcode): array
    {
        $rows = DB::table('catalogue_suggestions as s')
            ->join('businesses as b', 'b.id', '=', 's.business_id')
            ->where('s.barcode', $barcode)
            ->orderByDesc('s.updated_at')
            ->orderByDesc('s.id')
            ->get(['s.business_id', 'b.name as business_name', 's.name', 's.category_name', 's.updated_at']);

        $out = [];

        foreach ($rows as $row) {
            $out[] = [
                'business' => ['id' => self::text($row, 'business_id'), 'name' => self::text($row, 'business_name')],
                'name' => self::text($row, 'name'),
                'category_name' => self::nullableText($row, 'category_name'),
                'updated_at' => self::text($row, 'updated_at'),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $barcodes
     * @return array<string, list<array{name: string, businesses: int}>>
     */
    private function namesOf(array $barcodes): array
    {
        if ($barcodes === []) {
            return [];
        }

        $rows = DB::table('catalogue_suggestions')
            ->whereIn('barcode', $barcodes)
            ->groupBy('barcode', 'name_key')
            ->selectRaw('barcode, (array_agg(name order by updated_at desc, id desc))[1] as name, count(*)::integer as businesses')
            ->orderByDesc('businesses')
            ->orderByRaw('max(updated_at) desc')
            ->get();

        $names = [];

        foreach ($rows as $row) {
            $names[self::text($row, 'barcode')][] = ['name' => self::text($row, 'name'), 'businesses' => self::number($row, 'businesses')];
        }

        return $names;
    }

    private static function text(mixed $row, string $column): string
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_scalar($value) ? (string) $value : '';
    }

    private static function nullableText(mixed $row, string $column): ?string
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_scalar($value) ? (string) $value : null;
    }

    private static function number(mixed $row, string $column): int
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_numeric($value) ? (int) $value : 0;
    }
}
