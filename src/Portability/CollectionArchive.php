<?php

declare(strict_types=1);

namespace App\Portability;

use App\DeploymentMode;
use App\Hosted\Billing\CardQuota;
use App\Library\CardImage;
use App\Library\Decks;
use App\Review\StudySettings;
use App\Scheduling\Rating;
use App\Scheduling\SchedulerInterface;
use App\Security\CollectionScope;
use Doctrine\DBAL\Connection;

final readonly class CollectionArchive
{
    private const TABLES = [
        'deck' => 'id parent_id name description created_at',
        'tag' => 'id name',
        'card' => 'id deck_id question answer source created_at updated_at suspended_at archived_at',
        'card_tag' => 'card_id tag_id',
        'card_scheduling' => 'card_id revision due_at memory',
        'progress_reset' => 'card_id revision reset_at previous_state',
        'review' => 'id submission_id card_id deck_id_at_review reviewed_at rating previous_state new_state algorithm revision',
    ];

    private const IMAGE_FIELDS = ' question_image answer_image';

    public function __construct(
        private Connection $db,
        private SchedulerInterface $scheduler,
        private StudySettings $study,
        private CollectionScope $scope,
        private CardQuota $quota,
    )
    {
    }

    private function settings(): array
    {
        $day = $this->study->day();

        return ['timezone' => $day->timezone, 'new_card_limit' => $day->limit, 'day_start' => 4];
    }

    /** @param callable(string): void $write */
    public function export(callable $write, ?string $accountId = null): void
    {
        $accountId ??= $this->scope->resolve(null) ?? throw new \DomainException('Provision an owner before exporting a collection.');
        $this->scope->run($accountId, function () use ($write): void {
            $header = json_encode([
                'format' => 'recall', 'version' => 2, 'exported_at' => gmdate(DATE_ATOM),
                'settings' => $this->settings(), 'scheduler' => $this->scheduler->configuration(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $write(substr($header, 0, -1));

            // PDO buffers entire result sets. Bound each result on the server, including for large Markdown cards.
            foreach (self::tables(2) as $table => $fields) {
                $columns = str_replace(' ', ', ', $fields);
                $this->db->executeStatement("DECLARE archive_rows NO SCROLL CURSOR FOR
                    SELECT row_to_json(r) FROM (
                        SELECT $columns FROM $table WHERE account_id=recall_collection_account() ORDER BY 1, 2
                    ) r");
                $write(',"'.$table.'":[');
                $separator = '';
                $batchSize = 'card' === $table ? 8 : 256;
                while ($rows = $this->db->fetchFirstColumn("FETCH FORWARD $batchSize FROM archive_rows")) {
                    $write($separator.implode(',', $rows));
                    $separator = ',';
                }
                $this->db->executeStatement('CLOSE archive_rows');
                $write(']');
            }
        }, readOnly: true);
        $write('}');
    }

    public function restore(string $json, bool $withoutImages = false): void
    {
        $archive = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        $version = $archive->version ?? null;
        if ('recall' !== ($archive->format ?? null) || !in_array($version, [1, 2], true)
            || (array) ($archive->scheduler ?? []) != $this->scheduler->configuration()
            || (array) ($archive->settings ?? []) != $this->settings()) {
            throw new \DomainException('Use a v1 or v2 Recall export with matching study settings and scheduler.');
        }
        if (2 === $version && is_array($archive->card ?? null)) {
            $allowImages = DeploymentMode::SelfHosted === DeploymentMode::fromEnvironment();
            foreach ($archive->card as $card) {
                if (!$card instanceof \stdClass || (!isset($card->question_image) && !isset($card->answer_image))) {
                    continue;
                }
                if ($withoutImages) {
                    foreach (['question_image', 'answer_image'] as $side) {
                        if (isset($card->$side)) {
                            $card->$side = null;
                        }
                    }
                } elseif (!$allowImages) {
                    throw new \DomainException('Managed Recall accepts this archive only with the import without images option. Keep the original export.');
                }
            }
        }

        $this->db->transactional(function () use ($archive, $version): void {
            $this->db->fetchOne('SELECT recall_lock_collection()');
            if ($this->db->fetchOne(<<<'SQL'
                SELECT EXISTS(
                    SELECT FROM deck WHERE account_id=recall_collection_account()
                    UNION ALL SELECT FROM tag WHERE account_id=recall_collection_account()
                )
                SQL)) {
                throw new \DomainException('Restore requires an empty collection. No data was changed.');
            }
            if (!is_array($archive->card ?? null)) {
                throw new \DomainException('Missing collection data.');
            }
            $this->quota->assertCanAdd(count($archive->card));
            $this->db->executeStatement("SET LOCAL statement_timeout = '30s'");
            foreach (self::tables($version) as $table => $fields) {
                $rows = $archive->$table ?? null;
                if (!is_array($rows)) {
                    throw new \DomainException('Missing collection data.');
                }
                $keys = explode(' ', $fields);
                foreach ($rows as $row) {
                    if (!$row instanceof \stdClass || array_diff($keys, array_keys((array) $row)) || count($keys) !== count((array) $row)) {
                        throw new \DomainException('Invalid record structure.');
                    }
                    if ('card' === $table) {
                        // Restore bypasses Cards::save(), so enforce the same field limits
                        // here; an oversized imported card could never be edited again.
                        if (!is_string($row->question) || !is_string($row->answer) || !is_string($row->source)
                            || mb_strlen($row->question) > 65536 || mb_strlen($row->answer) > 65536 || mb_strlen($row->source) > 1024) {
                            throw new \DomainException('A card exceeds the maximum question, answer or source length.');
                        }
                        if (2 === $version) {
                            CardImage::validate($row->question_image);
                            CardImage::validate($row->answer_image);
                        }
                    }
                }
                $columns = implode(',', $keys);
                $this->db->executeStatement(
                    "INSERT INTO $table ($columns) SELECT $columns FROM json_populate_recordset(NULL::$table, ?::json)",
                    [json_encode($rows, JSON_THROW_ON_ERROR)],
                );
            }
            $this->validate();
        });
    }

    private static function tables(int $version): array
    {
        $tables = self::TABLES;
        if (2 === $version) {
            $tables['card'] .= self::IMAGE_FIELDS;
        }

        return $tables;
    }

    private function validate(): void
    {
        $invalid = $this->db->fetchOne(Decks::TREE.<<<'SQL'

            , changes AS (
                SELECT card_id, revision, reviewed_at, previous_state, new_state FROM review WHERE account_id=recall_collection_account()
                UNION ALL
                SELECT card_id, revision, reset_at, previous_state, '{}'::jsonb FROM progress_reset WHERE account_id=recall_collection_account()
            ), history AS (
                SELECT *, lag(new_state) OVER w AS prior, lag(reviewed_at) OVER w AS prior_date,
                    row_number() OVER (PARTITION BY card_id ORDER BY revision DESC) AS position
                FROM changes WINDOW w AS (PARTITION BY card_id ORDER BY revision)
            )
            SELECT (SELECT count(*) FROM deck WHERE account_id=recall_collection_account()) <> (SELECT count(*) FROM tree)
                OR EXISTS (
                    SELECT FROM card c LEFT JOIN card_scheduling s ON c.id=s.card_id AND c.account_id=s.account_id
                    WHERE c.account_id=recall_collection_account() AND s.card_id IS NULL
                )
                OR EXISTS (
                    SELECT FROM card_scheduling s LEFT JOIN history r ON r.card_id=s.card_id AND r.position=1
                    WHERE s.account_id=recall_collection_account()
                      AND (s.memory <> coalesce(r.new_state, '{}'::jsonb) OR s.revision < r.revision
                           OR s.due_at IS DISTINCT FROM (s.memory->>'due')::timestamptz)
                )
                OR EXISTS (
                    SELECT FROM history h
                    WHERE h.previous_state <> coalesce(h.prior, '{}'::jsonb) OR h.reviewed_at < h.prior_date
                )
                OR EXISTS (SELECT FROM changes GROUP BY card_id, revision HAVING count(*) > 1)
            SQL);
        if ($invalid) {
            throw new \DomainException('Broken deck hierarchy, history or schedule.');
        }

        foreach ($this->db->iterateAssociative('SELECT * FROM review WHERE account_id=recall_collection_account() ORDER BY card_id, revision') as $row) {
            $old = json_decode($row['previous_state'], true, flags: JSON_THROW_ON_ERROR);
            $expected = $this->scheduler->review($old, Rating::from($row['rating']), new \DateTimeImmutable($row['reviewed_at']));
            $actual = json_decode($row['new_state'], true, flags: JSON_THROW_ON_ERROR);
            // PostgreSQL JSON numbers do not distinguish 1.0 from 1.
            $expected = json_decode(json_encode($expected, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            ksort($expected);
            ksort($actual);
            if ($row['algorithm'] !== $expected['algorithm'] || $actual !== $expected) {
                throw new \DomainException('Review results do not match the saved algorithm.');
            }
        }
    }
}
