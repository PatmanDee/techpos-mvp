<?php

namespace App\Domain\Catalogue\Import;

/**
 * What a product import did, or would do (MIG-03, ADR 0022): the counts,
 * each row's outcome (created, updated, unchanged or error, with the column
 * and message), problems with the file as a whole, and the bad rows' cells
 * for the error file. Stored on the import as JSON.
 */
final readonly class ImportResult
{
    /**
     * @param  list<array{line: int, status: string, product: string|null, column: string|null, message: string|null}>  $rows
     * @param  list<string>  $fileErrors
     * @param  list<string>  $header
     */
    public function __construct(
        public array $rows,
        public array $fileErrors,
        public array $header,
        public int $categoriesCreated,
        public bool $costsIgnored,
    ) {}

    /**
     * @param  list<string>  $errors
     * @param  list<string>  $header
     */
    public static function fileErrors(array $errors, array $header): self
    {
        return new self([], $errors, $header, 0, false);
    }

    /**
     * @return array{rows: int, created: int, updated: int, unchanged: int, errors: int, categories_created: int}
     */
    public function counts(): array
    {
        $count = fn (string $status): int => count(array_filter($this->rows, fn (array $row): bool => $row['status'] === $status));

        return [
            'rows' => count($this->rows),
            'created' => $count('created'),
            'updated' => $count('updated'),
            'unchanged' => $count('unchanged'),
            'errors' => $count('error'),
            'categories_created' => $this->categoriesCreated,
        ];
    }

    public function savedAnything(): bool
    {
        $counts = $this->counts();

        return $counts['created'] > 0 || $counts['updated'] > 0;
    }

    /**
     * @param  array<int, list<string>>  $cellsByLine  The bad rows' cells, by row number.
     * @return array<string, mixed>
     */
    public function toArray(array $cellsByLine): array
    {
        $bad = [];

        foreach ($this->rows as $row) {
            if ($row['status'] === 'error') {
                $bad[] = [
                    'line' => $row['line'],
                    'error' => ($row['column'] === null ? '' : $row['column'].': ').$row['message'],
                    'cells' => $cellsByLine[$row['line']] ?? [],
                ];
            }
        }

        return [
            'counts' => $this->counts(),
            'rows' => $this->rows,
            'file_errors' => $this->fileErrors,
            'costs_ignored' => $this->costsIgnored,
            'header' => $this->header,
            'bad' => $bad,
        ];
    }
}
