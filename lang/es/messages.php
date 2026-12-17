<?php

return [
    'title' => 'Mis mensajes',
    'link' => 'Mensajes',
    'subtitle' => 'Avisos de tus clases y de tu escuela de los últimos :months meses.',
    'unread' => '{1} :count mensaje sin leer|[2,*] :count mensajes sin leer',
    'new' => 'Nuevo',
    'mark_read' => 'Marcar como leído',
    'mark_all' => 'Marcar todos como leídos',
    'empty' => 'No tienes mensajes',
    'empty_hint' => 'Aquí verás los avisos de tus clases: lugares de la lista de espera, cambios de aula, de hora y cancelaciones.',
    'before' => 'Antes: :before',
    'reason' => 'Motivo: :reason',
    'until' => 'Se pidió contestar antes de las :until',

    'answers' => [
        'confirmed' => 'Confirmaste que sí vienes.',
        'cancelled' => 'Esta clase se canceló.',
        'changed' => 'Esta clase cambió: revísala en Mi agenda.',
        'unanswered' => 'Sin respuesta: tu reservación siguió vigente.',
    ],

    'kinds' => [
        'confirm' => ['title' => '¿Vienes a tu clase?', 'body' => 'Avísanos si asistirás. Si no contestas, tu reservación sigue vigente y te esperamos.'],
        'offered' => ['title' => 'Se liberó un lugar para ti', 'body' => 'Estabas en lista de espera y te apartamos un lugar. Contesta en Mi agenda antes de que venza.'],
        'promoted' => ['title' => 'Ya tienes lugar', 'body' => 'Estabas en lista de espera y se liberó un lugar: ya tienes aula.'],
        'moved' => ['title' => 'Cambiamos tu aula', 'body' => 'Tu clase sigue a la misma fecha y hora, pero en otra aula.'],
        'cancelled' => ['title' => 'Se canceló tu clase', 'body' => 'Tu reservación quedó cancelada. Si tienes dudas, pregunta en Recepción.'],
        'changed' => ['title' => 'Cambió tu clase', 'body' => 'Recepción cambió tu reservación. Así quedó:'],
        'reordered' => ['title' => 'Cambió la actividad de tu clase', 'body' => 'Tu clase sigue a la misma fecha y hora. Cambiamos su actividad para que no te saltes ninguna. Así quedó:'],
        'offer_expired' => ['title' => 'Venció el lugar que te ofrecimos', 'body' => 'No recibimos tu respuesta a tiempo: tu reservación se canceló y el lugar pasó al siguiente de la lista.'],
    ],
];
