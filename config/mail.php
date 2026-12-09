<?php

$catchAllUsername = fn (string $domain): string => str_replace(
    '{domain}',
    $domain,
    env('CATCHALL_MAIL_USERNAME', 'catchall-temp@{domain}'),
);
$catchAllPassword = env('CATCHALL_MAIL_PASSWORD');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'rnb' => [
            'transport' => 'smtp',
            'scheme' => env('RNB_MAIL_SCHEME', 'smtps'),
            'host' => env('RNB_MAIL_HOST', 'mail.rnb.co.id'),
            'port' => env('RNB_MAIL_PORT', 465),
            'username' => $catchAllUsername('rnb.co.id'),
            'password' => $catchAllPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', 'rnb.co.id'),
        ],
        'kma' => [
            'transport' => 'smtp',
            'scheme' => env('KMA_MAIL_SCHEME', 'smtps'),
            'host' => env('KMA_MAIL_HOST', 'mail.karpetmerah.id'),
            'port' => env('KMA_MAIL_PORT', 465),
            'username' => $catchAllUsername('karpetmerah.id'),
            'password' => $catchAllPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', 'karpetmerah.id'),
        ],

        'niskala' => [
            'transport' => 'smtp',
            'scheme' => env('NISKALA_MAIL_SCHEME', 'smtps'),
            'host' => env('NISKALA_MAIL_HOST', 'mail.coffeeniskala.com'),
            'port' => env('NISKALA_MAIL_PORT', 465),
            'username' => $catchAllUsername('coffeeniskala.com'),
            'password' => $catchAllPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', 'coffeeniskala.com'),
        ],

        'rne' => [
            'transport' => 'smtp',
            'scheme' => env('RNE_MAIL_SCHEME', 'smtps'),
            'host' => env('RNE_MAIL_HOST', 'mail.rne.co.id'),
            'port' => env('RNE_MAIL_PORT', 465),
            'username' => $catchAllUsername('rne.co.id'),
            'password' => $catchAllPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', 'rne.co.id'),
        ],

        'tms' => [
            'transport' => 'smtp',
            'scheme' => env('TMS_MAIL_SCHEME', 'smtps'),
            'host' => env('TMS_MAIL_HOST', 'mail.tims.co.id'),
            'port' => env('TMS_MAIL_PORT', 465),
            'username' => $catchAllUsername('tims.co.id'),
            'password' => $catchAllPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', 'tims.co.id'),
        ],

        'trah' => [
            'transport' => 'smtp',
            'scheme' => env('TRAH_MAIL_SCHEME', 'smtps'),
            'host' => env('TRAH_MAIL_HOST', 'mail.trah.co.id'),
            'port' => env('TRAH_MAIL_PORT', 465),
            'username' => $catchAllUsername('trah.co.id'),
            'password' => $catchAllPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', 'trah.co.id'),
        ],

        'inticoal' => [
            'transport' => 'smtp',
            'scheme' => env('INTICOAL_MAIL_SCHEME', 'smtps'),
            'host' => env('INTICOAL_MAIL_HOST', 'mail.inticoal.co.id'),
            'port' => env('INTICOAL_MAIL_PORT', 465),
            'username' => $catchAllUsername('inticoal.co.id'),
            'password' => $catchAllPassword,
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', 'inticoal.co.id'),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Applicant Status Notifications
    |--------------------------------------------------------------------------
    |
    | Set APPLICANT_STATUS_MAIL_ENABLED=false to stop emailing applicants
    | when their status is changed (e.g. on the demo site).
    |
    */

    'applicant_status_notifications' => (bool) env('APPLICANT_STATUS_MAIL_ENABLED', true),

];
