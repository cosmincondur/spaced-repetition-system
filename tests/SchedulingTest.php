<?php

declare(strict_types=1);

namespace App\Tests;

use App\Library\Markdown;
use App\Review\StudyDay;
use App\Scheduling\FsrsScheduler;
use App\Scheduling\Rating;
use PHPUnit\Framework\TestCase;

final class SchedulingTest extends TestCase
{
    public function testReferenceIntervalsAfterLapses(): void
    {
        // py-fsrs TestPyFSRS.test_review_card, with fuzz disabled.
        $engine = new FsrsScheduler();
        $now = new \DateTimeImmutable('2022-11-29T12:30:00Z');
        $memory = $days = [];
        foreach ([3, 3, 3, 3, 3, 3, 1, 1, 3, 3, 3, 3, 3] as $grade) {
            $memory = $engine->review($memory, Rating::from($grade), $now);
            $due = new \DateTimeImmutable($memory['due']);
            $days[] = intdiv($due->getTimestamp() - $now->getTimestamp(), 86400);
            $now = $due;
        }
        self::assertSame([0, 2, 11, 46, 163, 498, 0, 0, 2, 4, 7, 12, 21], $days);
    }

    public function testAllInitialGradesAndMissedReview(): void
    {
        $now = new \DateTimeImmutable('2026-01-02T03:45:00+02:00');
        $engine = new FsrsScheduler();
        foreach (Rating::cases() as $grade) {
            $memory = $engine->review([], $grade, $now);
            self::assertSame([60, 330, 600, 691200][$grade->value - 1], strtotime($memory['due']) - $now->getTimestamp());
        }
        $later = $engine->review($memory, Rating::Good, $now->modify('+40 days'));
        self::assertGreaterThan($memory['stability'], $later['stability']);
        self::assertSame('2026-02-11T01:45:00+00:00', $later['last']);
    }

    public function testLocalBoundaryAcrossDst(): void
    {
        $day = new StudyDay('Europe/Bucharest', 10);
        foreach (['2026-03-29T01:00Z', '2026-10-25T02:00Z'] as $instant) {
            $at = new \DateTimeImmutable($instant);
            self::assertSame($at->getTimestamp(), $day->start($at)->getTimestamp());
            self::assertEquals($day->start($at)->modify('-1 day'), $day->start($at->modify('-1 second')));
        }
    }

    public function testMarkdownAllowsCodeButRejectsScript(): void
    {
        $html = (new Markdown())->render("<script>alert(1)</script>\n\n[x](javascript:alert)\n\n~~~php\n<?php\n~~~");
        self::assertStringContainsString('language-php', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('<script', $html);
    }
}
