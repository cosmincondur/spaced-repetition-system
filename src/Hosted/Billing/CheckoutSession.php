<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class CheckoutSession
{
    public function __construct(public string $id, public string $status, public ?string $url)
    {
    }
}
