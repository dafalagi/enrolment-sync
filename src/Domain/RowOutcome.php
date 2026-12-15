<?php

declare(strict_types=1);

namespace App\Domain;

final readonly class RowOutcome
{
    /**
     * @param array<string, string> $rawRow
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public array $rawRow = [],
        public ?NormalizedRow $normalizedRow = null,
    ) {}

    /**
     * @return array{line: int, action: string, reason: string}
     */
    public function toCliArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }
}