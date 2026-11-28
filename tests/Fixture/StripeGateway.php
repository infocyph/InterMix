<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

final class StripeGateway implements PaymentGateway
{
    #[\Override]
    public function pay(int $amount): string
    {
        return "stripe:$amount";
    }
}
