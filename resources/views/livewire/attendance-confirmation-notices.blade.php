<div @if ($this->isStudent) wire:poll.60s @endif>
    @if ($this->notices->isNotEmpty() && $decliningId === null)
        <div class="fixed inset-0 z-50 flex items-end justify-center md:items-center md:p-6" role="dialog" aria-modal="true" aria-labelledby="attendance-confirmation-title">
            <div class="absolute inset-0 bg-ink-900/45" aria-hidden="true"></div>
            <div x-data x-trap.inert.noscroll="true" x-on:keydown.escape.window="$wire.later()"
                 class="relative flex max-h-[92dvh] w-full flex-col gap-4 overflow-y-auto rounded-t-2xl bg-white px-6 pb-6 pt-7 shadow-pop md:max-w-[520px] md:rounded-2xl">
                <h2 id="attendance-confirmation-title" class="flex items-center gap-2 font-display text-h3 font-extrabold text-primary-700">
                    <x-ui.icon name="calendar" class="size-6" />{{ __('agenda.confirm.title') }}
                </h2>
                <p class="text-[15px] text-ink-700">{{ __('agenda.confirm.body') }}</p>
                <ul class="flex flex-col gap-3">
                    @foreach ($this->notices as $booking)
                        <li wire:key="confirm-{{ $booking->id }}" class="flex flex-col gap-3 rounded-lg border border-line bg-surface px-3 py-3">
                            <div>
                                <span class="block text-sm font-semibold text-ink-500 first-letter:uppercase">
                                    {{ \Carbon\CarbonImmutable::parse($booking->date->toDateString())->translatedFormat('l j \d\e F') }} · {{ $booking->slot?->range() }}
                                </span>
                                <span class="font-bold">{{ $booking->activityLabel() }} · {{ $booking->placeLabel() }}</span>@if ($booking->teacher) <span class="text-ink-700">· {{ __('agenda.moved.with', ['teacher' => $booking->teacher->panelName()]) }}</span>@endif
                            </div>
                            <div class="flex flex-col-reverse gap-2 md:flex-row md:justify-end">
                                <x-ui.button variant="outline" wire:click="askReason({{ $booking->id }})">{{ __('agenda.confirm.no') }}</x-ui.button>
                                <x-ui.button variant="success" wire:click="confirm({{ $booking->id }})" wire:loading.attr="disabled">{{ __('agenda.confirm.yes') }}</x-ui.button>
                            </div>
                        </li>
                    @endforeach
                </ul>
                <x-ui.button variant="muted" wire:click="later">{{ __('agenda.confirm.later') }}</x-ui.button>
            </div>
        </div>
    @endif

    @if ($this->isStudent)
        <x-ui.modal wire:model="decliningId" size="sm" :title="__('agenda.confirm.reason_title')">
            <p>{{ __('agenda.confirm.reason_body') }}</p>
            <x-ui.select name="reasonId" :label="__('agenda.form.reason')" :options="$reasons" :placeholder="__('students.select')" wire:model="reasonId" required />
            <x-slot:footer>
                <x-ui.button variant="muted" x-on:click="open = null">{{ __('agenda.actions.close') }}</x-ui.button>
                <x-ui.button variant="danger" wire:click="decline" wire:loading.attr="disabled">{{ __('agenda.actions.confirm_cancel') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
