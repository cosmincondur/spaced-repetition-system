<?php

declare(strict_types=1);

namespace App\Review;

use App\Library\Cards;
use App\Library\Decks;
use App\Scheduling\Rating;
use App\Scheduling\SchedulerInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class ReviewQueue
{
    public function __construct(
        private Connection $db,
        private SchedulerInterface $scheduler,
        private StudySettings $settings,
        private ClockInterface $clock,
    ) {
    }

    private function canIntroduce(\DateTimeImmutable $now): bool
    {
        $day = $this->settings->day();
        $introduced = (int) $this->db->fetchOne(
            "SELECT count(*) FROM review WHERE account_id=recall_collection_account() AND previous_state='{}' AND reviewed_at>=?",
            [$day->start($now)->format(DATE_ATOM)],
        );

        return $introduced < $day->limit;
    }

    public function next(?string $deck): ?array
    {
        $now = $this->clock->now();
        $row = $this->db->fetchAssociative(Decks::TREE.' SELECT '.Cards::CONTENT.<<<'SQL'
            , t.path, s.memory, s.revision, s.due_at
            FROM card c JOIN tree t ON t.account_id=c.account_id AND t.id=c.deck_id
            JOIN card_scheduling s ON s.account_id=c.account_id AND s.card_id=c.id
            WHERE c.suspended_at IS NULL AND c.archived_at IS NULL
              AND (:deck::uuid IS NULL OR :deck::uuid = ANY(t.ancestors))
              AND (s.due_at <= :now OR (s.due_at IS NULL AND :allowNew = 1))
            ORDER BY CASE WHEN s.memory->>'state' IN ('1','3') THEN 0 ELSE 1 END,
                s.due_at ASC NULLS LAST, c.created_at, c.id LIMIT 1
            SQL, ['deck' => $deck, 'now' => $now->format(DATE_ATOM), 'allowNew' => (int) $this->canIntroduce($now)]);
        if (!$row) {
            return null;
        }
        $memory = json_decode($row['memory'], true, flags: JSON_THROW_ON_ERROR);
        foreach (Rating::cases() as $grade) {
            $state = $this->scheduler->review($memory, $grade, $now);
            $seconds = strtotime($state['due']) - $now->getTimestamp();
            $row['choices'][] = [
                'name' => $grade->name,
                'value' => $grade->value,
                'interval' => $seconds < 86400 ? round($seconds / 60).'m' : round($seconds / 86400).'d',
            ];
        }
        $row['submission'] = Uuid::v7()->toRfc4122();

        return $row;
    }

    public function submit(string $card, int $revision, string $submission, Rating $rating): bool
    {
        return $this->db->transactional(function () use ($card, $revision, $submission, $rating): bool {
            $this->db->fetchOne('SELECT recall_lock_collection()');
            $row = $this->db->fetchAssociative(<<<'SQL'
                SELECT s.*, c.deck_id FROM card c JOIN card_scheduling s ON c.account_id=s.account_id AND c.id=s.card_id
                WHERE c.account_id=recall_collection_account() AND c.id=? AND c.suspended_at IS NULL AND c.archived_at IS NULL
                FOR UPDATE OF c,s
                SQL, [$card]);
            if (!$row || $revision !== $row['revision']
                || $this->db->fetchOne('SELECT 1 FROM review WHERE account_id=recall_collection_account() AND submission_id=?', [$submission])) {
                return false;
            }
            $now = $this->clock->now();
            if ($row['due_at'] ? new \DateTimeImmutable($row['due_at']) > $now : !$this->canIntroduce($now)) {
                return false;
            }
            $before = json_decode($row['memory'], true, flags: JSON_THROW_ON_ERROR);
            $state = $this->scheduler->review($before, $rating, $now);
            $json = json_encode($state, JSON_THROW_ON_ERROR);
            $this->db->insert('review', [
                'id' => Uuid::v7()->toRfc4122(),
                'submission_id' => $submission,
                'card_id' => $card,
                'deck_id_at_review' => $row['deck_id'],
                'reviewed_at' => $state['last'],
                'rating' => $rating->value,
                'previous_state' => $row['memory'],
                'new_state' => $json,
                'algorithm' => $state['algorithm'],
                'revision' => $revision + 1,
            ]);
            $this->db->update('card_scheduling', [
                'memory' => $json, 'revision' => $revision + 1, 'due_at' => $state['due'],
            ], ['account_id' => $row['account_id'], 'card_id' => $card]);

            return true;
        });
    }
}
