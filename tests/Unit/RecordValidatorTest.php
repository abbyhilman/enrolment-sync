<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\Csv\CsvRow;
use EnrolmentSync\Core\Csv\CsvStreamReader;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Validation\RecordValidator;
use EnrolmentSync\Tests\Support\CsvFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecordValidatorTest extends TestCase
{
    public function testNormalisesIdentityNamesAndDatesWithoutDamagingUnicode(): void
    {
        $values = CsvFixture::valid([
            'email' => '  PERSON+tag@EXAMPLE.COM  ', 'course_code' => ' cs101 ',
            'first_name' => "  Ta\u{0304}ne\t Jean-Luc  ", 'last_name' => " O'Brien ", 'role' => ' STUDENT ',
        ]);
        $row = new CsvRow(1, $values, array_values($values), CsvStreamReader::REQUIRED_COLUMNS);
        $result = (new RecordValidator())->validate($row);
        self::assertTrue($result->isValid());
        self::assertSame('person+tag@example.com', $result->values['email']);
        self::assertSame('CS101', $result->values['course_code']);
        self::assertSame('Tāne Jean-Luc', $result->values['first_name']);
        self::assertSame("O'Brien", $result->values['last_name']);
        self::assertSame('2026-03-10T20:00:00.000000Z', $result->values['starts_at']);
    }

    /** @return array<string, array{array<string, string>, ReasonCode}> */
    public static function invalidRows(): array
    {
        return [
            'missing takes priority' => [
                ['last_name' => ' ', 'email' => 'invalid', 'starts_at' => 'invalid'], ReasonCode::MissingField,
            ],
            'invalid email' => [['email' => 'john@example.com@example.com'], ReasonCode::InvalidEmail],
            'invalid email before bad date' => [
                ['email' => 'invalid', 'starts_at' => 'invalid'], ReasonCode::InvalidEmail,
            ],
            'invalid dotted domain' => [['email' => 'a@localhost'], ReasonCode::InvalidEmail],
            'invalid date' => [['starts_at' => '2026-02-30T00:00:00'], ReasonCode::BadDate],
            'ends before start' => [['ends_at' => '2026-01-01T09:00:00'], ReasonCode::EndsBeforeStart],
            'invalid role' => [['role' => 'admin'], ReasonCode::MissingField],
            'invalid status' => [['status' => 'archived'], ReasonCode::MissingField],
            'control in name' => [['last_name' => "A\x01B"], ReasonCode::MissingField],
            'long course' => [['course_code' => str_repeat('x', 129)], ReasonCode::MissingField],
            'gap' => [['starts_at' => '2026-09-27T02:30:00'], ReasonCode::BadDate],
        ];
    }

    /** @param array<string, string> $overrides */
    #[DataProvider('invalidRows')]
    public function testValidationReasonPrecedence(array $overrides, ReasonCode $reason): void
    {
        $values = CsvFixture::valid($overrides);
        $row = new CsvRow(1, $values, array_values($values), CsvStreamReader::REQUIRED_COLUMNS);
        $result = (new RecordValidator())->validate($row);
        self::assertSame($reason, $result->reason);
        self::assertNotEmpty($result->details);
    }

    public function testEqualStartAndEndIsValid(): void
    {
        $values = CsvFixture::valid(['ends_at' => '2026-03-11T09:00:00']);
        $row = new CsvRow(1, $values, array_values($values), CsvStreamReader::REQUIRED_COLUMNS);
        self::assertTrue((new RecordValidator())->validate($row)->isValid());
    }

    public function testRaggedRowIsInvalidEvenWhenRequiredFieldsArePresent(): void
    {
        $values = CsvFixture::valid();
        $row = new CsvRow(1, $values, array_values($values), CsvStreamReader::REQUIRED_COLUMNS, 'Extra value.');
        $result = (new RecordValidator())->validate($row);
        self::assertSame(ReasonCode::MissingField, $result->reason);
    }
}
