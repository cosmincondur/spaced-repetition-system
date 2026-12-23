<?php

declare(strict_types=1);

namespace App\Controller;

use App\Portability\CollectionArchive;
use App\Review\StudyDay;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

final class DataController extends AbstractController
{
    #[Route('/settings', name: 'settings', methods: ['GET'])]
    public function settings(StudyDay $day): Response
    {
        return $this->render('settings.html.twig', ['day' => $day]);
    }

    #[Route('/export', name: 'export', methods: ['POST'])]
    #[IsCsrfTokenValid('export')]
    public function export(CollectionArchive $archive): Response
    {
        return new StreamedResponse(static function () use ($archive): void {
            $archive->export(static function (string $chunk): void {
                echo $chunk;
            });
        }, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="recall-'.gmdate('Y-m-d').'.json"',
        ]);
    }

    #[Route('/import', name: 'import', methods: ['POST'])]
    #[IsCsrfTokenValid('import')]
    public function import(Request $request, CollectionArchive $archive): Response
    {
        $file = $request->files->get('archive');
        try {
            if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$file->isValid() || $file->getSize() > 8388608) {
                throw new \DomainException('Choose a valid JSON export up to 8 MiB or use the CLI for larger archives.');
            }
            $archive->restore($file->getContent());
            $this->addFlash('info', 'Collection restored.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (\Throwable) {
            $this->addFlash('error', 'Import failed. Check the original file and database. Nothing was imported.');
        }

        return $this->redirectToRoute('settings', [], 303);
    }
}
