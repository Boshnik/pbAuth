<?php
/**
 * Читатель QR-матрицы для tests/qr-code.php — отдельно от кодировщика.
 *
 * Нарочно ничего не берёт из Support\QrCode: если бы он звал те же функции
 * размещения, ошибка в них повторилась бы и при записи, и при чтении, и тест
 * был бы зелёным на нечитаемом коде. Поэтому всё здесь написано иначе:
 * служебные области — своей картой, выравнивающие узоры — формулой, а не
 * таблицей, информация формата — явным списком клеток, зигзаг — переключением
 * направления, проверка Рида — Соломона — синдромами, а не делением, поле
 * GF(256) — своими таблицами.
 */

final class QrReader
{
    /** Информация формата уровня L по маскам 0–7 — таблица C.1 стандарта. */
    public const FORMAT_L = [0x77C4, 0x72F3, 0x7DAA, 0x789D, 0x662F, 0x6318, 0x6C41, 0x6976];

    /** Уровня M — чтобы отличить код не того уровня от испорченного. */
    public const FORMAT_M = [0x5412, 0x5125, 0x5E7C, 0x5B4B, 0x45F9, 0x40CE, 0x4F97, 0x4AA0];

    /** Информация о версии 7–15 — таблица D.1 стандарта. */
    public const VERSION_INFO = [
        7 => 0x07C94, 8 => 0x085BC, 9 => 0x09A99, 10 => 0x0A4D3, 11 => 0x0BBF6,
        12 => 0x0C762, 13 => 0x0D847, 14 => 0x0E60D, 15 => 0x0F928,
    ];

    /** Уровень L: [коррекция в блоке, [длины блоков данных…]] — таблица 9 стандарта. */
    public const BLOCKS_L = [
        1 => [7, [19]],
        2 => [10, [34]],
        3 => [15, [55]],
        4 => [20, [80]],
        5 => [26, [108]],
        6 => [18, [68, 68]],
        7 => [20, [78, 78]],
        8 => [24, [97, 97]],
        9 => [30, [116, 116]],
        10 => [18, [68, 68, 69, 69]],
        11 => [20, [81, 81, 81, 81]],
        12 => [24, [92, 92, 93, 93]],
        13 => [26, [107, 107, 107, 107]],
        14 => [30, [115, 115, 115, 116]],
        15 => [22, [87, 87, 87, 87, 87, 88]],
    ];

    /** Сколько модулей остаётся после последнего кодового слова — таблица 1. */
    public const REMAINDER_BITS = [1 => 0, 2 => 7, 3 => 7, 4 => 7, 5 => 7, 6 => 7, 7 => 0, 8 => 0, 9 => 0, 10 => 0, 11 => 0, 12 => 0, 13 => 0, 14 => 3, 15 => 3];

    private static array $gfExp = [];
    private static array $gfLog = [];

    public static function version(array $matrix): int
    {
        $size = count($matrix);
        if (($size - 17) % 4 !== 0 || $size < 21) {
            throw new RuntimeException("сторона {$size} не бывает у QR");
        }

        return ($size - 17) >> 2;
    }

    /**
     * Центры выравнивающих узоров — формулой из приложения E, не таблицей.
     */
    public static function alignmentCenters(int $version): array
    {
        if ($version === 1) {
            return [];
        }

        $count = intdiv($version, 7) + 2;
        $size = 17 + 4 * $version;
        $step = $version === 32 ? 26 : intdiv($version * 4 + $count * 2 + 1, $count * 2 - 2) * 2;

        $centers = [];
        for ($i = 0, $pos = $size - 7; $i < $count - 1; $i++, $pos -= $step) {
            array_unshift($centers, $pos);
        }
        array_unshift($centers, 6);

        return $centers;
    }

    /**
     * Карта служебных модулей: [строка][столбец] => true.
     */
    public static function functionMap(int $version): array
    {
        $size = 17 + 4 * $version;
        $map = [];
        $mark = static function (int $r0, int $r1, int $c0, int $c1) use (&$map): void {
            for ($r = $r0; $r <= $r1; $r++) {
                for ($c = $c0; $c <= $c1; $c++) {
                    $map[$r][$c] = true;
                }
            }
        };

        // Поисковые узоры с разделителем и полосой формата.
        $mark(0, 8, 0, 8);
        $mark(0, 8, $size - 8, $size - 1);
        $mark($size - 8, $size - 1, 0, 8);
        // Синхронизация.
        $mark(6, 6, 0, $size - 1);
        $mark(0, $size - 1, 6, 6);

        $centers = static::alignmentCenters($version);
        foreach ($centers as $r) {
            foreach ($centers as $c) {
                $hitsFinder = ($r <= 8 && $c <= 8) || ($r <= 8 && $c >= $size - 9) || ($r >= $size - 9 && $c <= 8);
                if (!$hitsFinder) {
                    $mark($r - 2, $r + 2, $c - 2, $c + 2);
                }
            }
        }

        if ($version >= 7) {
            $mark(0, 5, $size - 11, $size - 9);
            $mark($size - 11, $size - 9, 0, 5);
        }

        return $map;
    }

    /**
     * Обе копии информации формата, от бита 14 к биту 0.
     */
    public static function formatCells(int $size): array
    {
        $first = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];

        $second = [];
        for ($r = $size - 1; $r >= $size - 7; $r--) {
            $second[] = [$r, 8];
        }
        for ($c = $size - 8; $c <= $size - 1; $c++) {
            $second[] = [8, $c];
        }

        return [$first, $second];
    }

    public static function readCells(array $matrix, array $cells): int
    {
        $value = 0;
        foreach ($cells as [$r, $c]) {
            $value = ($value << 1) | ($matrix[$r][$c] ? 1 : 0);
        }

        return $value;
    }

    /**
     * Маска по формату: обе копии обязаны совпасть и быть кодом уровня L.
     */
    public static function mask(array $matrix): int
    {
        [$first, $second] = static::formatCells(count($matrix));
        $a = static::readCells($matrix, $first);
        $b = static::readCells($matrix, $second);

        if ($a !== $b) {
            throw new RuntimeException(sprintf('копии формата расходятся: %04x и %04x', $a, $b));
        }

        if (in_array($a, static::FORMAT_M, true)) {
            throw new RuntimeException(sprintf('формат %04x — уровень M, ждали L', $a));
        }

        $mask = array_search($a, static::FORMAT_L, true);
        if ($mask === false) {
            throw new RuntimeException(sprintf('формат %04x — не код уровня L', $a));
        }

        return $mask;
    }

    /**
     * Обе копии версии: правый верхний блок читается по столбцам, левый
     * нижний — по строкам; бит 0 — в углу, ближнем к началу координат.
     */
    public static function versionInfo(array $matrix): array
    {
        $size = count($matrix);
        $topRight = 0;
        $bottomLeft = 0;
        for ($i = 17; $i >= 0; $i--) {
            $row = intdiv($i, 3);
            $col = $size - 11 + $i % 3;
            $topRight = ($topRight << 1) | ($matrix[$row][$col] ? 1 : 0);
            $bottomLeft = ($bottomLeft << 1) | ($matrix[$col][$row] ? 1 : 0);
        }

        return [$topRight, $bottomLeft];
    }

    public static function masked(int $mask, int $i, int $j): bool
    {
        return match ($mask) {
            0 => ($i + $j) % 2 === 0,
            1 => $i % 2 === 0,
            2 => $j % 3 === 0,
            3 => ($i + $j) % 3 === 0,
            4 => ((int)floor($i / 2) + (int)floor($j / 3)) % 2 === 0,
            5 => (($i * $j) % 2) + (($i * $j) % 3) === 0,
            6 => ((($i * $j) % 2) + (($i * $j) % 3)) % 2 === 0,
            7 => ((($i + $j) % 2) + (($i * $j) % 3)) % 2 === 0,
        };
    }

    /**
     * Модули данных по порядку, без маски.
     */
    public static function dataBits(array $matrix, int $version, int $mask): array
    {
        $size = count($matrix);
        $map = static::functionMap($version);
        $bits = [];

        $columns = [];
        for ($c = $size - 1; $c > 0; $c -= 2) {
            if ($c === 6) {
                $c--;
            }
            $columns[] = $c;
        }

        $up = true;
        foreach ($columns as $c) {
            $rows = $up ? range($size - 1, 0) : range(0, $size - 1);
            foreach ($rows as $r) {
                foreach ([$c, $c - 1] as $cc) {
                    if (empty($map[$r][$cc])) {
                        $bits[] = ($matrix[$r][$cc] xor static::masked($mask, $r, $cc)) ? 1 : 0;
                    }
                }
            }
            $up = !$up;
        }

        return $bits;
    }

    /**
     * Полное чтение: ['version', 'mask', 'text', 'free' => модулей данных].
     */
    public static function read(array $matrix): array
    {
        $version = static::version($matrix);
        $mask = static::mask($matrix);

        if ($version >= 7) {
            [$a, $b] = static::versionInfo($matrix);
            if ($a !== static::VERSION_INFO[$version] || $b !== static::VERSION_INFO[$version]) {
                throw new RuntimeException(sprintf('версия %d записана как %05x / %05x', $version, $a, $b));
            }
        }

        $bits = static::dataBits($matrix, $version, $mask);
        [$ecLength, $lengths] = static::BLOCKS_L[$version];
        $total = array_sum($lengths) + $ecLength * count($lengths);

        if (intdiv(count($bits), 8) !== $total || count($bits) % 8 !== static::REMAINDER_BITS[$version]) {
            throw new RuntimeException('модулей данных ' . count($bits) . ", ждали {$total} слов и " . static::REMAINDER_BITS[$version] . ' бит остатка');
        }

        $codewords = [];
        for ($k = 0; $k < $total; $k++) {
            $byte = 0;
            for ($b = 0; $b < 8; $b++) {
                $byte = ($byte << 1) | $bits[$k * 8 + $b];
            }
            $codewords[] = $byte;
        }

        // Разбор чередования: k-й байт данных каждого блока, пока у блока есть
        // данные, затем k-й байт коррекции каждого блока.
        $blocks = array_map(static fn() => [], $lengths);
        $pos = 0;
        for ($k = 0; $k < max($lengths); $k++) {
            foreach ($lengths as $n => $length) {
                if ($k < $length) {
                    $blocks[$n][] = $codewords[$pos++];
                }
            }
        }
        for ($k = 0; $k < $ecLength; $k++) {
            foreach ($lengths as $n => $length) {
                $blocks[$n][] = $codewords[$pos++];
            }
        }

        $data = [];
        foreach ($blocks as $n => $block) {
            if (!static::syndromesZero($block, $ecLength)) {
                throw new RuntimeException("блок {$n}: синдромы не нулевые");
            }
            $data = array_merge($data, array_slice($block, 0, $lengths[$n]));
        }

        return ['version' => $version, 'mask' => $mask, 'text' => static::parse($data, $version), 'free' => count($bits)];
    }

    /**
     * Байтовый режим: 0100, счётчик, байты, затем только терминатор и добивка.
     */
    public static function parse(array $data, int $version): string
    {
        $bits = '';
        foreach ($data as $byte) {
            $bits .= sprintf('%08b', $byte);
        }

        if (substr($bits, 0, 4) !== '0100') {
            throw new RuntimeException('режим ' . substr($bits, 0, 4) . ', а не байтовый');
        }

        $countLength = $version < 10 ? 8 : 16;
        $count = bindec(substr($bits, 4, $countLength));
        $offset = 4 + $countLength;

        $text = '';
        for ($i = 0; $i < $count; $i++) {
            $text .= chr(bindec(substr($bits, $offset, 8)));
            $offset += 8;
        }

        $tail = substr($bits, $offset);
        $terminator = min(4, strlen($tail));
        if (strspn($tail, '0', 0, $terminator) !== $terminator) {
            throw new RuntimeException('нет терминатора');
        }

        $afterByte = (int)ceil(($offset + $terminator) / 8);
        for ($i = $afterByte, $n = 0; $i < count($data); $i++, $n++) {
            if ($data[$i] !== ($n % 2 === 0 ? 0xEC : 0x11)) {
                throw new RuntimeException("добивка: байт {$i} = {$data[$i]}");
            }
        }

        return $text;
    }

    /**
     * Кодовое слово RS с порождающим ∏(x − α^i), i = 0…n−1, обращается в ноль
     * во всех α^i. Многочлен — байты блока от старшего.
     */
    public static function syndromesZero(array $block, int $ecLength): bool
    {
        static::gf();

        for ($i = 0; $i < $ecLength; $i++) {
            $x = static::$gfExp[$i];
            $acc = 0;
            foreach ($block as $byte) {
                $acc = static::gfMul($acc, $x) ^ $byte;
            }
            if ($acc !== 0) {
                return false;
            }
        }

        return true;
    }

    public static function gfMul(int $a, int $b): int
    {
        static::gf();

        return ($a && $b) ? static::$gfExp[(static::$gfLog[$a] + static::$gfLog[$b]) % 255] : 0;
    }

    /** α^k в GF(256) — для эталонов порождающих многочленов. */
    public static function alpha(int $k): int
    {
        static::gf();

        return static::$gfExp[$k % 255];
    }

    private static function gf(): void
    {
        if (static::$gfExp) {
            return;
        }

        $x = 1;
        for ($i = 0; $i < 510; $i++) {
            static::$gfExp[$i] = $x;
            if ($i < 255) {
                static::$gfLog[$x] = $i;
            }
            $x = ($x * 2) ^ (($x & 0x80) ? 0x11D : 0);
        }
    }

    /**
     * Штраф маски — своей реализацией правил 7.8.3.
     */
    public static function penalty(array $m): int
    {
        $n = count($m);
        $score = 0;

        for ($pass = 0; $pass < 2; $pass++) {
            for ($i = 0; $i < $n; $i++) {
                $run = 1;
                $line = [];
                for ($j = 0; $j < $n; $j++) {
                    $line[] = $pass === 0 ? $m[$i][$j] : $m[$j][$i];
                }
                for ($j = 1; $j <= $n; $j++) {
                    if ($j < $n && $line[$j] === $line[$j - 1]) {
                        $run++;
                        continue;
                    }
                    if ($run >= 5) {
                        $score += $run - 2;
                    }
                    $run = 1;
                }

                $patterns = [[1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0], [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1]];
                for ($j = 0; $j + 11 <= $n; $j++) {
                    $slice = array_map('intval', array_slice($line, $j, 11));
                    if ($slice === $patterns[0] || $slice === $patterns[1]) {
                        $score += 40;
                    }
                }
            }
        }

        $dark = 0;
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                $dark += $m[$i][$j] ? 1 : 0;
                if ($i + 1 < $n && $j + 1 < $n) {
                    $sum = $m[$i][$j] + $m[$i + 1][$j] + $m[$i][$j + 1] + $m[$i + 1][$j + 1];
                    if ($sum === 0 || $sum === 4) {
                        $score += 3;
                    }
                }
            }
        }

        $deviation = abs($dark * 20 - $n * $n * 10);
        $score += 10 * intdiv($deviation, $n * $n);

        return $score;
    }

    /**
     * Та же матрица под другой маской: снять свою, наложить новую, переписать
     * формат.
     */
    public static function remask(array $matrix, int $from, int $to): array
    {
        $size = count($matrix);
        $version = static::version($matrix);
        $map = static::functionMap($version);

        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if (empty($map[$r][$c])) {
                    $matrix[$r][$c] = ($matrix[$r][$c] xor static::masked($from, $r, $c) xor static::masked($to, $r, $c));
                }
            }
        }

        foreach (static::formatCells($size) as $cells) {
            foreach ($cells as $k => [$r, $c]) {
                $matrix[$r][$c] = ((static::FORMAT_L[$to] >> (14 - $k)) & 1) === 1;
            }
        }

        return $matrix;
    }
}
