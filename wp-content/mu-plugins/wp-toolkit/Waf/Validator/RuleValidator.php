<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Waf\Validator;

final class RuleValidator
{
    const STRING_FIELDS = [
        'vulnerabilityId',
        'engine',
        'provider',
    ];

    /**
     * @param mixed $rule
     *
     * @return void
     * @throws ValidationException
     */
    public static function validate($rule)
    {
        if (\is_array($rule) === false) {
            throw new ValidationException('Rule is not an array');
        }

        foreach (self::STRING_FIELDS as $field) {
            self::validateStringField($field, $rule);
        }

        self::validateArrayField('rules', $rule);
    }

    /**
     * @param string $field
     * @param array  $rule
     *
     * @return void
     * @throws ValidationException
     */
    private static function validateArrayField($field, $rule)
    {
        $value = isset($rule[$field]) ? $rule[$field] : null;

        if ($value === null) {
            throw new ValidationException($field . ' is not set');
        }

        if (\is_array($value) === false) {
            throw new ValidationException($field . ' is not an array');
        }

        if (empty($value)) {
            throw new ValidationException($field . ' is empty');
        }
    }

    /**
     * @param string $field
     * @param array  $rule
     *
     * @return void
     * @throws ValidationException
     */
    private static function validateStringField($field, $rule)
    {
        $value = isset($rule[$field]) ? $rule[$field] : null;

        if ($value === null) {
            throw new ValidationException($field . ' is not set');
        }

        if (\is_string($value) === false) {
            throw new ValidationException($field . ' is not a string');
        }

        if (empty($value)) {
            throw new ValidationException($field . ' is empty');
        }
    }
}
