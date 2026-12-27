<?php

declare(strict_types=1);

namespace App\Controller;

use App\Library\Decks;
use App\Review\StudySettings;
use App\Scheduling\Rating;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_recall_collection' => true])]
final class StatisticsController extends AbstractController
{
    #[Route('/statistics', name: 'statistics', methods: ['GET'])]
    public function index(Connection $db, StudySettings $study, ClockInterface $clock, Request $request): Response
    {
        $day = $study->day();
        $start = $day->start($clock->now());
        $page = max(1, min(1000000, $request->query->getInt('page', 1)));
        $summary = $db->fetchAssociative(<<<'SQL'
            SELECT count(*) AS total,
                count(*) FILTER (WHERE suspended_at IS NULL AND due_at IS NULL) AS fresh,
                count(*) FILTER (WHERE suspended_at IS NULL AND due_at<=now()) AS due,
                (SELECT count(*) FROM review WHERE account_id=recall_collection_account() AND reviewed_at>=?) AS today
            FROM card c JOIN card_scheduling s ON c.account_id=s.account_id AND c.id=s.card_id
            WHERE c.account_id=recall_collection_account() AND archived_at IS NULL
            SQL, [$start->format(DATE_ATOM)]);
        $history = $db->fetchAllAssociative(<<<'SQL'
            SELECT r.*, c.question, d.name FROM review r
            JOIN card c ON c.account_id=r.account_id AND r.card_id=c.id
            JOIN deck d ON d.account_id=r.account_id AND d.id=r.deck_id_at_review
            WHERE r.account_id=recall_collection_account()
            ORDER BY reviewed_at DESC, revision DESC, r.id DESC LIMIT 31 OFFSET ?
            SQL, [($page - 1) * 30]);
        $performance = $db->fetchAllAssociative(Decks::TREE.<<<'SQL'

            SELECT t.path, count(*) AS total, round(100.0*avg((r.rating>1)::integer)) AS recalled
            FROM tree t JOIN review r ON t.account_id=r.account_id AND t.id=r.deck_id_at_review
            GROUP BY t.id,t.path ORDER BY t.path
            SQL);
        $activity = $db->fetchAllKeyValue(<<<'SQL'
            SELECT ((reviewed_at AT TIME ZONE ?) - interval '4 hours')::date, count(*)
            FROM review WHERE account_id=recall_collection_account() AND reviewed_at>=? GROUP BY 1
            SQL, [$day->timezone, $start->modify('-13 days')->format(DATE_ATOM)]);
        $days = [];
        for ($i = 13; $i >= 0; --$i) {
            $date = $start->modify("-$i days")->format('Y-m-d');
            $days[$date] = $activity[$date] ?? 0;
        }
        $upcoming = $db->fetchAllAssociative(<<<'SQL'
            SELECT ((due_at AT TIME ZONE ?) - interval '4 hours')::date AS day, count(*) AS total
            FROM card c JOIN card_scheduling s ON c.account_id=s.account_id AND c.id=s.card_id
            WHERE c.account_id=recall_collection_account() AND due_at>now() AND archived_at IS NULL AND suspended_at IS NULL
            GROUP BY 1 ORDER BY 1 LIMIT 7
            SQL, [$day->timezone]);

        return $this->render('statistics.html.twig', compact('summary', 'history', 'performance', 'days', 'upcoming', 'page') + [
            'timezone' => $day->timezone, 'ratings' => Rating::cases(),
        ]);
    }
}
