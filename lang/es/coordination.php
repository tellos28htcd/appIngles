<?php

return [
    'title' => 'Horas Coordinador',
    'subtitle' => 'Plan mensual de las actividades de coordinación',
    'month_totals' => 'Programadas :programmed h de :authorized h autorizadas',
    'authorized' => 'Horas autorizadas al mes',
    'programmed' => 'Horas programadas en el mes',
    'all_match' => 'Todo coincide',
    'teacher_prefix' => 'T.',
    'not_matching' => 'Aún no coincide',
    'no_activities' => 'No hay actividades activas: agrégalas en Catálogos académicos → Actividades de coordinación.',
    'uses_teacher_hour' => 'Ocupa la hora del teacher (se marca en el panel de disponibilidad)',
    'coordination_option' => 'Actividad Coordinación',
    'coordination_short' => 'Coordinación',
    'choose_activity_first' => 'Primero elige la actividad',
    'teacher_hint' => 'Revisión de Planeaciones: teachers con esa hora libre. Evaluación de Club: solo el teacher con club a esa hora. Otras evaluaciones: el teacher que está trabajando a esa hora. Programación de clubs y juntas: "Actividad Coordinación".',
    'repeat_hint' => 'Misma actividad (y teacher) el mismo día y hora; si alguna semana no se puede, se avisa.',
    'add' => 'Programar actividad',
    'edit' => 'Actividad programada',
    'add_at' => 'Programar actividad el :day a las :hour',
    'delete' => 'Eliminar actividad',
    'confirm_delete' => '¿Eliminar esta hora del coordinador?',
    'save' => 'Guardar actividad',

    'state' => [
        'match' => 'Coincide con las horas autorizadas',
        'over' => 'Pasa de las horas autorizadas',
        'under' => 'Faltan horas por programar',
    ],

    'teacher_activities' => [
        'title' => 'Actividades de teachers sin alumnos',
        'hint' => 'Planeación de club, Junta academica, Capacitacion… Se asignan desde la Agenda al teacher que no tiene alumnos a esa hora (Recepción, Administración y Coordinación académica). No cuentan en las horas del coordinador.',
        'empty' => 'No hay actividades de teachers en el mes.',
        'date' => 'Fecha y hora',
        'by' => 'Registró',
        'remove' => 'Quitar',
        'confirm_delete' => '¿Quitar esta actividad? La hora del teacher vuelve a estar disponible para alumnos.',
        'assign' => 'Asignar actividad',
        'assign_title' => 'Actividad de :teacher a las :hour',
        'assign_hint' => 'El teacher no tiene alumnos a esa hora. La actividad ocupa su hora (ya no recibe alumnos) y queda en Horas Coordinador.',
        'saved' => 'Actividad asignada. Queda en Horas Coordinador.',
    ],

    'fields' => [
        'activity' => 'Actividad',
        'teacher' => 'Teacher',
    ],

    'club_picker' => [
        'open' => 'Ver sus clubs del mes para programar la evaluación',
        'title' => 'Clubs del teacher en el mes',
        'hint' => 'Elige el club que se evaluará: la Evaluación de Club se programa en su fecha y hora.',
        'add' => 'Evaluar',
        'evaluated' => 'Evaluado',
        'busy' => 'Hay otra actividad',
        'empty' => 'Este teacher no tiene clubs programados en el mes.',
        'close' => 'Cerrar',
    ],

    'summary' => [
        'teacher' => 'Resumen por teacher',
        'activity' => 'Resumen por actividad',
        'empty' => 'Sin horas programadas.',
    ],

    'validation' => [
        'activity' => 'Elige una actividad activa.',
        'slot' => 'Esa hora no se trabaja ese día.',
        'holiday' => 'Es día festivo.',
        'busy' => 'Ya hay una actividad del coordinador a esa hora.',
        'teacher' => 'El teacher no tiene esa hora libre (horario base, incidencias, club u otra actividad).',
        'teacher_has_students' => 'El teacher tiene alumnos a esa hora: solo se le asigna una actividad cuando no tiene alumnos.',
        'teacher_club' => 'Ese teacher no tiene un club programado en esa fecha y hora.',
        'teacher_working' => 'El teacher no está trabajando a esa hora (horario base o incidencias).',
        'over' => 'No se pueden agregar más horas a ":activity": ya llegó a sus :hours h autorizadas del mes.',
        'over_teacher' => 'Ese teacher ya tiene sus :hours h autorizadas de ":activity" en el mes.',
    ],

    'messages' => [
        'saved' => 'Actividad programada.',
        'saved_with_skips' => 'Actividad programada. No se pudo repetir en: :days',
        'deleted' => 'Actividad eliminada.',
    ],
];
