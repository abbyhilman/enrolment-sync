<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Normalisation;

use EnrolmentSync\Core\Csv\CsvStreamReader;
use Normalizer;

final class RecordNormaliser
{
    /** @param array<string, string> $fields
     * @return array<string, string>
     */
    public function normalise(array $fields): array
    {
        $values = [];
        foreach (CsvStreamReader::REQUIRED_COLUMNS as $name) {
            $values[$name] = trim($fields[$name] ?? '');
        }
        $values['email'] = mb_strtolower($values['email'], 'UTF-8');
        $values['course_code'] = strtoupper($values['course_code']);
        $values['role'] = strtolower($values['role']);
        $values['status'] = strtolower($values['status']);
        foreach (['first_name', 'last_name'] as $name) {
            $normal = Normalizer::normalize($values[$name], Normalizer::FORM_C);
            $values[$name] = trim(preg_replace('/[\s\p{Z}]+/u', ' ', $normal === false ? '' : $normal) ?? '');
        }
        return $values;
    }
}
