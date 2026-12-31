<div class="flex flex-col gap-6">
    <x-ui.page-header :title="__('students.graduation.title')" :subtitle="$student->fullName().' · '.$student->enrollment_number">
        <x-slot:actions>
            <a href="{{ route('students.index') }}" wire:navigate
               class="inline-flex h-11 items-center justify-center rounded-md px-4 text-[15px] font-bold text-ink-700 hover:bg-surface-2 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200">
                {{ __('students.actions.back') }}
            </a>
            <a href="{{ route('students.graduation-pdf', $student) }}" download
               class="inline-flex h-11 items-center justify-center gap-2 rounded-md bg-primary-600 px-5 text-[15px] font-bold text-on-primary transition hover:bg-primary-700 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary-200">
                <x-ui.icon name="download" class="size-4" />{{ __('students.graduation.export') }}
            </a>
        </x-slot:actions>
    </x-ui.page-header>

    @include('students.graduation.styles')
    @foreach ($sheet['levels'] as $level => $data)
        <section wire:key="level-{{ $level }}" class="relative overflow-x-auto rounded-xl border border-line bg-white p-3 shadow-xs" aria-label="{{ $data['title'] }}" tabindex="0">
            <div class="mx-auto flex w-max flex-col gap-3" style="zoom: 1.3">
                @include('students.graduation.level', ['level' => $level, 'sheet' => $data, 'general' => $sheet['general']])
                @if ($loop->last)
                    @include('students.graduation.extra', ['extra' => $sheet['extra']])
                @endif
            </div>
        </section>
    @endforeach
</div>
