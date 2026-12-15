<?php

declare(strict_types=1);

namespace App\Persistence;

use PDO;

final readonly class SchemaManager
{
    public function __construct(private PDO $pdo) {}

    public function createSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                id BIGSERIAL PRIMARY KEY,
                email VARCHAR(320) NOT NULL,
                first_name VARCHAR(255) NOT NULL DEFAULT '',
                last_name VARCHAR(255) NOT NULL DEFAULT '',
                course_code VARCHAR(100) NOT NULL,
                role VARCHAR(32) NOT NULL,
                starts_at TIMESTAMPTZ NULL,
                ends_at TIMESTAMPTZ NULL,
                status VARCHAR(32) NOT NULL,
                source_updated_at TIMESTAMPTZ NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                CONSTRAINT uq_enrolments_email_course UNIQUE (email, course_code)
            );
        SQL);
    }
}