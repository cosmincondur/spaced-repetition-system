<?php

declare(strict_types=1);

namespace App\Review;

use Doctrine\DBAL\Connection;

final readonly class StudySettings
{
    public function __construct(private Connection $db, private StudyDay $defaults)
    {
    }

    public function day(): StudyDay
    {
        $settings = $this->db->fetchAssociative(
            'SELECT study_timezone, new_card_limit FROM app_user WHERE id=recall_collection_account()',
        );
        if (!$settings || (null === $settings['study_timezone'] && null === $settings['new_card_limit'])) {
            return $this->defaults;
        }

        return new StudyDay(
            $settings['study_timezone'] ?? $this->defaults->timezone,
            $settings['new_card_limit'] ?? $this->defaults->limit,
        );
    }

    public function update(string $timezone, string $dailyLimit): void
    {
        $limit = filter_var($dailyLimit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
        if (false === $limit || !in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new \DomainException('Enter an IANA time zone and a non-negative daily limit.');
        }

        $this->db->fetchOne('SELECT recall_lock_collection()');
        $this->db->executeStatement(
            'UPDATE app_user SET study_timezone=?, new_card_limit=? WHERE id=recall_session_account()',
            [$timezone, $limit],
        );
    }
}
