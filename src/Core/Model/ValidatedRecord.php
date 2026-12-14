<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

use EnrolmentSync\Core\Csv\CsvRow;

final readonly class ValidatedRecord
{
    /**
     * @param array<string, string> $values Normalised fields; UTC dates use fixed microsecond precision.
     * @param list<string> $details
     */
    public function __construct(
        public CsvRow $source,
        public array $values,
        public ReasonCode $reason,
        public array $details,
    ) {
    }

    public function isValid(): bool
    {
        return $this->reason === ReasonCode::Ok;
    }
}
