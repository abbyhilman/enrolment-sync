<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Csv;

final readonly class CsvRow
{
    /**
     * @param array<string, string> $fields
     * @param list<string> $raw
     * @param list<string> $headers
     */
    public function __construct(
        public int $line,
        public array $fields,
        public array $raw,
        public array $headers,
        public ?string $structuralError = null,
    ) {
    }
}
