<?php
/**
 * COPY this file to  <domain folder>/private/config.php  (outside public_html) and fill it in.
 * Never commit the real config.php. The private folder sits next to public_html.
 */
return [
    'site_url'              => 'https://preview.sentariconsulting.com',
    'paddle_environment'    => 'sandbox',                 // 'sandbox' until Pamela authorizes live payments
    'paddle_api_key'        => 'pdl_sdbx_apikey_...',     // Paddle > Developer tools > Authentication (read customers)
    'paddle_webhook_secret' => 'pdl_ntfset_...',          // Paddle > Developer tools > Notifications > secret key
    'paddle_client_token'   => 'test_...',                // also pasted into professional.html (public, safe)
    'paddle_prices'         => [                          // Paddle price ID => SKU
        // 'pri_01...' => 'tk-committee',
    ],
    'link_days'             => 7,
    'retry_window_minutes'  => 120,                       // retries after a completed transfer (proposal for Pamela)
    'max_transfers'         => 3,
    'mail_from'             => 'orders@sentariconsulting.com',
    'admin_key'             => 'a long random password for /php/admin.php',
    'link_secret'           => 'another long random value (64 characters)',
    'mailerlite_key'        => '',
    'newsletter_group'      => '',
    'guide_url'             => '',
];
