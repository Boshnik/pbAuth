<?php
/**
 * Кодировщик QR (Support\QrCode) без декодера и без телефона.
 *
 * Настоящего сканера на машинах нет, поэтому проверка из четырёх слоёв:
 *
 * - Рид — Соломон на известных эталонах: «HELLO WORLD» 1-M и 1-Q из
 *   разборов стандарта, «01234567» 1-M из приложения I стандарта и
 *   порождающие многочлены степеней 7, 10 и 13 из приложения A (уровень L
 *   версий 1–2 и 1-Q). Данные «HELLO WORLD» собираются здесь же
 *   алфавитно-цифровым режимом, которого в кодировщике нет, — так
 *   проверяется и добивка 0xEC 0x11;
 * - поток данных байтового режима, собранный здесь строкой из нулей и единиц,
 *   против кодировщика; ёмкости версий уровня L против таблицы 7 стандарта;
 * - информация формата и версии против таблиц C.1 и D.1, структура матрицы:
 *   поисковые узоры, синхронизация, тёмный модуль, выравнивающие узоры на
 *   местах, вычисленных формулой, а не таблицей кодировщика;
 * - обратное чтение читателем tests/support/qr-reader.php, написанным
 *   отдельно: маска по формату, зигзаг, разбор блоков, синдромы, разбор
 *   режима и добивки — для всех версий 1–15 и случайных строк. И выбор маски:
 *   у выбранной наименьший штраф, посчитанный читателем.
 *
 * Что это не доказывает: что телефон код прочтёт. Сканированием на dev это
 * проверяет человек — tests/output/qr-sample.svg. Поэтому здесь же то, что
 * сканированию помогает: уровень L, короткая ссылка Totp::uri() и целое
 * число пикселей на модуль.
 *
 *   php tests/qr-code.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/QrCode.php';
require __DIR__ . '/../core/components/pbauth/src/Support/Totp.php';
require __DIR__ . '/support/qr-reader.php';

use Boshnik\PbAuth\Support\QrCode;
use Boshnik\PbAuth\Support\Totp;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 62 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

mt_srand(20261213);

function random_bytes_seeded(int $length): string
{
    $s = '';
    for ($i = 0; $i < $length; $i++) {
        $s .= chr(mt_rand(0, 255));
    }

    return $s;
}

echo '--- Рид — Соломон на эталонах ---', PHP_EOL;

/** Алфавитно-цифровой режим 1-го уровня — только ради эталона «HELLO WORLD». */
function alnum_codewords(string $text, int $capacity): array
{
    $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';
    $bits = '0010' . sprintf('%09b', strlen($text));
    foreach (str_split($text, 2) as $pair) {
        $bits .= strlen($pair) === 2
            ? sprintf('%011b', strpos($alphabet, $pair[0]) * 45 + strpos($alphabet, $pair[1]))
            : sprintf('%06b', strpos($alphabet, $pair));
    }
    $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
    $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
    $out = array_map('bindec', str_split($bits, 8));
    for ($i = 0; count($out) < $capacity; $i++) {
        $out[] = $i % 2 ? 17 : 236;
    }

    return $out;
}

$helloM = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17];
check('«HELLO WORLD» 1-M: данные', alnum_codewords('HELLO WORLD', 16) === $helloM);
check('«HELLO WORLD» 1-M: коррекция', QrCode::reedSolomon($helloM, 10) === [196, 35, 39, 119, 235, 215, 231, 226, 93, 23]);

$helloQ = alnum_codewords('HELLO WORLD', 13);
check('«HELLO WORLD» 1-Q: коррекция', QrCode::reedSolomon($helloQ, 13) === [168, 72, 22, 82, 217, 54, 156, 0, 46, 15, 180, 122, 16]);

$iso = [16, 32, 12, 86, 97, 128, 236, 17, 236, 17, 236, 17, 236, 17, 236, 17];
check('«01234567» 1-M (прил. I): коррекция', QrCode::reedSolomon($iso, 10) === [165, 36, 212, 193, 237, 54, 199, 135, 44, 85]);

// Остаток x^n по модулю g(x) — это сам g(x) без старшего члена.
$generators = [
    7 => [87, 229, 146, 149, 238, 102, 21],
    10 => [251, 67, 46, 61, 118, 70, 64, 94, 32, 45],
    13 => [74, 152, 176, 100, 86, 100, 106, 104, 130, 218, 206, 140, 78],
];
foreach ($generators as $degree => $exponents) {
    check("порождающий многочлен степени {$degree} (прил. A)", QrCode::reedSolomon([1], $degree) === array_map([QrReader::class, 'alpha'], $exponents));
}

$okSyndromes = true;
foreach ([7, 10, 15, 18, 20, 22, 24, 26, 30] as $degree) {
    $block = array_map(static fn() => mt_rand(0, 255), range(1, 40));
    $okSyndromes = $okSyndromes && QrReader::syndromesZero(array_merge($block, QrCode::reedSolomon($block, $degree)), $degree);
}
check('коррекция всех длин уровня L проходит синдромы читателя', $okSyndromes);

echo PHP_EOL, '--- Поток данных байтового режима ---', PHP_EOL;

/** Ожидаемые слова данных, собранные строкой битов. */
function byte_mode_expected(string $text, int $version, int $capacity): array
{
    $bits = '0100' . sprintf($version < 10 ? '%08b' : '%016b', strlen($text));
    for ($i = 0; $i < strlen($text); $i++) {
        $bits .= sprintf('%08b', ord($text[$i]));
    }
    $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
    if (strlen($bits) % 8) {
        $bits .= str_repeat('0', 8 - strlen($bits) % 8);
    }
    $words = array_map('bindec', str_split($bits, 8));
    $pad = [0xEC, 0x11];
    for ($i = 0; count($words) < $capacity; $i++) {
        $words[] = $pad[$i % 2];
    }

    return $words;
}

foreach ([[1, 'hello'], [1, str_repeat('x', 14)], [9, random_bytes_seeded(100)], [10, random_bytes_seeded(200)], [15, random_bytes_seeded(520)], [12, '']] as [$v, $text]) {
    $capacity = QrCode::dataCapacity($v);
    check("версия {$v}, " . strlen($text) . ' байт', QrCode::dataCodewords($text, $v) === byte_mode_expected($text, $v, $capacity));
}

echo PHP_EOL, '--- Ёмкость и блоки по таблицам стандарта ---', PHP_EOL;

// Таблица 7: байтов в байтовом режиме на уровне L.
$capacityL = [1 => 17, 32, 53, 78, 106, 134, 154, 192, 230, 271, 321, 367, 425, 458, 520];
$capOk = true;
$capDetail = '';
foreach ($capacityL as $v => $bytes) {
    $next = $v < 15 ? $v + 1 : null;
    if (QrCode::versionFor($bytes) !== $v || QrCode::versionFor($bytes + 1) !== $next) {
        $capOk = false;
        $capDetail .= " v{$v}";
    }
}
check('версия по длине: граница каждой версии', $capOk, $capDetail);

$blocksOk = true;
foreach (QrReader::BLOCKS_L as $v => [$ec, $lengths]) {
    $blocksOk = $blocksOk
        && QrCode::dataCapacity($v) === array_sum($lengths)
        && QrCode::totalCodewords($v) === array_sum($lengths) + $ec * count($lengths);
}
check('слова данных и коррекции по версиям', $blocksOk);

$freeOk = true;
for ($v = 1; $v <= 15; $v++) {
    $size = 17 + 4 * $v;
    $map = QrReader::functionMap($v);
    $free = 0;
    for ($r = 0; $r < $size; $r++) {
        for ($c = 0; $c < $size; $c++) {
            $free += empty($map[$r][$c]) ? 1 : 0;
        }
    }
    $freeOk = $freeOk && intdiv($free, 8) === QrCode::totalCodewords($v) && $free % 8 === QrReader::REMAINDER_BITS[$v];
}
check('модулей под данные ровно на все слова плюс остаток', $freeOk);

echo PHP_EOL, '--- Формат и версия ---', PHP_EOL;

$formatOk = true;
foreach (QrReader::FORMAT_L as $mask => $expected) {
    $formatOk = $formatOk && QrCode::formatBits($mask) === $expected;
}
check('информация формата L, маски 0–7 (табл. C.1)', $formatOk);
check('биты уровня в формате — 01 (L)', ((QrCode::formatBits(0) ^ 0x5412) >> 13) === 0b01);

$versionOk = true;
foreach (QrReader::VERSION_INFO as $v => $expected) {
    $versionOk = $versionOk && QrCode::versionBits($v) === $expected;
}
check('информация о версии 7–15 (табл. D.1)', $versionOk);

echo PHP_EOL, '--- Структура матрицы, версии 1–15 ---', PHP_EOL;

function finder_ok(array $m, int $top, int $left): bool
{
    $size = count($m);
    for ($r = -1; $r <= 7; $r++) {
        for ($c = -1; $c <= 7; $c++) {
            $rr = $top + $r;
            $cc = $left + $c;
            if ($rr < 0 || $cc < 0 || $rr >= $size || $cc >= $size) {
                continue;
            }
            $inside = $r >= 0 && $r <= 6 && $c >= 0 && $c <= 6;
            $dark = $inside && ($r === 0 || $r === 6 || $c === 0 || $c === 6 || ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4));
            if ($m[$rr][$cc] !== $dark) {
                return false;
            }
        }
    }

    return true;
}

$samples = [];
for ($v = 1; $v <= 15; $v++) {
    $min = $v === 1 ? 0 : $capacityL[$v - 1] + 1;
    $max = $capacityL[$v];
    $samples[$v] = [random_bytes_seeded($min), random_bytes_seeded($max)];
    for ($k = 0; $k < 4; $k++) {
        $samples[$v][] = random_bytes_seeded(mt_rand($min, $max));
    }
}

for ($v = 1; $v <= 15; $v++) {
    $encoded = QrCode::encode($samples[$v][1]);
    $m = $encoded['matrix'];
    $size = count($m);
    $problems = [];

    if ($encoded['version'] !== $v || $size !== 17 + 4 * $v) {
        $problems[] = "версия {$encoded['version']}, сторона {$size}";
    }
    foreach ($m as $row) {
        if (count($row) !== $size || array_filter($row, static fn($x) => !is_bool($x))) {
            $problems[] = 'не квадрат из bool';
            break;
        }
    }
    if (!finder_ok($m, 0, 0) || !finder_ok($m, 0, $size - 7) || !finder_ok($m, $size - 7, 0)) {
        $problems[] = 'поисковый узор';
    }
    for ($i = 8; $i < $size - 8; $i++) {
        if ($m[6][$i] !== ($i % 2 === 0) || $m[$i][6] !== ($i % 2 === 0)) {
            $problems[] = "синхронизация на {$i}";
            break;
        }
    }
    if ($m[4 * $v + 9][8] !== true) {
        $problems[] = 'тёмный модуль';
    }
    $centers = QrReader::alignmentCenters($v);
    $last = count($centers) - 1;
    foreach ($centers as $a => $r) {
        foreach ($centers as $b => $c) {
            if (($a === 0 && $b === 0) || ($a === 0 && $b === $last) || ($a === $last && $b === 0)) {
                continue;
            }
            for ($dr = -2; $dr <= 2; $dr++) {
                for ($dc = -2; $dc <= 2; $dc++) {
                    $dark = abs($dr) === 2 || abs($dc) === 2 || ($dr === 0 && $dc === 0);
                    if ($m[$r + $dr][$c + $dc] !== $dark) {
                        $problems[] = "выравнивание ({$r},{$c})";
                        break 4;
                    }
                }
            }
        }
    }

    check("версия {$v}: узоры на местах", $problems === [], implode(', ', array_unique($problems)));
}

echo PHP_EOL, '--- Обратное чтение независимым читателем ---', PHP_EOL;

for ($v = 1; $v <= 15; $v++) {
    $errors = [];
    foreach ($samples[$v] as $n => $text) {
        try {
            $encoded = QrCode::encode($text);
            $read = QrReader::read($encoded['matrix']);
            if ($read['text'] !== $text) {
                $errors[] = "#{$n}: строка не та";
            }
            if ($read['version'] !== $v || $read['mask'] !== $encoded['mask']) {
                $errors[] = "#{$n}: версия {$read['version']}, маска {$read['mask']}/{$encoded['mask']}";
            }
        } catch (\Throwable $e) {
            $errors[] = "#{$n} (" . strlen($text) . ' байт): ' . $e->getMessage();
        }
    }
    check("версия {$v}: " . count($samples[$v]) . ' строк читаются обратно', $errors === [], implode('; ', $errors));
}

echo PHP_EOL, '--- Ссылка Totp::uri() ---', PHP_EOL;

$secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
$uri = Totp::uri($secret, 'user@example.com', 'ComStil');
check('вид ссылки без параметров по умолчанию', $uri === 'otpauth://totp/ComStil:user%40example.com?secret=' . $secret . '&issuer=ComStil', $uri);
check('нет algorithm, digits, period', !preg_match('~algorithm=|digits=|period=~', $uri));
check('длина ссылки ' . strlen($uri) . ' байт', strlen($uri) === 96);

// Настоящая длина: почта ~28 знаков, секрет 32 знака — 108 байт.
$realUri = Totp::uri($secret, 'ivan.petrov.example@gmail.com', 'ComStil');
$real = QrCode::encode($realUri);
check('ссылка обычной длины (' . strlen($realUri) . ' байт) — версия ' . $real['version'], $real['version'] <= 6);

$read = QrReader::read(QrCode::matrix($uri));
check('ссылка otpauth:// читается обратно', $read['text'] === $uri, (string)$read['text']);
check('ссылка otpauth:// — версия ' . $read['version'], $read['version'] <= 5);

$utf = 'Сайт «Комстиль» — 二要素認証 ✓';
check('UTF-8 байты читаются обратно', QrReader::read(QrCode::matrix($utf))['text'] === $utf);

echo PHP_EOL, '--- Маска: наименьший штраф ---', PHP_EOL;

foreach ([1, 4, 7, 10, 15] as $v) {
    $encoded = QrCode::encode($samples[$v][2]);
    $scores = [];
    $same = true;
    for ($mask = 0; $mask < 8; $mask++) {
        $candidate = QrReader::remask($encoded['matrix'], $encoded['mask'], $mask);
        $scores[$mask] = QrReader::penalty($candidate);
        $same = $same && QrCode::penalty($candidate) === $scores[$mask];
        if ($mask !== $encoded['mask'] && QrReader::read($candidate)['text'] !== $samples[$v][2]) {
            $same = false;
        }
    }
    $best = array_search(min($scores), $scores, true);
    check("версия {$v}: выбрана маска {$encoded['mask']}, наименьший штраф у {$best}", $best === $encoded['mask'], implode(',', $scores));
    check("версия {$v}: штраф кодировщика = штраф читателя", $same);
}

echo PHP_EOL, '--- SVG ---', PHP_EOL;

$matrix = QrCode::matrix($uri);
$svg = QrCode::svg($uri, 6);
$view = count($matrix) + 8;
$px = $view * 6;

check('корень svg с размером и viewBox', str_starts_with($svg, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $view . ' ' . $view . '" width="' . $px . '" height="' . $px . '"'));
check('crispEdges, белый фон, чёрные модули', str_contains($svg, 'shape-rendering="crispEdges"') && str_contains($svg, 'fill="#fff"') && str_contains($svg, 'fill="#000"'));
check('без внешних ресурсов', !preg_match('~href|<image|url\(|<script|https?://(?!www\.w3\.org/2000/svg")~i', $svg));
check('svgParts: путь только из безопасных знаков', preg_match('~^[Mhvz0-9 \-]+$~', QrCode::svgParts($uri)['path']) === 1);

// Путь обратно в матрицу: каждый прямоугольник — модули строки.
preg_match_all('~M(\d+) (\d+)h(\d+)v1h-(\d+)z~', QrCode::path($matrix), $rects, PREG_SET_ORDER);
$back = array_fill(0, count($matrix), array_fill(0, count($matrix), false));
$pathOk = true;
foreach ($rects as [, $x, $y, $w, $w2]) {
    $pathOk = $pathOk && $w === $w2;
    for ($i = 0; $i < (int)$w; $i++) {
        $back[(int)$y - 4][(int)$x - 4 + $i] = true;
    }
}
check('контур svg совпадает с матрицей (тихая зона 4)', $pathOk && $back === $matrix);
$one = QrCode::svgParts('x');
check('по умолчанию 5 px на модуль: 21 + 8 = 29 → 145 px', $one['view'] === 29 && $one['size'] === 145);
check('размер — целое число пикселей на модуль', QrCode::svgParts('x', 7)['size'] === 29 * 7 && QrCode::svgParts($uri, 4)['size'] % QrCode::svgParts($uri, 4)['view'] === 0);
check('меньше 3 px на модуль не бывает', QrCode::svgParts('x', 1)['size'] === 29 * 3 && QrCode::svgParts('x', 0)['size'] === 29 * 3);
check('svg(): размер по пикселям на модуль', str_contains(QrCode::svg('x', 4), 'width="116" height="116"'));

echo PHP_EOL, '--- Предел длины ---', PHP_EOL;

try {
    QrCode::encode(str_repeat('a', 521));
    check('521 байт — отказ', false, 'исключения не было');
} catch (\InvalidArgumentException $e) {
    check('521 байт — отказ', true);
}
check('520 байт — версия 15', QrCode::encode(str_repeat('a', 520))['version'] === 15);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
