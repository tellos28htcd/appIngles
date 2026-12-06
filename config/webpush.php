<?php

use App\Models\PushSubscription;

/*
|--------------------------------------------------------------------------
| Push web (PWA)
|--------------------------------------------------------------------------
| Avisos al celular del alumno (oferta de lugar desde la lista de espera). Las
| llaves VAPID se generan una sola vez por servidor con "php artisan webpush:vapid"
| (las escribe en .env). Sin llaves, no se manda push y quedan correo y sistema.
*/

return [

    'vapid' => [
        'subject' => env('VAPID_SUBJECT', env('APP_URL')),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'pem_file' => env('VAPID_PEM_FILE'),
    ],

    'model' => PushSubscription::class,

    'table_name' => 'push_subscriptions',

    // null = la conexión por omisión de la aplicación.
    'database_connection' => null,

    'client_options' => [],

    'automatic_padding' => env('WEBPUSH_AUTOMATIC_PADDING', true),

];
