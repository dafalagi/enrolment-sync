<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final readonly class RowValidator
{
    private const ALLOWED_ROLES = ['student', 'teacher', 'assistant'];
    private const ALLOWED_STATUSES = ['active', 'suspended'];

    private DateTimeZone $sourceTz;
    private DateTimeZone $utcTz;

    public function __construct()
    {
        $this->sourceTz = new DateTimeZone('Pacific/Auckland');
        $this->utcTz = new DateTimeZone('UTC');
    }

    /**
     * @param array<string, string|null> $raw
     */
    public function validateAndNormalize(int $line, array $raw): ValidationResult
    {
        $email = $this->normalizeEmail($raw['email'] ?? null);
        $courseCode = $this->normalizeCourseCode($raw['course_code'] ?? null);
        $role = $this->normalizeToken($raw['role'] ?? null);
        $status = $this->normalizeToken($raw['status'] ?? null);
        $sourceUpdatedRaw = trim((string) ($raw['source_updated_at'] ?? ''));

        // 1. Required fields check
        if ($email === '' || $courseCode === '' || $role === '' || $status === '' || $sourceUpdatedRaw === '') {
            return ValidationResult::invalid(Reason::MissingField);
        }

        // 2. Email format
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ValidationResult::invalid(Reason::InvalidEmail);
        }

        // 3. Enum checks
        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            return ValidationResult::invalid(Reason::InvalidRole);
        }

        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            return ValidationResult::invalid(Reason::InvalidStatus);
        }

        // 4. Timestamp parsing (Pacific/Auckland local without offset -> UTC)
        $sourceUpdatedAtUtc = $this->parseAucklandToUtc($sourceUpdatedRaw);
        if ($sourceUpdatedAtUtc === null) {
            return ValidationResult::invalid(Reason::BadDate);
        }

        $startsRaw = trim((string) ($raw['starts_at'] ?? ''));
        $startsAtUtc = null;
        if ($startsRaw !== '') {
            $startsAtUtc = $this->parseAucklandToUtc($startsRaw);
            if ($startsAtUtc === null) {
                return ValidationResult::invalid(Reason::BadDate);
            }
        }

        $endsRaw = trim((string) ($raw['ends_at'] ?? ''));
        $endsAtUtc = null;
        if ($endsRaw !== '') {
            $endsAtUtc = $this->parseAucklandToUtc($endsRaw);
            if ($endsAtUtc === null) {
                return ValidationResult::invalid(Reason::BadDate);
            }
        }

        // 5. Date range consistency
        if ($startsAtUtc !== null && $endsAtUtc !== null && $endsAtUtc < $startsAtUtc) {
            return ValidationResult::invalid(Reason::EndsBeforeStart);
        }

        return ValidationResult::ok(new NormalizedRow(
            line: $line,
            email: $email,
            firstName: $this->normalizeName($raw['first_name'] ?? null),
            lastName: $this->normalizeName($raw['last_name'] ?? null),
            courseCode: $courseCode,
            role: $role,
            startsAtUtc: $startsAtUtc,
            endsAtUtc: $endsAtUtc,
            status: $status,
            sourceUpdatedAtUtc: $sourceUpdatedAtUtc,
        ));
    }

    private function normalizeEmail(?string $value): string
    {
        return mb_strtolower(trim((string) $value), 'UTF-8');
    }

    private function normalizeCourseCode(?string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
        return mb_strtoupper($collapsed, 'UTF-8');
    }

    private function normalizeToken(?string $value): string
    {
        return mb_strtolower(trim((string) $value), 'UTF-8');
    }

    private function normalizeName(?string $value): string
    {
        return preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
    }

    private function parseAucklandToUtc(string $input): ?DateTimeImmutable
    {
        // Reject inputs that already carry a timezone suffix (e.g., Z or +13:00)
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $input) === 1) {
            return null;
        }

        $formats = [
            'Y-m-d H:i:s',
            'Y-m-d\TH:i:s',
            'Y-m-d H:i',
            'Y-m-d\TH:i',
        ];

        foreach ($formats as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $input, $this->sourceTz);
            $errors = DateTimeImmutable::getLastErrors();

            if ($dt === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                continue;
            }

            // Catch DST spring-forward non-existent times (e.g. 02:30 when clocks jump 02:00 -> 03:00),
            // which PHP silently rolls forward instead of failing.
            if ($dt->format($format) !== $input) {
                return null;
            }

            try {
                return $dt->setTimezone($this->utcTz);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }
}