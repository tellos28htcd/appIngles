{{-- Tarjeta para activar los avisos push en este dispositivo (lógica del navegador en resources/js/push.js). --}}
<div x-data="pushSubscriptions(@js($publicKey))" x-cloak x-show="state !== 'hidden'"
     class="flex flex-col gap-3 rounded-xl border border-line bg-white px-4 py-3 md:flex-row md:items-center md:justify-between">
    <div class="flex items-start gap-3">
        <x-ui.icon name="bell" class="mt-0.5 size-5 flex-none text-primary-600" />
        <div class="flex flex-col gap-0.5">
            <span class="font-bold">{{ __('agenda.push.title') }}</span>
            <span class="text-sm text-ink-700" x-show="state === 'off'">{{ __('agenda.push.hint') }}</span>
            <span class="text-sm font-semibold text-success-700" x-show="state === 'on'">{{ __('agenda.push.enabled') }}</span>
            <span class="text-sm text-warning-700" x-show="state === 'denied'">{{ __('agenda.push.denied') }}</span>
            <span class="text-sm text-ink-700" x-show="state === 'ios'">{{ __('agenda.push.ios_install') }}</span>
            <span class="text-sm text-ink-500" x-show="state === 'unsupported'">{{ __('agenda.push.unsupported') }}</span>
            <span class="text-sm text-ink-500" x-show="state === 'unconfigured'">{{ __('agenda.push.not_configured') }}</span>
            <span class="text-sm text-danger-700" x-show="failed">{{ __('agenda.push.error') }}</span>
        </div>
    </div>
    <div class="flex-none">
        <x-ui.button size="sm" x-show="state === 'off'" x-on:click="enable()" x-bind:disabled="busy">{{ __('agenda.push.enable') }}</x-ui.button>
        <x-ui.button size="sm" variant="ghost" x-show="state === 'on'" x-on:click="disable()" x-bind:disabled="busy">{{ __('agenda.push.disable') }}</x-ui.button>
    </div>
</div>
