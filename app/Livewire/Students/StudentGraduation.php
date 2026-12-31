<?php

namespace App\Livewire\Students;

use App\Actions\Students\GraduationSheet;
use App\Models\Student;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Alumnos → Expedientes → Ficha graduación: los formatos de los 3 niveles del alumno, solo lectura. */
#[Layout('layouts.app')]
class StudentGraduation extends Component
{
    #[Locked]
    public int $studentId;

    public function mount(Student $student): void
    {
        $this->studentId = $student->id;
    }

    public function render(GraduationSheet $sheet): View
    {
        $student = Student::findOrFail($this->studentId);
        $this->authorize('view', $student);

        return view('livewire.students.graduation', [
            'student' => $student,
            'sheet' => $sheet->for($student),
            'photo' => $student->hasPhoto() ? route('student-photos.show', $student) : null,
            'logo' => $student->school->documentLogoImage(),
            'brandName' => $student->school->name,
        ])->title(__('students.graduation.title'));
    }
}
