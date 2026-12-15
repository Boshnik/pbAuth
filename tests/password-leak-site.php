<?php
/**
 * Пакет «Проверка пароля по базе утечек» на сайте Comstil: ключи в девяти
 * локалях сайта, сайтовые шаблоны и подключение.
 *
 * `lang()` сайта читает только `App/lang/<локаль>/auth.php` — ключа нет там,
 * и на странице голый ключ. Сайтовые страницы «Безопасность» и смены пароля
 * собираются настоящим движком на каждой локали — и со СТАРЫМ компонентом:
 * сайт едет на боевой отдельно, и без переменной `password_leaked` блока нет
 * и ничего не падает. Свой RegisterController сайта не проверяет пароль,
 * который придумал сам, и без метода у родителя (старый pbAuth) не падает.
 *
 * Сайт лежит в отдельном репозитории: ищется на три уровня выше
 * (Comstil/Extras/pbAuth) или по PBAUTH_SITE_APP; нет — выход с кодом 2.
 *
 *   php tests/password-leak-site.php
 */

$app = rtrim((string)(getenv('PBAUTH_SITE_APP') ?: __DIR__ . '/../../../App'), '/') . '/';
if (!is_dir($app . 'lang') || !is_dir($app . 'elements')) {
    echo "Пропущено: нет сайтового App/ ({$app}) - задайте PBAUTH_SITE_APP.", PHP_EOL;

    exit(2);
}

$vendor = __DIR__ . '/vendor/autoload.php';
if (!is_readable($vendor)) {
    fwrite(STDERR, "Нет зависимостей тестов: запустите composer install в tests/.\n");

    exit(1);
}

require $vendor;
require __DIR__ . '/support/password-leak-keys.php';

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

$root = __DIR__ . '/../core/components/pbauth/';
$locales = ['de', 'en', 'es', 'pl', 'ro', 'ru', 'tr', 'uk', 'zh'];
$keys = password_leak_keys($root);

// Ключи сайтовых шаблонов тоже: сайт мог позвать ключ, которого нет в
// компоненте.
foreach (array_merge(glob($app . 'elements/auth/chunks/*.tpl') ?: [], glob($app . 'elements/chunks/profile/*.tpl') ?: []) as $file) {
    preg_match_all('~auth\.(password_leak_[a-z_]+)\b~', (string)file_get_contents($file), $m);
    $keys = array_values(array_unique(array_merge($keys, $m[1])));
}

echo '--- Ключи в девяти локалях сайта ---', PHP_EOL;

foreach ($locales as $locale) {
    $set = include $app . "lang/{$locale}/auth.php";
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $odd = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && (preg_match('~:[a-z_]+~', $set[$key]) || $set[$key] !== strip_tags($set[$key]))));
    check("{$locale}: без подстановок и разметки", $odd === [], implode(', ', $odd));
}

echo PHP_EOL, '--- Сайтовые шаблоны ---', PHP_EOL;

/** То же, что `Lang::get()` PageBlocks: группа, вложенный ключ, `:имя`. */
function site_lang(string $key, array $replace = []): string
{
    global $app, $locale;
    static $loaded = [];

    [$group, $path] = array_pad(explode('.', $key, 2), 2, '');
    $file = $app . "lang/{$locale}/{$group}.php";
    $loaded[$locale][$group] ??= is_readable($file) ? include $file : [];

    $text = $loaded[$locale][$group];
    foreach (explode('.', $path) as $segment) {
        if (!is_array($text) || !array_key_exists($segment, $text)) {
            return $key;
        }
        $text = $text[$segment];
    }
    if (!is_string($text)) {
        return $key;
    }

    foreach ($replace as $name => $value) {
        $text = str_replace(":{$name}", (string) $value, $text);
    }

    return $text;
}

/** `$modx`, который View отдаёт любому чанку: здесь - только плейсхолдеры. */
class PasswordLeakModxStub
{
    public array $placeholders = [];

    public function getPlaceholder(string $key)
    {
        return $this->placeholders[$key] ?? null;
    }
}

class PasswordLeakSiteProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-password-leak-site-' . getmypid() . '/';
mkdir($cache, 0777, true);

$fenom = pbFenom::factory(new PasswordLeakSiteProvider($app . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new PasswordLeakSiteProvider($app . 'elements/'));
$fenom->addFunction('lang', static fn (array $params) => site_lang($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => site_lang((string) $key, $params));
$fenom->addModifier('asset', static fn ($path) => '/' . $path);
$fenom->addFunction('route', static fn (array $params) => '/' . ($params[0] ?? ''));
$fenom->addFunction('csrf_token', static fn () => 'token');

$bare = '~\bauth\.[a-z_.]+~';
$base = ['errors' => [], 'old_input' => [], 'success_message' => '', 'error_message' => ''];
$security = ['log_enabled' => false, 'entries' => [], 'trust_enabled' => false, 'trusted_devices' => [], 'trusted_count' => 0, 'logout_everywhere' => false] + $base;

foreach ($locales as $locale) {
    try {
        $title = site_lang('auth.password_leak_warning_title');
        $text = site_lang('auth.password_leak_warning_text');

        $old = $fenom->fetch('auth/chunks/form.security', $security);
        check("{$locale}: «Безопасность» со старым компонентом - блока нет", !str_contains($old, $title) && !preg_match($bare, $old));
        $on = $fenom->fetch('auth/chunks/form.security', ['password_leaked' => true] + $security);
        check("{$locale}: «Безопасность» - блок и ссылка на смену", str_contains($on, $title) && str_contains($on, $text) && str_contains($on, 'href="/pageChangePassword"') && !preg_match($bare, $on));

        $old = $fenom->fetch('auth/chunks/form.changePassword', $base);
        $clean = $fenom->fetch('auth/chunks/form.changePassword', ['password_leaked' => false] + $base);
        check("{$locale}: смена пароля без отметки - блока нет", !str_contains($old, $title) && !str_contains($clean, $title) && !preg_match($bare, $old));
        $on = $fenom->fetch('auth/chunks/form.changePassword', ['password_leaked' => true] + $base);
        check("{$locale}: смена пароля - блок и ссылка к полю", str_contains($on, $title) && str_contains($on, 'href="#password"') && str_contains($on, 'id="password"') && !preg_match($bare, $on));

        // Кабинет /profile: форма смены пароля - блок ресурса, ему приходят
        // только данные блока и `$modx`. Признак - плейсхолдер, который ставит
        // сайтовый ProfileController::show(); со старым pbAuth его нет.
        $modxStub = new PasswordLeakModxStub();
        $cabinet = ['modx' => $modxStub] + $base;
        $old = $fenom->fetch('chunks/profile/form.changePassword', $cabinet);
        check("{$locale}: кабинет без плейсхолдера - блока нет", !str_contains($old, $title) && str_contains($old, 'name="old_password"') && !preg_match($bare, $old));
        $modxStub->placeholders['pbauth.password_leaked'] = false;
        check("{$locale}: кабинет, пароль чистый - блока нет", !str_contains($fenom->fetch('chunks/profile/form.changePassword', $cabinet), $title));
        $modxStub->placeholders['pbauth.password_leaked'] = true;
        $on = $fenom->fetch('chunks/profile/form.changePassword', $cabinet);
        check("{$locale}: кабинет - блок и ссылка к полю этой формы", str_contains($on, $title) && str_contains($on, $text) && str_contains($on, 'href="#password"') && substr_count($on, 'id="password"') === 1 && !preg_match($bare, $on));
        check("{$locale}: кабинет - переменная страницы блок не включает", !str_contains($fenom->fetch('chunks/profile/form.changePassword', ['modx' => new PasswordLeakModxStub(), 'password_leaked' => true] + $base), $title));
    } catch (\Throwable $e) {
        check("{$locale}: шаблоны собираются", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, '--- Шаблоны вставляются не на каждой странице ---', PHP_EOL;

// Окно входа и шапка есть на любой странице: новая функция там на секунды
// выкладки уронила бы весь сайт. Блок живёт только в страницах профиля.
foreach (array_merge([$app . 'elements/auth/chunks/auth_modal.tpl'], glob($app . 'elements/auth/chunks/modals/*.tpl') ?: []) as $file) {
    check(basename(dirname($file)) . '/' . basename($file) . ': пакет не трогает', !str_contains((string)file_get_contents($file), 'password_leak'));
}

foreach (['auth/chunks/form.changePassword.tpl', 'chunks/profile/form.changePassword.tpl'] as $tpl) {
    $body = (string)file_get_contents($app . 'elements/' . $tpl);
    check("{$tpl}: переводы строк CRLF целиком", substr_count($body, "\n") === substr_count($body, "\r\n"));
}

// Кабинетный чанк: признак только из плейсхолдера, без новых функций.
// Вызовы в теге - имена перед `(`, кроме методов объекта (`->имя(`).
$cabinetTpl = (string)file_get_contents($app . 'elements/chunks/profile/form.changePassword.tpl');
$cabinetBody = (string)preg_replace('~\{\*.*?\*\}~us', '', $cabinetTpl);
preg_match_all('~(?<![>\w$])([a-z_][a-z0-9_]*)\s*\(~i', implode(' ', preg_match_all('~\{[^{}]*\}~u', $cabinetBody, $tags) ? $tags[0] : []), $fn);
check('кабинетный чанк: признак читается из плейсхолдера', str_contains($cabinetTpl, "{if \$modx->getPlaceholder('pbauth.password_leaked')}"));
check('кабинетный чанк: функций в тегах нет', $fn[1] === [], implode(', ', $fn[1]));

echo PHP_EOL, '--- Подключение ---', PHP_EOL;

$config = (string)file_get_contents($app . 'config/pbauth.php');
// Ссылка из блока ведёт на /profile/password: кабинетный templates/profile
// $form не подставляет, и страница вышла бы без формы.
$profileCtl = (string)file_get_contents($app . 'Http/Controllers/Auth/ProfileController.php');
check('кабинет: контроллер ставит признак до отрисовки страницы', (bool)preg_match('~function show\(\)\s*\{.*?setPlaceholder\(self::PASSWORD_LEAKED, \$leaked\);\s*return parent::show\(\);~s', $profileCtl) && str_contains($profileCtl, "public const PASSWORD_LEAKED = 'pbauth.password_leaked';"));
check('кабинет: со старым pbAuth без фатала', str_contains($profileCtl, 'class_exists(\\Boshnik\\PbAuth\\Support\\PasswordLeak::class)') && str_contains($profileCtl, "method_exists(\\Boshnik\\PbAuth\\Support\\PasswordLeak::class, 'flagged')"));
check('смена пароля рисуется обёрткой с формой', str_contains($config, "'change_password' => 'file:auth/templates/profile',"));
check('на сайте обе проверки включены', str_contains($config, "'password_leak_check' => true,") && str_contains($config, "'password_leak_check_on_login' => true,"));

$register = (string)file_get_contents($app . 'Http/Controllers/Auth/RegisterController.php');
check('регистрация сайта: свой пароль не проверяет', (bool)preg_match('~function passwordLeakError\(string \$password\)\s*\{\s*if \(\$this->generatedPassword !== \'\' && hash_equals\(\$this->generatedPassword, \$password\)\)\s*\{\s*return null;~', $register));
check('регистрация сайта: без метода у родителя не падает', str_contains($register, "if (!method_exists(BaseRegisterController::class, 'passwordLeakError')) {") && str_contains($register, 'return parent::passwordLeakError($password);'));
check('регистрация сайта: логику не дублирует', !str_contains($register, 'PasswordLeak::') && !str_contains($register, 'pwnedpasswords'));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
