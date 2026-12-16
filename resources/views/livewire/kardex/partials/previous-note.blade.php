{{-- Nota de la clase anterior que quedó sin calificar (KardexService::previousNotes). Variable: $note (o null). --}}
@if ($note)
    <span class="mt-0.5 flex w-fit items-start gap-1 rounded-md bg-warning-50 px-2 py-0.5 text-xs font-semibold text-warning-700">
        <x-ui.icon name="alert" class="mt-px size-3.5 flex-none" />
        <span>{{ __('kardex.previous_note', ['practice' => $note['practice'], 'reason' => $note['reason']]) }} <span class="font-medium">({{ $note['when'] }} · {{ $note['teacher'] }})</span></span>
    </span>
@endif
