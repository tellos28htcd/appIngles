<?php

namespace App\Http\Controllers;

use App\Actions\Students\GraduationSheet;
use App\Models\Student;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Ficha graduación en PDF: una hoja carta horizontal por nivel y la segunda del nivel 3. */
class StudentGraduationPdfController extends Controller
{
    public function __invoke(Student $student, GraduationSheet $sheet): Response
    {
        Gate::authorize('view', $student);

        // La caché de fuentes va en storage: en el servidor vendor no se escribe.
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);
        $options = new Options(['fontCache' => $cache, 'tempDir' => $cache, 'isRemoteEnabled' => false, 'isPhpEnabled' => false]);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('students.graduation.pdf', [
            'sheet' => $sheet->for($student),
            'photo' => $this->image('local', $student->photo_path),
            'logo' => $this->image('public', $student->school->document_logo_path ?? $student->school->logo_path),
            'brandName' => $student->school->name,
        ])->render(), 'UTF-8');
        $pdf->setPaper('letter', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="ficha-graduacion-'.Str::slug($student->enrollment_number).'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Imagen incrustada en el documento (el PDF no lee archivos ni direcciones). */
    private function image(string $disk, ?string $path): ?string
    {
        if (! $path || ! Storage::disk($disk)->exists($path)) {
            return null;
        }

        return 'data:'.Storage::disk($disk)->mimeType($path).';base64,'.base64_encode(Storage::disk($disk)->get($path));
    }
}
