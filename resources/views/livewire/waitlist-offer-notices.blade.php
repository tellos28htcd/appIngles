<div @if ($this->studentId !== null) wire:poll.60s @endif>
    @if ($this->offers->isNotEmpty())
        @php($timezone = auth()->user()?->school?->timezone ?: config('appingles.timezone'))
        <div class="fixed inset-0 z-50 flex items-end justify-center md:items-center md:p-6" role="dialog" aria-modal="true" aria-labelledby="waitlist-offers-title">
            <div class="absolute inset-0 bg-ink-900/45" aria-hidden="true"></div>
            <div x-data x-trap.inert.noscroll="true"
                 class="relative flex w-full flex-col gap-4 overflow-y-auto rounded-t-2xl bg-white px-6 pb-6 pt-7 shadow-pop md:max-w-[520px] md:rounded-2xl">
                <h2 id="waitlist-offers-title" class="flex items-center gap-2 font-display text-h3 font-extrabold text-primary-700">
                    <x-ui.icon name="calendar" class="size-6" />{{ __('agenda.offer.title') }}
                </h2>
                <p class="text-[15px] text-ink-700">{{ __('agenda.offer.body') }}</p>
                <ul class="flex flex-col gap-3">
                    @foreach ($this->offers as $offer)
                        <li wire:key="offer-{{ $offer->id }}" class="flex flex-col gap-3 rounded-lg border border-line bg-surface px-3 py-3">
                            <div>
                                <span class="block text-sm font-semibold text-ink-500 first-letter:uppercase">
                                    {{ \Carbon\CarbonImmutable::parse($offer->date->toDateString())->translatedFormat('l j \d\e F') }} · {{ $offer->slot?->range() }}
                                </span>
                                <span class="font-bold">{{ $offer->placeLabel() }}</span>
                                <span class="block text-sm font-bold text-warning-700">{{ __('agenda.offer.until', ['until' => $offer->offer_expires_at->setTimezone($timezone)->format('H:i')]) }}</span>
                            </div>
                            <div class="flex flex-col-reverse gap-2 md:flex-row md:justify-end">
                                <x-ui.button variant="outline" wire:click="decline({{ $offer->id }})" wire:confirm="{{ __('agenda.offer.confirm_decline') }}">{{ __('agenda.offer.decline') }}</x-ui.button>
                                <x-ui.button variant="success" wire:click="accept({{ $offer->id }})">{{ __('agenda.offer.accept') }}</x-ui.button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
</div>
