# Módulo: Horas Coordinador

Decisiones del 23-oct-2026.

## Catálogo (Catálogos académicos → Actividades de coordinación)
`coordinator_activities` (base en Plataforma y copia por escuela): nombre, **horas autorizadas al mes (HA)**,
"Se elige teacher", "Ocupa la hora del teacher" y la letra que se ve en el panel. Iniciales: las 13 actividades del
Excel más **Evaluación de Sesión** (2 h). Sin teacher ("Actividad Coordinación"): Programación de Clubs, Elaboración
de club en Canva, Elaboración de clubs, Preparación de junta Mensual y Junta mensual. Todas las demás llevan teacher;
solo **Revisión de Planeaciones** ocupa su hora (letra **R**). **Evaluación de Club** y **Evaluación de Sesión** tienen
HA **por teacher** (2 h al mes cada teacher). Se agregan "Carpetas mensuales de Oscar" y "Reporte mensual CN de Oscar"
(2 h, sin teacher). La tabla HA/HP va en dos columnas (`table_column`), como el Excel; las actividades por teacher
muestran un renglón por teacher del panel (activo, sin Lista de espera, ya ingresado).

## Programación (Teachers → Horas Coordinador)
Calendario del mes igual al de clubs (una cuadrícula por semana, renglones alternos). Arriba, la tabla del catálogo
con **HA** y **HP** (horas programadas en el mes) y el indicador "Todo coincide"; pestañas colapsadas "Resumen por
teacher" y "Resumen por actividad" (mes elegido y mes anterior). Clic en el + de un día y hora: Actividad y Teacher;
opción "Repetir en las semanas siguientes del mes" (se conserva al editar).

Reglas (`App\Actions\Coordination\ScheduleCoordinatorHour`):
- Una actividad del coordinador por hora; no en festivos ni en horas cuyo turno no aplica.
- Si la actividad ocupa la hora del teacher (Revisión de Planeaciones): solo teachers con esa hora libre (horario
  base o "Cubre horas", sin ausencia, club ni otra actividad). Esa hora deja de servir para clases y clubs; en el panel
  se ve su letra en blanco sobre negro (`teacher_availabilities.coordinator_session_id`, sin aula).
- Las que llevan teacher sin ocupar su hora (Evaluación de Sesión, de Club, retroalimentación, registros…): el teacher
  que está trabajando a esa hora (la coordinadora entra a su clase); su hora no cambia ni se ve en el panel.
- Las de planeación de clubs y juntas se programan como "Actividad Coordinación" (sin teacher).
- Las horas del mes de una actividad no pasan de sus HA: al llegar ya no se agregan más; si se pasan (p. ej. al bajar
  las HA) se marcan en rojo.

- La barra de resúmenes queda fija arriba al bajar al calendario (con HP/HA y "Todo coincide"); lo mismo en
  Programación de clubs (clubs y horas del mes).
- Clic en "Evaluación de Club T. …": ventana con los clubs de ese teacher en el mes (fecha · hora · abreviatura); al
  elegir uno se programa la Evaluación de Club con ese teacher en la fecha y hora del club (marca los ya evaluados).
- La Evaluación de Club muestra la abreviatura del club que evalúa (p. ej. C23) en la cuadrícula y en la lista de
  teachers ("MELISSA · C23"), con el color de esa abreviatura en Programación de clubs, en tono pastel.

## Tablas
`coordinator_activities`, `coordinator_sessions` (school_id, coordinator_activity_id, teacher_id nulo, date,
schedule_slot_id, repeats, user_id; único escuela+fecha+hora), `teacher_availabilities.coordinator_session_id`.

## Permisos
Ven y editan: Coordinador académico y Administrador del instituto.

## Horas reservadas del histórico (29-dic-2026)
Los renglones "RESERVADO PARA ACTIVIDAD" del Excel de la agenda (`coordinator_sessions.is_history`) salen en "Actividades de
teachers sin alumnos" del mes, con su observación (`note`). La actividad se reconoce por la observación (Planeación de club, Junta
academica…); lo demás es "Reservado para actividad". No salen en la Agenda, no ocupan la hora del teacher ni cuentan en HA/HP.
