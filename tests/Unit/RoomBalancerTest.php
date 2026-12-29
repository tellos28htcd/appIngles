<?php

namespace Tests\Unit;

use App\Support\RoomBalancer;
use PHPUnit\Framework\TestCase;

class RoomBalancerTest extends TestCase
{
    /** @return array<string, mixed> */
    private function item(string $room, int $weight, bool $online = false, bool $movable = true, array $excluded = []): array
    {
        return ['room' => $room, 'weight' => $weight, 'online' => $online, 'movable' => $movable, 'excluded' => $excluded];
    }

    /** @return array{group: string, capacity: int, teacher_id: ?int} */
    private function room(int $teacherId, int $capacity = 5, string $group = 'physical'): array
    {
        return ['group' => $group, 'capacity' => $capacity, 'teacher_id' => $teacherId];
    }

    public function test_the_example_rooms_get_balanced_around_the_average(): void
    {
        // MUCHO 145, UN POCO MÁS 125, FÁCIL 90 (promedio 120).
        $rooms = ['a' => $this->room(1), 'b' => $this->room(2), 'c' => $this->room(3)];
        $items = [];
        foreach (['a' => [5, 40, 40, 20, 40], 'b' => [5, 40, 40, 40], 'c' => [10, 40, 40]] as $room => $weights) {
            foreach ($weights as $weight) {
                $items[] = $this->item($room, $weight);
            }
        }
        $this->assertSame(['a' => 145, 'b' => 125, 'c' => 90], RoomBalancer::loads($rooms, $items));

        foreach (RoomBalancer::rebalance($rooms, $items) as $id => $room) {
            $items[$id]['room'] = $room;
        }

        $loads = RoomBalancer::loads($rooms, $items);
        $this->assertSame(360, array_sum($loads));
        $this->assertLessThanOrEqual(15, max($loads) - min($loads));
        $this->assertGreaterThanOrEqual(110, min($loads));
    }

    public function test_hybrid_rooms_take_three_with_at_most_two_online(): void
    {
        $room = $this->room(1);

        $this->assertTrue(RoomBalancer::fits($room, [$this->item('a', 5, online: true), $this->item('a', 5, online: true), $this->item('a', 5)]));
        $this->assertFalse(RoomBalancer::fits($room, [$this->item('a', 5, online: true), $this->item('a', 5), $this->item('a', 5), $this->item('a', 5)]));
        $this->assertFalse(RoomBalancer::fits($room, array_fill(0, 3, $this->item('a', 5, online: true))));
        // Solo presencial: el cupo de Mi Instituto.
        $this->assertTrue(RoomBalancer::fits($room, array_fill(0, 5, $this->item('a', 5))));
        $this->assertFalse(RoomBalancer::fits($room, array_fill(0, 6, $this->item('a', 5))));
    }

    public function test_the_limits_of_my_school_apply_to_the_whole_hour(): void
    {
        $limits = fn (string $group) => ['online_capacity' => 3, 'pronunciation_capacity' => 2, 'group_limit' => $group === 'virtual' ? 1 : 2];
        $rooms = [];
        foreach (['a' => 'physical', 'b' => 'physical', 'c' => 'physical', 'v' => 'virtual', 'w' => 'virtual'] as $key => $group) {
            $rooms[$key] = [...$this->room(ord($key), 5, $group), ...$limits($group)];
        }
        $online = $this->item('', 5, online: true);

        // Vacía: 2 aulas físicas con 3 en línea y 1 virtual con 5.
        $this->assertSame(11, RoomBalancer::totalSeats($rooms, [], $online, ['a', 'b', 'c', 'v', 'w']));
        // Con dos físicas y una virtual en uso, no se abre otra.
        $items = [$this->item('a', 5, online: true), $this->item('b', 5, online: true), $this->item('v', 5, online: true)];
        $this->assertSame([0, 0, 2], [RoomBalancer::seatsFor($rooms, $items, 'c', $online), RoomBalancer::seatsFor($rooms, $items, 'w', $online), RoomBalancer::seatsFor($rooms, $items, 'a', $online)]);
        $this->assertSame(5, RoomBalancer::seatsFor($rooms, $items, 'c', $this->item('', 5)));

        // Tres de pronunciación en un aula: el balanceo saca a uno aunque las cargas ya estén parejas.
        $items = [...array_fill(0, 3, [...$this->item('a', 10), 'pronunciation' => true]), $this->item('b', 30), $this->item('c', 30)];
        $this->assertSame(1, RoomBalancer::excess($rooms, $items));
        foreach (RoomBalancer::rebalance($rooms, $items) as $id => $room) {
            $items[$id]['room'] = $room;
        }
        $this->assertSame(0, RoomBalancer::excess($rooms, $items));
    }

    public function test_a_third_mentoring_student_swaps_with_another_room(): void
    {
        // Caso real: aula 2 híbrida llena (1P en línea, WP y SP), aula 5 con 5 presenciales y tres con la actividad M.
        $rooms = ['2' => [...$this->room(2), 'pronunciation_capacity' => 2, 'mentoring_capacity' => 2], '5' => [...$this->room(5), 'pronunciation_capacity' => 2, 'mentoring_capacity' => 2]];
        $pronunciation = fn (string $room, int $weight, bool $online = false) => [...$this->item($room, $weight, online: $online), 'pronunciation' => true];
        $mentoring = [...$this->item('5', 10), 'mentoring' => true];
        $items = [1 => $pronunciation('2', 7, true), 2 => $this->item('2', 11), 3 => $pronunciation('2', 18),
            4 => $pronunciation('5', 18), 5 => $mentoring, 6 => $mentoring, 7 => $mentoring, 8 => $pronunciation('5', 7)];

        $this->assertSame(1, RoomBalancer::excess($rooms, $items));
        foreach (RoomBalancer::rebalance($rooms, $items) as $id => $room) {
            $items[$id]['room'] = (string) $room;
        }
        $this->assertSame(0, RoomBalancer::excess($rooms, $items));
        $this->assertCount(3, RoomBalancer::itemsIn($items, '2'));
    }

    public function test_only_trained_teachers_take_each_modality(): void
    {
        $training = fn (bool $inPerson, bool $online) => ['online_capacity' => 3, 'trained_in_person' => $inPerson, 'trained_online' => $online];
        $rooms = ['p' => [...$this->room(1), ...$training(true, false)], 'o' => [...$this->room(2), ...$training(false, true)], 'n' => [...$this->room(3), ...$training(false, false)],
            'b' => [...$this->room(4), ...$training(true, true)], 'v' => [...$this->room(5, 5, 'virtual'), ...$training(true, false)]];
        [$inPerson, $online] = [$this->item('', 5), $this->item('', 5, online: true)];
        $seats = fn (array $items, array $item) => array_map(fn (string $key) => RoomBalancer::seatsFor($rooms, $items, $key, $item), ['p', 'o', 'n', 'b', 'v']);

        $this->assertSame([5, 0, 0, 5], array_slice($seats([], $inPerson), 0, 4));
        $this->assertSame([0, 3, 0, 3, 0], $seats([], $online));
        // Híbrida: solo con el capacitado en las dos.
        $mixed = [$this->item('p', 5), $this->item('o', 5, online: true), $this->item('b', 5)];
        $this->assertSame([0, 2, 0, 2, 0], $seats($mixed, $online));
        // Se le apagó En línea con uno en línea ya reservado: no entra nadie más, tampoco presencial.
        $this->assertSame(0, RoomBalancer::seatsFor($rooms, [$this->item('p', 5, online: true)], 'p', $inPerson));

        // El balanceo corrige lo que ya estaba (de uno en uno), sin mandar a nadie con quien no está capacitado.
        $items = [$this->item('n', 5), $this->item('n', 5), $this->item('p', 5, online: true), $this->item('b', 5), $this->item('b', 5)];
        $this->assertSame(3, RoomBalancer::untrained($rooms, $items));
        foreach (RoomBalancer::rebalance($rooms, $items) as $id => $room) {
            $items[$id]['room'] = $room;
        }
        $this->assertSame(0, RoomBalancer::untrained($rooms, $items));
        $this->assertSame('o', $items[2]['room']);
    }

    public function test_moving_the_in_person_student_turns_the_hybrid_room_into_an_online_one_with_a_seat(): void
    {
        // Aula a: 4 presenciales; aula b: 2 en línea y 1 presencial. Solo en línea caben 3.
        $rooms = ['a' => [...$this->room(1), 'online_capacity' => 3], 'b' => [...$this->room(2), 'online_capacity' => 3]];
        $items = [
            1 => $this->item('a', 40), 2 => $this->item('a', 40), 3 => $this->item('a', 40), 4 => $this->item('a', 40),
            5 => $this->item('b', 5, online: true), 6 => $this->item('b', 5, online: true), 7 => $this->item('b', 5),
        ];
        $new = $this->item('', 5, online: true);

        $this->assertNull(RoomBalancer::bestRoom($rooms, $items, $new));
        $this->assertSame([7 => 'a'], RoomBalancer::makeRoom($rooms, $items, $new, ['a', 'b']));

        // Con 3 en línea ya no entra nadie más, ni en línea ni presencial.
        $online = array_fill(0, 3, $this->item('b', 5, online: true));
        $this->assertTrue(RoomBalancer::fits($rooms['b'], $online));
        $this->assertFalse(RoomBalancer::fits($rooms['b'], [...$online, $new]));
        $this->assertFalse(RoomBalancer::fits($rooms['b'], [...$online, $this->item('b', 5)]));

        // Con la otra aula llena de presenciales (5) no hay movimiento.
        $items[8] = $this->item('a', 40);
        $this->assertNull(RoomBalancer::makeRoom($rooms, $items, $new, ['a', 'b']));
    }

    public function test_a_room_does_not_take_a_student_who_excluded_its_teacher(): void
    {
        $room = $this->room(7);

        $this->assertFalse(RoomBalancer::fits($room, [$this->item('a', 5, excluded: [7])]));
        $this->assertNull(RoomBalancer::bestRoom(['a' => $room], [], $this->item('', 5, excluded: [7])));
        $this->assertSame('a', RoomBalancer::bestRoom(['a' => $room], [], $this->item('', 5, excluded: [3])));
    }

    public function test_only_movable_students_move_and_in_person_ones_never_go_to_a_virtual_room(): void
    {
        $rooms = ['a' => $this->room(1), 'b' => $this->room(2), 'v' => $this->room(3, 5, 'virtual')];
        $items = [
            1 => $this->item('a', 40, movable: false),
            2 => $this->item('a', 40, excluded: [2, 3]),
            3 => $this->item('a', 40),
        ];

        // Solo el 3 puede salir (el 1 ya asistió, el 2 excluyó a esos teachers) y, presencial, solo a "b".
        $this->assertSame([3 => 'b'], RoomBalancer::rebalance($rooms, $items));
    }

    public function test_online_students_go_to_the_room_with_the_lowest_load_physical_or_virtual(): void
    {
        $rooms = ['a' => $this->room(1), 'b' => $this->room(2), 'v' => $this->room(3, 5, 'virtual')];
        $items = [1 => $this->item('a', 7), 2 => $this->item('b', 10), 3 => $this->item('v', 4, online: true)];

        $this->assertSame('v', RoomBalancer::bestRoom($rooms, $items, $this->item('', 7, online: true)));

        $items[4] = $this->item('v', 9, online: true);
        $this->assertSame('a', RoomBalancer::bestRoom($rooms, $items, $this->item('', 7, online: true)));
    }

    public function test_an_empty_virtual_room_opens_only_when_the_other_rooms_are_full(): void
    {
        $rooms = ['a' => $this->room(1), 'b' => $this->room(2), 'v' => $this->room(3, 5, 'virtual')];
        $new = $this->item('', 5, online: true);

        // Las físicas pesan más, pero todavía cabe: no se abre la virtual. Equilibrar tampoco la abre.
        $items = [1 => $this->item('a', 40, online: true), 2 => $this->item('a', 40, online: true), 3 => $this->item('b', 30, online: true)];
        $this->assertSame('b', RoomBalancer::bestRoom($rooms, $items, $new));
        $this->assertNotContains('v', RoomBalancer::rebalance($rooms, $items));

        // Las dos híbridas con 2 en línea: ya no cabe y se abre.
        $items[4] = $this->item('b', 30, online: true);
        $this->assertSame('v', RoomBalancer::bestRoom($rooms, $items, $new));

        // Ya abierta, entra al equilibrio de pesos.
        $items[5] = $this->item('v', 5, online: true);
        $this->assertContains('v', RoomBalancer::rebalance($rooms, $items));
    }

    public function test_rebalance_moves_online_students_from_hybrid_rooms_to_the_virtual_teacher(): void
    {
        // Ejemplo de las 19:00: dos híbridas pesadas (2 en línea + 1 presencial) y el aula virtual con 1 alumno.
        $rooms = ['a3' => $this->room(1), 'a4' => $this->room(2), 'v8' => $this->room(3, 5, 'virtual')];
        $items = [
            1 => $this->item('a3', 9, online: true), 2 => $this->item('a3', 18, online: true), 3 => $this->item('a3', 18),
            4 => $this->item('a4', 15, online: true), 5 => $this->item('a4', 10, online: true), 6 => $this->item('a4', 18),
            7 => $this->item('v8', 11, online: true),
        ];

        $changes = RoomBalancer::rebalance($rooms, $items);
        foreach ($changes as $id => $room) {
            $items[$id]['room'] = $room;
        }

        // Pasan alumnos en línea con el teacher virtual y las cargas quedan parejas (de 45, 43 y 11 a menos de 15 de diferencia).
        $this->assertContains('v8', $changes);
        $this->assertTrue(collect($changes)->keys()->every(fn ($id) => $items[$id]['online']));
        $loads = RoomBalancer::loads($rooms, $items);
        $this->assertLessThan(15, max($loads) - min($loads));
    }

    public function test_make_room_moves_an_online_student_to_the_virtual_room_to_seat_an_in_person_one(): void
    {
        // Aula 5 híbrida (1 en línea + 2 presenciales, máximo 3), Aula 3 llena; Alfonso (virtual) con 2.
        $rooms = ['a3' => $this->room(1), 'a5' => $this->room(2), 'v8' => $this->room(3, 5, 'virtual')];
        $items = [
            1 => $this->item('a3', 10), 2 => $this->item('a3', 10), 3 => $this->item('a3', 10), 4 => $this->item('a3', 10), 5 => $this->item('a3', 10),
            6 => $this->item('a5', 10, online: true), 7 => $this->item('a5', 10), 8 => $this->item('a5', 10),
            9 => $this->item('v8', 10, online: true), 10 => $this->item('v8', 10, online: true),
        ];
        $new = $this->item('', 10);

        $this->assertNull(RoomBalancer::bestRoom(['a3' => $rooms['a3'], 'a5' => $rooms['a5']], $items, $new));
        $this->assertSame([6 => 'v8'], RoomBalancer::makeRoom($rooms, $items, $new, ['a3', 'a5']));

        // Sin lugar en ningún lado (la virtual llena), no hay movimiento.
        $rooms['v8']['capacity'] = 2;
        $this->assertNull(RoomBalancer::makeRoom($rooms, $items, $new, ['a3', 'a5']));
    }

    public function test_make_room_gathers_online_students_in_one_hybrid_room_when_there_is_no_virtual_room(): void
    {
        // Cada aula con 1 en línea y 2 presenciales (las dos híbridas, máximo 3): el presencial nuevo no cabe.
        $rooms = ['a' => $this->room(1), 'b' => $this->room(2)];
        $items = [
            1 => $this->item('a', 10, online: true), 2 => $this->item('a', 10), 3 => $this->item('a', 10),
            4 => $this->item('b', 10, online: true), 5 => $this->item('b', 10), 6 => $this->item('b', 10),
        ];

        $changes = RoomBalancer::makeRoom($rooms, $items, $this->item('', 10), ['a', 'b']);

        // Se intercambia un alumno en línea con un presencial: una híbrida (2 en línea + 1) y la otra solo presencial.
        $this->assertNotNull($changes);
        foreach ($changes as $id => $room) {
            $items[$id]['room'] = $room;
        }
        $hybrid = collect($items)->groupBy('room')->filter(fn ($students) => $students->contains('online', true));
        $this->assertCount(1, $hybrid);
    }
}
