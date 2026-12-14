<?php

namespace App\Enums;

enum EmailKind: string
{
    case ResultFailed = 'result_failed';
    case ResultPassed = 'result_passed';
    case FirstNotice = 'first_notice';
    case SecondNotice = 'second_notice';

    /** message_templates.data_id */
    public function templateDataId(): int
    {
        return match ($this) {
            self::ResultFailed => 3,
            self::ResultPassed => 6,
            self::FirstNotice => 4,
            self::SecondNotice => 5,
        };
    }

    public function isNotice(): bool
    {
        return $this === self::FirstNotice || $this === self::SecondNotice;
    }
}
