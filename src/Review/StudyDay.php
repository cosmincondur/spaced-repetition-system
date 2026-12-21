<?php

declare(strict_types=1);

namespace App\Review;

final readonly class StudyDay
{
    public \DateTimeZone $zone;

    public function __construct(public string $timezone, public int $limit)
    {
        $this->zone = new \DateTimeZone($timezone);
        if ($limit < 0) {
            throw new \InvalidArgumentException('NEW_CARD_LIMIT must be non-negative.');
        }
    }

    public function start(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $boundary = $now->setTimezone($this->zone)->setTime(4, 0);

        return $boundary > $now ? $boundary->modify('-1 day') : $boundary;
    }
}
