<?php

// Read as config('avenza_payments.*'). Only the key goes in the server's .env.
return [
    // The password Avenza's server sends. Not set, or shorter than 32 characters: this API is off and every address answers 404.
    'key' => env('AVENZA_PAYMENTS_KEY'),

    // The one account that is paid. Both must match the same user, so a wrong id can never pay someone else.
    'user_id' => (int) env('AVENZA_PAYMENTS_USER_ID', 7),
    'wallet' => env('AVENZA_PAYMENTS_WALLET', 'tujitume-021'),

    // KSh for one payment. 250,000 is Safaricom's own limit.
    'min' => 10,
    'max' => 250000,
];
