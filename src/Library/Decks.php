<?php

declare(strict_types=1);

namespace App\Library;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class Decks
{
    public const TREE = <<<'SQL'
        WITH RECURSIVE tree AS (
            SELECT id, name, parent_id, description, name::text AS path, ARRAY[id] AS ancestors
            FROM deck WHERE parent_id IS NULL
            UNION ALL
            SELECT d.id, d.name, d.parent_id, d.description, t.path || ' / ' || d.name, t.ancestors || d.id
            FROM deck d JOIN tree t ON t.id = d.parent_id
        )
        SQL;

    public function __construct(private Connection $db)
    {
    }

    public function options(): array
    {
        return $this->db->fetchAllAssociative(self::TREE.' SELECT id, path FROM tree ORDER BY lower(path)');
    }

    public function all(): array
    {
        return $this->db->fetchAllAssociative(self::TREE.<<<'SQL'

            SELECT t.*, count(c.id) AS total,
                count(c.id) FILTER (WHERE s.due_at <= now() AND c.suspended_at IS NULL) AS due,
                count(c.id) FILTER (WHERE s.due_at IS NULL AND c.suspended_at IS NULL) AS fresh
            FROM tree t JOIN tree child ON t.id = ANY(child.ancestors)
            LEFT JOIN card c ON c.deck_id = child.id AND c.archived_at IS NULL
            LEFT JOIN card_scheduling s ON s.card_id = c.id
            GROUP BY t.id,t.name,t.description,t.parent_id,t.path,t.ancestors ORDER BY lower(t.path)
            SQL);
    }

    public function find(string $id): array
    {
        $deck = Uuid::isValid($id) ? $this->db->fetchAssociative('SELECT * FROM deck WHERE id = ?', [$id]) : false;
        if (!$deck) {
            throw new \DomainException('Deck not found.');
        }

        return $deck;
    }

    public function save(?string $id, string $name, string $description, ?string $parent): void
    {
        if ('' === $name || mb_strlen($name) > 120 || mb_strlen($description) > 2000) {
            throw new \DomainException('Enter a deck name up to 120 characters and a shorter description.');
        }
        $this->db->transactional(function () use ($id, $name, $description, $parent): void {
            $this->db->executeStatement('LOCK TABLE deck IN SHARE ROW EXCLUSIVE MODE');
            if ($parent) {
                $this->find($parent);
                if ($id && $this->db->fetchOne(self::TREE.' SELECT 1 FROM tree WHERE id = ? AND ? = ANY(ancestors)', [$parent, $id])) {
                    throw new \DomainException('A deck cannot be moved into itself or its descendants.');
                }
            }
            $data = ['name' => $name, 'parent_id' => $parent, 'description' => $description];
            if ($id) {
                $this->find($id);
                $this->db->update('deck', $data, ['id' => $id]);
            } else {
                $this->db->insert('deck', ['id' => Uuid::v7()->toRfc4122()] + $data);
            }
        });
    }

    public function delete(string $id): void
    {
        $this->db->delete('deck', ['id' => $id]);
    }
}
