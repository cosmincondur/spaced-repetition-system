<?php

declare(strict_types=1);

namespace App\Controller;

use App\DeploymentMode;
use App\Library\CardImage;
use App\Library\Cards;
use App\Library\Decks;
use App\Library\DiagramRenderer;
use App\Library\Markdown;
use App\Security\CollectionVoter;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Uid\Uuid;

#[Route(defaults: ['_recall_collection' => true])]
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
        if ($id) {
            $this->denyAccessUnlessGranted($request->isMethod('POST') ? CollectionVoter::EDIT : CollectionVoter::READ, $deck);
        }
        $error = null;
        if ($request->isMethod('POST')) {
            $data = $request->request;
            $deck = ['name' => trim($data->getString('name')), 'description' => trim($data->getString('description')), 'parent_id' => $data->getString('parent_id') ?: null];
            try {
                if ($deck['parent_id']) {
                    $this->denyAccessUnlessGranted(CollectionVoter::MOVE, $decks->find($deck['parent_id']));
                }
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
            $this->denyAccessUnlessGranted(CollectionVoter::DELETE, $decks->find($id));
            $decks->delete($id);
        } catch (\DomainException) {
            throw $this->createNotFoundException();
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
    public function edit(Request $request, Cards $cards, Decks $decks, Markdown $markdown, ?string $id = null): Response
    {
        $allowImageUploads = DeploymentMode::SelfHosted === DeploymentMode::fromEnvironment();
        try {
            $card = $id ? $cards->find($id) : ['deck_id' => $request->query->getString('deck') ?: $request->getSession()->get('last_deck')];
        } catch (\DomainException) {
            throw $this->createNotFoundException();
        }
        if ($id) {
            $this->denyAccessUnlessGranted($request->isMethod('POST') ? CollectionVoter::EDIT : CollectionVoter::READ, $card);
        }
        $error = null;
        $imageFields = [];
        $diagrams = [];
        if ($request->isMethod('POST')) {
            $data = $request->request;
            $fields = [];
            foreach (['question', 'answer', 'source', 'deck_id'] as $name) {
                $fields[$name] = trim($data->getString($name));
            }
            $tags = $data->getString('tags');
            foreach (['question', 'answer'] as $side) {
                if ($data->has($side.'_diagram')) {
                    $diagrams[$side] = trim($data->getString($side.'_diagram'));
                }
                $imageFields[$side] = [
                    'alt' => $data->getString($side.'_image_alt', $card[$side.'_image_alt'] ?? ''),
                    'remove' => $data->getBoolean($side.'_image_remove'),
                ];
            }
            try {
                $content = $fields;
                foreach ($diagrams as $side => $diagram) {
                    $content[$side] = $markdown->withDiagram($fields[$side], $diagram);
                }
                $this->denyAccessUnlessGranted(CollectionVoter::MOVE, $decks->find($fields['deck_id']));
                $images = [];
                foreach ($imageFields as $side => $imageField) {
                    $column = $side.'_image';
                    $file = $request->files->get($column);
                    $currentAlt = $card[$column.'_alt'] ?? null;
                    if ($file instanceof UploadedFile) {
                        if (!$allowImageUploads) {
                            throw new \DomainException('New image uploads are disabled on managed Recall.');
                        }
                        $images[$column] = CardImage::upload($file, $imageField['alt']);
                    } elseif (null !== $currentAlt && $imageField['remove']) {
                        $images[$column] = null;
                    } elseif (null !== $currentAlt && $imageField['alt'] !== $currentAlt) {
                        $images[$column] = CardImage::alt($imageField['alt']);
                    }
                }
                $cards->save($id, $content, $tags, $data->getInt('revision', -1), $images);
                $request->getSession()->set('last_deck', $fields['deck_id']);
                $this->addFlash('info', 'Card saved.');

                return $this->redirectToRoute($data->has('another') ? 'card_edit' : 'cards', ['deck' => $fields['deck_id']], 303);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
                $card = $fields + ['tags' => $tags, 'revision' => $data->getInt('revision')] + $card;
            }
        }

        foreach (['question', 'answer'] as $side) {
            if (!isset($diagrams[$side])) {
                [$card[$side], $diagrams[$side]] = $markdown->splitDiagram($card[$side] ?? '');
            }
        }

        return $this->render('card_form.html.twig', compact('id', 'card', 'error', 'diagrams', 'imageFields', 'allowImageUploads') + ['decks' => $decks->options()], new Response(status: $error ? 422 : 200));
    }

    #[Route('/cards/diagram-preview', name: 'card_diagram_preview', methods: ['POST'])]
    #[IsCsrfTokenValid('card')]
    public function diagramPreview(Request $request, DiagramRenderer $renderer): JsonResponse
    {
        $source = trim($request->request->getString('source'));
        if ('' === $source) {
            return $this->json(['html' => '', 'message' => 'Enter a connection in Edit to preview the diagram.']);
        }

        $html = strlen($source) <= 16384 ? $renderer->renderSource($source) : null;

        return null === $html
            ? $this->json(['html' => '', 'message' => DiagramRenderer::INVALID_SOURCE], 422)
            : $this->json(['html' => $html, 'message' => 'Diagram preview ready.']);
    }

    #[Route('/cards/{id}/image/{side}', name: 'card_image', requirements: ['id' => Requirement::UUID, 'side' => 'question|answer'], methods: ['GET'])]
    public function image(Cards $cards, string $id, string $side): Response
    {
        $image = $cards->image($id, $side);
        if (!$image) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(CollectionVoter::READ, $image);

        return new Response(base64_decode($image['data'], true), headers: ['Content-Type' => $image['mime']]);
    }

    #[Route('/cards/{id}/change', name: 'card_change', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('change')]
    public function change(Request $request, string $id, Cards $cards): Response
    {
        try {
            $action = $request->request->getString('action');
            $this->denyAccessUnlessGranted('delete' === $action ? CollectionVoter::DELETE : CollectionVoter::EDIT, $cards->find($id));
            $cards->change($id, $request->request->getInt('revision', -1), $action);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('cards', [], 303);
    }
}
