<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Validation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class AucklandDateParser
{
    private DateTimeZone $utc;
    private DateTimeZone $auckland;

    public function __construct()
    {
        $this->utc = new DateTimeZone('UTC');
        $this->auckland = new DateTimeZone('Pacific/Auckland');
    }

    public function parse(string $value): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.(\d{1,6}))?$/D', $value, $matches) !== 1) {
            throw new InvalidArgumentException('Expected a local ISO-8601 timestamp without an offset.');
        }
        if (substr($value, 0, 4) === '0000') {
            throw new InvalidArgumentException('Year zero is not supported.');
        }
        $wall = substr($value, 0, 19) . '.' . str_pad($matches[1] ?? '', 6, '0');
        $naive = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u', $wall, $this->utc);
        $errors = DateTimeImmutable::getLastErrors();
        if ($naive === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('Invalid calendar date or time.');
        }

        // Enumerate real offsets rather than relying on PHP's implicit DST overlap choice.
        $transitions = $this->auckland->getTransitions(
            $naive->getTimestamp() - 172800,
            $naive->getTimestamp() + 172800,
        );
        $offsets = [];
        foreach ($transitions as $transition) {
            $offsets[$transition['offset']] = true;
        }
        $result = null;
        foreach (array_keys($offsets) as $offset) {
            $candidate = $naive->modify(sprintf('%+d seconds', -$offset));
            if ($candidate->setTimezone($this->auckland)->format('Y-m-d\TH:i:s.u') === $wall) {
                if ($result === null || $candidate < $result) {
                    $result = $candidate;
                }
            }
        }
        if ($result === null) {
            throw new InvalidArgumentException('Local timestamp does not exist during a daylight-saving transition.');
        }
        return $result;
    }
}
