<?php

/*
|--------------------------------------------------------------------------
| Ficha graduación
|--------------------------------------------------------------------------
| Formato impreso de la escuela (Excel "IQN3Fecha_graduacion"): versión, colores de cada nivel y renglones de
| Experiences. Los renglones van en el orden del formato; los clubs se reconocen por las letras de su abreviatura.
*/

return [

    'version' => '20250219',

    'levels' => [
        1 => [
            'title' => 'LEVEL ONE',
            'colors' => ['main' => '#132A43', 'head' => '#B7B7B7', 'tint' => '#C6C6C6', 'club' => '#ECECEC', 'empty' => '#FFFFFF', 'line' => '#A2B1A9', 'ink' => '#132A43'],
            'experiences' => ['CC' => 10, 'MOV' => 5, 'SB' => 5, 'FT' => 2],
        ],
        2 => [
            'title' => 'LEVEL TWO',
            'colors' => ['main' => '#2C9DE6', 'head' => '#9FC5E8', 'tint' => '#9FC5E8', 'club' => '#9FC5E8', 'empty' => '#9FC5E8', 'line' => '#6FA8DC', 'ink' => '#132A43'],
            'experiences' => ['CC' => 12, 'MOV' => 8, 'SB' => 7, 'FT' => 3, 'BC' => 2],
        ],
        3 => [
            'title' => 'LEVEL THREE',
            'colors' => ['main' => '#D19744', 'head' => '#F6B26B', 'tint' => '#F6B26B', 'club' => '#F6B26B', 'empty' => '#D19744', 'line' => '#FFD966', 'ink' => '#132A43'],
            'experiences' => ['CC' => 15, 'TT' => 10, 'SB' => 9, 'FT' => 4, 'BC' => 3],
        ],
    ],

    /* Segunda hoja del nivel 3: sigla => [primer número, último número]. */
    'extra' => ['CC' => [16, 40], 'MOV' => [1, 25], 'BC' => [1, 25], 'SB' => [1, 25], 'FT' => [1, 25], 'TT' => [1, 25]],

    /* Letras de la abreviatura del club (C12, M12, S23…) => sigla del formato. */
    'clubs' => ['C' => 'CC', 'M' => 'MOV', 'S' => 'SB', 'F' => 'FT', 'B' => 'BC', 'T' => 'TT'],

];
