<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class ValidationResult
{
    private function __construct(
        public bool $valid,
        public ?NormalizedRow $row,
        public ?Reason $reason,
    ) {}

    public static function ok(NormalizedRow $row): self
    {
        return new self(true, $row, null);
    }

    public static function invalid(Reason $reason): self
    {
        return new self(false, null, $reason);
    }
}