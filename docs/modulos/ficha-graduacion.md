# Módulo: Ficha graduación (Alumnos → Expedientes)

Decisiones del 30-dic-2026. Referencia: Excel "IQN3Fecha_graduacion" (Ver: 20250219). Icono en cada alumno; lo ven los roles que
consultan expedientes de su escuela. Muestra los 3 niveles y se exporta a PDF (carta horizontal, 4 hojas).

- Datos: `App\Actions\Students\GraduationSheet`. Formato (versión, colores, renglones): `config/graduation.php`. Las mismas vistas
  (`resources/views/students/graduation`) sirven para la pantalla y el PDF (dompdf, `StudentGraduationPdfController`).
- **DATE** = fecha de la clase calificada; **MNT** = primeros 4 caracteres de la CURP del teacher; **GRADE** = la letra. Si se
  calificó varias veces, la más reciente. Sin calificar, en blanco.
- **NO** (Worksheet y Written Performance): número de la lección, solo si la actividad está calificada.
- **CP 1-7 / CP 8-14**, Written Performance: solo el texto DIRECT P. / CON. EXP., sin fecha.
- **Experiences**: clubs a los que asistió, por fecha, en los renglones de su tipo (letras de la abreviatura del club): nivel 1, 2, 3 y
  la segunda hoja. Los que no caben no se muestran.
- **DUE DATE** = fin del curso. Mi Instituto → "El fin del curso se cuenta desde la" → *Fecha de inicio* (+ 1 año, ausencias y movimientos
  del plazo).
- **Logo**: Mi Instituto → Identidad visual → "Logo para documentos" (`schools.document_logo_path`); sin él, el logo de la escuela.

## Despliegue
- Dependencia nueva `dompdf/dompdf`: `composer install --no-dev -o`. La caché de fuentes va en `storage/framework/cache/dompdf`.
- Querétaro Norte: elegir "Fecha de inicio" y cargar el logo blanco en Mi Instituto.
