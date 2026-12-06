@php($booking = $this->booking)
@php($timezone = $booking ? (\App\Models\School::withoutGlobalScopes()->find($booking->school_id)?->timezone ?: config('appingles.timezone')) : config('appingles.timezone'))
<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-1.5">
        <h1 class="text-[26px] font-extrabold tracking-tight md:text-[34px]">{{ __('agenda.offer.title') }}</h1>
    </div>

    @if ($answer !== null)
        <div role="status" @class([
            'rounded-lg border px-4 py-3 text-[15px] font-semibold',
            'border-success-200 bg-success-50 text-success-700' => $answer === 'accepted',
            'border-line bg-surface text-ink-700' => $answer !== 'accepted',
        ])>
            {{ __('agenda.offer.'.$answer) }}
        </div>
    @elseif ($booking === null)
        <div role="status" class="rounded-lg border border-line bg-surface px-4 py-3 text-[15px] text-ink-700">{{ __('agenda.offer.not_found') }}</div>
    @else
        <p class="text-[15px] text-ink-700">{{ __('agenda.offer.body') }}</p>
        <div class="rounded-lg border border-line bg-surface px-4 py-3">
            <span class="block text-sm font-semibold text-ink-500 first-letter:uppercase">
                {{ \Carbon\CarbonImmutable::parse($booking->date->toDateString())->translatedFormat('l j \d\e F') }} · {{ $booking->slot?->range() }}
            </span>
            <span class="font-bold">{{ $booking->placeLabel() }}</span>
        </div>
        <p class="text-[15px] font-bold text-warning-700">{{ __('agenda.offer.until', ['until' => $booking->offer_expires_at->setTimezone($timezone)->format('H:i')]) }}</p>
        <div class="flex flex-col gap-2.5 md:flex-row">
            <x-ui.button variant="success" size="lg" class="w-full md:flex-1" wire:click="accept">{{ __('agenda.offer.accept') }}</x-ui.button>
            <x-ui.button variant="outline" size="lg" class="w-full md:flex-1" wire:click="decline" wire:confirm="{{ __('agenda.offer.confirm_decline') }}">{{ __('agenda.offer.decline') }}</x-ui.button>
        </div>
    @endif
</div>
