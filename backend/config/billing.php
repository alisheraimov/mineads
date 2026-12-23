<?php

return [
    'bank_transfer' => [
        'beneficiary' => env('BILLING_BANK_BENEFICIARY'),
        'bank_name' => env('BILLING_BANK_NAME'),
        'account' => env('BILLING_BANK_ACCOUNT'),
        'swift' => env('BILLING_BANK_SWIFT'),
        'address' => env('BILLING_BANK_ADDRESS'),
        'instructions' => env('BILLING_BANK_INSTRUCTIONS'),
    ],
];
