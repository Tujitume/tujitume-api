<?php

namespace App\Service\Demo;

use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

/**
 * Stripe's HTTP client while a demo account is acting (DemoMoney::enter): every card charge, deposit or Connect call is
 * refused before it leaves the server, so a demo can never charge a real card or move real money through Stripe.
 */
class DemoStripeBlocker implements ClientInterface
{
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        throw new ApiConnectionException('Card payments are switched off in a demo account: it uses test money only.');
    }
}
