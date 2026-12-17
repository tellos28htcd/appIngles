<div class="flex flex-col gap-6">
    <x-ui.page-header :title="__('messages.title')" :subtitle="__('messages.subtitle', ['months' => \App\Support\StudentInbox::MONTHS])">
        @if ($unread > 0)
            <x-slot:actions>
                <x-ui.button variant="secondary" wire:click="markAllRead">{{ __('messages.mark_all') }}</x-ui.button>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    <section class="flex flex-col overflow-hidden rounded-xl border border-line bg-white shadow-xs">
        @if ($this->messages->isEmpty())
            <x-ui.empty-state icon="mail" :title="__('messages.empty')" :description="__('messages.empty_hint')" />
        @else
            <ul class="divide-y divide-line">
                @foreach ($this->messages as $message)
                    @php($content = \App\Support\StudentInbox::present($message, $timezone))
                    @php($isNew = $message->inbox_read_at === null)
                    <li wire:key="message-{{ $message->id }}" @class(['flex gap-3 px-4 py-4', 'bg-primary-50' => $isNew])>
                        <span @class(['flex size-10 flex-none items-center justify-center rounded-full', 'bg-primary-100 text-primary-700' => $isNew, 'bg-surface text-ink-500' => ! $isNew])>
                            <x-ui.icon :name="$content['icon']" class="size-5" />
                        </span>
                        <div class="flex min-w-0 flex-1 flex-col gap-1">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <h2 @class(['text-base', 'font-bold' => $isNew, 'font-semibold text-ink-700' => ! $isNew])>{{ $content['title'] }}</h2>
                                @if ($isNew)
                                    <x-ui.badge variant="info">{{ __('messages.new') }}</x-ui.badge>
                                @endif
                            </div>
                            <p class="text-sm text-ink-700">{{ $content['body'] }}</p>
                            @foreach ($content['lines'] as $line)
                                <p class="text-sm font-semibold first-letter:uppercase">{{ $line }}</p>
                            @endforeach
                            @if (($answer = $this->answers[$message->id] ?? null) === 'pending')
                                <div class="mt-2 flex flex-col gap-2 sm:flex-row">
                                    <x-ui.button variant="success" x-on:click="$dispatch('attendance-confirm', { bookingId: {{ (int) $message->data['booking_id'] }} })">{{ __('agenda.confirm.yes') }}</x-ui.button>
                                    <x-ui.button variant="outline" x-on:click="$dispatch('attendance-decline', { bookingId: {{ (int) $message->data['booking_id'] }} })">{{ __('agenda.confirm.no') }}</x-ui.button>
                                </div>
                            @elseif ($answer !== null)
                                <p @class(['text-sm font-bold', 'text-success-700' => $answer === 'confirmed', 'text-ink-500' => $answer !== 'confirmed'])>{{ __('messages.answers.'.$answer) }}</p>
                            @endif
                            <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1">
                                <time datetime="{{ $message->created_at->toIso8601String() }}" class="text-xs text-ink-500">{{ $message->created_at->setTimezone($timezone)->translatedFormat('j M Y, H:i') }}</time>
                                @if ($isNew)
                                    <button type="button" wire:click="markRead('{{ $message->id }}')"
                                            class="rounded-md text-sm font-bold text-primary-700 hover:underline focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200">{{ __('messages.mark_read') }}</button>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($this->messages->hasPages())
                <div class="border-t border-line p-4">{{ $this->messages->links('partials.pagination') }}</div>
            @endif
        @endif
    </section>
</div>
