<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

enum Plan: string
{
    case Free = 'free';
    case Plus = 'plus';
    case Pro = 'pro';

    public function limit(): int
    {
        return match ($this) {
            self::Free => 100,
            self::Plus => 1000,
            self::Pro => 10000,
        };
    }
}
