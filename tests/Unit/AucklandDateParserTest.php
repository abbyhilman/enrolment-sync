<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\Validation\AucklandDateParser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AucklandDateParserTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function validDates(): array
    {
        return [
            'summer' => ['2026-03-11T09:00:00', '2026-03-10T20:00:00.000000Z'],
            'winter' => ['2026-07-11T09:00:00', '2026-07-10T21:00:00.000000Z'],
            'fall overlap first occurrence' => ['2026-04-05T02:30:00', '2026-04-04T13:30:00.000000Z'],
            'leap day' => ['2024-02-29T00:00:00', '2024-02-28T11:00:00.000000Z'],
            'fraction' => ['2026-03-11T09:00:00.1', '2026-03-10T20:00:00.100000Z'],
            'microseconds' => ['2026-03-11T09:00:00.123456', '2026-03-10T20:00:00.123456Z'],
        ];
    }

    #[DataProvider('validDates')]
    public function testConvertsLocalTimeToUtc(string $input, string $expected): void
    {
        self::assertSame($expected, (new AucklandDateParser())->parse($input)->format('Y-m-d\TH:i:s.u\Z'));
    }

    /** @return array<string, array{string}> */
    public static function invalidDates(): array
    {
        return [
            'spring gap' => ['2026-09-27T02:30:00'],
            'invalid day' => ['2026-02-30T00:00:00'],
            'not leap year' => ['2026-02-29T00:00:00'],
            'offset' => ['2026-03-11T09:00:00+13:00'],
            'zulu' => ['2026-03-11T09:00:00Z'],
            'leap second' => ['2026-03-11T09:00:60'],
            'year zero' => ['0000-03-11T09:00:00'],
            'date only' => ['2026-03-11'],
            'too precise' => ['2026-03-11T09:00:00.1234567'],
        ];
    }

    #[DataProvider('invalidDates')]
    public function testRejectsInvalidLocalTimes(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AucklandDateParser())->parse($input);
    }
}
