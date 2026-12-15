<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use RuntimeException;

final class CsvReader
{
    public const EXPECTED_HEADERS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    /**
     * Yields [int $lineNumber (1-based data row), array<string, string> $associativeRow].
     *
     * @return Generator<int, array{0: int, 1: array<string, string>}>
     */
    public function read(string $filePath): Generator
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException("CSV file not readable: {$filePath}");
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Failed to open CSV file: {$filePath}");
        }

        try {
            $rawHeaders = fgetcsv($handle, 0, ',', '"', '\\');
            if ($rawHeaders === false || $rawHeaders === [null]) {
                return;
            }

            $headers = $this->normalizeHeaders($rawHeaders);
            $line = 0;

            while (($cells = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                // Skip completely blank lines
                if ($cells === [null] || (count($cells) === 1 && trim((string) $cells[0]) === '')) {
                    continue;
                }

                $line++;
                $row = [];
                foreach ($headers as $index => $header) {
                    if ($header !== '') {
                        $row[$header] = (string) ($cells[$index] ?? '');
                    }
                }

                yield [$line, $row];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<int, string|null> $rawHeaders
     * @return array<int, string>
     */
    private function normalizeHeaders(array $rawHeaders): array
    {
        $headers = [];
        foreach ($rawHeaders as $i => $header) {
            $clean = (string) $header;
            if ($i === 0) {
                // Strip UTF-8 BOM if present
                $clean = preg_replace('/^\xEF\xBB\xBF/', '', $clean) ?? $clean;
            }
            $headers[] = mb_strtolower(trim($clean), 'UTF-8');
        }

        return $headers;
    }
}