<?php

namespace Boshnik\PbAuth\Support;

/**
 * QR-код по ISO/IEC 18004 — ровно то, что нужно для ссылки `otpauth://`.
 *
 * Своя реализация, без библиотеки: на площадках composer не запустить, а
 * отдавать ссылку с секретом чужому сервису картинок — значит отдать второй
 * фактор. Поэтому код рисуется здесь, в HTML самой страницы.
 *
 * Только байтовый режим и уровень коррекции L (7% повреждений): код читают
 * с экрана, а не с мятой бумаги, и чем реже модули, тем легче камере. Версии
 * с 1 по 15 — до 520 байт, ссылка приложения-аутентификатора занимает около
 * сотни. Версия выбирается по длине, маска — по штрафу из всех восьми.
 *
 * Координаты везде как в стандарте: `$matrix[$row][$col]`, true — тёмный
 * модуль. Без MODX: проверяет tests/qr-code.php, в том числе обратным чтением
 * собственным читателем.
 */
class QrCode
{
    public const MAX_VERSION = 15;
    public const QUIET_ZONE = 4;
    public const DEFAULT_MODULE = 5;
    public const MIN_MODULE = 3;

    /** Биты уровня коррекции L в информации формата. */
    protected const LEVEL_L = 0b01;

    /**
     * Уровень L по версиям: [кодовых слов коррекции в блоке,
     * блоков группы 1, данных в блоке группы 1, блоков группы 2, данных в блоке группы 2].
     */
    protected const BLOCKS = [
        1 => [7, 1, 19, 0, 0],
        2 => [10, 1, 34, 0, 0],
        3 => [15, 1, 55, 0, 0],
        4 => [20, 1, 80, 0, 0],
        5 => [26, 1, 108, 0, 0],
        6 => [18, 2, 68, 0, 0],
        7 => [20, 2, 78, 0, 0],
        8 => [24, 2, 97, 0, 0],
        9 => [30, 2, 116, 0, 0],
        10 => [18, 2, 68, 2, 69],
        11 => [20, 4, 81, 0, 0],
        12 => [24, 2, 92, 2, 93],
        13 => [26, 4, 107, 0, 0],
        14 => [30, 3, 115, 1, 116],
        15 => [22, 5, 87, 1, 88],
    ];

    /** Центры выравнивающих узоров по версиям (строки и столбцы одни и те же). */
    protected const ALIGNMENT = [
        1 => [],
        2 => [6, 18],
        3 => [6, 22],
        4 => [6, 26],
        5 => [6, 30],
        6 => [6, 34],
        7 => [6, 22, 38],
        8 => [6, 24, 42],
        9 => [6, 26, 46],
        10 => [6, 28, 50],
        11 => [6, 30, 54],
        12 => [6, 32, 58],
        13 => [6, 34, 62],
        14 => [6, 26, 46, 66],
        15 => [6, 26, 48, 70],
    ];

    /** @var int[]|null */
    protected static $exp;
    /** @var int[]|null */
    protected static $log;

    /**
     * Кодирует строку: ['version' => …, 'mask' => …, 'matrix' => bool[][]].
     *
     * @throws \InvalidArgumentException строка не влезает в версию 15
     */
    public static function encode(string $data): array
    {
        $version = static::versionFor(strlen($data));
        if ($version === null) {
            throw new \InvalidArgumentException('QR: ' . strlen($data) . ' bytes do not fit version ' . static::MAX_VERSION);
        }

        $codewords = static::interleave(static::dataCodewords($data, $version), $version);

        [$base, $reserved] = static::functionPatterns($version);
        $base = static::placeCodewords($base, $reserved, $codewords);

        $best = null;
        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = static::drawFormat(static::applyMask($base, $reserved, $mask), $mask);
            if ($version >= 7) {
                $candidate = static::drawVersion($candidate, $version);
            }

            $penalty = static::penalty($candidate);
            if ($penalty < $bestPenalty) {
                $best = $candidate;
                $bestMask = $mask;
                $bestPenalty = $penalty;
            }
        }

        return ['version' => $version, 'mask' => $bestMask, 'matrix' => $best];
    }

    /**
     * @return bool[][]
     */
    public static function matrix(string $data): array
    {
        return static::encode($data)['matrix'];
    }

    /**
     * Части SVG для шаблона: `view` — сторона viewBox в модулях вместе с тихой
     * зоной, `size` — сторона в пикселях, `path` — контур тёмных модулей (одни
     * латинские буквы, цифры и пробелы — печатается экранированным).
     *
     * Размер задаётся пикселями на модуль, а не итоговой стороной: при дробном
     * модуле браузер размывает или съедает границы, и камера телефона код с
     * экрана не берёт. Меньше MIN_MODULE пикселей не бывает.
     */
    public static function svgParts(string $data, int $module = self::DEFAULT_MODULE): array
    {
        $matrix = static::matrix($data);
        $view = count($matrix) + 2 * static::QUIET_ZONE;

        return [
            'view' => $view,
            'size' => $view * static::moduleSize($module),
            'path' => static::path($matrix),
        ];
    }

    public static function moduleSize(int $module): int
    {
        return max(static::MIN_MODULE, $module);
    }

    /**
     * Готовый inline SVG: чёрное на белом, тихая зона четыре модуля, без
     * внешних ресурсов.
     */
    public static function svg(string $data, int $module = self::DEFAULT_MODULE): string
    {
        $parts = static::svgParts($data, $module);

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" width="%2$d" height="%2$d" shape-rendering="crispEdges">'
            . '<rect width="%1$d" height="%1$d" fill="#fff"/><path fill="#000" d="%3$s"/></svg>',
            $parts['view'],
            $parts['size'],
            $parts['path']
        );
    }

    /**
     * Контур: подряд идущие тёмные модули строки — один прямоугольник.
     *
     * @param bool[][] $matrix
     */
    public static function path(array $matrix): string
    {
        $parts = [];
        $quiet = static::QUIET_ZONE;

        foreach ($matrix as $row => $cells) {
            $count = count($cells);
            for ($col = 0; $col < $count; $col++) {
                if (!$cells[$col]) {
                    continue;
                }

                $start = $col;
                while ($col + 1 < $count && $cells[$col + 1]) {
                    $col++;
                }

                $width = $col - $start + 1;
                $parts[] = 'M' . ($start + $quiet) . ' ' . ($row + $quiet) . 'h' . $width . 'v1h-' . $width . 'z';
            }
        }

        return implode('', $parts);
    }

    /* ------------------------------------------------------------------ */
    /* Данные                                                              */
    /* ------------------------------------------------------------------ */

    public static function size(int $version): int
    {
        return 17 + 4 * $version;
    }

    public static function dataCapacity(int $version): int
    {
        [, $blocks1, $data1, $blocks2, $data2] = static::BLOCKS[$version];

        return $blocks1 * $data1 + $blocks2 * $data2;
    }

    public static function totalCodewords(int $version): int
    {
        [$ec, $blocks1, , $blocks2] = static::BLOCKS[$version];

        return static::dataCapacity($version) + $ec * ($blocks1 + $blocks2);
    }

    /**
     * Длина счётчика символов байтового режима: 8 бит до версии 9, дальше 16.
     */
    public static function countBits(int $version): int
    {
        return $version <= 9 ? 8 : 16;
    }

    /**
     * Наименьшая версия, в которую влезают `$bytes` байт, или null.
     */
    public static function versionFor(int $bytes): ?int
    {
        for ($version = 1; $version <= static::MAX_VERSION; $version++) {
            if (4 + static::countBits($version) + 8 * $bytes <= static::dataCapacity($version) * 8) {
                return $version;
            }
        }

        return null;
    }

    /**
     * Кодовые слова данных до коррекции: режим 0100, счётчик, байты,
     * терминатор, добивка нулями до байта и чередованием 0xEC 0x11.
     *
     * @return int[]
     */
    public static function dataCodewords(string $data, int $version): array
    {
        $capacity = static::dataCapacity($version) * 8;
        $bits = [];

        static::pushBits($bits, 0b0100, 4);
        static::pushBits($bits, strlen($data), static::countBits($version));
        foreach (str_split($data) as $char) {
            if ($char !== '') {
                static::pushBits($bits, ord($char), 8);
            }
        }

        if (count($bits) > $capacity) {
            throw new \InvalidArgumentException('QR: data do not fit version ' . $version);
        }

        static::pushBits($bits, 0, min(4, $capacity - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }

        $codewords = [];
        foreach (array_chunk($bits, 8) as $byte) {
            $value = 0;
            foreach ($byte as $bit) {
                $value = ($value << 1) | $bit;
            }
            $codewords[] = $value;
        }

        for ($pad = 0; count($codewords) < static::dataCapacity($version); $pad++) {
            $codewords[] = $pad % 2 === 0 ? 0xEC : 0x11;
        }

        return $codewords;
    }

    /**
     * Блоки данных, коррекция Рида — Соломона к каждому и чередование:
     * сначала данные по столбцам, затем коррекция по столбцам.
     *
     * @param int[] $data
     * @return int[]
     */
    public static function interleave(array $data, int $version): array
    {
        [$ec, $blocks1, $data1, $blocks2, $data2] = static::BLOCKS[$version];

        $blocks = [];
        $offset = 0;
        foreach (array_merge(array_fill(0, $blocks1, $data1), array_fill(0, $blocks2, $data2)) as $length) {
            $chunk = array_slice($data, $offset, $length);
            $offset += $length;
            $blocks[] = [$chunk, static::reedSolomon($chunk, $ec)];
        }

        $result = [];
        $longest = max($data1, $data2);
        for ($i = 0; $i < $longest; $i++) {
            foreach ($blocks as [$chunk]) {
                if ($i < count($chunk)) {
                    $result[] = $chunk[$i];
                }
            }
        }

        for ($i = 0; $i < $ec; $i++) {
            foreach ($blocks as [, $correction]) {
                $result[] = $correction[$i];
            }
        }

        return $result;
    }

    /**
     * Остаток от деления данных, умноженных на x^n, на порождающий многочлен
     * (x - α^0)…(x - α^(n-1)) над GF(256) с многочленом 0x11D.
     *
     * @param int[] $data
     * @return int[]
     */
    public static function reedSolomon(array $data, int $degree): array
    {
        $generator = static::generator($degree);
        $remainder = array_fill(0, $degree, 0);

        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($remainder);
            $remainder[] = 0;
            for ($i = 0; $i < $degree; $i++) {
                $remainder[$i] ^= static::multiply($generator[$i + 1], $factor);
            }
        }

        return $remainder;
    }

    /**
     * Коэффициенты порождающего многочлена от старшего (всегда 1).
     *
     * @return int[]
     */
    public static function generator(int $degree): array
    {
        $poly = [1];
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($poly) + 1, 0);
            foreach ($poly as $j => $coefficient) {
                $next[$j] ^= $coefficient;
                $next[$j + 1] ^= static::multiply($coefficient, static::exp($i));
            }
            $poly = $next;
        }

        return $poly;
    }

    public static function multiply(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        static::tables();

        return static::$exp[(static::$log[$a] + static::$log[$b]) % 255];
    }

    protected static function exp(int $power): int
    {
        static::tables();

        return static::$exp[$power % 255];
    }

    protected static function tables(): void
    {
        if (static::$exp !== null) {
            return;
        }

        $exp = [];
        $log = array_fill(0, 256, 0);
        $value = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $value;
            $log[$value] = $i;
            $value <<= 1;
            if ($value & 0x100) {
                $value ^= 0x11D;
            }
        }

        static::$exp = $exp;
        static::$log = $log;
    }

    protected static function pushBits(array &$bits, int $value, int $length): void
    {
        for ($i = $length - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Служебная информация                                                */
    /* ------------------------------------------------------------------ */

    /**
     * 15 бит информации формата уровня L: пять бит данных, десять BCH
     * (многочлен 0x537), поверх маска 0x5412.
     */
    public static function formatBits(int $mask): int
    {
        $data = (static::LEVEL_L << 3) | ($mask & 7);

        return (($data << 10) | static::bchRemainder($data, 0x537, 10)) ^ 0x5412;
    }

    /**
     * 18 бит информации о версии: шесть бит версии и двенадцать BCH
     * (многочлен 0x1F25). Только с версии 7.
     */
    public static function versionBits(int $version): int
    {
        return ($version << 12) | static::bchRemainder($version, 0x1F25, 12);
    }

    protected static function bchRemainder(int $data, int $poly, int $degree): int
    {
        $value = $data << $degree;
        $top = 1 << $degree;

        for ($bit = 31; $bit >= $degree; $bit--) {
            if ($value & ($top << ($bit - $degree))) {
                $value ^= $poly << ($bit - $degree);
            }
        }

        return $value;
    }

    /* ------------------------------------------------------------------ */
    /* Матрица                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Поисковые узоры с разделителями, линии синхронизации, выравнивающие
     * узоры, тёмный модуль и место под формат и версию.
     *
     * @return array{0: bool[][], 1: bool[][]} модули и признак «служебный»
     */
    public static function functionPatterns(int $version): array
    {
        $size = static::size($version);
        $modules = array_fill(0, $size, array_fill(0, $size, false));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        $set = static function (int $row, int $col, bool $dark) use (&$modules, &$reserved, $size): void {
            if ($row >= 0 && $row < $size && $col >= 0 && $col < $size) {
                $modules[$row][$col] = $dark;
                $reserved[$row][$col] = true;
            }
        };

        foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$top, $left]) {
            for ($dr = -1; $dr <= 7; $dr++) {
                for ($dc = -1; $dc <= 7; $dc++) {
                    $ring = max(abs($dr - 3), abs($dc - 3));
                    $set($top + $dr, $left + $dc, $ring !== 2 && $ring !== 4);
                }
            }
        }

        for ($i = 8; $i < $size - 8; $i++) {
            $set(6, $i, $i % 2 === 0);
            $set($i, 6, $i % 2 === 0);
        }

        $centers = static::ALIGNMENT[$version];
        $last = count($centers) - 1;
        foreach ($centers as $a => $row) {
            foreach ($centers as $b => $col) {
                if (($a === 0 && $b === 0) || ($a === 0 && $b === $last) || ($a === $last && $b === 0)) {
                    continue;
                }

                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $set($row + $dr, $col + $dc, max(abs($dr), abs($dc)) !== 1);
                    }
                }
            }
        }

        for ($i = 0; $i < 9; $i++) {
            $reserved[8][$i] = true;
            $reserved[$i][8] = true;
        }
        for ($i = 0; $i < 8; $i++) {
            $reserved[8][$size - 1 - $i] = true;
            $reserved[$size - 1 - $i][8] = true;
        }
        $set($size - 8, 8, true);

        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $reserved[$i][$size - 11 + $j] = true;
                    $reserved[$size - 11 + $j][$i] = true;
                }
            }
        }

        return [$modules, $reserved];
    }

    /**
     * Раскладка зигзагом: парами столбцов справа налево, попеременно вверх и
     * вниз, в обход столбца синхронизации и служебных модулей. Старший бит
     * кодового слова — первым. Остаток модулей — нули.
     *
     * @param int[] $codewords
     */
    public static function placeCodewords(array $modules, array $reserved, array $codewords): array
    {
        $size = count($modules);
        $total = count($codewords) * 8;
        $index = 0;

        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }

            $upward = (($right + 1) & 2) === 0;
            for ($step = 0; $step < $size; $step++) {
                $row = $upward ? $size - 1 - $step : $step;
                for ($j = 0; $j < 2; $j++) {
                    $col = $right - $j;
                    if ($reserved[$row][$col]) {
                        continue;
                    }

                    $bit = false;
                    if ($index < $total) {
                        $bit = (($codewords[$index >> 3] >> (7 - ($index & 7))) & 1) === 1;
                        $index++;
                    }
                    $modules[$row][$col] = $bit;
                }
            }
        }

        return $modules;
    }

    public static function maskBit(int $mask, int $row, int $col): bool
    {
        switch ($mask) {
            case 0:
                return ($row + $col) % 2 === 0;
            case 1:
                return $row % 2 === 0;
            case 2:
                return $col % 3 === 0;
            case 3:
                return ($row + $col) % 3 === 0;
            case 4:
                return (intdiv($row, 2) + intdiv($col, 3)) % 2 === 0;
            case 5:
                return ($row * $col) % 2 + ($row * $col) % 3 === 0;
            case 6:
                return (($row * $col) % 2 + ($row * $col) % 3) % 2 === 0;
            default:
                return (($row + $col) % 2 + ($row * $col) % 3) % 2 === 0;
        }
    }

    public static function applyMask(array $modules, array $reserved, int $mask): array
    {
        $size = count($modules);
        for ($row = 0; $row < $size; $row++) {
            for ($col = 0; $col < $size; $col++) {
                if (!$reserved[$row][$col] && static::maskBit($mask, $row, $col)) {
                    $modules[$row][$col] = !$modules[$row][$col];
                }
            }
        }

        return $modules;
    }

    /**
     * Две копии информации формата. Бит 0 — младший.
     */
    public static function drawFormat(array $modules, int $mask): array
    {
        $size = count($modules);
        $bits = static::formatBits($mask);
        $bit = static function (int $i) use ($bits): bool {
            return (($bits >> $i) & 1) === 1;
        };

        for ($i = 0; $i <= 5; $i++) {
            $modules[$i][8] = $bit($i);
        }
        $modules[7][8] = $bit(6);
        $modules[8][8] = $bit(7);
        $modules[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) {
            $modules[8][14 - $i] = $bit($i);
        }

        for ($i = 0; $i < 8; $i++) {
            $modules[8][$size - 1 - $i] = $bit($i);
        }
        for ($i = 8; $i < 15; $i++) {
            $modules[$size - 15 + $i][8] = $bit($i);
        }
        $modules[$size - 8][8] = true;

        return $modules;
    }

    /**
     * Две копии информации о версии: блоки 6×3 у правого верхнего и левого
     * нижнего поисковых узоров.
     */
    public static function drawVersion(array $modules, int $version): array
    {
        $size = count($modules);
        $bits = static::versionBits($version);

        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $a = $size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $modules[$b][$a] = $dark;
            $modules[$a][$b] = $dark;
        }

        return $modules;
    }

    /* ------------------------------------------------------------------ */
    /* Штраф маски                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Сумма четырёх правил стандарта: серии одного цвета от пяти, квадраты
     * 2×2, узор 1:1:3:1:1 с четырьмя светлыми сбоку, отклонение доли тёмных
     * от половины.
     *
     * @param bool[][] $matrix
     */
    public static function penalty(array $matrix): int
    {
        $size = count($matrix);
        $penalty = 0;
        $dark = 0;

        $lines = [];
        for ($i = 0; $i < $size; $i++) {
            $row = '';
            $col = '';
            for ($j = 0; $j < $size; $j++) {
                $row .= $matrix[$i][$j] ? '1' : '0';
                $col .= $matrix[$j][$i] ? '1' : '0';
            }
            $lines[] = $row;
            $lines[] = $col;
            $dark += substr_count($row, '1');
        }

        foreach ($lines as $line) {
            if (preg_match_all('~0{5,}|1{5,}~', $line, $runs)) {
                foreach ($runs[0] as $run) {
                    $penalty += 3 + strlen($run) - 5;
                }
            }

            for ($k = 0; $k + 11 <= $size; $k++) {
                $window = substr($line, $k, 11);
                if ($window === '10111010000' || $window === '00001011101') {
                    $penalty += 40;
                }
            }
        }

        for ($i = 0; $i < $size - 1; $i++) {
            for ($j = 0; $j < $size - 1; $j++) {
                $color = $matrix[$i][$j];
                if ($matrix[$i][$j + 1] === $color && $matrix[$i + 1][$j] === $color && $matrix[$i + 1][$j + 1] === $color) {
                    $penalty += 3;
                }
            }
        }

        $percent = $dark * 100 / ($size * $size);
        $penalty += 10 * (int)floor(abs($percent - 50) / 5);

        return $penalty;
    }
}
