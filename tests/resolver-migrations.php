<?php
/**
 * Резолвер миграций гонит Phinx внутри процесса, а на старом PageBlocks -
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

$report = resolve(['action' => 'uninstall', 'functions' => true, 'sets' => ['pbauth']]);
check('удаление: откат набора', steps($report) === ['migrations:pbauth:rollback'], implode(', ', steps($report)));
check('удаление: резолвер доволен', ($report['returned'] ?? null) === true);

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

$report = resolve(['action' => 'uninstall', 'functions' => false, 'sets' => []], true);
check('функции нет: PageBlocks не вызван', steps($report) === []);
check(
    'функции нет: откат ушёл в exec()',
    str_contains($report['log'] ?? '', '[pbAuth] Phinx rollback: функция exec() отключена')
    && str_contains($report['log'] ?? '', 'rollback --target=0'),
    $report['log'] ?? ''
);
check('функции нет: резолвер отдаёт false', ($report['returned'] ?? null) === false);

$report = resolve(['action' => 'install', 'functions' => true, 'sets' => ['pbauth'], 'runner' => false]);
check('файла раннера нет: прежняя ошибка', str_contains($report['log'] ?? '', 'Is PageBlocks installed?'), $report['log'] ?? '');
check('файла раннера нет: резолвер отдаёт false', ($report['returned'] ?? null) === false);

echo PHP_EOL, '--- Удаление после файлового резолвера ---', PHP_EOL;

// Файловый резолвер на удалении отрабатывает раньше и уносит миграции:
// PageBlocks такой набор пропускает молча, и таблица осталась бы без слова.
$report = resolve(['action' => 'uninstall', 'functions' => true, 'sets' => ['pbauth'], 'pbauth' => false]);
check('миграций нет: PageBlocks не вызван', steps($report) === []);
check('миграций нет: предупреждение WARN', ($report['levels'][0] ?? null) === 2, json_encode($report['levels'] ?? null));
check('миграций нет: сказано, что таблица осталась', str_contains($report['log'] ?? '', 'осталась в базе'));

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);

/**
 * Дочерний процесс: собрать стенд, объявить дубли MODX, прогнать резолвер.
 *
 * Сценарий: action (install|upgrade|uninstall), functions - объявляет ли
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

    $returned = require __DIR__ . '/../_build/resolvers/migrations.php';

    echo json_encode([
        'returned' => $returned,
        'calls'    => $GLOBALS['pbaCalls'],
        'log'      => implode("\n", array_column($transport->xpdo->logged, 'message')),
        'levels'   => array_column($transport->xpdo->logged, 'level'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
