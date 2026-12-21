<?php

declare(strict_types=1);

namespace App\Scheduling;

use PhpFsrs\Card;
use PhpFsrs\Parameters;
use PhpFsrs\Rating as Grade;
use PhpFsrs\Scheduler;
use PhpFsrs\State;

final class FsrsScheduler implements SchedulerInterface
{
    public const VERSION = 'fsrs-6/hoenes-0.1.0/preset-1';

    public function configuration(): array
    {
        $parameters = Parameters::default();

        return [
            'id' => self::VERSION,
            'weights' => array_map($parameters->get(...), range(0, 20)),
            'retention' => 0.9,
            'learning_seconds' => [60, 600],
            'relearning_seconds' => [600],
            'maximum_days' => 36500,
            'fuzz' => false,
        ];
    }

    public function review(array $memory, Rating $rating, \DateTimeImmutable $now): array
    {
        $now = $now->setTimezone(new \DateTimeZone('UTC'));
        $card = !$memory ? Card::new($now) : new Card(
            State::from($memory['state']),
            $memory['step'],
            $memory['stability'],
            $memory['difficulty'],
            new \DateTimeImmutable($memory['due']),
            new \DateTimeImmutable($memory['last']),
        );
        $engine = new Scheduler(enableFuzzing: false);
        $next = $engine->review($card, Grade::from($rating->value), $now)->card;

        return [
            'algorithm' => self::VERSION,
            'state' => $next->state->value,
            'step' => $next->step,
            'difficulty' => $next->difficulty,
            'stability' => $next->stability,
            'last' => $now->format(DATE_ATOM),
            'due' => $next->due->format(DATE_ATOM),
        ];
    }
}
