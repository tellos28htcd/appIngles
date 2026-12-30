<?php

namespace App\Livewire\Students;

use App\Actions\Students\TechnicalSheet;
use App\Models\Student;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Mi aprendizaje → Ficha técnica: datos, horas por mes, avance por libro y clubs del alumno; solo lectura y solo la suya. */
#[Layout('layouts.app')]
class MyTechnicalSheet extends Component
{
    public function mount(): void
    {
        $this->authorize('viewOwnSheet', Student::class);
    }

    public function render(TechnicalSheet $sheet): View
    {
        $student = Student::query()->where('user_id', auth()->id())->first();

        return view('livewire.students.my-technical-sheet', [
            'student' => $student,
            'sheet' => $student ? $sheet->for($student) : null,
        ])->title(__('technical-sheet.title'));
    }
}
