<?php

declare(strict_types=1);

namespace App\Scheduling;

interface SchedulerInterface
{
    public function review(array $memory, Rating $rating, \DateTimeImmutable $now): array;

    public function configuration(): array;
}
