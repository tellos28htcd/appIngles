<div wire:poll.60s.visible @class(['contents' => $variant === 'badge'])>
    @php($count = $unread > 99 ? '99+' : $unread)
    @if ($variant === 'badge')
        @if ($unread > 0)
            <span class="pointer-events-none absolute -right-1 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-danger-600 px-1 text-[11px] font-bold tabular-nums text-white">
                <span aria-hidden="true">{{ $count }}</span><span class="sr-only">{{ trans_choice('messages.unread', $unread) }}</span>
            </span>
        @endif
    @else
        <a href="{{ route('messages.index') }}" wire:navigate @class([
            'flex h-11 w-full items-center gap-2.5 rounded-md px-3 text-sm font-bold transition focus-visible:outline-none focus-visible:ring-4',
            'text-on-primary/85 hover:bg-on-primary/10 hover:text-on-primary focus-visible:ring-on-primary/40' => $variant === 'brand',
            'text-ink-700 hover:bg-surface-2 focus-visible:ring-primary-200' => $variant !== 'brand',
        ])>
            <x-ui.icon name="mail" class="size-[18px]" />{{ __('messages.link') }}
            @if ($unread > 0)
                <span class="ml-auto flex h-5 min-w-5 items-center justify-center rounded-full bg-danger-600 px-1.5 text-[11px] font-bold tabular-nums text-white">
                    <span aria-hidden="true">{{ $count }}</span><span class="sr-only">{{ trans_choice('messages.unread', $unread) }}</span>
                </span>
            @endif
        </a>
    @endif
</div>
