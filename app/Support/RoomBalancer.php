<?php

namespace App\Support;

/**
 * Balanceo de aulas de práctica a una hora (modelo por pesos): cada actividad tiene un peso y la carga de
 * un teacher es la suma de los pesos de sus alumnos. Se busca que las cargas queden parejas.
 *
 * Trabaja con arreglos simples (no consulta la base):
 * - Aula: ['group' => 'physical'|'virtual', 'capacity' => int, 'teacher_id' => ?int], y opcionales 'hybrid_capacity',
 *   'hybrid_max_online' (Mi Instituto; sin ellos, HYBRID_CAPACITY y HYBRID_MAX_ONLINE), 'online_capacity',
 *   'pronunciation_capacity', 'mentoring_capacity' y 'group_limit' (null = sin máximo),
 *   'trained_in_person' y 'trained_online' (capacitación de su teacher; sin ellos, sí).
 * - Alumno (reservación): ['room' => ?string, 'weight' => int, 'online' => bool,
 *   'movable' => bool, 'excluded' => list<int>] y opcionales 'pronunciation' => bool y 'mentoring' => bool (actividad M).
 *
 * Reglas de un aula:
 * - Física híbrida (presenciales y en línea): hasta su cupo híbrido (sin pasar su cupo) y a lo más los de línea que permite.
 * - Física solo con alumnos en línea: los de una sesión en línea ('online_capacity', sin pasar su cupo); así, si su
 *   presencial pasa a otra aula, cabe otro en línea.
 * - Física solo presencial y aula virtual: su cupo.
 * - Un aula virtual vacía está "cerrada": se abre solo cuando el alumno ya no cabe en las físicas ni en una virtual
 *   abierta (con alumnos). Ya abierta, entra al balanceo como las demás.
 * - Nunca con un teacher que el alumno excluyó en su expediente.
 * - Máximos de Mi Instituto (excess): alumnos con pronunciación ('pronunciation_capacity') y con la actividad Mentoría
 *   ('mentoring_capacity') en un aula, y aulas de cada grupo
 *   con alumnos en línea a la misma hora ('group_limit'). Si una hora ya los pasaba, ningún movimiento la empeora y el
 *   balanceo la corrige primero.
 * - Capacitación del teacher (untrained): presenciales solo con uno capacitado presencial, en línea solo con uno capacitado en
 *   línea y un aula híbrida con uno capacitado en las dos. Quien ya estaba no se saca, pero nadie más entra y el balanceo lo
 *   corrige antes que nada.
 * - Con un alumno 'exclusive', nadie más.
 * - Con un alumno 'only' (mentoría especial, entrega de material o presentación 1 a 1), solo alumnos de ese mismo tipo, hasta 'only_capacity'.
 */
final class RoomBalancer
{
    public const HYBRID_CAPACITY = 3;

    public const HYBRID_MAX_ONLINE = 2;

    /** Vueltas máximas de la búsqueda (cada una mejora el balance o termina). */
    private const MAX_ROUNDS = 200;

    /**
     * ¿Caben juntos estos alumnos en el aula?
     *
     * @param  array{group: string, capacity: int, teacher_id: ?int}  $room
     * @param  list<array<string, mixed>>  $items
     */
    public static function fits(array $room, array $items): bool
    {
        $count = count($items);

        if ($count === 0) {
            return true;
        }

        foreach ($items as $item) {
            if ($room['teacher_id'] !== null && in_array($room['teacher_id'], $item['excluded'], true)) {
                return false;
            }
            // El aula queda solo para ese alumno.
            if (($item['exclusive'] ?? false) && $count > 1) {
                return false;
            }
        }

        // Mentoría especial, entrega de material y presentación 1 a 1: el aula queda solo para ese tipo, hasta su cupo.
        $only = array_values(array_unique(array_map(fn (array $item) => (string) ($item['only'] ?? ''), $items)));
        if (count($only) > 1) {
            return false;
        }
        if ($only[0] !== '' && $count > min(array_map(fn (array $item) => (int) ($item['only_capacity'] ?? 1), $items))) {
            return false;
        }

        $online = collect($items)->where('online', true)->count();

        $maxOnline = $room['hybrid_max_online'] ?? self::HYBRID_MAX_ONLINE;

        if ($room['group'] === 'physical' && $online === $count) {
            return $count <= min(max($room['online_capacity'] ?? 0, $maxOnline), $room['capacity']);
        }

        if ($room['group'] === 'physical' && $online > 0) {
            return $count <= min($room['hybrid_capacity'] ?? self::HYBRID_CAPACITY, $room['capacity'])
                && $online <= $maxOnline;
        }

        return $count <= $room['capacity'];
    }

    /**
     * Cuánto pasa la hora de los máximos de Mi Instituto: alumnos con pronunciación o mentoría de más en un aula y aulas de más con
     * alumnos en línea (físicas y virtuales, cada grupo con el suyo). 0 = dentro de los máximos.
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     */
    public static function excess(array $rooms, array $items): int
    {
        $counts = ['pronunciation' => [], 'mentoring' => []];
        $online = [];

        foreach ($items as $item) {
            $key = $item['room'];

            if ($key === null || ! isset($rooms[$key])) {
                continue;
            }
            foreach (array_keys($counts) as $type) {
                if ($item[$type] ?? false) {
                    $counts[$type][$key] = ($counts[$type][$key] ?? 0) + 1;
                }
            }
            if ($item['online'] || $rooms[$key]['group'] === 'virtual') {
                $online[$rooms[$key]['group']][$key] = true;
            }
        }

        $excess = 0;

        foreach ($counts as $type => $byRoom) {
            foreach ($byRoom as $key => $count) {
                $excess += max(0, $count - ($rooms[$key][$type.'_capacity'] ?? $count));
            }
        }
        foreach ($online as $used) {
            $excess += max(0, count($used) - ($rooms[array_key_first($used)]['group_limit'] ?? count($used)));
        }

        return $excess;
    }

    /**
     * Alumnos en aulas cuyo teacher no está capacitado para las modalidades que tiene ahí (en una híbrida, las dos).
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     */
    public static function untrained(array $rooms, array $items): int
    {
        $total = 0;

        foreach ($rooms as $key => $room) {
            $trainedInPerson = $room['trained_in_person'] ?? true;
            $trainedOnline = $room['trained_online'] ?? true;

            if ($trainedInPerson && $trainedOnline) {
                continue;
            }

            $inRoom = self::itemsIn($items, (string) $key);
            $online = $room['group'] === 'virtual' ? count($inRoom) : count(array_filter($inRoom, fn (array $item) => $item['online']));

            if (($online > 0 && ! $trainedOnline) || (count($inRoom) > $online && ! $trainedInPerson)) {
                $total += count($inRoom);
            }
        }

        return $total;
    }

    /**
     * ¿El alumno puede entrar a esa aula sin pasar los máximos de Mi Instituto y con un teacher capacitado? (No revisa el cupo: eso es fits.)
     *
     * @param  array<string, array<string, mixed>>  $rooms  todas las aulas de la hora
     * @param  array<int|string, array<string, mixed>>  $items
     * @param  array<string, mixed>  $item
     */
    public static function withinLimits(array $rooms, array $items, string $key, array $item): bool
    {
        $after = [...$items, [...$item, 'room' => $key]];

        return self::excess($rooms, $after) <= self::excess($rooms, $items) && self::untrained($rooms, $after) <= self::untrained($rooms, $items);
    }

    /**
     * Cuántos alumnos como $item caben todavía en el aula $key.
     *
     * @param  array<string, array<string, mixed>>  $rooms  todas las aulas de la hora
     * @param  array<int|string, array<string, mixed>>  $items
     * @param  array<string, mixed>  $item
     */
    public static function seatsFor(array $rooms, array $items, string $key, array $item): int
    {
        $seats = 0;
        $item = [...$item, 'room' => $key];

        while ($seats < 100 && self::fits($rooms[$key], [...self::itemsIn($items, $key), $item]) && self::withinLimits($rooms, $items, $key, $item)) {
            $items[] = $item;
            $seats++;
        }

        return $seats;
    }

    /**
     * Cuántos alumnos como $item caben en total en las aulas $targets, sin abrir más aulas en línea de las permitidas:
     * primero las que ya tienen alumnos en línea y luego las de más lugares.
     *
     * @param  array<string, array<string, mixed>>  $rooms  todas las aulas de la hora
     * @param  array<int|string, array<string, mixed>>  $items
     * @param  array<string, mixed>  $item
     * @param  list<string>  $targets
     */
    public static function totalSeats(array $rooms, array $items, array $item, array $targets): int
    {
        $order = [];
        foreach ($targets as $key) {
            $inRoom = self::itemsIn($items, $key);
            $open = $rooms[$key]['group'] === 'virtual' ? $inRoom !== [] : self::isHybrid($rooms[$key], $inRoom);
            $order[$key] = [(int) $open, self::seatsFor($rooms, $items, $key, $item)];
        }
        arsort($order);

        $total = 0;
        foreach (array_keys($order) as $key) {
            $free = self::seatsFor($rooms, $items, $key, $item);
            $total += $free;

            for ($seat = 0; $seat < $free; $seat++) {
                $items[] = [...$item, 'room' => $key];
            }
        }

        return $total;
    }

    /**
     * Aula para un alumno nuevo: entre las que lo aceptan, la de menor carga (empates al azar). El de línea entra
     * igual a un aula física (híbrida) que a una virtual ya abierta: gana la de menor carga. Un aula virtual vacía, solo
     * si no cabe en ninguna de esas.
     *
     * @param  array<string, array{group: string, capacity: int, teacher_id: ?int}>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     * @param  array<string, mixed>  $item
     * @param  array<string, array<string, mixed>>|null  $allRooms  todas las aulas de la hora, si $rooms son solo algunas
     */
    public static function bestRoom(array $rooms, array $items, array $item, bool $random = true, ?array $allRooms = null): ?string
    {
        $loads = self::loads($rooms, $items);
        $candidates = [];

        foreach ($rooms as $key => $room) {
            if (self::fits($room, [...self::itemsIn($items, (string) $key), $item]) && self::withinLimits($allRooms ?? $rooms, $items, (string) $key, $item)) {
                $candidates[(string) $key] = $loads[$key];
            }
        }

        if ($candidates === []) {
            return null;
        }

        // Las virtuales vacías, solo si las demás ya se agotaron.
        $open = array_filter($candidates, fn (int $load, string $key) => ! self::isClosed($rooms[$key], self::itemsIn($items, $key)), ARRAY_FILTER_USE_BOTH);
        $candidates = $open !== [] ? $open : $candidates;

        // Mentoría especial y entrega de material: primero el aula que ya es de ese tipo (así no ocupa otra aula completa).
        $same = ($item['only'] ?? null) !== null
            ? array_filter($candidates, fn (int $load, string $key) => self::itemsIn($items, $key) !== [], ARRAY_FILTER_USE_BOTH)
            : [];

        if ($same !== []) {
            $candidates = $same;
        }

        $lowest = min($candidates);
        $ties = array_keys(array_filter($candidates, fn (int $load) => $load === $lowest));

        return $random ? $ties[array_rand($ties)] : $ties[0];
    }

    /**
     * Sin lugar para un alumno nuevo: el movimiento (mover un alumno o intercambiar dos) que le abre lugar en una de
     * las aulas $targets, p. ej. pasar a un alumno en línea de un aula híbrida a una virtual (el aula vuelve a su cupo
     * presencial). Entre los que sirven, primero los que no abren un aula virtual vacía y luego el que deja las
     * cargas más parejas con el alumno nuevo ya acomodado.
     *
     * @param  array<string, array{group: string, capacity: int, teacher_id: ?int}>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     * @param  array<string, mixed>  $item
     * @param  list<string>  $targets  aulas donde puede quedar el alumno nuevo
     * @return array<int|string, string>|null alumno => aula nueva
     */
    public static function makeRoom(array $rooms, array $items, array $item, array $targets): ?array
    {
        $targetRooms = array_intersect_key($rooms, array_flip($targets));
        $best = null;
        $bestCost = null;

        foreach (self::moves($rooms, $items) as $changes) {
            $after = self::apply($items, $changes);

            if (! self::valid($rooms, $after, $changes, $items)) {
                continue;
            }

            $key = self::bestRoom($targetRooms, $after, $item, random: false, allRooms: $rooms);

            if ($key === null) {
                continue;
            }

            $cost = [(int) self::opensVirtual($rooms, $items, $changes), self::squares(self::loads($rooms, [...$after, '__new' => [...$item, 'room' => $key]])), count($changes)];

            if ($bestCost === null || $cost < $bestCost) {
                [$best, $bestCost] = [$changes, $cost];
            }
        }

        return $best;
    }

    /**
     * Aula física con alumnos en línea.
     *
     * @param  array{group: string, capacity: int, teacher_id: ?int}  $room
     * @param  list<array<string, mixed>>  $items
     */
    private static function isHybrid(array $room, array $items): bool
    {
        return $room['group'] === 'physical' && collect($items)->contains('online', true);
    }

    /**
     * Aula virtual sin alumnos: no se usa mientras quepan en las demás.
     *
     * @param  array{group: string, capacity: int, teacher_id: ?int}  $room
     * @param  list<array<string, mixed>>  $items
     */
    private static function isClosed(array $room, array $items): bool
    {
        return $room['group'] === 'virtual' && $items === [];
    }

    /**
     * ¿El movimiento abre un aula virtual vacía?
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     * @param  array<int|string, string>  $changes
     */
    private static function opensVirtual(array $rooms, array $items, array $changes): bool
    {
        foreach ($changes as $room) {
            if (self::isClosed($rooms[$room], self::itemsIn($items, $room))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reacomoda a los alumnos que se pueden mover para que las cargas de todos los teachers de la hora (aulas
     * físicas, híbridas y virtuales juntas) queden lo más parejas posible. El de línea puede pasar de un aula
     * híbrida a una virtual ya abierta (con alumnos) y al revés; el presencial, solo entre aulas físicas. Mueve o intercambia alumnos
     * mientras baje la suma de los cuadrados de las cargas (con la misma suma, si quita aulas híbridas).
     *
     * @param  array<string, array{group: string, capacity: int, teacher_id: ?int}>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     * @return array<int|string, string> alumno => aula nueva (solo los que cambian)
     */
    public static function rebalance(array $rooms, array $items): array
    {
        $original = array_map(fn (array $item) => $item['room'], $items);

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $best = self::bestMove($rooms, $items);

            if ($best === null) {
                break;
            }

            foreach ($best as $id => $room) {
                $items[$id]['room'] = $room;
            }
        }

        $changes = [];
        foreach ($items as $id => $item) {
            if ($item['room'] !== $original[$id]) {
                $changes[$id] = $item['room'];
            }
        }

        return $changes;
    }

    /**
     * Carga (suma de pesos) por aula.
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     * @return array<string, int>
     */
    public static function loads(array $rooms, array $items): array
    {
        $loads = array_fill_keys(array_map('strval', array_keys($rooms)), 0);

        foreach ($items as $item) {
            if ($item['room'] !== null && isset($loads[$item['room']])) {
                $loads[$item['room']] += $item['weight'];
            }
        }

        return $loads;
    }

    /**
     * Mejor movimiento (mover un alumno o intercambiar dos) que baja el desbalance; null si ya no hay.
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     * @return array<int|string, string>|null
     */
    private static function bestMove(array $rooms, array $items): ?array
    {
        $squares = self::squares(self::loads($rooms, $items));
        $hybrids = self::hybridCount($rooms, $items);
        $best = null;
        $excess = self::excess($rooms, $items);
        $untrained = self::untrained($rooms, $items);
        $bestScore = [0, 0, 0, 0];

        foreach (self::moves($rooms, $items) as $changes) {
            $after = self::apply($items, $changes);
            // Primero los teachers capacitados y lo que corrige los máximos de Mi Instituto; luego cargas más parejas; con las mismas, menos aulas híbridas.
            $score = [$untrained - self::untrained($rooms, $after), $excess - self::excess($rooms, $after), $squares - self::squares(self::loads($rooms, $after)), $hybrids - self::hybridCount($rooms, $after)];

            // Equilibrar no abre un aula virtual vacía.
            if ($score > $bestScore && ! self::opensVirtual($rooms, $items, $changes) && self::valid($rooms, $after, $changes, $items)) {
                [$best, $bestScore] = [$changes, $score];
            }
        }

        return $best;
    }

    /**
     * Movimientos posibles: mover a un alumno a otra aula o intercambiarlo con uno de esa aula. El presencial solo
     * entre aulas físicas; el de línea también entre una física (híbrida) y una virtual.
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     * @return list<array<int|string, string>>
     */
    private static function moves(array $rooms, array $items): array
    {
        $moves = [];
        $movable = array_filter($items, fn (array $item) => $item['movable'] && $item['room'] !== null && isset($rooms[$item['room']]));

        foreach ($movable as $id => $item) {
            $from = $item['room'];

            foreach ($rooms as $to => $room) {
                $to = (string) $to;

                if ($to === $from || ! self::canGo($item, $rooms[$from], $room)) {
                    continue;
                }

                $moves[] = [$id => $to];

                foreach ($movable as $otherId => $other) {
                    // Cada intercambio una sola vez (desde el alumno con la llave menor).
                    if ($other['room'] === $to && strcmp((string) $id, (string) $otherId) < 0 && self::canGo($other, $room, $rooms[$from])) {
                        $moves[] = [$id => $to, $otherId => $from];
                    }
                }
            }
        }

        return $moves;
    }

    /**
     * ¿El alumno puede pasar de un aula a otra? Del mismo grupo, sí; entre física y virtual, solo el de línea.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     */
    private static function canGo(array $item, array $from, array $to): bool
    {
        return $from['group'] === $to['group'] || $item['online'];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $items
     * @param  array<int|string, string>  $changes
     * @return array<int|string, array<string, mixed>>
     */
    private static function apply(array $items, array $changes): array
    {
        foreach ($changes as $id => $room) {
            $items[$id]['room'] = $room;
        }

        return $items;
    }

    /**
     * ¿Siguen cabiendo las aulas que tocó el movimiento, sin pasarse más de los máximos de Mi Instituto ni usar un teacher sin capacitar?
     *
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $after
     * @param  array<int|string, string>  $changes
     * @param  array<int|string, array<string, mixed>>  $before
     */
    private static function valid(array $rooms, array $after, array $changes, array $before): bool
    {
        $touched = array_unique([...array_values($changes), ...array_map(fn ($id) => $before[$id]['room'], array_keys($changes))]);

        foreach ($touched as $key) {
            if (! self::fits($rooms[$key], self::itemsIn($after, $key))) {
                return false;
            }
        }

        return self::excess($rooms, $after) <= self::excess($rooms, $before) && self::untrained($rooms, $after) <= self::untrained($rooms, $before);
    }

    /** @param  array<string, int>  $loads */
    private static function squares(array $loads): int
    {
        return array_sum(array_map(fn (int $load) => $load ** 2, $loads));
    }

    /**
     * @param  array<string, array<string, mixed>>  $rooms
     * @param  array<int|string, array<string, mixed>>  $items
     */
    private static function hybridCount(array $rooms, array $items): int
    {
        $count = 0;
        foreach ($rooms as $key => $room) {
            $count += (int) self::isHybrid($room, self::itemsIn($items, (string) $key));
        }

        return $count;
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function itemsIn(array $items, string $room, int|string|null $except = null): array
    {
        $result = [];
        foreach ($items as $id => $item) {
            if ($item['room'] === $room && $id !== $except) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
