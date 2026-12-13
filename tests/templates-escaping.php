<?php
/**
 * Экранирование вывода в шаблонах pbAuth.
 *
 * До 12.10.2026 `|escape` не стоял ни в одном из 22 шаблонов, а автоэкранирования
 * у Fenom нет: `View::init()` PageBlocks опцию `auto_escape` не передаёт. Печаталось
 * сырым всё - `username`, `fullname`, почта, телефон, адрес аватара, - причём
 * `old_input` это `request()->all()`, то есть присланное целиком
 * (`Response::with('old_input', request()->all())` в PageBlocks).
 *
 * Само по себе это выглядело как self-XSS: свой профиль видит только его хозяин.
 * Опасным это делает `/impersonate/{id}`: менеджер с флагом `sudo` входит под
 * любым пользователем, а менеджер и фронт **делят одну PHP-сессию** - так и
 * написано в `ImpersonateController`. То есть имя, набранное обычным
 * пользователем, печатается в браузере администратора, у которого в той же
 * сессии лежит токен mgr-контекста. Это уже не self-XSS, а повышение прав, и
 * `username` при этом проверяется без ограничения символов.
 *
 * Правило здесь **сплошное**, и это главное отличие от pbShop: в шаблонах pbAuth
 * нет ни одной намеренной разметки - ни готового HTML из PHP, ни HTML в
 * лексиконе (проверено обходом `lang` всех четырёх языков: ни одного тега).
 * Поэтому экранируется каждая печать, без списка исключений, и новое поле
 * попадает под проверку само, без правки теста. В pbShop так нельзя - там
 * `layout.tpl` печатает `{$content}` телом страницы, - и список приходится
 * держать вручную.
 *
 *   php tests/templates-escaping.php
 */

/**
 * Движок приходит composer'ом тестов (`pageblocks/fenom`) - тем же пакетом той
 * же версии, что уедет в поставку, и он есть на раннере, где каталога с
 * исходниками pbFenom не существует.
 *
 * Раньше здесь стоял путь к чекауту на моей машине, а его отсутствие считалось
 * пропуском. На раннере это означало бы «замер и сборка не прогнались» молча -
 * то есть зелёную галочку без главной половины проверки.
 */
$vendor = __DIR__ . '/vendor/autoload.php';

if (!is_readable($vendor)) {
    fwrite(STDERR, "Нет зависимостей тестов: запустите composer install в tests/.\n");

    exit(1);
}

require $vendor;

$dir = __DIR__ . '/../core/components/pbauth/elements/';

$fail = 0;

/**
 * Пользователь для сборки профиля: `modUser` без базы не поднять, а шаблон
 * читает `username`, `Profile` и зовёт `getGravatar()`.
 *
 * Имя и почта несут нагрузку намеренно - проверяется, что они уедут в разметку
 * экранированными. Адрес аватара безобидный: иначе нельзя отличить
 * «нагрузку экранировали» от «нагрузка пришла из второго места».
 */
class ProfileUserStub
{
    public object $Profile;

    public function __construct(public string $username)
    {
        $this->Profile = (object) ['photo' => '', 'email' => $username];
    }

    public function getGravatar(): string
    {
        return '/assets/gravatar.png';
    }
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    // Не printf: %-58s считает байты, и кириллица разъезжается по столбцам.
    $pad = str_repeat(' ', max(1, 62 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

/**
 * Печати шаблона: [номер строки, выражение].
 *
 * Комментарии вырезаются с сохранением переводов строк - иначе номера в отчёте
 * съезжают. Печать начинается с `$` или `(`; `{if ...}`, `{foreach ...}`,
 * `{lang ...}`, `{route ...}`, `{include ...}` - это теги, а не вывод.
 */
function prints(string $body): array
{
    $body = preg_replace_callback(
        '~\{\*.*?\*\}~us',
        static fn(array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
        $body
    );

    $keywords = '~^(if|elseif|else|/|foreach|for|set|include|extends|block|lang|route|csrf|auth|guest|admin|switch|case)\b|^/~';
    $found = [];

    foreach (explode("\n", (string) $body) as $number => $line) {
        if (!preg_match_all('~\{([^{}]*(?:\([^()]*\)[^{}]*)*)\}~u', $line, $matches)) {
            continue;
        }

        foreach ($matches[1] as $tag) {
            $tag = trim($tag);

            if ($tag === '' || !preg_match('~^[\$(]~u', $tag) || preg_match($keywords, $tag)) {
                continue;
            }

            $found[] = [$number + 1, $tag];
        }
    }

    return $found;
}

$templates = [];
$walk = static function (string $path) use (&$walk, &$templates): void {
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $full = $path . '/' . $entry;

        if (is_dir($full)) {
            $walk($full);
        } elseif (str_ends_with($entry, '.tpl')) {
            $templates[] = $full;
        }
    }
};
$walk(rtrim($dir, '/'));
sort($templates);

echo '--- Движок сам не экранирует ---', PHP_EOL;

// Отсутствие движка - провал, а не пропуск: он лежит в зависимостях теста,
// и без него эта половина проверки ничего не доказывает.
if (!class_exists(pbFenom::class)) {
    fwrite(STDERR, "Нет pageblocks/fenom: запустите composer install в tests/.\n");

    exit(1);
}

class_alias(pbFenom::class, 'Fenom');

/** Дописывает `.tpl`, как FileProvider PageBlocks. */
class AuthProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-esc-' . getmypid() . '/';
$probe = sys_get_temp_dir() . '/pbauth-probe-' . getmypid() . '/';
mkdir($cache, 0777, true);
mkdir($probe, 0777, true);

// Нагрузка на выход из атрибута: так же, как она работала в поиске pbShop.
$payload = '" autofocus onfocus=alert(document.domain) x="';
$breakout = '" autofocus';

file_put_contents($probe . 'bare.tpl', '<input value="{$q}">');

// Настройки повторяют View PageBlocks - см. View::init(). `auto_escape`
// там не передаётся, и именно это здесь и замеряется.
$options = [
    'auto_reload' => true,
    'force_compile' => true,
    'disable_cache' => false,
    'force_include' => true,
    'force_verify' => true,
];

$probeFenom = Fenom::factory(new AuthProvider($probe), $cache, $options);

check(
    'без |escape нагрузка выходит из атрибута',
    str_contains($probeFenom->fetch('bare.tpl', ['q' => $payload]), $breakout),
    'движок стал экранировать сам - сплошное правило ниже можно снимать'
);

$fenom = Fenom::factory(new AuthProvider($dir), $cache, $options);
$fenom->addProvider('file', new AuthProvider($dir));

// Заглушки: регистрирует их View PageBlocks, без них шаблон не собирается.
foreach (['config', 'trim'] as $modifier) {
    $fenom->addModifier($modifier, static fn($value = '', ...$rest) => (string) $value);
}

// `route` и `lang` PageBlocks заводит **дважды** - модификатором
// (`View::modifiers()`) и тегом (`View::addFunctions()`), - и формы это
// разные: `{route 'login'}` разбирается тегом, `{route('x', [...])}` -
// вызовом. Заглушка обязана повторять обе, иначе тест врёт в обе стороны:
// объявляет поломкой рабочий вызов и пропускает нерабочий тег с запятой.
foreach (['route', 'lang'] as $modifier) {
    $fenom->addModifier($modifier, static fn($name = '', ...$rest) => (string) $name);
}

foreach (['lang', 'route', 'csrf', 'csrf_token'] as $function) {
    $fenom->addFunction($function, static fn() => '');
}

foreach (['auth', 'guest', 'admin'] as $block) {
    $fenom->addBlockFunction($block, static fn(array $params, $content) => $content);
}

echo PHP_EOL, '--- Шаблоны собираются ---', PHP_EOL;

foreach ($templates as $path) {
    $name = str_replace($dir, '', $path);

    try {
        $fenom->compile($name);
        check($name, true);
    } catch (\Throwable $e) {
        check($name, false, $e->getMessage());
    }
}

echo PHP_EOL, '--- Профиль печатает присланное экранированным ---', PHP_EOL;

// Проверка не на текст шаблона, а на то, что он печатает. Профиль - то
// самое место, куда смотрит администратор, вошедший под пользователем.
$rendered = $fenom->fetch('auth/chunks/form.profile.tpl', [
    'old_input' => [
        'username' => $payload,
        'fullname' => $payload,
        'email' => $payload,
        'phone' => $payload,
    ],
    'up' => (object) ['fullname' => '', 'email' => '', 'phone' => ''],
    'errors' => [],
    'photo' => $payload,
    'avatar' => $payload,
    // Заглушка пользователя, а не stdClass: шаблон зовёт `getGravatar()`
    // и читает `Profile`, и без них падает на рантайме.
    'modx' => (object) ['user' => new ProfileUserStub($payload)],
    'success_message' => '',
    'error_message' => '',
    'social_providers' => [],
    'social_linked' => [],
]);

check(
    'form.profile.tpl не выпускает нагрузку из атрибута',
    !str_contains($rendered, $breakout),
    'присланное печатается сырым в value'
);

check(
    'нагрузка в нём экранирована, а не выброшена',
    str_contains($rendered, '&quot; autofocus'),
    'значение потерялось - проверка ничего не доказывает'
);

echo PHP_EOL, '--- Журнал входов печатает присланное экранированным ---', PHP_EOL;

// Устройство в журнале - разбор User-Agent, который прислал клиент. Чужой
// вход с такой строкой открывает страницу «Безопасность» у владельца.
$security = $fenom->fetch('auth/chunks/form.security.tpl', [
    'log_enabled' => true,
    'logout_everywhere' => true,
    'entries' => [[
        'date' => $payload,
        'event' => $payload,
        'method' => $payload,
        'ip' => $payload,
        'device' => $payload,
        'failed' => true,
    ]],
    'success_message' => '',
    'error_message' => '',
    'errors' => [],
]);

check(
    'form.security.tpl не выпускает нагрузку',
    !str_contains($security, $breakout),
    'запись журнала печатается сырой'
);

check(
    'нагрузка в нём экранирована, а не выброшена',
    substr_count($security, '&quot; autofocus') === 5,
    'не все пять полей записи доехали до страницы'
);

echo PHP_EOL, '--- Плашка режима под пользователем экранирует логин ---', PHP_EOL;

// Логин пользователя - в браузере менеджера, у которого в той же сессии токен
// mgr. Заглушка `lang` здесь подставляет параметры, как настоящая: иначе
// нагрузке не из чего было бы попасть в текст плашки.
$fenom->addModifier('lang', static fn($key = '', array $params = []) => (string) $key . ' ' . implode(' ', array_map('strval', $params)));

$banner = $fenom->fetch('auth/chunks/impersonate.banner.tpl', [
    'impersonation' => [
        'active' => true,
        'id' => 42,
        'username' => $payload,
        'action' => '/impersonate/stop" onclick="alert(1)',
    ],
]);

check('impersonate.banner.tpl не выпускает логин из разметки', !str_contains($banner, $breakout), 'логин печатается сырым');
check('логин в плашке экранирован, а не выброшен', str_contains($banner, '&quot; autofocus') && str_contains($banner, ' 42'), substr($banner, 0, 300));
check('адрес формы экранирован', !str_contains($banner, '" onclick=') && str_contains($banner, 'method="post"'));
check('в плашке форма с csrf-полем', str_contains($banner, 'name="_token"'));
check(
    'режим не действует - плашки нет',
    trim($fenom->fetch('auth/chunks/impersonate.banner.tpl', ['impersonation' => ['active' => false]])) === ''
        && trim($fenom->fetch('auth/chunks/impersonate.banner.tpl', [])) === ''
);

echo PHP_EOL, '--- QR-код подключения второго фактора ---', PHP_EOL;

// Путь QR приходит из PHP и печатается экранированным, как любое поле:
// нагрузка в нём не должна выйти из атрибута `d`.
$setup = [
    'two_factor_on' => false,
    'otpauth_uri' => 'otpauth://totp/Site:a?secret=ABC',
    'secret_readable' => 'ABCD EFGH',
    'errors' => [],
    'success_message' => '',
    'error_message' => '',
    'backup_codes' => [],
];
$qrPage = $fenom->fetch('auth/chunks/form.twoFactor.tpl', $setup + ['otpauth_qr' => ['view' => 37, 'size' => 200, 'path' => 'M4 4h7v1h-7z' . $payload]]);
check('form.twoFactor.tpl рисует svg из otpauth_qr', str_contains($qrPage, '<svg') && str_contains($qrPage, 'viewBox="0 0 37 37"') && str_contains($qrPage, 'width="200"'));
check('путь QR экранирован', !str_contains($qrPage, $breakout) && str_contains($qrPage, 'M4 4h7v1h-7z&quot; autofocus'));
check('QR сжимается на узком экране', str_contains($qrPage, 'style="max-width:100%;height:auto"'));
check('ссылка и ключ остаются рядом с QR', str_contains($qrPage, 'otpauth://totp/Site:a?secret=ABC') && str_contains($qrPage, 'ABCD EFGH'));
check('нет otpauth_qr - нет svg', !str_contains($fetched = $fenom->fetch('auth/chunks/form.twoFactor.tpl', $setup), '<svg') && str_contains($fetched, 'ABCD EFGH'));

echo PHP_EOL, '--- Обязательный второй фактор: кнопки выключения нет ---', PHP_EOL;

$enabledPage = ['two_factor_on' => true, 'backup_codes_left' => 8, 'errors' => [], 'success_message' => '', 'error_message' => '', 'backup_codes' => []];
// Заглушки `route` и `lang` здесь печатают пустое, поэтому формы считаются
// по разметке: у обычного их две (перевыпуск кодов и выключение).
check('обычному - форма выключения есть', substr_count($fenom->fetch('auth/chunks/form.twoFactor.tpl', $enabledPage), '<form') === 2 && str_contains($fenom->fetch('auth/chunks/form.twoFactor.tpl', $enabledPage), 'btn-danger'));
$requiredPage = $fenom->fetch('auth/chunks/form.twoFactor.tpl', $enabledPage + ['two_factor_required' => true]);
check('обязательному - формы выключения нет', !str_contains($requiredPage, 'btn-danger') && str_contains($requiredPage, '<p class="small text-muted mb-0">'));
check('обязательному - перевыпуск кодов остаётся', substr_count($requiredPage, '<form') === 1 && str_contains($requiredPage, 'btn-outline-dark'));
check('не подключён - предупреждение на странице', str_contains($fenom->fetch('auth/chunks/form.twoFactor.tpl', $setup + ['two_factor_required' => true]), 'role="alert"'));
check('не обязателен - предупреждения нет', !str_contains($fenom->fetch('auth/chunks/form.twoFactor.tpl', $setup), 'role="alert"'));

echo PHP_EOL, '--- Доверенные устройства ---', PHP_EOL;

$challenge = ['errors' => [], 'success_message' => '', 'error_message' => ''];
check('шаг кода: флажок при trust_device_days', str_contains($fenom->fetch('auth/chunks/form.twoFactorChallenge.tpl', $challenge + ['trust_device_days' => 30]), 'name="trust_device"'));
check('шаг кода: без trust_device_days флажка нет', !str_contains($fenom->fetch('auth/chunks/form.twoFactorChallenge.tpl', $challenge), 'name="trust_device"')
    && !str_contains($fenom->fetch('auth/chunks/form.twoFactorChallenge.tpl', $challenge + ['trust_device_days' => 0]), 'name="trust_device"'));

$trusted = $fenom->fetch('auth/chunks/form.security.tpl', [
    'log_enabled' => false,
    'logout_everywhere' => false,
    'trust_enabled' => true,
    'trusted_count' => 1,
    'trusted_devices' => [['device' => $payload, 'ip' => $payload, 'added' => $payload, 'used' => $payload, 'current' => true]],
    'success_message' => '',
    'error_message' => '',
]);
check('список устройств не выпускает нагрузку', !str_contains($trusted, $breakout));
check('устройство, добавлено, последний вход - экранированы', substr_count($trusted, '&quot; autofocus') === 3);
check('кнопка «забыть все» - POST с csrf', str_contains($trusted, 'method="post"') && str_contains($trusted, 'name="_token"'));
check('отметка текущего устройства', str_contains($trusted, 'badge'));
check('trust_enabled нет - блока нет', !str_contains($fenom->fetch('auth/chunks/form.security.tpl', ['trusted_devices' => [['device' => 'x', 'added' => '', 'used' => '', 'current' => false]], 'trusted_count' => 1, 'success_message' => '', 'error_message' => '']), '<table'));

array_map('unlink', glob($cache . '*'));
array_map('unlink', glob($probe . '*'));
@rmdir($cache);
@rmdir($probe);


echo PHP_EOL, '--- Каждая печать экранирована (правило сплошное) ---', PHP_EOL;

$totalPrints = 0;

foreach ($templates as $path) {
    $name = str_replace($dir, '', $path);
    $raw = [];

    foreach (prints((string) file_get_contents($path)) as [$number, $tag]) {
        $totalPrints++;

        if (!preg_match('~\|\s*e(scape)?\b~u', $tag)) {
            $raw[] = "{$number}: {$tag}";
        }
    }

    check($name, $raw === [], implode(' | ', $raw));
}

check('печатей найдено', $totalPrints > 100, "их {$totalPrints} - разбор печатей сломался?");

echo PHP_EOL, '--- `?:` целиком в скобках ---', PHP_EOL;

// Отдельная проверка, и не ради порядка. Модификатор у `?:` цепляется только к
// последнему операнду: `{$typed ?: $saved|escape}` экранирует запасное значение
// и печатает присланное **сырым**, при этом выглядит исправленным. Замерено на
// движке. Поэтому выражение с тернарником обязано уехать в скобки целиком:
// `{($typed ?: $saved)|escape}`.
foreach ($templates as $path) {
    $name = str_replace($dir, '', $path);
    $bad = [];

    foreach (prints((string) file_get_contents($path)) as [$number, $tag]) {
        if (!str_contains($tag, '?')) {
            continue;
        }

        // Годится только когда всё выражение завёрнуто: `(...)|escape`.
        if (!preg_match('~^\(.*\)\s*\|\s*e(scape)?\b~u', $tag)) {
            $bad[] = "{$number}: {$tag}";
        }
    }

    check($name, $bad === [], implode(' | ', $bad));
}

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
