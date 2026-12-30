# Módulo: Ficha técnica (Mi aprendizaje → Ficha técnica)

Decisiones del 29-dic-2026. Referencia: Excel "IQN3 ficha_alumno". Solo lectura; cada alumno ve la suya y se calcula al
consultarla (`App\Actions\Students\TechnicalSheet`, `App\Livewire\Students\MyTechnicalSheet`). Lo que falta en el expediente sale
como "Sin registro" y no impide ver lo demás.

- **Datos**: expediente. Último día de asistencia y días sin venir, de la Agenda. "Días congelados" y "Ausencias" son el mismo
  número (total de días de ausencia). El **día de pago** queda pendiente hasta tener el módulo de pagos.
- **Prácticas por mes**: un renglón por año, del inicio a la expiración. Cada reservación es una hora, clubs incluidos.
  Efectivas = asistió; No asistió = cancelada con un motivo que cuenta como falta; Canceladas = los demás motivos.
- **Fecha proyectada**: inicio + 121, 242 y 363 días + los días de ausencia.
- **Fecha real**: cuando se calificó la presentación final del libro (lección 17, A7).
- **Gestión de tiempo**: (real − proyectada) ÷ 6.76, como en el Excel. Mayor a 0, de retraso; si no, en cumplimiento. Libro sin
  terminar: "En curso" y, si ya pasó la proyectada, el retraso corre hasta hoy.
- **Avance por lección**: verde = terminada; si no, el número de la última actividad. Cuenta hasta la más avanzada calificada; una
  presentación saltada sin calificar sigue faltando. % = actividades hechas ÷ actividades del libro.
- **Línea de tiempo**: avanza cada día con los días por tipo de lección del Excel y se detiene durante las ausencias.
- **Clubs**: lo que debe tomar sale del catálogo (`book_club.hours`). Su asistencia llena primero el libro 1, después el 2 y el 3.
  El total suma los tres libros.
