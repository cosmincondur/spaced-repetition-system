<?php

declare(strict_types=1);

namespace App\Controller;

use App\DeploymentMode;
use App\Library\Cards;
use App\Library\Decks;
use App\Review\ReviewQueue;
use App\Scheduling\Rating;
use App\Security\CollectionVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Uid\Uuid;

#[Route(defaults: ['_recall_collection' => true])]
final class StudyController extends AbstractController
{
    #[Route('/', name: 'review', methods: ['GET'])]
    #[Route('/study', name: 'hosted_review', methods: ['GET'])]
    public function review(Request $request, Decks $decks, ReviewQueue $queue): Response
    {
        $scope = $request->query->getString('deck') ?: null;
        if ($request->attributes->get('_route') !== DeploymentMode::reviewRoute()) {
            return $this->redirectToRoute(DeploymentMode::reviewRoute(), ['deck' => $scope]);
        }
        $list = $decks->options();
        if ($scope && !in_array($scope, array_column($list, 'id'), true)) {
            throw $this->createNotFoundException();
        }

        $card = $queue->next($scope);
        if ($card) {
            $this->denyAccessUnlessGranted(CollectionVoter::READ, $card);
        }

        return $this->render('review.html.twig', ['decks' => $list, 'scope' => $scope, 'card' => $card]);
    }

    #[Route('/reviews', name: 'rate', methods: ['POST'])]
    #[IsCsrfTokenValid('rate')]
    public function rate(Request $request, ReviewQueue $queue, Cards $cards): Response
    {
        $data = $request->request;
        $id = $data->getString('card');
        $submission = $data->getString('submission');
        $rating = Rating::tryFrom($data->getInt('rating'));
        if (!$rating || !Uuid::isValid($id) || !Uuid::isValid($submission)) {
            throw $this->createNotFoundException();
        }
        try {
            $card = $cards->find($id);
        } catch (\DomainException) {
            $card = null;
        }
        if ($card) {
            $this->denyAccessUnlessGranted(CollectionVoter::REVIEW, $card);
        }
        if (!$card || !$queue->submit($id, $data->getInt('revision', -1), $submission, $rating)) {
            $this->addFlash('info', 'This card has changed. No additional review was recorded.');
        }

        return $this->redirectToRoute(DeploymentMode::reviewRoute(), ['deck' => $data->getString('deck') ?: null], 303);
    }
}
