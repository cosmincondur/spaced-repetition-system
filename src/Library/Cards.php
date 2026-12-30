<?php

declare(strict_types=1);

namespace App\Library;

use App\DeploymentMode;
use App\Hosted\Billing\CardQuota;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class Cards
{
    public const CONTENT = <<<'SQL'
        c.account_id, c.id, c.deck_id, c.question, c.answer, c.source, c.created_at, c.updated_at, c.suspended_at, c.archived_at,
        c.question_image->>'alt' AS question_image_alt, c.answer_image->>'alt' AS answer_image_alt
        SQL;

    private const DETAILS = <<<'SQL'
        , t.path, s.revision, s.due_at,
            (SELECT string_agg(g.name, ', ' ORDER BY g.name) FROM tag g
             JOIN card_tag ct ON ct.account_id=g.account_id AND ct.tag_id=g.id
             WHERE ct.account_id=c.account_id AND ct.card_id=c.id) AS tags
        FROM card c JOIN tree t ON t.account_id=c.account_id AND t.id=c.deck_id
        JOIN card_scheduling s ON s.account_id=c.account_id AND s.card_id=c.id
        SQL;

    public function __construct(private Connection $db, private Decks $decks, private CardQuota $quota)
    {
    }

    public function find(string $id): array
    {
        $card = $this->db->fetchAssociative(Decks::TREE.' SELECT '.self::CONTENT.self::DETAILS.' WHERE c.id=?', [$id]);

        return $card ?: throw new \DomainException('Card not found.');
    }

    public function search(string $query, string $status, ?string $deck, string $tag, int $page): array
    {
        $statusSql = match ($status) {
            'archived' => 'c.archived_at IS NOT NULL',
            'suspended' => 'c.archived_at IS NULL AND c.suspended_at IS NOT NULL',
            'due' => 'c.archived_at IS NULL AND c.suspended_at IS NULL AND s.due_at <= now()',
            'new' => 'c.archived_at IS NULL AND c.suspended_at IS NULL AND s.due_at IS NULL',
            default => 'c.archived_at IS NULL',
        };

        return $this->db->fetchAllAssociative(Decks::TREE.' SELECT '.self::CONTENT.self::DETAILS." WHERE $statusSql ".<<<'SQL'
            AND (:deck::uuid IS NULL OR :deck::uuid = ANY(t.ancestors))
            AND (:tag = '' OR EXISTS (
                SELECT FROM card_tag l JOIN tag g ON g.account_id=l.account_id AND g.id=l.tag_id
                WHERE l.account_id=c.account_id AND l.card_id=c.id AND g.name=:tag
            ))
            AND concat_ws(' ', c.question, c.answer, c.source) ILIKE :pattern
            ORDER BY c.created_at DESC, c.id DESC LIMIT 31 OFFSET :start
            SQL, ['deck' => $deck, 'tag' => mb_strtolower($tag), 'pattern' => '%'.addcslashes($query, '\\%_').'%', 'start' => ($page - 1) * 30]);
    }

    public function image(string $id, string $side): ?array
    {
        $column = match ($side) {
            'question' => 'question_image',
            'answer' => 'answer_image',
        };
        $row = $this->db->fetchAssociative(
            "SELECT account_id, $column AS image FROM card WHERE account_id=recall_collection_account() AND id=?",
            [$id],
        );

        return $row && $row['image']
            ? ['account_id' => $row['account_id']] + json_decode($row['image'], true, flags: JSON_THROW_ON_ERROR)
            : null;
    }

    public function save(?string $id, array $data, string $tags, int $revision, array $images = []): void
    {
        if (DeploymentMode::Hosted === DeploymentMode::fromEnvironment() && array_filter($images, 'is_array')) {
            throw new \DomainException('New image uploads are disabled on managed Recall.');
        }
        if ('' === $data['question'] || '' === $data['answer'] || mb_strlen($data['source']) > 1024
            || mb_strlen($data['question']) > 65536 || mb_strlen($data['answer']) > 65536) {
            throw new \DomainException('Enter a question and answer of up to 65536 characters each and an optional source up to 1024 characters.');
        }
        $names = array_unique(array_filter(array_map('trim', explode(',', mb_strtolower($tags))), 'strlen'));
        if (count($names) > 30 || array_filter($names, static fn ($name) => mb_strlen($name) > 60)) {
            throw new \DomainException('Use up to 30 tags of 60 characters each.');
        }
        $this->db->transactional(function () use ($id, $data, $names, $revision, $images): void {
            $this->db->fetchOne('SELECT recall_lock_collection()');
            $this->decks->find($data['deck_id']);
            $accountId = $this->db->fetchOne('SELECT recall_collection_account()');
            if (!$id) {
                $this->quota->assertCanAdd(1);
                $id = Uuid::v7()->toRfc4122();
                $this->db->insert('card', ['id' => $id] + $data);
                $this->db->insert('card_scheduling', ['card_id' => $id]);
            } else {
                $this->db->update('card', $data + ['updated_at' => 'now'], ['account_id' => $accountId, 'id' => $id]);
                $this->advanceRevision($accountId, $id, $revision);
                $this->db->delete('card_tag', ['account_id' => $accountId, 'card_id' => $id]);
            }
            foreach (['question_image', 'answer_image'] as $column) {
                if (!array_key_exists($column, $images)) {
                    continue;
                }
                $image = $images[$column];
                if (is_string($image)) {
                    // Edit the description without reading or rewriting the image data in PHP.
                    $this->db->executeStatement(
                        "UPDATE card SET $column = jsonb_set($column, '{alt}', to_jsonb(?::text)) WHERE account_id=? AND id=?",
                        [$image, $accountId, $id],
                    );
                } else {
                    $this->db->update('card', [$column => null === $image ? null : json_encode($image, JSON_THROW_ON_ERROR)], ['account_id' => $accountId, 'id' => $id]);
                }
            }
            sort($names);
            foreach ($names as $name) {
                $tagId = $this->db->fetchOne('INSERT INTO tag(id,name) VALUES (?,?) ON CONFLICT(account_id,name) DO UPDATE SET name=excluded.name RETURNING id', [Uuid::v7()->toRfc4122(), $name]);
                $this->db->insert('card_tag', ['tag_id' => $tagId, 'card_id' => $id]);
            }
            $this->removeUnusedTags();
        });
    }

    private function removeUnusedTags(): void
    {
        $this->db->executeStatement(<<<'SQL'
            DELETE FROM tag WHERE account_id=recall_collection_account()
                AND NOT EXISTS (SELECT FROM card_tag WHERE account_id=tag.account_id AND tag_id=tag.id)
            SQL);
    }

    private function advanceRevision(string $accountId, string $id, int $revision): void
    {
        if (!$this->db->executeStatement('UPDATE card_scheduling SET revision=revision+1 WHERE account_id=? AND card_id=? AND revision=?', [$accountId, $id, $revision])) {
            throw new \DomainException('This card has changed. Reload before editing again.');
        }
    }

    public function change(string $id, int $revision, string $action): void
    {
        $this->db->transactional(function () use ($id, $revision, $action): void {
            $this->db->fetchOne('SELECT recall_lock_collection()');
            $accountId = $this->db->fetchOne('SELECT recall_collection_account()');
            $card = $this->db->fetchAssociative('SELECT archived_at FROM card WHERE account_id=? AND id=? FOR UPDATE', [$accountId, $id]);
            $this->advanceRevision($accountId, $id, $revision);
            if ('reset' === $action) {
                $this->db->executeStatement(<<<'SQL'
                    INSERT INTO progress_reset(card_id, revision, previous_state)
                    SELECT card_id, revision, memory FROM card_scheduling WHERE account_id=? AND card_id=? AND due_at IS NOT NULL
                    SQL, [$accountId, $id]);
                $this->db->update('card_scheduling', ['memory' => '{}', 'due_at' => null], ['account_id' => $accountId, 'card_id' => $id]);

                return;
            }
            if ('delete' === $action && $card['archived_at']) {
                $this->db->delete('card', ['account_id' => $accountId, 'id' => $id]);
                $this->removeUnusedTags();

                return;
            }
            $fields = match ($action) {
                'resume' => ['suspended_at' => null],
                'suspend' => ['suspended_at' => 'now'],
                'archive' => ['archived_at' => 'now'],
                'restore' => ['archived_at' => null],
                default => throw new \DomainException('Unsupported action.'),
            };
            $this->db->update('card', $fields + ['updated_at' => 'now'], ['account_id' => $accountId, 'id' => $id]);
        });
    }
}
