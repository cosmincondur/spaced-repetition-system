<?php

declare(strict_types=1);

namespace App\Controller;

use App\Library\Decks;
use App\Review\ReviewQueue;
use App\Scheduling\Rating;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Uid\Uuid;

final class StudyController extends AbstractController
{
    #[Route('/', name: 'review', methods: ['GET'])]
    public function review(Request $request, Decks $decks, ReviewQueue $queue): Response
    {
        $scope = $request->query->getString('deck') ?: null;
        $list = $decks->options();
        if ($scope && !in_array($scope, array_column($list, 'id'), true)) {
            throw $this->createNotFoundException();
        }

        return $this->render('review.html.twig', [
            'decks' => $list, 'scope' => $scope, 'card' => $queue->next($scope),
        ]);
    }

    #[Route('/reviews', name: 'rate', methods: ['POST'])]
    #[IsCsrfTokenValid('rate')]
    public function rate(Request $request, ReviewQueue $queue): Response
    {
        $data = $request->request;
        $id = $data->getString('card');
        $submission = $data->getString('submission');
        $rating = Rating::tryFrom($data->getInt('rating'));
        if (!$rating || !Uuid::isValid($id) || !Uuid::isValid($submission)) {
            throw $this->createNotFoundException();
        }
        if (!$queue->submit($id, $data->getInt('revision', -1), $submission, $rating)) {
            $this->addFlash('info', 'This card has changed. No additional review was recorded.');
        }

        return $this->redirectToRoute('review', ['deck' => $data->getString('deck') ?: null], 303);
    }
}
