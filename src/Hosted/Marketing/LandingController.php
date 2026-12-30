<?php

declare(strict_types=1);

namespace App\Hosted\Marketing;

use App\DeploymentMode;
use App\Hosted\Accounts\AccountSettings;
use App\Hosted\Billing\BillingConfig;
use App\Hosted\Billing\Plan;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

final class LandingController extends AbstractController
{
    public function __invoke(Request $request, AccountSettings $accounts, BillingConfig $billing, bool $pricing = false): Response
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            throw $this->createNotFoundException();
        }
        if (!$pricing && $this->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->redirectToRoute('hosted_review', ['deck' => $request->query->getString('deck') ?: null]);
        }

        $language = 'ro' === $request->getLocale() ? 'ro' : 'en';

        return $this->render('hosted/marketing/landing.html.twig', [
            'copy' => Yaml::parseFile(__DIR__.'/'.$language.'.yaml'),
            'publicRegistration' => 'public' === $accounts->registration(),
            'plans' => $billing->enabled() && $billing->live() ? Plan::cases() : [Plan::Free],
            'pricing' => $pricing,
        ]);
    }
}
