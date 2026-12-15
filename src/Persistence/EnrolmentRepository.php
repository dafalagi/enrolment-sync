<?php

declare(strict_types=1);

namespace App\Persistence;

use App\Domain\NormalizedRow;
use PDO;

final readonly class EnrolmentRepository
{
    public function __construct(private PDO $pdo) {}

    public function beginTransactionWithLock(): void
    {
        $this->pdo->beginTransaction();
        // Serialize concurrent imports safely until transaction commits/rolls back
        $this->pdo->exec("SELECT pg_advisory_xact_lock(hashtext('enrolment_sync_import'))");
    }

    public function commit(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * Fetch existing records matching any (email, course_code) pair in the batch.
     *
     * @param array<int, NormalizedRow> $rows
     * @return array<string, array{
     *     first_name: string,
     *     last_name: string,
     *     role: string,
     *     starts_at: ?string,
     *     ends_at: ?string,
     *     status: string,
     *     source_updated_at: string
     * }> Keyed by "email|course_code"
     */
    public function findExistingByKeys(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($rows as $row) {
            $placeholders[] = '(?, ?)';
            $params[] = $row->email;
            $params[] = $row->courseCode;
        }

        $sql = sprintf(
            'SELECT email, course_code, first_name, last_name, role,
                    starts_at AT TIME ZONE \'UTC\' AS starts_at,
                    ends_at AT TIME ZONE \'UTC\' AS ends_at,
                    status,
                    source_updated_at AT TIME ZONE \'UTC\' AS source_updated_at
             FROM enrolments
             WHERE (email, course_code) IN (%s)',
            implode(', ', $placeholders)
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $existing = [];
        while ($record = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $key = $record['email'] . '|' . $record['course_code'];
            $existing[$key] = [
                'first_name' => (string) $record['first_name'],
                'last_name' => (string) $record['last_name'],
                'role' => (string) $record['role'],
                'starts_at' => $record['starts_at'] !== null ? substr((string) $record['starts_at'], 0, 19) : null,
                'ends_at' => $record['ends_at'] !== null ? substr((string) $record['ends_at'], 0, 19) : null,
                'status' => (string) $record['status'],
                'source_updated_at' => substr((string) $record['source_updated_at'], 0, 19),
            ];
        }

        return $existing;
    }

    /**
     * @param array<int, NormalizedRow> $rows
     */
    public function upsertBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $valuesSql = [];
        $params = [];

        foreach ($rows as $row) {
            $valuesSql[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())';
            $params[] = $row->email;
            $params[] = $row->firstName;
            $params[] = $row->lastName;
            $params[] = $row->courseCode;
            $params[] = $row->role;
            $params[] = $row->startsAtUtc?->format('Y-m-d H:i:sP');
            $params[] = $row->endsAtUtc?->format('Y-m-d H:i:sP');
            $params[] = $row->status;
            $params[] = $row->sourceUpdatedAtUtc->format('Y-m-d H:i:sP');
        }

        $sql = sprintf(
            <<<'SQL'
            INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, created_at, updated_at
            )
            VALUES %s
            ON CONFLICT (email, course_code) DO UPDATE SET
                first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                role = EXCLUDED.role,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = NOW()
            WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
            SQL,
            implode(', ', $valuesSql)
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }
}