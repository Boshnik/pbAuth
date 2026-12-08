<?php
/**
 * Резолверы миграций гонят Phinx внутри процесса, а на старом PageBlocks -
 * прежним `exec()`.
 *
 * Было так: `_build/resolvers/migrations.php` собирал командную строку и звал
 * `exec()`, и на хостинге, где он запрещён, таблица привязок соцсетей не
 * создавалась - вход через Google падал на первом же запросе.
 *
 * Стало так: основной путь - `pageblocks_run_migrations($modx, 'pbauth', …)`
 * из раннера PageBlocks. Версию PageBlocks по номеру не различить (до и после
 * перехода это `3.0.0-pl`), поэтому `exec()` остаётся запасным, и резолвер
 * уходит в него по двум признакам: функции нет, или она есть, но набора
 * `pbauth` нет в `PendingMigrations::sets()`. Второй - промежуточная сборка
 * PageBlocks, которая уже стоит на стендах: прогон внутри процесса кончился бы
 * там ошибкой «неизвестный набор».
 *
 * Откат на удалении - `migrations_before.php`: он стоит в пакете до файлового
 * резолвера, пока миграции ещё на диске. `migrations.php` на удалении молчит.
 * Не вышло откатить - WARN, что таблица осталась, и `true`: пакет снимается
 * дальше.
 *
 * Резолвер гоняется отдельным процессом (этот же файл с `--child`): что
 * объявит раннер, решает сценарий, а объявленную функцию в том же процессе не
 * снять. PageBlocks - заглушки, записывающие вызов. Запасной путь гоняется
 * под `-d disable_functions=exec`: ничего не запускается, а журнал называет
 * шаг и команду.
 *
 *   php tests/resolver-migrations.php
 */

if (($argv[1] ?? '') === '--child') {
    pbaMigrationsChild((string) $argv[2], (array) json_decode((string) $argv[3], true));
    exit(0);
}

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

/**
 * Прогнать резолвер по сценарию и вернуть отчёт дочернего процесса.
 *
 * @return array{returned: mixed, calls: array<int, array<string, string>>, log: string, levels: array<int, int>}|null
 */
function resolve(array $scenario, bool $execDisabled = false): ?array
{
    $stand = sys_get_temp_dir() . '/pbauth-migrations-' . bin2hex(random_bytes(6));
    mkdir($stand, 0777, true);

    $out = shell_exec(
        escapeshellarg(PHP_BINARY)
        . ($execDisabled ? ' -d disable_functions=exec' : '')
        . ' ' . escapeshellarg(__FILE__) . ' --child '
        . escapeshellarg($stand) . ' ' . escapeshellarg((string) json_encode($scenario)) . ' 2>&1'
    );

    rmrf($stand);

    $report = json_decode((string) $out, true);
    if (!is_array($report)) {
        echo "дочерний процесс отдал не JSON:\n", $out, PHP_EOL;

        return null;
    }

    return $report;
}

function rmrf(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($path);
}

/** Вызовы одной строкой: `migrations:pbauth:migrate`. */
function steps(?array $report): array
{
    return array_map(
        static fn (array $call): string => implode(':', $call),
        $report['calls'] ?? []
    );
}

echo '--- Новый PageBlocks: прогон внутри процесса ---', PHP_EOL;

$report = resolve(['action' => 'install', 'functions' => true, 'sets' => ['pbauth']]);
check('установка: миграции набора pbauth', steps($report) === ['migrations:pbauth:migrate'], implode(', ', steps($report)));
check('установка: резолвер доволен', ($report['returned'] ?? null) === true);
check('установка: exec() не упомянут', !str_contains($report['log'] ?? '', 'exec()'), 'основной путь ушёл в запасной');

$report = resolve(['action' => 'upgrade', 'functions' => true, 'sets' => ['pbauth']]);
check('обновление: те же миграции', steps($report) === ['migrations:pbauth:migrate'], implode(', ', steps($report)));

// Откат - дело migrations_before.php: к этому резолверу на удалении каталога
// компонента уже нет. Здесь ни вызова, ни строки в журнале, даже без PageBlocks.
foreach ([true, false] as $runner) {
    $report = resolve(['action' => 'uninstall', 'functions' => true, 'sets' => ['pbauth'], 'runner' => $runner]);
    $label = $runner ? '' : ' без PageBlocks';
    check('удаление' . $label . ': migrations.php не откатывает', steps($report) === [], implode(', ', steps($report)));
    check('удаление' . $label . ': migrations.php молчит', ($report['log'] ?? null) === '', (string) ($report['log'] ?? ''));
    check('удаление' . $label . ': резолвер доволен', ($report['returned'] ?? null) === true);
}

$report = resolve(['action' => 'install', 'functions' => true, 'sets' => ['pbauth'], 'result' => false]);
check('провал миграций: резолвер отдаёт false', ($report['returned'] ?? null) === false);

echo PHP_EOL, '--- Старый PageBlocks: запасной путь через exec() ---', PHP_EOL;

// Промежуточная сборка: функция есть, набора нет. Без проверки набора в
// журнале была бы ложная ошибка «неизвестный набор».
$report = resolve(['action' => 'install', 'functions' => true, 'sets' => ['pageblocks', 'pbshop']], true);
check('набор неизвестен: PageBlocks не вызван', steps($report) === [], implode(', ', steps($report)));
check(
    'набор неизвестен: шаг ушёл в exec()',
    str_contains($report['log'] ?? '', '[pbAuth] Phinx migrate: функция exec() отключена'),
    $report['log'] ?? ''
);
check(
    'набор неизвестен: названа команда для руки',
    str_contains($report['log'] ?? '', 'phinx migrate --configuration=core/components/pbauth/src/phinx.php')
);

$report = resolve(['action' => 'install', 'functions' => false, 'sets' => []], true);
check('функции нет: PageBlocks не вызван', steps($report) === []);
check(
    'функции нет: миграции ушли в exec()',
    str_contains($report['log'] ?? '', '[pbAuth] Phinx migrate: функция exec() отключена'),
    $report['log'] ?? ''
);
check('функции нет: резолвер отдаёт false', ($report['returned'] ?? null) === false);

$report = resolve(['action' => 'install', 'functions' => true, 'sets' => ['pbauth'], 'runner' => false]);
check('файла раннера нет: прежняя ошибка', str_contains($report['log'] ?? '', 'Is PageBlocks installed?'), $report['log'] ?? '');
check('файла раннера нет: резолвер отдаёт false', ($report['returned'] ?? null) === false);

echo PHP_EOL, '--- Откат на удалении: migrations_before.php ---', PHP_EOL;

/** Последняя запись - WARN, что таблица осталась, с командой отката. */
function leftover(?array $report): bool
{
    $lines = explode("\n", (string) ($report['log'] ?? ''));

    return end($report['levels']) === 2
        && str_contains((string) end($lines), 'осталась в базе')
        && str_contains((string) end($lines), 'rollback --target=0 --configuration=core/components/pbauth/src/phinx.php');
}

$before = ['resolver' => 'migrations_before', 'action' => 'uninstall', 'functions' => true, 'sets' => ['pbauth']];

$report = resolve($before);
check('удаление: один откат набора', steps($report) === ['migrations:pbauth:rollback'], implode(', ', steps($report)));
check('удаление: журнал пишет PageBlocks', ($report['log'] ?? null) === '', (string) ($report['log'] ?? ''));
check('удаление: резолвер доволен', ($report['returned'] ?? null) === true);

foreach (['install', 'upgrade'] as $action) {
    $report = resolve(['action' => $action] + $before);
    check($action . ': _before ничего не делает', steps($report) === [] && ($report['log'] ?? null) === '');
}

$report = resolve(['runner' => false] + $before);
check('PageBlocks снят: WARN про таблицу', leftover($report), (string) ($report['log'] ?? ''));
check('PageBlocks снят: удаление идёт дальше', ($report['returned'] ?? null) === true);

$report = resolve(['result' => false] + $before);
check('откат упал: WARN про таблицу', leftover($report), (string) ($report['log'] ?? ''));
check('откат упал: удаление идёт дальше', ($report['returned'] ?? null) === true);

$report = resolve(['sets' => ['pageblocks']] + $before, true);
check('набор неизвестен: PageBlocks не вызван', steps($report) === []);
check('набор неизвестен: exec() назван', str_contains($report['log'] ?? '', 'exec() отключена'));
check('набор неизвестен: WARN про таблицу и true', leftover($report) && ($report['returned'] ?? null) === true);

// Без каталога миграций PageBlocks пропустил бы набор молча.
$report = resolve(['pbauth' => false] + $before);
check('миграций на диске нет: PageBlocks не вызван', steps($report) === []);
check('миграций на диске нет: WARN про таблицу', leftover($report), (string) ($report['log'] ?? ''));

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);

/**
 * Дочерний процесс: собрать стенд, объявить дубли MODX, прогнать резолвер.
 *
 * Сценарий: resolver (migrations|migrations_before, по умолчанию первый),
 * action (install|upgrade|uninstall), functions - объявляет ли
 * раннер `pageblocks_run_migrations()`, sets - что знает
 * `PendingMigrations::sets()`, result - ответ заглушки, runner - есть ли файл
 * раннера, pbauth - есть ли каталог миграций pbAuth.
 */
function pbaMigrationsChild(string $stand, array $scenario): void
{
    define('MODX_CORE_PATH', $stand . '/core/');

    $pageblocks = MODX_CORE_PATH . 'components/pageblocks/';
    mkdir($pageblocks . 'src/Database', 0777, true);
    mkdir($pageblocks . 'vendor', 0777, true);
    if ($scenario['pbauth'] ?? true) {
        mkdir(MODX_CORE_PATH . 'components/pbauth/src/Database/migrations', 0777, true);
    }

    $runner = "<?php\n";
    if ($scenario['functions'] ?? false) {
        $runner .= <<<'PHP'
function pageblocks_run_migrations($modx, string $set = 'pageblocks', string $action = 'migrate'): bool
{
    $GLOBALS['pbaCalls'][] = ['fn' => 'migrations', 'set' => $set, 'action' => $action];

    return $GLOBALS['pbaResult'];
}

PHP;
    }
    if ($scenario['runner'] ?? true) {
        file_put_contents($pageblocks . 'src/Database/phinx-runner.php', $runner . "return true;\n");
    }

    file_put_contents(
        $pageblocks . 'vendor/autoload.php',
        "<?php\nnamespace Boshnik\\PageBlocks\\Database;\n"
        . "final class PendingMigrations { public static function sets(): array { return "
        . var_export(array_fill_keys((array) ($scenario['sets'] ?? []), ['label' => 'x']), true)
        . "; } }\n"
    );

    eval(<<<'PHP'
        class modX
        {
            public const LOG_LEVEL_ERROR = 1;
            public const LOG_LEVEL_WARN = 2;
            public const LOG_LEVEL_INFO = 3;

            public array $logged = [];

            public function log($level, $message): void
            {
                $this->logged[] = ['level' => (int) $level, 'message' => (string) $message];
            }
        }

        final class xPDOTransport
        {
            public const PACKAGE_ACTION = 'package_action';
            public const ACTION_INSTALL = 0;
            public const ACTION_UPGRADE = 1;
            public const ACTION_UNINSTALL = 2;

            public function __construct(public modX $xpdo)
            {
            }
        }
        PHP);

    $GLOBALS['pbaCalls'] = [];
    $GLOBALS['pbaResult'] = (bool) ($scenario['result'] ?? true);

    $actions = ['install' => 0, 'upgrade' => 1, 'uninstall' => 2];
    $transport = new xPDOTransport(new modX());
    $options = [xPDOTransport::PACKAGE_ACTION => $actions[$scenario['action'] ?? 'install']];

    $resolver = (string) ($scenario['resolver'] ?? 'migrations');
    if (!in_array($resolver, ['migrations', 'migrations_before'], true)) {
        fwrite(STDERR, "Неизвестный резолвер: {$resolver}\n");
        exit(1);
    }

    $returned = require __DIR__ . '/../_build/resolvers/' . $resolver . '.php';

    echo json_encode([
        'returned' => $returned,
        'calls'    => $GLOBALS['pbaCalls'],
        'log'      => implode("\n", array_column($transport->xpdo->logged, 'message')),
        'levels'   => array_column($transport->xpdo->logged, 'level'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
