<?php

declare(strict_types=1);

namespace App\Controller;

use App\Library\Cards;
use App\Library\Decks;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Uid\Uuid;

final class LibraryController extends AbstractController
{
    #[Route('/decks', name: 'decks', methods: ['GET'])]
    public function decks(Decks $decks): Response
    {
        return $this->render('decks.html.twig', ['decks' => $decks->all()]);
    }

    #[Route('/decks/edit/{id}', name: 'deck_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    #[IsCsrfTokenValid('deck', methods: ['POST'])]
    public function deck(Request $request, Decks $decks, ?string $id = null): Response
    {
        try {
            $deck = $id ? $decks->find($id) : ['parent_id' => $request->query->getString('parent')];
        } catch (\DomainException) {
            throw $this->createNotFoundException();
        }
        $error = null;
        if ($request->isMethod('POST')) {
            $data = $request->request;
            $deck = ['name' => trim($data->getString('name')), 'description' => trim($data->getString('description')), 'parent_id' => $data->getString('parent_id') ?: null];
            try {
                $decks->save($id, $deck['name'], $deck['description'], $deck['parent_id']);

                return $this->redirectToRoute('decks', [], 303);
            } catch (UniqueConstraintViolationException) {
                $error = 'Choose a unique name within this deck.';
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('deck_form.html.twig', compact('id', 'deck', 'error') + ['decks' => $decks->options()], new Response(status: $error ? 422 : 200));
    }

    #[Route('/decks/{id}/delete', name: 'deck_delete', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('deck-delete')]
    public function delete(string $id, Decks $decks): Response
    {
        try {
            $decks->delete($id);
        } catch (ForeignKeyConstraintViolationException) {
            $this->addFlash('error', 'Only empty decks with no children or review history can be deleted.');
        }

        return $this->redirectToRoute('decks', [], 303);
    }

    #[Route('/cards', name: 'cards', methods: ['GET'])]
    public function cards(Request $request, Cards $cards, Decks $decks): Response
    {
        $query = trim($request->query->getString('q'));
        $tag = trim($request->query->getString('tag'));
        $status = $request->query->getString('status');
        $deck = $request->query->getString('deck') ?: null;
        if ($deck && !Uuid::isValid($deck)) {
            throw $this->createNotFoundException();
        }
        $page = max(1, min(1000000, $request->query->getInt('page', 1)));

        return $this->render('cards.html.twig', compact('query', 'status', 'deck', 'tag', 'page') + [
            'cards' => $cards->search($query, $status, $deck, $tag, $page), 'decks' => $decks->options(),
        ]);
    }

    #[Route('/cards/edit/{id}', name: 'card_edit', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    #[IsCsrfTokenValid('card', methods: ['POST'])]
    public function edit(Request $request, Cards $cards, Decks $decks, ?string $id = null): Response
    {
        try {
            $card = $id ? $cards->find($id) : ['deck_id' => $request->query->getString('deck') ?: $request->getSession()->get('last_deck')];
        } catch (\DomainException) {
            throw $this->createNotFoundException();
        }
        $error = null;
        if ($request->isMethod('POST')) {
            $data = $request->request;
            $fields = [];
            foreach (['question', 'answer', 'source', 'deck_id'] as $name) {
                $fields[$name] = trim($data->getString($name));
            }
            $tags = $data->getString('tags');
            try {
                $cards->save($id, $fields, $tags, $data->getInt('revision', -1));
                $request->getSession()->set('last_deck', $fields['deck_id']);
                $this->addFlash('info', 'Card saved.');

                return $this->redirectToRoute($data->has('another') ? 'card_edit' : 'cards', ['deck' => $fields['deck_id']], 303);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
                $card = $fields + ['tags' => $tags, 'revision' => $data->getInt('revision')] + $card;
            }
        }

        return $this->render('card_form.html.twig', compact('id', 'card', 'error') + ['decks' => $decks->options()], new Response(status: $error ? 422 : 200));
    }

    #[Route('/cards/{id}/change', name: 'card_change', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('change')]
    public function change(Request $request, string $id, Cards $cards): Response
    {
        try {
            $cards->change($id, $request->request->getInt('revision', -1), $request->request->getString('action'));
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('cards', [], 303);
    }
}
