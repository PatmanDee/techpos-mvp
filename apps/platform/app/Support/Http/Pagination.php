<?php

namespace App\Support\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Lists in pages, with one shape for every table's footer ("Showing x to y
 * of z" and the numbered pager). A page past the end, say after archiving
 * the last row on it, shows the last page instead of an empty list.
 */
final class Pagination
{
    /**
     * The page sizes a person may choose (the table's rows-per-page menu).
     */
    public const array SIZES = [10, 25, 50, 100];

    /**
     * The page size asked for in `per_page`, if it is one of SIZES, else
     * the list's own size. Anything else (a page of 5,000) is ignored.
     */
    public static function perPage(Request $request, int $default): int
    {
        $asked = $request->integer('per_page');

        return in_array($asked, self::SIZES, true) ? $asked : $default;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function query(Builder $query, int $perPage): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, TModel> $page */
        $page = (clone $query)->paginate($perPage)->withQueryString();

        if ($page->isEmpty() && $page->currentPage() > 1 && $page->total() > 0) {
            /** @var LengthAwarePaginator<int, TModel> $page */
            $page = (clone $query)->paginate($perPage, ['*'], 'page', $page->lastPage())->withQueryString();
        }

        return $page;
    }

    /**
     * A list already in memory, in pages.
     *
     * @template TItem
     *
     * @param  list<TItem>  $items
     * @return LengthAwarePaginator<int, TItem>
     */
    public static function items(array $items, int $perPage, Request $request): LengthAwarePaginator
    {
        $lastPage = max(1, (int) ceil(count($items) / $perPage));
        $page = min(max(1, $request->integer('page', 1)), $lastPage);

        return (new LengthAwarePaginator(
            array_slice($items, ($page - 1) * $perPage, $perPage),
            count($items),
            $perPage,
            $page,
            ['path' => $request->url()],
        ))->withQueryString();
    }

    /**
     * @template TItem
     *
     * @param  LengthAwarePaginator<int, TItem>  $page
     * @return array{page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null}
     */
    public static function props(LengthAwarePaginator $page): array
    {
        return [
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ];
    }
}
