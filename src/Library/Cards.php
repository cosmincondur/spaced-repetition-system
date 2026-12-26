<?php

declare(strict_types=1);

namespace App\Library;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class Cards
{
    public const CONTENT = <<<'SQL'
        c.id, c.deck_id, c.question, c.answer, c.source, c.created_at, c.updated_at, c.suspended_at, c.archived_at,
        c.question_image->>'alt' AS question_image_alt, c.answer_image->>'alt' AS answer_image_alt
        SQL;

    private const DETAILS = <<<'SQL'
        , t.path, s.revision, s.due_at,
            (SELECT string_agg(g.name, ', ' ORDER BY g.name) FROM tag g
             JOIN card_tag ct ON ct.tag_id=g.id WHERE ct.card_id=c.id) AS tags
        FROM card c JOIN tree t ON t.id=c.deck_id JOIN card_scheduling s ON c.id=s.card_id
        SQL;

    public function __construct(private Connection $db, private Decks $decks)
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
            AND (:tag = '' OR EXISTS (SELECT 1 FROM card_tag l JOIN tag g ON g.id=l.tag_id WHERE l.card_id=c.id AND g.name=:tag))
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
        $image = $this->db->fetchOne("SELECT $column FROM card WHERE id=?", [$id]);

        return $image ? json_decode($image, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function save(?string $id, array $data, string $tags, int $revision, array $images = []): void
    {
        $this->decks->find($data['deck_id']);
        if ('' === $data['question'] || '' === $data['answer'] || mb_strlen($data['source']) > 1024) {
            throw new \DomainException('Enter a question, answer and an optional source up to 1024 characters.');
        }
        $names = array_unique(array_filter(array_map('trim', explode(',', mb_strtolower($tags))), 'strlen'));
        if (count($names) > 30 || array_filter($names, static fn ($name) => mb_strlen($name) > 60)) {
            throw new \DomainException('Use up to 30 tags of 60 characters each.');
        }
        $this->db->transactional(function () use ($id, $data, $names, $revision, $images): void {
            if (!$id) {
                $id = Uuid::v7()->toRfc4122();
                $this->db->insert('card', ['id' => $id] + $data);
                $this->db->insert('card_scheduling', ['card_id' => $id]);
            } else {
                $this->db->update('card', $data + ['updated_at' => 'now'], ['id' => $id]);
                $this->advanceRevision($id, $revision);
                $this->db->delete('card_tag', ['card_id' => $id]);
            }
            foreach (['question_image', 'answer_image'] as $column) {
                if (!array_key_exists($column, $images)) {
                    continue;
                }
                $image = $images[$column];
                if (is_string($image)) {
                    // Edit the description without reading or rewriting the image data in PHP.
                    $this->db->executeStatement(
                        "UPDATE card SET $column = jsonb_set($column, '{alt}', to_jsonb(?::text)) WHERE id=?",
                        [$image, $id],
                    );
                } else {
                    $this->db->update('card', [$column => null === $image ? null : json_encode($image, JSON_THROW_ON_ERROR)], ['id' => $id]);
                }
            }
            sort($names);
            foreach ($names as $name) {
                $tagId = $this->db->fetchOne('INSERT INTO tag(id,name) VALUES (?,?) ON CONFLICT(name) DO UPDATE SET name=excluded.name RETURNING id', [Uuid::v7()->toRfc4122(), $name]);
                $this->db->insert('card_tag', ['tag_id' => $tagId, 'card_id' => $id]);
            }
            $this->removeUnusedTags();
        });
    }

    private function removeUnusedTags(): void
    {
        $this->db->executeStatement('DELETE FROM tag WHERE NOT EXISTS (SELECT 1 FROM card_tag WHERE tag_id=tag.id)');
    }

    private function advanceRevision(string $id, int $revision): void
    {
        if (!$this->db->executeStatement('UPDATE card_scheduling SET revision=revision+1 WHERE card_id=? AND revision=?', [$id, $revision])) {
            throw new \DomainException('This card has changed. Reload before editing again.');
        }
    }

    public function change(string $id, int $revision, string $action): void
    {
        $this->db->transactional(function () use ($id, $revision, $action): void {
            $card = $this->db->fetchAssociative('SELECT archived_at FROM card WHERE id=? FOR UPDATE', [$id]);
            $this->advanceRevision($id, $revision);
            if ('reset' === $action) {
                $this->db->executeStatement(<<<'SQL'
                    INSERT INTO progress_reset(card_id, revision, previous_state)
                    SELECT card_id, revision, memory FROM card_scheduling WHERE card_id=? AND due_at IS NOT NULL
                    SQL, [$id]);
                $this->db->update('card_scheduling', ['memory' => '{}', 'due_at' => null], ['card_id' => $id]);

                return;
            }
            if ('delete' === $action && $card['archived_at']) {
                $this->db->delete('card', ['id' => $id]);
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
            $this->db->update('card', $fields + ['updated_at' => 'now'], ['id' => $id]);
        });
    }
}
