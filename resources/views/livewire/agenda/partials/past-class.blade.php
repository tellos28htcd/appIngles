{{-- Clase que ya pasó (histórico): la actividad se elige a mano y, si se quiere, el teacher que la dio. Variable: $past
     (AgendaDay::pastData). --}}
@if ($past['hours'] !== [])
    <div class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-4">
        <p class="text-sm text-ink-700"><span class="font-bold">{{ __('agenda.past.title') }}</span> {{ __('agenda.past.hint') }}</p>
        @if (collect($past['hours'])->contains('by_book', true) && count($past['books']) > 1)
            <div class="flex flex-col gap-2">
                <label for="past-book" class="text-sm font-semibold text-ink-900">{{ __('agenda.past.book') }}</label>
                <select id="past-book" wire:change="$set('pastBook', $event.target.value)"
                        class="h-11 w-full rounded-md border-[1.5px] border-line-strong bg-white px-3 text-base focus:border-primary-500 focus:outline-none focus:ring-4 focus:ring-primary-100">
                    @foreach ($past['books'] as $id => $name)
                        <option value="{{ $id }}" @selected((string) $id === $past['book'])>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @foreach ($past['hours'] as $hour)
            @if ($hour['needs_step'] || $hour['teachers'] !== [])
                <div wire:key="past-{{ $hour['slot']->id }}-{{ $past['book'] }}-{{ $hour['by_book'] ? 'practice' : 'other' }}" class="grid gap-3 sm:grid-cols-2">
                    @if ($hour['needs_step'])
                        <x-ui.select :name="'pastSteps.'.$hour['slot']->id" :label="__('agenda.past.activity', ['hour' => substr((string) $hour['slot']->starts_at, 0, 5)])" :options="$hour['steps']"
                                     :placeholder="__('agenda.past.choose_activity')" wire:model="pastSteps.{{ $hour['slot']->id }}" />
                    @endif
                    @if ($hour['teachers'] !== [])
                        <x-ui.select :name="'pastTeachers.'.$hour['slot']->id" :label="__('agenda.past.teacher', ['hour' => substr((string) $hour['slot']->starts_at, 0, 5)])" :options="$hour['teachers']"
                                     :placeholder="__('agenda.past.any_teacher')" wire:model="pastTeachers.{{ $hour['slot']->id }}" />
                    @endif
                </div>
            @endif
        @endforeach
    </div>
@endif
