<?php

namespace App\Support\Http;

use Illuminate\Http\Request;

/**
 * A list's sort column and direction, from `sort` and `direction` in the
 * query string. Only the columns the list offers are taken; anything else
 * is the list's default, so the query never orders by a column it was not
 * meant to. Sorting is on the server, so every page of a list follows it.
 */
final readonly class Sorting
{
    private function __construct(
        public string $key,
        public bool $descending,
    ) {}

    /**
     * @param  list<string>  $keys  the columns the list sorts by
     */
    public static function from(Request $request, array $keys, string $default, bool $descending = false): self
    {
        $key = $request->string('sort')->value();

        if (! in_array($key, $keys, true)) {
            return new self($default, $descending);
        }

        return new self($key, $request->string('direction')->value() === 'desc');
    }

    /**
     * @return 'asc'|'desc'
     */
    public function direction(): string
    {
        return $this->descending ? 'desc' : 'asc';
    }

    /**
     * @return array{key: string, direction: string}
     */
    public function props(): array
    {
        return ['key' => $this->key, 'direction' => $this->direction()];
    }
}
