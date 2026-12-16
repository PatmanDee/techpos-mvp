<?php

namespace App\Domain\Demo;

use UnexpectedValueException;

/**
 * One object or tuple of the demo data file, read by type so a mistake in
 * the file stops the fill instead of becoming a wrong figure.
 */
final readonly class DemoRow
{
    /**
     * @param  array<array-key, mixed>  $values
     */
    public function __construct(private array $values) {}

    public static function file(string $path): self
    {
        $values = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        return is_array($values) ? new self($values) : throw new UnexpectedValueException("[{$path}] is not a JSON object.");
    }

    public function text(string|int $key): string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) ? $value : throw self::wrong($key, 'text');
    }

    public function textOrNull(string|int $key): ?string
    {
        return isset($this->values[$key]) ? $this->text($key) : null;
    }

    public function int(string|int $key): int
    {
        $value = $this->values[$key] ?? null;

        return is_int($value) ? $value : throw self::wrong($key, 'a whole number');
    }

    public function intOrNull(string|int $key): ?int
    {
        return isset($this->values[$key]) ? $this->int($key) : null;
    }

    /** Missing is false. */
    public function flag(string|int $key): bool
    {
        $value = $this->values[$key] ?? false;

        return is_bool($value) ? $value : throw self::wrong($key, 'true or false');
    }

    public function row(string|int $key): self
    {
        return $this->rowOrNull($key) ?? throw self::wrong($key, 'an object');
    }

    public function rowOrNull(string|int $key): ?self
    {
        $value = $this->values[$key] ?? null;

        return $value === null ? null : (is_array($value) ? new self($value) : throw self::wrong($key, 'an object'));
    }

    /**
     * @return list<self>
     */
    public function rows(string|int $key): array
    {
        $value = $this->values[$key] ?? null;

        if (! is_array($value) || ! array_is_list($value)) {
            throw self::wrong($key, 'a list');
        }

        return array_map(fn (mixed $row): self => is_array($row) ? new self($row) : throw self::wrong($key, 'a list of objects'), $value);
    }

    /**
     * @return list<string>
     */
    public function texts(string|int $key): array
    {
        return array_map(
            fn (mixed $text): string => is_string($text) ? $text : throw self::wrong($key, 'a list of texts'),
            array_values($this->row($key)->values),
        );
    }

    /**
     * Whole numbers by key, e.g. counted cash by currency.
     *
     * @return array<string, int>
     */
    public function amounts(string|int $key): array
    {
        $row = $this->row($key);
        $amounts = [];

        foreach (array_keys($row->values) as $code) {
            $amounts[(string) $code] = $row->int($code);
        }

        return $amounts;
    }

    private static function wrong(string|int $key, string $wanted): UnexpectedValueException
    {
        return new UnexpectedValueException("The demo data's [{$key}] must be {$wanted}.");
    }
}
