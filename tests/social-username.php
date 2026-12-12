<?php
/**
 * Логин нового пользователя из соцсети: первое свободное из `base`, `base1`,
 * `base2`, …
 *
 * Раньше свободный логин искали циклом `getObject()` по одному на попытку.
 * Теперь занятые с тем же началом достаются одним запросом с `LIKE`, а
 * суффикс выбирает `SocialAccounts::freeUsername()` — здесь и проверяется,
 * что он выбирает то же, что выбирал цикл. MySQL сравнивает `username` без
 * учёта регистра, поэтому и выбор тоже.
 *
 *   php tests/social-username.php
 */

require __DIR__ . '/../core/components/pbauth/src/Social/SocialAccounts.php';

use Boshnik\PbAuth\Social\SocialAccounts;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 56 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

/**
 * Прежний цикл: по запросу на попытку, сравнение как в MySQL.
 */
function oldLoop(string $base, array $taken): string
{
    $exists = static function (string $name) use ($taken): bool {
        foreach ($taken as $item) {
            if (mb_strtolower($item, 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                return true;
            }
        }

        return false;
    };

    $username = $base;
    $suffix = 0;
    while ($exists($username)) {
        $suffix++;
        $username = $base . $suffix;
    }

    return $username;
}

$cases = [
    'пусто - сам base' => ['ivan', [], 'ivan'],
    'занят только base - base1' => ['ivan', ['ivan'], 'ivan1'],
    'заняты base и base1 - base2' => ['ivan', ['ivan', 'ivan1'], 'ivan2'],
    'дырка в нумерации - первая свободная' => ['ivan', ['ivan', 'ivan1', 'ivan3', 'ivan4'], 'ivan2'],
    'base свободен, хоть заняты номера' => ['ivan', ['ivan1', 'ivan2'], 'ivan'],
    'чужие с тем же началом не мешают' => ['base', ['base_x', 'basement', 'base-1', 'base.2', 'base01'], 'base'],
    'чужие с тем же началом и занятый base' => ['base', ['base', 'base_x', 'basement', 'base01'], 'base1'],
    'разный регистр - занято' => ['Ivan', ['IVAN', 'ivan1'], 'Ivan2'],
    'регистр base сохраняется' => ['Ivan', [], 'Ivan'],
    'подчёркивание в base - буквально' => ['ivan_k', ['ivanXk', 'ivan_k'], 'ivan_k1'],
    'много номеров подряд' => ['a_user', array_merge(['a_user'], array_map(fn($i) => "a_user{$i}", range(1, 120))), 'a_user121'],
];

foreach ($cases as $name => [$base, $taken, $expected]) {
    $got = SocialAccounts::freeUsername($base, $taken);
    check($name, $got === $expected, "ждали {$expected}, вышло {$got}");
    check($name . ': как прежний цикл', $got === oldLoop($base, $taken));
}

echo PHP_EOL, '--- Когда сравнению в PHP верить нельзя ---', PHP_EOL;

check('одна латиница - сравнение точное', SocialAccounts::comparableInPhp(['ivan', 'IVAN1', 'ivan_x', 'ivan.2']));
check('пустой список - точное', SocialAccounts::comparableInPhp([]));
check('диакритика - перепроверка базой', !SocialAccounts::comparableInPhp(['ivan', 'josé1']));
check('кириллица - перепроверка базой', !SocialAccounts::comparableInPhp(['иван']));

echo PHP_EOL, '--- Запрос ---', PHP_EOL;

$code = (string) file_get_contents(__DIR__ . '/../core/components/pbauth/src/Social/SocialAccounts.php');
check('цикла getObject() больше нет', !str_contains($code, 'getObject(\modUser::class'));
check('LIKE экранирует _ и %', str_contains($code, "addcslashes(\$base, '\\\\%_') . '%'"));
check('выбор по списку занятых', str_contains($code, '$username = static::freeUsername($base, $taken);'));
check('не-ASCII - перепроверка getCount()', str_contains($code, 'if (!static::comparableInPhp($taken))') && str_contains($code, "getCount(\\modUser::class, ['username' => \$username])"));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
