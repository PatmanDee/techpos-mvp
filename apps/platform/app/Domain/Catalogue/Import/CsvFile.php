<?php

namespace App\Domain\Catalogue\Import;

/**
 * A CSV file as a header and rows (MIG-03, ADR 0022). Reads what Excel and
 * Google Sheets save: UTF-8 with or without a byte order mark, or Excel's
 * Windows-1252 when the file is not valid UTF-8; commas, or the semicolons
 * Excel uses where the comma is the decimal sign. Cells are trimmed; empty
 * lines are skipped. A row's `line` is its row number in a spreadsheet
 * (the header is row 1).
 */
final readonly class CsvFile
{
    /**
     * @param  list<string>  $header
     * @param  list<array{line: int, cells: list<string>}>  $rows
     */
    private function __construct(
        public array $header,
        public array $rows,
    ) {}

    public static function read(string $contents): self
    {
        if (str_starts_with($contents, "\u{FEFF}")) {
            $contents = substr($contents, 3);
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }

        $firstLine = strtok($contents, "\r\n");
        $delimiter = is_string($firstLine) && substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return new self([], []);
        }

        fwrite($stream, $contents);
        rewind($stream);

        $header = null;
        $rows = [];
        $line = 0;

        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;
            $cells = array_map(fn (?string $cell): string => trim((string) $cell), $cells);

            if (implode('', $cells) === '') {
                continue;
            }

            if ($header === null) {
                $header = $cells;

                continue;
            }

            $rows[] = ['line' => $line, 'cells' => $cells];
        }

        fclose($stream);

        return new self($header ?? [], $rows);
    }
}
