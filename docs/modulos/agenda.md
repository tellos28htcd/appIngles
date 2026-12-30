# Agenda (fase 1)

Reservación de horas de **práctica** y **club**, presenciales o en línea. Las hacen
recepción (Agenda) y el alumno (Mi aprendizaje → Agendar clase / Agendar club).

## Pantallas

| Pantalla | Ruta | Quién |
|---|---|---|
| Agenda del día | `/agenda` (`agenda.index`) | Roles con la opción "Agenda". Los teachers solo consultan. |
| Mi agenda | `/mi-agenda` (`my-agenda.index`) | Alumno ligado a su usuario. |
| Agendar club | `/mi-agenda/clubs` (`my-agenda.clubs`) | Igual que Mi agenda, pero solo muestra clubs. |

- **Calendario semanal** (en Agenda y en Mi agenda): horas × días, como Programación de clubs. Cada celda muestra los lugares libres/cupo de práctica presencial, en línea y de cada club (abreviatura), "Lista de espera" o "Lleno". Clic en la celda: agendar en ese día y hora. En Agenda, clic en el día: su listado.
- **Agenda del día:** las reservaciones se agrupan por hora y se ordenan por aula → teacher → alumno, con su actividad (LLA) o club.
  - Recepción agenda: elige al alumno y una opción; el aula la asigna el sistema.
  - Desde aquí se marca la asistencia, se cancela con motivo y se pasa a un aula al alumno de la lista de espera cuando se libera un lugar ("Lugares liberados").
  - **Nueva reservación** (26-nov-2026): 1) Presencial o En línea; 2) **Reservación** (Práctica y Club) o **Especial** (Mentoría especial, Entrega de material y Presentación: 1 a 1 o en el club); 3) la opción de cada hora. Se pueden elegir horas de los dos grupos; cada botón muestra cuántas lleva. El alumno en "Especial" solo ve que se pide en Recepción.
  - **Lugar ofrecido con aceptación** (5-dic-2026; reemplaza el pase automático del 26-nov): al cancelar (o cambiar a club) y liberarse un lugar, al primero de la lista de espera de esa hora (en el orden en que reservaron, hasta los minutos de Mi Instituto antes de la clase, `rebalance_cutoff_minutes`; 22-dic-2026) se le **aparta** un aula: queda en el aula pero sin confirmar ("Lugar ofrecido · vence HH:MM" en la Agenda y en Mi agenda; evento "offered").
    - Tiene los minutos de Mi Instituto ("Minutos para aceptar el lugar de la lista de espera", 10 por omisión, máximo 10; nunca más allá del fin de la clase) para contestar **Sí, la tomo** / **No la tomo**.
    - Acepta: queda reservado (evento "accepted"). Rechaza o no contesta a tiempo: su reservación se cancela (motivo de cancelación del alumno; eventos "offer_declined" / "offer_expired") y el lugar se le ofrece al siguiente de la lista.
    - Pasado ese momento ya no se ofrece solo a nadie (tampoco al cancelar): el lugar sale en "Lugares liberados" de la Agenda, de práctica o de club, y Recepción pasa al alumno a mano.
    - Fuera del horario de la escuela (antes de la primera hora del panel del día o después de la última) la oferta espera: el aviso sale a la primera hora del panel y desde ahí corren los minutos (evita que de noche se cancele la lista en cadena).
    - Avisos: **push** al celular (PWA, si activó "Avisos en este celular" en Mi agenda; con botones Sí/No en Android), **correo** con el enlace `/lugar-disponible/{token}` (el token identifica al alumno, sin iniciar sesión) y **ventana en el sistema** (revisa cada minuto). Sin cuenta: solo correo.
    - La tarea `agenda:waitlist-offers` (cada minuto, requiere el cron de `schedule:run`) avisa las ofertas que abren y vence las no contestadas.
    - Recepción/Administración: pasar a un alumno a mano ("Lugares liberados", "Pasar el lugar") sigue siendo directo, sin oferta.
  - En el encabezado de cada hora, junto a la carga de cada aula, salen **en amarillo** los teachers disponibles a esa hora que aún no tienen alumnos (26-nov-2026).
- **Mi agenda:** el alumno elige un día (hoy + 6), ve los lugares disponibles y reserva.
  - Ve sus próximas reservaciones con su aula, aula virtual o lista de espera, y la actividad que le toca.
  - Puede cancelar una reservación; el motivo queda como "Aviso para cancelar".

## Mi Instituto → Operación

| Campo | Uso |
|---|---|
| Cupo de alumnos por sesión | Cupo de cada aula en práctica. Si el aula tiene menos cupo, se usa el del aula. |

**Reglas de la agenda** (16-dic-2026; antes fijas en el código; `School::AGENDA_RULES`). Si otra parte de este documento
menciona uno de estos valores como fijo, manda Mi Instituto:

| Campo | Omisión | Uso |
|---|---|---|
| Alumnos por sesión en línea (`online_capacity`) | 3 | Cupo de práctica de cada aula virtual y de un aula física solo con alumnos en línea, sin pasar la capacidad del aula. Vacío: la capacidad del aula (en una física, los en línea de la híbrida). |
| Alumnos por sesión híbrida, total (`hybrid_capacity`) | 3 | Presenciales y en línea juntos, sin pasar el cupo por sesión. |
| Alumnos en línea en sesión híbrida (`hybrid_max_online`) | 2 | No más que el total de la híbrida. |
| Minutos antes de la práctica para dejar de mover alumnos (`rebalance_cutoff_minutes`) | 3 | Rebalanceo y abrir lugar (0 a 60). |
| Mentorías especiales por semana (`mentoring_per_week`) | 3 | Por alumno, de lunes a domingo. |
| Mentorías y entregas de material a la misma hora (`special_per_slot`) | 2 | En todo el instituto, de cada tipo. |
| Alumnos por aula en mentoría especial, presencial / en línea (`mentoring_capacity`, `online_mentoring_capacity`) | 2 / 2 | El aula queda solo para mentoría. |
| Alumnos por aula en presentación 1 a 1 en línea (`online_presentation_capacity`) | 1 | La presencial es siempre de 1. |
| Presentaciones por club, presencial / en línea (`club_presentation_capacity`, `online_club_presentation_capacity`) | 1 / 1 | Alumnos que presentan en un mismo club. |
| Aulas físicas en línea por hora (`hybrid_rooms_per_hour`, 21-dic-2026) | 2 | Aulas físicas que pueden tener alumnos en línea a la misma hora (práctica, mentoría y presentación 1 a 1; no clubs). Vacío: sin máximo. |
| Aulas home office en línea por hora (`virtual_rooms_per_hour`, 21-dic-2026) | 1 | Aulas virtuales en uso a la misma hora, solo con teacher en el panel (no clubs). Vacío: sin máximo. |
| Alumnos por aula en pronunciación (`pronunciation_capacity`, 21-dic-2026) | 2 | Actividades 1P, 2P y SP (números 2, 5 y 7) juntas; los demás lugares son para otras actividades. Vacío: sin máximo. |
| Mentoría Actividad A3 (`mentoring_activity_capacity`, 22-dic-2026) | 2 | Alumnos por aula (física o virtual) con la actividad A3 (M, número 3) de la ruta; los demás lugares son para otras actividades. No es la mentoría especial. Vacío: sin máximo. |
| Días posteriores en que puede agendar el alumno (`booking_days_ahead`, 21-dic-2026) | 1 | Días naturales; aplica a "Día anterior" (desde mañana) y a "A cualquier hora" (desde hoy). Recepción no tiene este límite. Máximo 14. |
| Días de solicitud de ausencia (`absence_max_days`, 21-dic-2026) | 60 | Por alumno en cada ciclo del programa (expediente e impresión). |
| La presentación 1 a 1 presencial / en línea cuenta para el máximo de horas (`presentation_counts_as_practice`, `online_presentation_counts_as_practice`) | Sí / Sí | Máximo de horas por día del alumno. |
| La presentación en club presencial / en línea cuenta para el máximo de club (`club_presentation_counts_as_club`, `online_club_presentation_counts_as_club`) | Sí / Sí | Máximo de clubs por día. |

Los máximos por hora y por aula se revisan en `RoomBalancer` (`excess`), así que aplican al agendar, al mover a mano, al
abrir lugar, al equilibrar y en la lista de espera. Si una hora ya los pasaba, no se saca a nadie: ningún movimiento la
empeora y el equilibrio la corrige primero.

El cupo de clubs (presenciales y en línea) es la **capacidad de cada aula** en Configuración →
Aulas (sin capacidad, el cupo por sesión). Se ofrecen todas las aulas virtuales con teacher programado a esa hora.
(Los campos "Cupo de alumnos por club", "Alumnos por aula virtual" y "Aulas virtuales por horario" se quitaron el
18-nov-2026.)

## Reglas

- **Semana armada:** solo se reserva en semanas ya armadas en el panel de disponibilidad.
- **Horas futuras:** solo se reservan horas que todavía no empiezan, en la zona horaria de la escuela.
- **Práctica presencial:**
  - Se ofrecen las horas del panel con aula, sin club ni actividad de coordinación, y sin la columna "Lista de espera".
  - El aula la asigna el **balanceo por pesos** (ver abajo): la de menor carga entre las que aceptan al alumno.
  - Si todas están llenas y "Agendar en lista de espera" está activo, el alumno entra a la **lista de espera** y lo ve así en Mi agenda.
- **Práctica en línea:** al aula física (híbrida) o virtual ya abierta de menor carga; un aula virtual vacía solo se usa si ya
  no cabe en esas (16-dic-2026; ver "Balanceo por pesos"). Llena, entra a la **lista de espera** igual que la presencial.
- **Club:**
  - Se ofrecen los clubs programados.
  - El nivel del alumno debe estar en la abreviatura del club.
  - En el primer libro, el alumno debe ir en la lección mínima para clubs o más adelante.
  - Cupo: la capacidad del aula del club (física o virtual).
- **Dos horas a la vez** (19-nov-2026; ajustado 23-nov): con el botón "Nueva reservación" (recepción) se ven todas
  las horas del día y se marcan **hasta 2 opciones de horas distintas**; con clic en una celda del calendario solo sale esa hora (otra opción de la misma hora reemplaza a la
  anterior). Se reservan juntas: si una no se puede, no se reserva ninguna. Botones: Reservar blanco y Cerrar gris claro.
- **Tipos de reservación** (23-nov-2026; `BookingKind`). En "Nueva reservación" primero se elige **Presencial / En
  línea** y luego el tipo:

  | Tipo | Quién | Lugar | Peso | En línea | Límite | Kardex |
  |---|---|---|---|---|---|---|
  | Práctica | Recepción y alumno | Aula de práctica (balanceo) | Sí | Sí | Horas por día | A/B/C o F, mueve la ruta |
  | Club | Recepción y alumno | Club programado | — | Si el club es en línea | Clubs por día | F |
  | Mentoría especial | Recepción | Un aula **solo para mentoría** (sin prácticas ni otros tipos), hasta "Alumnos por aula en mentoría especial" de Mi Instituto (normalmente 1); con cupo, se junta en la que ya es de mentoría | 0 (no se muestra) | Sí | Horas por día y **3 por semana** | No se califica |
  | Entrega de material | Recepción | Un aula **solo para entrega de material**, hasta "Alumnos por aula en entrega de material" de Mi Instituto (normalmente 1) | 0 | **No** | Horas por día | No se califica |
  | Presentación 1 a 1 | Recepción, **solo cuando le toca su A7** (lecciones 15 y 17) o tiene una pendiente | Un aula **vacía** que queda solo para el alumno (con su teacher) | 0 | Sí | Horas por día | A/B/C, es su actividad de la ruta |
  | Presentación en club | Recepción, igual que la 1 a 1 | Un lugar del club de esa hora (sin revisar nivel) | — | Si el club es en línea | Clubs por día; **una sola presentación por club** | A/B/C, es su actividad de la ruta |
- **Quién reserva:** recepción siempre puede. El alumno (si "Reservaciones del alumno" no está en "No permitir"):
  - Solo **Práctica y Club**; los demás tipos los pide en Recepción.
  - Días según Mi Instituto (5-dic-2026): **"Día anterior"** = a partir del día siguiente (el mismo día, mensaje de que lo haga con Recepción); **"A cualquier hora del día"** = **hoy y mañana** (otro día, con Recepción). Mi agenda muestra la regla que aplica.
  - Con clic en una celda, esa hora; con su botón **"+ Nueva reservación"**, elige el día y hasta 2 horas.
  - Su calendario no muestra números de cupo; lo lleno sale en tono tenue; puede entrar a lista de espera.
  - **Mis reservaciones** (5-dic-2026): tabla como la de Recepción (por día; hora, aula y modalidad, teacher, actividad, estado), cada renglón con el color de su aula.
- **Botón de calificaciones** (5-dic-2026): en la Agenda y en Calificaciones, en verde con el texto **"Calificado"** cuando la reservación ya tiene al menos una calificación.
  - Cancela con un **motivo de su menú** (catálogo Motivos de cancelación, casilla "Lo puede elegir el alumno"; no
    cuentan como falta ni asistencia): Por mas tiempo en el trabajo, Por viaje de trabajo, Por estudio, Por enfermedad,
    Por accidente, Por trafico, Por vacaciones, Otra.
  - Arriba ve "Tu siguiente actividad" en grande; ya no ve "Puedes reservar hasta 2 h por día" (Recepción sí).
- **Teacher en la Agenda:** solo ve el listado del día con **sus** reservaciones (sin calendario ni filtro de teacher).
- **Botón "Calificaciones"** en cada reservación de Práctica, Club o Presentación (Teacher, Recepción, Coordinador y
  Administrador): abre la ventana de Kardex → Calificaciones sin salir de la Agenda.
- **Por día:**
  - No se permiten dos reservaciones a la misma hora.
  - Se respetan el máximo de prácticas y el máximo de clubs por día de Mi Instituto.
  - **Horas por día según la asistencia de sus últimas 3 prácticas** (1-dic-2026; antes, últimos 7 días con 0.8): asistió ÷ (asistió + faltó), contando solo prácticas con "Asistió" o canceladas con un motivo que cuenta como asistencia o falta (las cancelaciones con aviso y las no marcadas no entran):
    - 60% o menos (asistió a 1 o a ninguna de las 3): 1 hora.
    - Más (2 o 3 de 3), o alumno sin historial: 2 horas.
    - Solo cuentan las prácticas (práctica, mentoría, entrega de material y presentación 1 a 1); **los clubs no cuentan** (su único tope es el máximo de clubs por día de Mi Instituto, si se llena).
  - **Caso especial** (expediente, 25-nov-2026): "Máximo de horas de práctica" por día (1–12; lo captura quien edita el expediente). Si tiene número, reemplaza la regla de 2/1 horas y el máximo de Mi Instituto; en "Nueva reservación" se eligen a la vez hasta ese número.
- **Presentaciones de la ruta** (25-nov-2026): ver docs/modulos/kardex.md. Cuando la siguiente actividad es presentación, la práctica sale deshabilitada ("Le toca su presentación …") y se agenda como Presentación (1 a 1 presencial o en línea, o en el club de la hora), que lleva esa actividad. En "Nueva reservación" Recepción puede **"Dejar pendiente y continuar"**. El alumno ve el aviso en Agendar y en Mi avance.
- **Actividad (LLA):**
  - Cada práctica lleva la actividad siguiente de la ruta de avance (`App\Support\ProgressPath`): libros por nivel → lecciones en su orden → actividades 1–7 (8 en Check Points).
  - Parte de la última práctica reservada; si no hay, del punto de inicio de la ficha de inscripción.
  - La 2.ª hora del día toma la actividad que sigue.
- **Motivos de cancelación:** catálogo con base en Plataforma y copia por escuela (Configuración → Catálogos académicos → Motivos de cancelación). Cada motivo dice si cuenta como asistencia, como falta o no cuenta. Base: No se presentó (falta), Aviso para cancelar (no cuenta), No terminó la actividad y Asistió, decidió cancelar (asistencia). Cuando el alumno cancela él mismo elige uno de los marcados "Lo puede elegir el alumno".

- **Historial:** todo movimiento (reservó, entró a lista de espera, pasó a aula, canceló, asistencia) se guarda en `booking_events` con usuario y hora.

## Tablas

- `bookings`: escuela, alumno, fecha, hora, tipo y modalidad.
  - Lugar: celda del panel o club, teacher, aula, aula virtual o lista de espera.
  - Estado, motivo de cancelación y actividad (libro, lección, número).
  - Si la agendó recepción y quién la hizo.
- `booking_events`: historial de movimientos.

## Pendiente

- Significado de los valores AxU = 0 del catálogo de avance.
- Factor de proyección para la 2.ª hora.
- Límite de tiempo para cancelar.
- Calificaciones y avance del Kardex: ver docs/modulos/kardex.md.
- Mover las reservaciones al teacher que cubre (RN-28).

## Ajustes (nov-2026)

- **Práctica** (antes "Asesoría"): al elegir la hora se escoge **Presencial** o **En línea**; las opciones son botones (Tab para recorrer, Enter para elegir).
- **En línea / híbrida (reemplazado por "Balanceo por pesos": ahora primero híbrida y luego virtual):** primero un aula virtual del catálogo de Aulas (las marcadas "Virtual" sin club en línea ni reserva a esa hora), cada una con su capacidad de lugares. Llenas (o si la escuela tiene 0 aulas virtuales), el alumno entra en línea a la clase de un teacher presencial con lugar ("Aula X (híbrida, en línea)") y ocupa un lugar del cupo por sesión de esa aula. El calendario muestra cuántos van presencial y cuántos en línea.
- **Tolerancia:** **Recepción y el Administrador** agendan mientras la clase no termine (p. ej. el alumno ya está en la clase de las 10 y a las 10:40 no estaba en la agenda; 25-nov-2026); el resto del personal, hasta 10 minutos después de que empezó; el alumno solo antes de que empiece.
- **Portal del alumno:** una sola opción "Agendar" (prácticas y clubs). "Agendar club" queda desactivada en el menú (su código se conserva).
- **Ventanas:** todas las ventanas de captura se mueven arrastrando su título.
- **Listado del día:** letra más grande; filtros por hora, aula, teacher y alumno (este muestra solo las sesiones del día de ese alumno; se recuerdan en la sesión); cada renglón con el color tenue de su aula (como en el panel).
- **Cambiar reservación** (solo recepción; botón "Cambiar" o clic en el alumno): otra aula disponible a esa hora (con lugar; el teacher es el que da clase en esa aula según el panel; en aula virtual, el que la atiende) y/o pasar el lugar a otro alumno (no puede tener esa hora; respeta su límite por día; se recalcula su actividad). En clubs solo se cambia el alumno. Queda en el historial ("changed").
  - **Presencial ↔ en línea** (19-nov-2026): la sección "Cambiar presencial / en línea o actividad" muestra la modalidad
    actual ("Ahora: Presencial") y la otra opción de esa hora con lugar, para corregir cuando el alumno o recepción
    eligieron por error. Solo **Recepción y el Administrador de la escuela** (`BookingPolicy::changeActivity`).
- **Lista de espera (aula de espera):** cuando presencial y en línea se llenan, se ofrece "Lista de espera" si el panel tiene a esa hora la columna "Lista de espera" (su aula, p. ej. Aula 9), aunque "Agendar en lista de espera" de Mi Instituto esté apagado.
- **Pasar el lugar:** en "Cambiar reservación" solo se puede pasar a un alumno de la lista de espera de ese día y hora; la reservación del alumno que sale se cancela con el motivo elegido (por omisión el que cuenta como falta) y el de la lista toma su aula y teacher.
- **Cambiar actividad:** en "Cambiar reservación" se elige otra opción de la misma hora con lugar (club ↔ práctica, presencial ↔ en línea); el alumno se vuelve a acomodar y libera su lugar anterior.
- **Corregir alumno:** si se reservó al alumno equivocado, se busca y elige el correcto (con sus validaciones). Pasar el lugar a la lista de espera se conserva.
- **Asistencia por error:** doble clic en "Asistió" regresa la reservación a "Reservada".
- "En línea" se muestra en morado en el listado; "+ Nueva reservación" es un botón flotante siempre visible.
- **Listado compacto (nov-2026):** cada renglón en una línea. Sin botones "Cambiar" ni "Asistió": clic en el **aula** o en el **alumno** abre "Cambiar reservación"; clic en **Reservada** marca Asistió; doble clic en **Asistió** regresa a Reservada. Solo queda "Cancelar".
- **Lista de espera (arriba, en la leyenda):** clic en "Lista de espera" muestra los alumnos en lista de espera del día elegido, con fecha y hora.
- **Teacher capacitado** (28-dic-2026): en la ficha del teacher (Panel de disponibilidad), "Capacitado Presencial" y "Capacitado en línea" (encendidos al inicio). Todo lo que usa un aula de práctica (práctica, mentoría especial, entrega de material y presentación 1 a 1) solo se acomoda con un teacher capacitado en esa modalidad; un aula híbrida, con uno capacitado en las dos. Aplica al agendar, lista de espera, reponer, cambiar de aula a mano y balanceo. Sin teacher capacitado con lugar: lista de espera o sin lugar. Al apagarlo, lo ya reservado no se cancela: el día de la clase la revisión de cada minuto lo pasa con un teacher capacitado si cabe. Los clubs no cambian (su teacher se elige en Programación de clubs).
- **Teachers excluidos:** las prácticas no se acomodan con los teachers que el alumno excluyó en su expediente (hasta 3); ver docs/modulos/alumnos.md.
- **Coordinador ocupado:** a la fecha y hora de **cualquier** actividad de Horas Coordinador (evaluación de club o de sesión, carpetas, juntas…; 1-dic-2026), los teachers con cargo de Coordinador académico no reciben alumnos: sus lugares no cuentan en el calendario, ni al reservar, ni para aula virtual o híbrida, ni en "Cambiar". En la actividad de coordinación (sin teacher) se ve el nombre del coordinador.
- **Reacomodo al cambiar el panel** (1-dic-2026): al guardar o quitar una incidencia del teacher, programar Horas Coordinador o un club, o cambiar el aula de una hora en el panel, las reservaciones de una hora que el teacher ya no da pasan solas a otra aula con lugar a esa hora (o a la lista de espera), con aviso al alumno y evento "Cambió de aula (su teacher ya no da esa hora)"; si solo cambió el aula, la reservación la sigue. Solo horas que no han terminado.
- **Reponer al cancelar** (1-dic-2026; ampliado 16-dic-2026): solo Recepción y solo prácticas (también en lista de espera). Se repone una hora
  por cada práctica que se cancela, en la misma modalidad. Al activarlo propone **el día siguiente a la misma hora** o la siguiente con lugar
  (si ese día no hay, el que sigue, hasta una semana); se puede cambiar al mismo día o a otro. Respeta el límite de prácticas por día del
  alumno. **Teacher opcional**: vacío, se acomoda como cualquier reservación (balanceo); elegido (el mismo u otro con lugar), queda con él
  (`bookings.keeps_teacher`: el balanceo no la mueve). Evento "Reposición". Si alguna no se puede reponer, no se cancela nada.
- **Cambio de horario** (1-dic-2026): en "Cambiar reservación" de una práctica, el campo Hora la pasa a otra hora del mismo día: conserva su actividad y modalidad, se acomoda en un aula con lugar (o la lista de espera) y su lugar anterior queda libre (pasa el de la lista de espera). Evento "Cambió de hora".
- **Club en línea:** sus lugares son el "Cupo máximo para club en línea" de Mi Instituto; vacío, el cupo del aula virtual.

## Balanceo por pesos (nov-2026)

- **Pesos newton:** Catálogos académicos → pestaña "Pesos newton". **Tabla general** (como el Excel del instituto): renglón por lección (Lesson 1–7, Check Point C1 (15), Verb in context 1 (16), Lesson 8–14, Check Point C2 (17), Verb in context 2 (18)) × actividades 1–7 (BA, 1P, M, WS, 2P, WP, SP), con T Min (suma de los pesos) y T Hrs (÷ 60). Lo que se cambia aplica a esa lección en los 3 libros. Oscuro = la actividad no se hace en esa lección (según el catálogo de Prácticas). Se guarda en `lessons.activity_weights`. Valores (nov-2026): Lesson BA 4, 1P 7, M 10, WS 9, 2P 15, WP 11, SP 18; Check Point BA 6, M 11, WP 180, SP 50; Verb in context M 7, WP 6, SP 9.
- **Ruta de avance = catálogo de Prácticas** (Excel `Cat_Practicas.xlsx`, tabla `practices`): 336 prácticas (3 libros) con libro, lección, actividad, **orden**, puntos acumulados y nombre propio (A6 del Check Point: DIRECT P. / CON. EXP.). La práctica que sigue se asigna por el **orden**: el Check Point se abre (A1 BA, A3 M), sigue todo el Verb in context (A3 M, A6 WP, A7 SP) y se cierra (A6 DIRECT P./CON. EXP., A7 SP). Sin avance, el alumno empieza en el orden 1 (o en el punto de inicio de su ficha, si lo tiene); la 2.ª práctica del día toma el orden siguiente. El avance es lo más adelantado entre lo calificado en el Kardex y la última práctica reservada (no cancelada ni sin calificación). Nombre de la práctica: `L1-L1-A2-1P`, `L1-CP1-A6-DIRECT P.`, `L1-VIC1-A3-M` (en el listado del día sin la palabra "Práctica"). Se consulta en Catálogos académicos → Prácticas.
- **Carga de un teacher** = suma de los pesos de las actividades de sus alumnos a esa hora, cada una con el peso de **la lección del alumno** (sin pesos, cuenta 1 por alumno). Se busca que las cargas queden parejas (alrededor del promedio).
- **Aulas:**
  - El aula audiovisual (marcada para clubs) nunca recibe prácticas mientras tenga esa marca.
  - Física solo presencial: el cupo por sesión de Mi Instituto.
  - Física híbrida (con alumnos en línea): máximo 3 (sin pasar el cupo por sesión) y a lo más 2 en línea.
  - **Física solo con alumnos en línea** (16-dic-2026): usa "Alumnos por sesión en línea" (3). Ejemplo: un teacher con 4 presenciales y otro
    con 2 en línea y 1 presencial; para meter a otro en línea, el presencial pasa con el primero (5) y el segundo queda con 3 en línea.
  - **Aula virtual vacía** (16-dic-2026): necesita teacher programado a esa hora y solo se abre cuando el alumno ya no cabe en
    las aulas físicas (ni en otra virtual con alumnos). El equilibrio de pesos no la abre; al abrir lugar se prefiere un
    movimiento que no la use. Ya con alumnos, entra al balanceo como las demás.
  - En línea (8-dic-2026): al aula de menor carga, física (queda híbrida) o virtual con alumnos. Ya no se juntan los de línea en
    una sola híbrida: solo cuando un presencial necesita el lugar (ver "Abrir lugar").
  - (nov-2026) Se eliminó la actividad PR y la regla "uno a uno"; también las actividades 8 y 9 (DP, CE).
- **Al agendar:** el alumno va al aula de menor carga que lo acepta; después se **rebalancea** la hora.
- **Rebalanceo** (al agendar, cancelar, pasar de la lista de espera o cambiar de actividad; 8-dic-2026): se mueven alumnos (o se intercambian) solo de aula y teacher, misma fecha y hora, mientras bajen las diferencias de carga entre **todos** los teachers de la hora (físicas, híbridas y virtuales juntas; con la misma carga, se prefiere quitar aulas híbridas). El presencial solo se mueve entre aulas físicas; el de línea también entre un aula híbrida y una virtual (p. ej. de un aula híbrida pesada con el teacher virtual que tiene un alumno).
- **Revisión de cada minuto** (`agenda:rebalance`, 10-dic-2026): las horas de hoy que todavía se balancean se rebalancean y, si a una le cabe alguien de la lista de espera (libre o moviendo a otro alumno), se le ofrece el lugar. Corrige lo que cambió sin pasar por el balanceo; además, al calificar, las horas cuyas prácticas se recorrieron de actividad (y de peso) se rebalancean en ese momento. Requiere el cron de `schedule:run` cada minuto.
- **Cambio de hora y orden de actividades** (10-dic-2026): al pasar una práctica a otra hora, las prácticas reservadas del alumno sin calificar (desde ese día) quedan en el orden de su ruta según su fecha y hora (p. ej. la de las 12 toma la A2 y la de las 13 la A3); queda en el historial ("Se acomodó su actividad en orden") y se rebalancean esas horas.
- **Sin saltarse el avance** (16-dic-2026; `reorderActivities`): lo mismo aplica al reservar antes de otra práctica ya reservada,
  cancelar, reponer, pasar a club, cambiar presencial ↔ en línea y corregir al alumno. Con A3 y A4 reservadas, si se quita la
  A3, la que queda toma la A3. No se tocan las que ya tienen asistencia o calificación ni las que ya terminaron.
- **Encabezado de la hora** (10-dic-2026): también salen el teacher que da un club ("Aula 7 · ALFONSO · Club M12") y el que está en el panel sin aula (en amarillo). El recuadro con entrega de material, mentoría o presentación se toca para abrir esa reservación y cambiarla.
- **Abrir lugar** (8-dic-2026): si al agendar (o al pasar de la lista de espera) no hay lugar, el sistema busca el movimiento de otro alumno (o intercambio) que le abra lugar, p. ej. pasar al alumno en línea de un aula híbrida llena a un aula virtual con lugar: el aula vuelve a su cupo presencial y ahí entra el nuevo, sin lista de espera. Al agendar ya se ofrece ese lugar. Solo si ningún movimiento sirve va a la lista de espera. Recepción ve la propuesta de la lista de espera también cuando el lugar se abre así.
  - No se mueve a quien ya asistió, ni a un aula con un teacher que el alumno excluyó en su expediente; se respetan las reglas de aulas.
  - Se deja de balancear **3 minutos antes** de la clase. La tolerancia de 10 minutos de recepción para agendar después de empezar sigue igual.
  - Cada movimiento queda en el historial ("Cambió de aula por balanceo") y el alumno recibe un aviso en su cuenta (ventana al entrar, hasta "Entendido"); en Mi agenda ve su aula nueva.
  - "Cambiar reservación" (manual) no rebalancea; el siguiente rebalanceo de esa hora puede volver a mover al alumno.
- **Código:** `App\Support\RoomBalancer` (reglas de aulas y búsqueda del balance), `AgendaService::placeSession()` y `rebalance()`, aviso `App\Notifications\BookingMoved` y ventana `App\Livewire\BookingNotices`.
- **Listado del día con pesos:** columna "Peso" (peso newton de la actividad en la lección del alumno) y, en el renglón de cada hora, la carga total de cada aula con su teacher. Solo los ven Administrador de escuela y Recepción (`BookingPolicy::viewWeights`). Si un aula física tiene alumnos en línea a esa hora, todos sus renglones dicen "Aula N" y, en letra chica, "(híbrida, presencial)" o "(híbrida, en línea)".
- **Aula virtual con teacher programado:** un aula virtual solo se ofrece (al agendar, en el calendario y en "Cambiar") si en la disponibilidad de horario hay un teacher programado en esa aula a esa hora; él la atiende. Sin teacher programado, el alumno en línea solo puede ir híbrido en un aula física. Ya no se toma a un teacher presencial para atenderla.
- **Aula audiovisual para prácticas:** en Configuración → Aulas, el aula audiovisual tiene el botón "Habilitar para prácticas" (`classrooms.allows_practice`). Habilitada, recibe alumnos de práctica (máximo 5, o el cupo por sesión si es menor), salvo a las horas con un club en esa aula o una reserva para otra actividad.
- **Cancelada:** en el listado su peso se muestra "—" y no cuenta en la carga del aula; la lista de espera muestra su peso en gris (no cuenta hasta tener aula).
- **Horas Coordinador en la agenda:** lo programado en Horas Coordinador aparece en el calendario semanal (en la celda de su día y hora: actividad, club evaluado y teacher; la Evaluación de Club en el pastel de su club) y en el listado del día (bloque "Horas Coordinador"). Solo lo ven Administrador de escuela, Recepción, Teacher y Coordinador académico (`BookingPolicy::viewCoordination`); el alumno no lo ve (Mi agenda no lo muestra).

## Lista de espera en clubs (16-dic-2026)
- Todo club lleno, **presencial o en línea**, admite lista de espera de **ese club** (Recepción y alumno); antes solo el Field Trip.
  No depende de "Agendar en lista de espera" (solo prácticas). Se respetan nivel, lección mínima y máximo de clubs por día.
- Al liberarse un lugar o subir el cupo se le ofrece al primero, con los minutos de Mi Instituto para aceptar, como en prácticas.
- La presentación en club no tiene lista de espera: necesita lugar en el club.
- En "Cambiar reservación", quien ya tiene su lugar no pasa a un club lleno (perdería su clase): sale deshabilitado.
- Si se elimina el club, el alumno en espera no pasa a una práctica.

## ¿Vienes a tu clase? (16-dic-2026)
- `agenda:attendance-confirmations` (cada minuto) pregunta al alumno los minutos de Mi Instituto antes de su clase
  (`confirmation_minutes`, 60; vacío: no se pregunta). Llega a Mis mensajes con botones, en ventana y al celular; sin correo.
- **Sí:** queda "Confirmada" en la Agenda (sigue siendo Reservada). **No puedo ir:** pide un motivo de los del alumno y cancela
  como en Mi agenda (lista de espera, equilibrio de aulas y orden de sus actividades). **Sin respuesta:** viene; no cambia nada.
- Todos los tipos de clase, menos en lista de espera o con un lugar ofrecido. Contesta hasta que empieza la clase.
- Clases seguidas (o con un hueco menor al tiempo de aviso): se preguntan juntas antes de la primera; contesta cada una.
- No se pregunta lo que se reservó, cambió o aceptó con menos anticipación que el aviso, ni a alumnos sin usuario.
- Si la clase pasa a otra hora o a otro alumno, la respuesta se borra. Código: `App\Actions\Agenda\AttendanceConfirmations`.

## Field Trip (5-dic-2026)
- Cupo = máximo de alumnos del Field Trip programado, repartido entre sus teachers (ver docs/modulos/clubs-programacion.md).
- Al reservar, el alumno va al primer grupo con lugar (principal y luego los otros, en su orden), con el aula de ese teacher.
  Lleno, el club sale con "Lista de espera" y el alumno entra a la **lista de espera del club**; cuando se libera un lugar
  (cancelación, cambio de actividad o se sube el máximo) pasa solo, con aviso, como en prácticas.
- **Cambio de teacher:** en "Cambiar reservación", Recepción y Administración eligen el teacher del alumno (solo grupos
  con lugar). Queda en el historial ("Cambió de teacher (Field Trip)"). En los demás tipos el teacher no se elige.
- Cada teacher califica a sus alumnos (Calificaciones filtra por el teacher de la reservación).

## Clases que ya pasaron: histórico (29-dic-2026)
- Administrador, Recepción y Atención al alumno capturan clases de horas que ya terminaron (`BookingPolicy::bookPast`), en semanas
  armadas. La celda conserva su tono tenue y se puede elegir. El alumno y los demás roles, como antes.
- La **actividad se elige a mano** entre las que no están calificadas ni en otra clase pasada; el teacher es opcional.
- Queda como "Asistió" (`bookings.is_history`), sin lista de espera y sin mensajes al alumno. Respeta cupos y reglas del aula y los
  máximos por día de Mi Instituto; no aplica el límite por asistencia ni el nivel o la lección mínima del club.
- Se califica en cualquier fecha, solo la actividad elegida, desde el botón "Calificaciones" de la Agenda. No recorre otras clases
  pasadas; las próximas se recorren solo si llevaban algo ya calificado. Si fue un error, se cancela y se captura otra vez.

## Histórico importado del Excel (29-dic-2026)
`php artisan agenda:import-history archivo.xlsx --school=026 --cutoff="AAAA-MM-DD HH:MM" [--names=nombres.json] [--report=avisos.csv] [--dry-run]`
(`App\Actions\History\ImportAgendaHistory`). Lee la hoja "historia". **Solo agrega**: no cambia ni borra lo que ya está en el
sistema, no avisa a nadie y se puede volver a correr (cada renglón lleva `import_ref`; solo entran los que falten).
- **Alumno por nombre** (sin acentos). Si no existe, se da de alta con la matrícula que sigue. `nombres.json` (fuera del
  repositorio): `aliases` (mal escritos => el del sistema), `ignore` (no son alumnos) y `withdrawn` (alta como baja).
- **Asistencia**: 1 asistió; 2 cancelada ("Aviso para cancelar"); 0 cancelada ("No se presentó"). Desde `--cutoff`, el 1 entra
  como Reservada.
- **Una sola clase por hora**: si el alumno ya tenía clase en el sistema a esa hora (aunque esté cancelada), se queda la del sistema y
  la del Excel no entra; su calificación pasa al Kardex ligada a la del sistema (`kardex_entries.import_ref`).
- **Tipo**: P/O práctica (en línea con O o si lo dice la observación), C12/S12… club (`bookings.club_code`, sin club programado; en
  qué actividad iba queda en la observación), E presentación, SM mentoría especial, M entrega de material.
- **Observación** en `bookings.history_note`: se ve en el listado del día (solo el personal). Ahí queda también la calificación de
  una clase cancelada, que no pasa al Kardex.
- **Teachers** que no existen: alta como baja, sin acceso; solo nombre y, en la CURP, las 4 primeras letras.
- "RESERVADO PARA ACTIVIDAD" va a Horas Coordinador (ver horas-coordinador.md).
- El listado del día se ve aunque la semana no esté armada en Disponibilidad.
