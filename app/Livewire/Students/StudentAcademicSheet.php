<?php

namespace App\Livewire\Students;

use App\Actions\Students\AcademicSheet;
use App\Models\Student;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Alumnos → Expedientes → Ficha Académica: expediente, avance e indicadores del alumno, solo lectura. */
#[Layout('layouts.app')]
class StudentAcademicSheet extends Component
{
    #[Locked]
    public int $studentId;

    public function mount(Student $student): void
    {
        $this->studentId = $student->id;
    }

    public function render(AcademicSheet $sheet): View
    {
        $student = Student::findOrFail($this->studentId);
        $this->authorize('view', $student);

        return view('livewire.students.academic-sheet', [
            'student' => $student,
            'sheet' => $sheet->for($student),
            'canViewPayments' => auth()->user()->can('viewPayments', $student),
        ])->title(__('academic-sheet.title'));
    }
}
