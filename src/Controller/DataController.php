<?php

declare(strict_types=1);

namespace App\Controller;

use App\DeploymentMode;
use App\Entity\User;
use App\Hosted\Billing\BillingConfig;
use App\Hosted\Retention\AccountRetirement;
use App\Hosted\Retention\RetentionSettings;
use App\Portability\CollectionArchive;
use App\Review\StudySettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[Route(defaults: ['_recall_collection' => true])]
final class DataController extends AbstractController
{
    #[Route('/settings', name: 'settings', methods: ['GET', 'POST'])]
    #[IsCsrfTokenValid('study-settings', methods: ['POST'])]
    public function settings(Request $request, StudySettings $study, BillingConfig $billing, RetentionSettings $retirement): Response
    {
        $error = null;
        if ($request->isMethod('POST')) {
            try {
                $study->update(trim($request->request->getString('timezone')), $request->request->getString('daily_limit'));
                $this->addFlash('info', 'Study preferences saved.');

                return $this->redirectToRoute('settings', [], 303);
            } catch (\DomainException $exception) {
                $error = $exception->getMessage();
            }
        }

        return $this->render('settings.html.twig', [
            'day' => $study->day(),
            'error' => $error,
            'hosted' => DeploymentMode::Hosted === DeploymentMode::fromEnvironment(),
            'billingEnabled' => $billing->enabled(),
            'retirementEnabled' => $retirement->enabled(),
        ], new Response(status: $error ? 422 : 200));
    }

    #[Route('/export', name: 'export', methods: ['POST'])]
    #[IsCsrfTokenValid('export')]
    public function export(CollectionArchive $archive): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return new StreamedResponse(static function () use ($archive, $user): void {
            $archive->export(static function (string $chunk): void {
                echo $chunk;
            }, $user->getId());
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
            $archive->restore($file->getContent(), $request->request->getBoolean('without_images'));
            $this->addFlash('info', 'Collection restored.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (\Throwable) {
            $this->addFlash('error', 'Import failed. Check the original file and database. Nothing was imported.');
        }

        return $this->redirectToRoute('settings', [], 303);
    }

    #[Route('/settings/close-account', name: 'close_account', methods: ['POST'])]
    #[IsCsrfTokenValid('close-account')]
    public function closeAccount(
        Request $request,
        RetentionSettings $settings,
        AccountRetirement $retirement,
        UserPasswordHasherInterface $hasher,
        RateLimiterFactoryInterface $hostedAccountEmailLimiter,
    ): Response {
        if (!$settings->enabled()) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $limit = $hostedAccountEmailLimiter->create('close-'.$user->getId())->consume();
        if (!$limit->isAccepted()) {
            $this->addFlash('error', 'Too many attempts. Try again later.');

            return $this->redirectToRoute('settings', [], 303);
        }
        if (!$request->request->getBoolean('confirm') || !$hasher->isPasswordValid($user, $request->request->getString('password'))) {
            $this->addFlash('error', 'Confirm the closure and enter your current password.');

            return $this->redirectToRoute('settings', [], 303);
        }
        $retirement->requestClosure($user->getId());
        $request->getSession()->invalidate();

        return $this->redirectToRoute('login', [], 303);
    }
}
