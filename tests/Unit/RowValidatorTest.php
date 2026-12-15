<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Reason;
use App\Domain\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private RowValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new RowValidator();
    }

    public function testNormalizesFieldsAndConvertsNzstToUtc(): void
    {
        // July in Auckland is NZST (UTC+12)
        $result = $this->validator->validateAndNormalize(1, [
            'email' => '  Alice.Smith@Example.COM ',
            'first_name' => '  Alice   Marie ',
            'last_name' => "  O'Connor  ",
            'course_code' => ' cs101 ',
            'role' => ' Student ',
            'starts_at' => '2026-07-15 10:00:00',
            'ends_at' => '2026-07-20 17:30:00',
            'status' => ' ACTIVE ',
            'source_updated_at' => '2026-07-15 09:00:00',
        ]);

        self::assertTrue($result->valid);
        self::assertNotNull($result->row);
        self::assertSame('alice.smith@example.com', $result->row->email);
        self::assertSame('Alice Marie', $result->row->firstName);
        self::assertSame("O'Connor", $result->row->lastName);
        self::assertSame('CS101', $result->row->courseCode);
        self::assertSame('student', $result->row->role);
        self::assertSame('active', $result->row->status);
        self::assertSame('2026-07-14 22:00:00', $result->row->startsAtUtc?->format('Y-m-d H:i:s'));
        self::assertSame('2026-07-20 05:30:00', $result->row->endsAtUtc?->format('Y-m-d H:i:s'));
        self::assertSame('2026-07-14 21:00:00', $result->row->sourceUpdatedAtUtc->format('Y-m-d H:i:s'));
    }

    public function testConvertsNzdtSummerTimeToUtc(): void
    {
        // December in Auckland is NZDT (UTC+13)
        $result = $this->validator->validateAndNormalize(2, [
            'email' => 'bob@example.com',
            'first_name' => 'Bob',
            'last_name' => 'Jones',
            'course_code' => 'MATH201',
            'role' => 'teacher',
            'starts_at' => '',
            'ends_at' => '',
            'status' => 'active',
            'source_updated_at' => '2026-12-15 10:00:00',
        ]);

        self::assertTrue($result->valid);
        self::assertNull($result->row?->startsAtUtc);
        self::assertNull($result->row?->endsAtUtc);
        self::assertSame('2026-12-14 21:00:00', $result->row?->sourceUpdatedAtUtc->format('Y-m-d H:i:s'));
    }

    public function testRejectsMissingRequiredField(): void
    {
        $result = $this->validator->validateAndNormalize(3, [
            'email' => 'bob@example.com',
            'first_name' => 'Bob',
            'last_name' => 'Jones',
            'course_code' => '   ',
            'role' => 'student',
            'starts_at' => '',
            'ends_at' => '',
            'status' => 'active',
            'source_updated_at' => '2026-07-15 09:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(Reason::MissingField, $result->reason);
    }

    public function testRejectsInvalidEmail(): void
    {
        $result = $this->validator->validateAndNormalize(4, [
            'email' => 'not-an-email',
            'course_code' => 'CS101',
            'role' => 'student',
            'status' => 'active',
            'source_updated_at' => '2026-07-15 09:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(Reason::InvalidEmail, $result->reason);
    }

    public function testRejectsTimestampWithOffsetOrDstGap(): void
    {
        // Explicit offset should be rejected
        $withOffset = $this->validator->validateAndNormalize(5, [
            'email' => 'a@example.com',
            'course_code' => 'CS101',
            'role' => 'student',
            'status' => 'active',
            'source_updated_at' => '2026-07-15T09:00:00Z',
        ]);
        self::assertSame(Reason::BadDate, $withOffset->reason);

        // 2026-09-27 02:30:00 does not exist in Pacific/Auckland (clocks jump 02:00 -> 03:00)
        $dstGap = $this->validator->validateAndNormalize(6, [
            'email' => 'a@example.com',
            'course_code' => 'CS101',
            'role' => 'student',
            'status' => 'active',
            'source_updated_at' => '2026-09-27 02:30:00',
        ]);
        self::assertSame(Reason::BadDate, $dstGap->reason);
    }

    public function testRejectsEndsBeforeStart(): void
    {
        $result = $this->validator->validateAndNormalize(7, [
            'email' => 'a@example.com',
            'course_code' => 'CS101',
            'role' => 'student',
            'status' => 'active',
            'starts_at' => '2026-07-20 10:00:00',
            'ends_at' => '2026-07-19 10:00:00',
            'source_updated_at' => '2026-07-15 09:00:00',
        ]);

        self::assertFalse($result->valid);
        self::assertSame(Reason::EndsBeforeStart, $result->reason);
    }
}