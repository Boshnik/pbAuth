<?php
/**
 * Тема `pbauth:setup` - тексты резолверов и валидатора удаления - полна во всех
 * четырёх локалях и согласована с кодом.
 *
 * Резолверы пишут в журнал установки `$text('pbauth_setup_…', [...])`. Ключа
 * нет в теме - в журнал уходит сам ключ; плейсхолдера нет в переводе - строка
 * теряет путь к файлу или команду отката, ради которых написана. Поэтому
 * сверяется: одинаковые ключи в en/ru/uk/de, одинаковые плейсхолдеры у каждого
 * ключа, каждый ключ из `_build/` есть в теме и каждый ключ темы где-то
 * используется.
 *
 *   php tests/lexicon-setup.php
 */

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    // Не printf: %-56s считает байты, и кириллица разъезжается по столбцам.
    $pad = str_repeat(' ', max(1, 60 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

/** @return array<string, string> */
function topic(string $language): array
{
    $_lang = [];
    $file = __DIR__ . '/../core/components/pbauth/lexicon/' . $language . '/setup.inc.php';
    if (is_readable($file)) {
        include $file;
    }

    return $_lang;
}

/** @return list<string> */
function placeholders(string $text): array
{
    preg_match_all('~\[\[\+(\w+)\]\]~', $text, $m);
    $names = array_values(array_unique($m[1]));
    sort($names);

    return $names;
}

$languages = ['en', 'ru', 'uk', 'de'];
$topics = array_combine($languages, array_map('topic', $languages));
$keys = array_keys($topics['en']);
sort($keys);

check('en: тема на месте', $keys !== []);

foreach (['ru', 'uk', 'de'] as $language) {
    $own = array_keys($topics[$language]);
    sort($own);
    check(
        $language . ': те же ключи, что в en',
        $own === $keys,
        'лишние: ' . implode(', ', array_diff($own, $keys)) . '; нет: ' . implode(', ', array_diff($keys, $own))
    );

    $broken = array_filter(
        $keys,
        static fn (string $key): bool => isset($topics[$language][$key])
            && placeholders($topics[$language][$key]) !== placeholders($topics['en'][$key])
    );
    check($language . ': те же плейсхолдеры', $broken === [], implode(', ', $broken));
}

$used = [];
foreach (array_merge(glob(__DIR__ . '/../_build/resolvers/*.php'), glob(__DIR__ . '/../_build/validators/*.php')) as $file) {
    preg_match_all("~'(pbauth_setup_\\w+)'~", (string) file_get_contents($file), $m);
    $used = array_merge($used, $m[1]);
}
$used = array_values(array_unique($used));
sort($used);

check('каждый ключ из кода есть в теме', array_diff($used, $keys) === [], implode(', ', array_diff($used, $keys)));
check('каждый ключ темы используется', array_diff($keys, $used) === [], implode(', ', array_diff($keys, $used)));

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
