<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database;
use App\Domain\Action;
use App\Domain\Reason;
use App\Domain\RowValidator;
use App\Import\CsvReader;
use App\Import\ImportService;
use App\Persistence\EnrolmentRepository;
use App\Persistence\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportServiceIntegrationTest extends TestCase
{
    private PDO $pdo;
    private ImportService $service;
    private string $tempFile;

    protected function setUp(): void
    {
        $this->pdo = Database::connect();
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments RESTART IDENTITY');

        $this->service = new ImportService(
            new CsvReader(),
            new RowValidator(),
            new EnrolmentRepository($this->pdo),
        );

        $this->tempFile = tempnam(sys_get_temp_dir(), 'enrol_test_') . '.csv';
    }

    protected function tearDown(): void
    {
        if (is_file($this->tempFile)) {
            unlink($this->tempFile);
        }
    }

    public function testDryRunDoesNotMutateDatabase(): void
    {
        $this->writeCsv([
            ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'],
            ['alice@example.com', 'Alice', 'Smith', 'CS101', 'student', '', '', 'active', '2026-07-15 09:00:00'],
        ]);

        $outcomes = iterator_to_array($this->service->process($this->tempFile, true));

        self::assertCount(1, $outcomes);
        self::assertSame(Action::Create, $outcomes[0]->action);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    public function testImportIsIdempotentAndProtectsAgainstStaleUpdates(): void
    {
        // 1. Initial import -> create
        $this->writeCsv([
            ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'],
            ['alice@example.com', 'Alice', 'Smith', 'CS101', 'student', '', '', 'active', '2026-07-15 10:00:00'],
        ]);

        $firstRun = iterator_to_array($this->service->process($this->tempFile, false));
        self::assertSame(Action::Create, $firstRun[0]->action);

        // 2. Re-importing exact same file -> unchanged
        $secondRun = iterator_to_array($this->service->process($this->tempFile, false));
        self::assertSame(Action::Unchanged, $secondRun[0]->action);

        // 3. Older source_updated_at -> skip (stale_source), DB status stays 'active'
        $this->writeCsv([
            ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'],
            ['alice@example.com', 'Alice', 'Smith', 'CS101', 'student', '', '', 'suspended', '2026-07-15 08:00:00'],
        ]);

        $staleRun = iterator_to_array($this->service->process($this->tempFile, false));
        self::assertSame(Action::Skip, $staleRun[0]->action);
        self::assertSame(Reason::StaleSource, $staleRun[0]->reason);
        self::assertSame('active', $this->pdo->query("SELECT status FROM enrolments WHERE email = 'alice@example.com'")->fetchColumn());

        // 4. Newer source_updated_at -> update
        $this->writeCsv([
            ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'],
            ['alice@example.com', 'Alice', 'Smith', 'CS101', 'student', '', '', 'suspended', '2026-07-15 12:00:00'],
        ]);

        $updateRun = iterator_to_array($this->service->process($this->tempFile, false));
        self::assertSame(Action::Update, $updateRun[0]->action);
        self::assertSame('suspended', $this->pdo->query("SELECT status FROM enrolments WHERE email = 'alice@example.com'")->fetchColumn());
    }

    public function testQuarantinesAllRowsOnRoleConflictInFile(): void
    {
        $this->writeCsv([
            ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'],
            ['bob@example.com', 'Bob', 'Lee', 'MATH101', 'student', '', '', 'active', '2026-07-15 09:00:00'],
            ['bob@example.com', 'Bob', 'Lee', 'MATH101', 'teacher', '', '', 'active', '2026-07-15 10:00:00'],
        ]);

        $outcomes = iterator_to_array($this->service->process($this->tempFile, false));

        self::assertCount(2, $outcomes);
        self::assertSame(Action::Conflict, $outcomes[0]->action);
        self::assertSame(Reason::RoleConflictInFile, $outcomes[0]->reason);
        self::assertSame(Action::Conflict, $outcomes[1]->action);
        self::assertSame(Reason::RoleConflictInFile, $outcomes[1]->reason);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    public function testProcesses200kRowsWithin128MbMemoryLimit(): void
    {
        $fp = fopen($this->tempFile, 'wb');
        self::assertNotFalse($fp);
        fputcsv($fp, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'], ',', '"', '\\');
        for ($i = 1; $i <= 200_000; $i++) {
            fputcsv($fp, ["user{$i}@example.com", 'First', 'Last', 'CS101', 'student', '', '', 'active', '2026-07-15 09:00:00'], ',', '"', '\\');
        }
        fclose($fp);

        $beforeBytes = memory_get_usage(true);
        $count = 0;
        foreach ($this->service->process($this->tempFile, true) as $outcome) {
            $count++;
        }
        $afterBytes = memory_get_usage(true);

        self::assertSame(200_000, $count);
        // Previously exceeded 128 MB (~134 MB); bit-packed index keeps overhead under 50 MB
        self::assertLessThan(50 * 1024 * 1024, $afterBytes - $beforeBytes);
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function writeCsv(array $rows): void
    {
        $fp = fopen($this->tempFile, 'wb');
        self::assertNotFalse($fp);
        foreach ($rows as $row) {
            fputcsv($fp, $row, ',', '"', '\\');
        }
        fclose($fp);
    }
}