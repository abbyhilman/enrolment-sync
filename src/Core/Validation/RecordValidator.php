<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Validation;

use EnrolmentSync\Core\Csv\CsvRow;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Model\ValidatedRecord;
use EnrolmentSync\Core\Normalisation\RecordNormaliser;
use InvalidArgumentException;

final readonly class RecordValidator
{
    public function __construct(
        private RecordNormaliser $normaliser = new RecordNormaliser(),
        private AucklandDateParser $dates = new AucklandDateParser(),
    ) {
    }

    public function validate(CsvRow $row): ValidatedRecord
    {
        $values = $this->normaliser->normalise($row->fields);
        /** @var array<string, list<string>> $errors */
        $errors = [];
        if ($row->structuralError !== null) {
            $errors['missing_field'][] = $row->structuralError;
        }
        foreach ($values as $name => $value) {
            if ($value === '') {
                $errors['missing_field'][] = $name . ' is required.';
            }
        }
        $enums = ['role' => ['student', 'teacher', 'assistant'], 'status' => ['active', 'suspended']];
        foreach ($enums as $name => $allowed) {
            if ($values[$name] !== '' && !in_array($values[$name], $allowed, true)) {
                $errors['missing_field'][] = $name . ' must be one of: ' . implode(', ', $allowed) . '.';
            }
        }
        foreach (['first_name', 'last_name', 'course_code'] as $name) {
            if (preg_match('/[\x00-\x1F\x7F]/', $values[$name]) === 1) {
                $errors['missing_field'][] = $name . ' contains control characters.';
            }
        }
        if (mb_strlen($values['course_code'], 'UTF-8') > 128) {
            $errors['missing_field'][] = 'course_code exceeds 128 characters.';
        }
        if (
            $values['email'] !== '' && (
                filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false
                || preg_match('/[\s\x00-\x1F\x7F]/', $values['email']) === 1
                || !str_contains(substr($values['email'], (int) strrpos($values['email'], '@')), '.')
            )
        ) {
            $errors['invalid_email'][] = 'email must be a valid address with a dotted domain.';
        }
        $parsed = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $name) {
            if ($values[$name] === '') {
                continue;
            }
            try {
                $parsed[$name] = $this->dates->parse($values[$name]);
                $values[$name] = $parsed[$name]->format('Y-m-d\TH:i:s.u\Z');
            } catch (InvalidArgumentException $error) {
                $errors['bad_date'][] = $name . ': ' . $error->getMessage();
            }
        }
        if (isset($parsed['starts_at'], $parsed['ends_at']) && $parsed['ends_at'] < $parsed['starts_at']) {
            $errors['ends_before_start'][] = 'ends_at must be on or after starts_at.';
        }
        $reason = ReasonCode::Ok;
        $details = [];
        $precedence = [
            ReasonCode::MissingField, ReasonCode::InvalidEmail, ReasonCode::BadDate, ReasonCode::EndsBeforeStart,
        ];
        foreach ($precedence as $code) {
            if (isset($errors[$code->value])) {
                if ($reason === ReasonCode::Ok) {
                    $reason = $code;
                }
                array_push($details, ...$errors[$code->value]);
            }
        }
        return new ValidatedRecord($row, $values, $reason, $details);
    }
}
