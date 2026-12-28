<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Waf\Validator;

final class RuleCollectionValidator
{
    /**
     * @param mixed $rules
     *
     * @return void
     * @throws ValidationException
     */
    public static function validate($rules)
    {
        if (\is_array($rules) === false) {
            throw new ValidationException('Rules is not an array');
        }

        foreach ($rules as $rule) {
            RuleValidator::validate($rule);
        }
    }
}
