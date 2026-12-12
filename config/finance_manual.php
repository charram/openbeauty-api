<?php
return [
    'enabled' => env('FINANCE_MANUAL_TRANSFER_ENABLED', false),
    'bank' => 'KASIKORN',
    'account_name' => env('FINANCE_COMPANY_ACCOUNT_NAME', ''),
    'account_number' => env('FINANCE_COMPANY_ACCOUNT_NUMBER', ''),
];
