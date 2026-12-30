<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

enum Plan: string
{
    case Free = 'free';
    case Plus = 'plus';
    case Pro = 'pro';

    public function monthlyUsd(): int
    {
        return match ($this) {
            self::Free => 0,
            self::Plus => 2,
            self::Pro => 5,
        };
    }

    public function limit(): int
    {
        return match ($this) {
            self::Free => 100,
            self::Plus => 1000,
            self::Pro => 10000,
        };
    }
}
