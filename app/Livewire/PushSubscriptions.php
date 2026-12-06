<?php

namespace App\Livewire;

use App\Models\PushSubscription;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * "Avisos en este celular": el navegador pide permiso y se suscribe al push (service worker /sw.js); aquí se guarda
 * o se quita su suscripción para el usuario. El endpoint lo da el servicio de push del navegador (siempre https).
 */
class PushSubscriptions extends Component
{
    /** @param array{endpoint?: mixed, keys?: array{p256dh?: mixed, auth?: mixed}, contentEncoding?: mixed} $subscription */
    public function subscribe(array $subscription): void
    {
        $data = validator($subscription, [
            'endpoint' => ['required', 'string', 'url:https', 'max:'.PushSubscription::ENDPOINT_MAX_LENGTH],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', 'in:aesgcm,aes128gcm'],
        ])->validate();

        $user = auth()->user();
        abort_if($user === null, 403);

        $saved = $user->updatePushSubscription($data['endpoint'], $data['keys']['p256dh'], $data['keys']['auth'], $data['contentEncoding'] ?? 'aes128gcm');
        $saved->forceFill(['school_id' => $user->school_id])->save();
    }

    public function unsubscribe(string $endpoint): void
    {
        auth()->user()?->deletePushSubscription($endpoint);
    }

    public function render(): View
    {
        return view('livewire.push-subscriptions', ['publicKey' => (string) config('webpush.vapid.public_key')]);
    }
}
