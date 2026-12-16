<?php
return [
 'enabled'=>env('PAYMENT_GATEWAY_ENABLED',false),'mode'=>env('PAYMENT_GATEWAY_MODE','sandbox'),
 'public_url'=>env('PAYMENT_GATEWAY_PUBLIC_URL','https://openbeauty-api.onrender.com'),
 'omise_public'=>env('OMISE_PUBLIC_KEY',''),'omise_secret'=>env('OMISE_SECRET_KEY',''),
 'paypal_client'=>env('PAYPAL_CLIENT_ID',''),'paypal_secret'=>env('PAYPAL_CLIENT_SECRET',''),
 'paypal_merchant'=>env('PAYPAL_MERCHANT_ID',''),'paypal_webhook_id'=>env('PAYPAL_WEBHOOK_ID',''),
];
