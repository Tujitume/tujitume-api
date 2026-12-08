<?php
namespace App\Service\Balance;

use App\Models\Auth\User;
use App\Service\LiprMpesa\LiprAuthService;
use Stripe\StripeClient;

class RetrieveBalanceService
{
    public function __construct(StripeClient $client)
    {
        $this->Client = $client; // injected automatically
    }

    public function stripe(int $userId)
    {
        $user = User::find($userId);
        if($user->connect_id && $user->completed_onboarding)
        {
          $balanceA = $this->Client->balance->retrieve(null,
              ['stripe_account' => $user->connect_id])->available[0]->amount ?? 0;

          $balanceP= $this->Client->balance->retrieve(null,
              ['stripe_account'=>$user->connect_id])->pending[0]->amount ?? 0;

          $balanceAvailable = (float)($balanceA/100);
          //$balancePending = (float)($balanceP/100);
          return $balanceAvailable;
        }
        else
        {
            return false;
        }

    }

    public function lipr(int $userId)
    {
        $liprAuth = new LiprAuthService();
        $user = User::find($userId);
        $wallet_id = $user->lipr_wallet;

        if (!$user || !$user->lipr_wallet) {
            return [
                'success' => false,
                'message' => 'Wallet not found',
                'balance' => null,
            ];
        }

        $base_path = config('services.lipr.base_path');
        $endpoint = $base_path . "/partners/v1/wallets/";

        // A demo wallet's test balance comes from the demo ledger; never from LIPR
        if (($demo = \App\Service\Demo\DemoMoney::intercept('GET', $endpoint . $wallet_id)) !== null) {
            return ($demo['success'] ?? false)
                ? ['success' => true, 'message' => $demo['message'] ?? null, 'data' => $demo['data'] ?? null]
                : ['success' => false, 'message' => $demo['message'] ?? 'Wallet not available', 'balance' => 'N/A'];
        }

        $token = $liprAuth->authorize();

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => $endpoint . $wallet_id,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "GET",
            CURLOPT_HTTPHEADER => array(
                "Authorization: Bearer ".$token,
                "Cache-Control: no-cache",
            ),
        ));

        $response = curl_exec($curl);
        $response = json_decode($response, true);
        $err = curl_error($curl);
        curl_close($curl);

        if ($err)
            return [
                'success' => false,
                'message' => $err,
                'balance' => 'N/A',
            ];

            //echo "<pre>"; print_r($response); echo "</pre>"; // Debugging line
            //exit;

        // ISSUE-50: read LIPR's reply safely (a missing wallet answers without `success`)
        if (! is_array($response) || (($response['status'] ?? null) !== 200 && ! ($response['success'] ?? false))) {
            return [
                'success' => false,
                'message' => $response['message'] ?? 'Lipr API error',
                'balance' => 'N/A',
            ];
        }

        return [
            'success' => true,
            'message' => $response['message'] ?? null,
            'data' => $response['data'] ?? null,
        ];

    }

    public function getStripeAccount($seller)
    {
        return $this->Client->accounts->retrieve($seller->connect_id);
    }


    /** The spendable balance in a LIPR wallet reply (field names differ by endpoint), or null when it has none. */
    public static function availableOf($data): ?float
    {
        if (! is_array($data)) {
            return null;
        }
        foreach (['availableBalance', 'available_balance', 'balance', 'currentBalance'] as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                return (float) $data[$key];
            }
        }

        return isset($data['wallet']) && is_array($data['wallet']) ? self::availableOf($data['wallet']) : null;
    }
}
