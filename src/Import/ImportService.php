<?php

declare(strict_types=1);

namespace App\Import;

use App\Domain\Action;
use App\Domain\NormalizedRow;
use App\Domain\Reason;
use App\Domain\RowOutcome;
use App\Domain\RowValidator;
use App\Persistence\EnrolmentRepository;
use Generator;
use Throwable;

final readonly class ImportService
{
    private const BATCH_SIZE = 1000;

    public function __construct(
        private CsvReader $csvReader,
        private RowValidator $validator,
        private EnrolmentRepository $repository,
    ) {}

    /**
     * Streams RowOutcome items in CSV line order.
     *
     * @return Generator<int, RowOutcome>
     */
    public function process(string $filePath, bool $dryRun): Generator
    {
        // Pass 1: Compact index of valid keys to detect file-wide role conflicts
        // Format: binary xxh128 key => ['role' => string, 'conflict' => bool]
        $fileIndex = [];

        foreach ($this->csvReader->read($filePath) as [$line, $rawRow]) {
            $validation = $this->validator->validateAndNormalize($line, $rawRow);
            if (!$validation->valid || $validation->row === null) {
                continue;
            }

            $row = $validation->row;
            $binKey = hash('xxh128', $row->naturalKey(), true);

            if (!isset($fileIndex[$binKey])) {
                $fileIndex[$binKey] = ['role' => $row->role, 'conflict' => false];
            } elseif ($fileIndex[$binKey]['role'] !== $row->role) {
                $fileIndex[$binKey]['conflict'] = true;
            }
        }

        // Pass 2: Stream validation, file-level deduplication, DB diffing, and optional batch writes
        $seenWinnerTs = []; // binary xxh128 key => int unix timestamp of first valid row
        $pendingChunk = []; // list of ['line' => int, 'raw' => array, 'row' => NormalizedRow]

        if (!$dryRun) {
            $this->repository->beginTransactionWithLock();
        }

        try {
            foreach ($this->csvReader->read($filePath) as [$line, $rawRow]) {
                $validation = $this->validator->validateAndNormalize($line, $rawRow);
                if (!$validation->valid || $validation->row === null) {
                    yield new RowOutcome(
                        line: $line,
                        action: Action::Skip,
                        reason: $validation->reason ?? Reason::MissingField,
                        rawRow: $rawRow,
                    );
                    continue;
                }

                $row = $validation->row;
                $binKey = hash('xxh128', $row->naturalKey(), true);

                // Quarantine all rows for a (email, course_code) pair with conflicting roles
                if (($fileIndex[$binKey]['conflict'] ?? false) === true) {
                    yield new RowOutcome(
                        line: $line,
                        action: Action::Conflict,
                        reason: Reason::RoleConflictInFile,
                        rawRow: $rawRow,
                        normalizedRow: $row,
                    );
                    continue;
                }

                $rowTs = $row->sourceUpdatedAtUtc->getTimestamp();

                if (isset($seenWinnerTs[$binKey])) {
                    $firstTs = $seenWinnerTs[$binKey];
                    $reason = $rowTs < $firstTs ? Reason::StaleSource : Reason::DuplicateInFile;

                    yield new RowOutcome(
                        line: $line,
                        action: Action::Skip,
                        reason: $reason,
                        rawRow: $rawRow,
                        normalizedRow: $row,
                    );
                    continue;
                }

                $seenWinnerTs[$binKey] = $rowTs;
                $pendingChunk[] = ['line' => $line, 'raw' => $rawRow, 'row' => $row];

                if (count($pendingChunk) >= self::BATCH_SIZE) {
                    yield from $this->flushChunk($pendingChunk, $dryRun);
                    $pendingChunk = [];
                }
            }

            if ($pendingChunk !== []) {
                yield from $this->flushChunk($pendingChunk, $dryRun);
            }

            if (!$dryRun) {
                $this->repository->commit();
            }
        } catch (Throwable $e) {
            if (!$dryRun) {
                $this->repository->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<int, array{line: int, raw: array<string, string>, row: NormalizedRow}> $chunk
     * @return Generator<int, RowOutcome>
     */
    private function flushChunk(array $chunk, bool $dryRun): Generator
    {
        $rows = array_column($chunk, 'row');
        $existingMap = $this->repository->findExistingByKeys($rows);
        $toUpsert = [];

        foreach ($chunk as $item) {
            $row = $item['row'];
            $key = $row->naturalKey();

            if (!isset($existingMap[$key])) {
                $toUpsert[] = $row;
                yield new RowOutcome($item['line'], Action::Create, Reason::Ok, $item['raw'], $row);
                continue;
            }

            $dbRecord = $existingMap[$key];
            $incomingUpdated = $row->sourceUpdatedAtUtc->format('Y-m-d H:i:s');

            if ($incomingUpdated < $dbRecord['source_updated_at']) {
                yield new RowOutcome($item['line'], Action::Skip, Reason::StaleSource, $item['raw'], $row);
                continue;
            }

            if ($this->isIdenticalToDb($row, $dbRecord)) {
                yield new RowOutcome($item['line'], Action::Unchanged, Reason::Ok, $item['raw'], $row);
                continue;
            }

            $toUpsert[] = $row;
            yield new RowOutcome($item['line'], Action::Update, Reason::Ok, $item['raw'], $row);
        }

        if (!$dryRun && $toUpsert !== []) {
            $this->repository->upsertBatch($toUpsert);
        }
    }

    /**
     * @param array{
     *     first_name: string,
     *     last_name: string,
     *     role: string,
     *     starts_at: ?string,
     *     ends_at: ?string,
     *     status: string,
     *     source_updated_at: string
     * } $db
     */
    private function isIdenticalToDb(NormalizedRow $row, array $db): bool
    {
        return $row->firstName === $db['first_name']
            && $row->lastName === $db['last_name']
            && $row->role === $db['role']
            && $row->startsAtUtc?->format('Y-m-d H:i:s') === $db['starts_at']
            && $row->endsAtUtc?->format('Y-m-d H:i:s') === $db['ends_at']
            && $row->status === $db['status']
            && $row->sourceUpdatedAtUtc->format('Y-m-d H:i:s') === $db['source_updated_at'];
    }
}