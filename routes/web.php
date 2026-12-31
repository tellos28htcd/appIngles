<?php

use App\Http\Controllers\Agenda\WaitlistOfferResponseController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\StudentAbsencePrintController;
use App\Http\Controllers\StudentGraduationPdfController;
use App\Http\Controllers\StudentImportTemplateController;
use App\Http\Controllers\StudentPhotoController;
use App\Http\Controllers\TeacherPhotoController;
use App\Livewire\Agenda\AgendaDay;
use App\Livewire\Agenda\MyAgenda;
use App\Livewire\Agenda\WaitlistOfferPage;
use App\Livewire\Audit\AuditLogIndex;
use App\Livewire\Auth\AcceptInvitation;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\ResetPassword;
use App\Livewire\Catalogs\BaseCatalogs;
use App\Livewire\Catalogs\SchoolCatalogs;
use App\Livewire\Catalogs\StudentCatalogs;
use App\Livewire\Dashboard;
use App\Livewire\Guardians\GuardianIndex;
use App\Livewire\Kardex\GradesDay;
use App\Livewire\Kardex\MyKardex;
use App\Livewire\Menu\MenuManager;
use App\Livewire\Messages\MyMessages;
use App\Livewire\Roles\RoleEditor;
use App\Livewire\Roles\RoleIndex;
use App\Livewire\Schools\SchoolEditor;
use App\Livewire\Schools\SchoolIndex;
use App\Livewire\Settings\BankAccountIndex;
use App\Livewire\Settings\ChargeConceptIndex;
use App\Livewire\Settings\ClassroomIndex;
use App\Livewire\Settings\HolidayIndex;
use App\Livewire\Settings\MySchool;
use App\Livewire\Settings\PaymentMethodIndex;
use App\Livewire\Students\MyTechnicalSheet;
use App\Livewire\Students\StudentAcademicSheet;
use App\Livewire\Students\StudentEditor;
use App\Livewire\Students\StudentGraduation;
use App\Livewire\Students\StudentImport;
use App\Livewire\Students\StudentIndex;
use App\Livewire\Students\StudentShow;
use App\Livewire\Teachers\AvailabilityPanel;
use App\Livewire\Teachers\ClubSchedule;
use App\Livewire\Teachers\CoordinatorSchedule;
use App\Livewire\Teachers\TeacherEditor;
use App\Livewire\Teachers\TeacherIncidentIndex;
use App\Livewire\Teachers\TeacherIndex;
use App\Livewire\Teachers\TeacherSchedule;
use App\Livewire\Users\UserEditor;
use App\Livewire\Users\UserIndex;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/inicio');

Route::middleware('guest')->group(function () {
    Route::livewire('/login', Login::class)->name('login');
    Route::livewire('/recuperar-contrasena', ForgotPassword::class)->name('password.request');
});

// Enlaces que llegan por correo: se abren aunque haya otra sesión iniciada (la pantalla ofrece cerrarla).
Route::livewire('/restablecer-contrasena/{token}', ResetPassword::class)->name('password.reset');
Route::livewire('/crear-contrasena/{token}', AcceptInvitation::class)->name('invitation.accept');

// Lugar ofrecido desde la lista de espera (enlace del correo y del push): el token identifica al alumno. Los botones del
// push contestan por POST desde el service worker (sin CSRF; ver bootstrap/app.php).
Route::livewire('/lugar-disponible/{token}', WaitlistOfferPage::class)->name('waitlist-offer.show');
Route::post('/lugar-disponible/{token}/respuesta', WaitlistOfferResponseController::class)
    ->middleware('throttle:20,1')->name('waitlist-offer.respond');

Route::middleware(['auth', 'auth.session', 'active', 'menu.access'])->group(function () {
    Route::livewire('/inicio', Dashboard::class)->name('dashboard');

    Route::livewire('/agenda', AgendaDay::class)->name('agenda.index');
    Route::livewire('/mi-agenda', MyAgenda::class)->name('my-agenda.index');
    Route::livewire('/mi-agenda/clubs', MyAgenda::class)->name('my-agenda.clubs');

    Route::livewire('/kardex/calificaciones', GradesDay::class)->name('kardex.grades');
    Route::livewire('/mi-kardex', MyKardex::class)->name('my-kardex.index');
    Route::livewire('/mi-ficha-tecnica', MyTechnicalSheet::class)->name('my-sheet.index');
    Route::livewire('/mis-mensajes', MyMessages::class)->name('messages.index');

    Route::livewire('/escuelas', SchoolIndex::class)->name('schools.index');
    Route::livewire('/escuelas/nueva', SchoolEditor::class)->name('schools.create');
    Route::livewire('/escuelas/{school}/editar', SchoolEditor::class)->name('schools.edit');

    Route::livewire('/roles', RoleIndex::class)->name('roles.index');
    Route::livewire('/roles/nuevo', RoleEditor::class)->name('roles.create');
    Route::livewire('/roles/{role}/editar', RoleEditor::class)->name('roles.edit');

    Route::livewire('/menu', MenuManager::class)->name('menu.index');

    // Bitácora: Plataforma (todas las escuelas) y Configuración (solo la escuela del usuario).
    Route::livewire('/bitacora', AuditLogIndex::class)->name('audit-logs.index');
    Route::livewire('/configuracion/bitacora', AuditLogIndex::class)->name('school-audit-logs.index');

    Route::livewire('/catalogos-base', BaseCatalogs::class)->name('base-catalogs.index');
    Route::livewire('/configuracion/catalogos', SchoolCatalogs::class)->name('catalogs.index');
    Route::livewire('/configuracion/catalogos-de-alumnos', StudentCatalogs::class)->name('student-catalogs.index');
    Route::livewire('/configuracion/mi-escuela', MySchool::class)->name('my-school.edit');
    Route::livewire('/configuracion/salones', ClassroomIndex::class)->name('classrooms.index');
    Route::livewire('/configuracion/metodos-de-pago', PaymentMethodIndex::class)->name('payment-methods.index');
    Route::livewire('/configuracion/cuentas-bancarias', BankAccountIndex::class)->name('bank-accounts.index');
    Route::livewire('/configuracion/conceptos-de-cobro', ChargeConceptIndex::class)->name('charge-concepts.index');
    Route::livewire('/configuracion/dias-festivos', HolidayIndex::class)->name('holidays.index');

    Route::livewire('/teachers', TeacherIndex::class)->name('teachers.index');
    Route::livewire('/teachers/nuevo', TeacherEditor::class)->name('teachers.create');
    Route::livewire('/teachers/{teacher}/editar', TeacherEditor::class)->name('teachers.edit');
    Route::livewire('/teachers/{teacher}/horario', TeacherSchedule::class)->name('teachers.schedule');
    Route::livewire('/disponibilidad-de-horarios', AvailabilityPanel::class)->name('availability.index');
    Route::livewire('/incidencias-de-teachers', TeacherIncidentIndex::class)->name('teacher-incidents.index');
    Route::livewire('/programacion-de-clubs', ClubSchedule::class)->name('clubs.schedule');
    Route::livewire('/horas-coordinador', CoordinatorSchedule::class)->name('coordinator.schedule');

    Route::livewire('/alumnos', StudentIndex::class)->name('students.index');
    Route::livewire('/alumnos/nuevo', StudentEditor::class)->name('students.create');
    Route::livewire('/alumnos/importar', StudentImport::class)->name('students.import');
    Route::get('/alumnos/plantilla', StudentImportTemplateController::class)->name('students.template');
    Route::livewire('/alumnos/{student}', StudentShow::class)->name('students.show');
    Route::livewire('/alumnos/{student}/ficha-graduacion', StudentGraduation::class)->name('students.graduation');
    Route::get('/alumnos/{student}/ficha-graduacion/pdf', StudentGraduationPdfController::class)->name('students.graduation-pdf');
    Route::livewire('/alumnos/{student}/ficha-academica', StudentAcademicSheet::class)->name('students.academic-sheet');
    Route::livewire('/alumnos/{student}/editar', StudentEditor::class)->name('students.edit');
    Route::get('/alumnos/{student}/ausencias/{absence}/imprimir', StudentAbsencePrintController::class)->name('students.absence-print');
    Route::livewire('/tutores', GuardianIndex::class)->name('guardians.index');

    Route::livewire('/usuarios', UserIndex::class)->name('users.index');
    Route::livewire('/usuarios/nuevo', UserEditor::class)->name('users.create');
    Route::livewire('/usuarios/{user}/editar', UserEditor::class)->name('users.edit');
});

// Foto privada del alumno: la ve quien consulta su expediente y el propio alumno.
Route::get('/fotos/alumnos/{student}', StudentPhotoController::class)
    ->middleware(['auth', 'auth.session', 'active'])
    ->name('student-photos.show');

// Foto privada del teacher: la ve quien lo administra y el propio teacher (fuera del control por menú).
Route::get('/fotos/teachers/{teacher}', TeacherPhotoController::class)
    ->middleware(['auth', 'auth.session', 'active'])
    ->name('teacher-photos.show');

Route::post('/logout', LogoutController::class)->middleware('auth')->name('logout');
