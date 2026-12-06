<?php

namespace App\Models;

use NotificationChannels\WebPush\PushSubscription as BasePushSubscription;

/**
 * Celular (navegador) del usuario donde activó los avisos push. Lleva la escuela del usuario; un mismo endpoint
 * pertenece a un solo usuario (si otro lo registra, se le pasa).
 */
class PushSubscription extends BasePushSubscription
{
    protected $fillable = ['school_id', 'endpoint', 'public_key', 'auth_token', 'content_encoding'];
}
