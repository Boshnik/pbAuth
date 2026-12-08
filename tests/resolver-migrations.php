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
 * Откат на удалении - валидатор `_build/validators/uninstall.php`: он
 * проверяет каждый vehicle раньше любого резолвера, пока миграции ещё на
 * диске. `migrations.php` на удалении молчит. Откат упал - ERROR, что удаление
 * остановлено, и `false`; откатить нечем - WARN, что таблица осталась, и
 * `true`. Откатывает валидатор один раз, остальным vehicle отдаёт тот же итог.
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

// Откат - дело валидатора: к этому резолверу на удалении каталога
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
check('файла раннера нет: прежняя ошибка', str_contains($report['log'] ?? '', 'PageBlocks установлен?'), $report['log'] ?? '');
check('файла раннера нет: резолвер отдаёт false', ($report['returned'] ?? null) === false);

echo PHP_EOL, '--- Откат на удалении: валидатор uninstall.php ---', PHP_EOL;

/** Последняя запись - WARN, что таблица осталась, с командой отката. */
function leftover(?array $report): bool
{
    $lines = explode("\n", (string) ($report['log'] ?? ''));

    return end($report['levels']) === 2
        && str_contains((string) end($lines), 'осталась в базе')
        && str_contains((string) end($lines), 'rollback --target=0 --configuration=core/components/pbauth/src/phinx.php');
}

/** Последняя запись - ERROR, что удаление остановлено, с командой отката. */
function stopped(?array $report): bool
{
    $lines = explode("\n", (string) ($report['log'] ?? ''));

    return end($report['levels']) === 1
        && str_contains((string) end($lines), 'удаление остановлено')
        && str_contains((string) end($lines), 'rollback --target=0 --configuration=core/components/pbauth/src/phinx.php');
}

$validator = ['resolver' => 'validator', 'action' => 'uninstall', 'functions' => true, 'sets' => ['pbauth']];

$report = resolve($validator);
check('удаление: один откат набора', steps($report) === ['migrations:pbauth:rollback'], implode(', ', steps($report)));
check('удаление: журнал пишет PageBlocks', ($report['log'] ?? null) === '', (string) ($report['log'] ?? ''));
check('удаление: валидатор пропускает', ($report['returned'] ?? null) === true);

foreach (['install', 'upgrade'] as $action) {
    $report = resolve(['action' => $action] + $validator);
    check(
        $action . ': валидатор ничего не делает',
        steps($report) === [] && ($report['log'] ?? null) === '' && ($report['returned'] ?? null) === true
    );
}

// xPDO проверяет каждый vehicle: откат один, ответ у всех один.
foreach ([true, false] as $result) {
    $report = resolve(['repeat' => 3, 'result' => $result] + $validator);
    $label = $result ? 'откат прошёл' : 'откат упал';
    check($label . ': три vehicle - один откат', steps($report) === ['migrations:pbauth:rollback'], implode(', ', steps($report)));
    check($label . ': у всех vehicle один ответ', ($report['all'] ?? null) === [$result, $result, $result], json_encode($report['all'] ?? null));
}

$report = resolve(['result' => false] + $validator);
check('откат упал: ERROR, что удаление остановлено', stopped($report), (string) ($report['log'] ?? ''));
check('откат упал: валидатор не пропускает', ($report['returned'] ?? null) === false);

$report = resolve(['runner' => false] + $validator);
check('PageBlocks снят: WARN про таблицу', leftover($report), (string) ($report['log'] ?? ''));
check('PageBlocks снят: удаление идёт дальше', ($report['returned'] ?? null) === true);

$report = resolve(['sets' => ['pageblocks']] + $validator, true);
check('набор неизвестен: PageBlocks не вызван', steps($report) === []);
check('набор неизвестен: exec() назван', str_contains($report['log'] ?? '', 'exec() отключена'));
check('exec() отключён: WARN про таблицу и true', leftover($report) && ($report['returned'] ?? null) === true);

// exec() разрешён, но phinx на стенде нет - команда падает с ненулевым кодом.
$report = resolve(['sets' => ['pageblocks']] + $validator);
check('exec() упал: PageBlocks не вызван', steps($report) === []);
check('exec() упал: код выхода в журнале', str_contains($report['log'] ?? '', 'Phinx rollback завершился с кодом'), (string) ($report['log'] ?? ''));
check('exec() упал: удаление остановлено', stopped($report) && ($report['returned'] ?? null) === false, (string) ($report['log'] ?? ''));

// Без каталога миграций PageBlocks пропустил бы набор молча.
$report = resolve(['pbauth' => false] + $validator);
check('миграций на диске нет: PageBlocks не вызван', steps($report) === []);
check('миграций на диске нет: WARN про таблицу', leftover($report), (string) ($report['log'] ?? ''));

echo PHP_EOL, '--- Пустой журнал pba_migrations после отката ---', PHP_EOL;

/** Был ли DROP TABLE журнала. */
function dropped(?array $report): bool
{
    return in_array('DROP TABLE `modx_pba_migrations`', (array) ($report['sql'] ?? []), true);
}

$report = resolve(['journal' => ['exists' => true, 'rows' => 0]] + $validator);
check('журнал пуст: удалён', dropped($report), json_encode($report['sql'] ?? null, JSON_UNESCAPED_UNICODE));
check('журнал пуст: INFO об удалении', str_contains($report['log'] ?? '', 'журнал миграций `modx_pba_migrations` удалён'), (string) ($report['log'] ?? ''));
check('журнал пуст: валидатор пропускает', ($report['returned'] ?? null) === true);

$report = resolve(['journal' => ['exists' => true, 'rows' => 1]] + $validator);
check('в журнале строки: не тронут', !dropped($report) && ($report['log'] ?? null) === '', (string) ($report['log'] ?? ''));

$report = resolve(['journal' => ['exists' => false]] + $validator);
check('журнала нет: ни DROP, ни записи', !dropped($report) && ($report['log'] ?? null) === '', (string) ($report['log'] ?? ''));

$report = resolve(['journal' => ['exists' => true, 'rows' => 0, 'drop' => false]] + $validator);
check(
    'DROP не прошёл: WARN',
    end($report['levels']) === 2 && str_contains($report['log'] ?? '', 'не удалён'),
    (string) ($report['log'] ?? '')
);
check('DROP не прошёл: причина от базы', str_contains($report['log'] ?? '', 'DROP TABLE: DROP command denied'), (string) ($report['log'] ?? ''));
check('DROP не прошёл: удаление идёт дальше', ($report['returned'] ?? null) === true);

$report = resolve(['journal' => ['exists' => true, 'rows' => 0], 'repeat' => 3] + $validator);
check('три vehicle: журнал удалён один раз', count(array_keys((array) ($report['sql'] ?? []), 'DROP TABLE `modx_pba_migrations`')) === 1);

$report = resolve(['journal' => ['exists' => true, 'rows' => 0], 'sets' => ['pageblocks'], 'phinx' => 0] + $validator);
check('откат через exec(): журнал удалён', dropped($report), (string) ($report['log'] ?? ''));
check('откат через exec(): валидатор пропускает', ($report['returned'] ?? null) === true);

$report = resolve(['journal' => ['exists' => true, 'rows' => 0], 'result' => false] + $validator);
check('откат упал: журнал не тронут', ($report['sql'] ?? null) === [], json_encode($report['sql'] ?? null));

$report = resolve(['journal' => ['exists' => true, 'rows' => 0], 'runner' => false] + $validator);
check('PageBlocks снят: журнал не тронут', ($report['sql'] ?? null) === [], json_encode($report['sql'] ?? null));

echo PHP_EOL, '--- Тексты из лексикона pbauth:setup ---', PHP_EOL;

$report = resolve(['language' => 'de', 'result' => false] + $validator);
check('язык менеджера de: немецкий текст', str_contains($report['log'] ?? '', 'Deinstallation angehalten'), (string) ($report['log'] ?? ''));

$report = resolve(['language' => 'xx', 'result' => false] + $validator);
check('темы на языке нет: английский', str_contains($report['log'] ?? '', 'the uninstall stopped'), (string) ($report['log'] ?? ''));

$report = resolve(['language' => '../en', 'result' => false] + $validator);
check('язык не похож на код: английский', str_contains($report['log'] ?? '', 'the uninstall stopped'), (string) ($report['log'] ?? ''));

$report = resolve(['runner' => false] + $validator);
check('ни одного ключа вместо текста', !str_contains($report['log'] ?? '', 'pbauth_setup_'), (string) ($report['log'] ?? ''));

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);

/**
 * Дочерний процесс: собрать стенд, объявить дубли MODX, прогнать резолвер.
 *
 * Сценарий: resolver (migrations|validator, по умолчанию первый), repeat -
 * сколько раз подключить файл подряд (так xPDO проверяет vehicle за vehicle),
 * action (install|upgrade|uninstall), functions - объявляет ли
 * раннер `pageblocks_run_migrations()`, sets - что знает
 * `PendingMigrations::sets()`, result - ответ заглушки, runner - есть ли файл
 * раннера, pbauth - есть ли каталог миграций pbAuth, journal - журнал Phinx в
 * базе: exists, rows, drop (удаётся ли DROP TABLE), phinx - код выхода
 * поддельного `vendor/bin/phinx` (без ключа файла нет), language - язык
 * менеджера (по умолчанию ru).
 */
function pbaMigrationsChild(string $stand, array $scenario): void
{
    define('MODX_CORE_PATH', $stand . '/core/');

    $pageblocks = MODX_CORE_PATH . 'components/pageblocks/';
    mkdir($pageblocks . 'src/Database', 0777, true);
    mkdir($pageblocks . 'vendor/bin', 0777, true);
    if (isset($scenario['phinx'])) {
        file_put_contents($pageblocks . 'vendor/bin/phinx', "<?php\necho 'All Done.';\nexit(" . (int) $scenario['phinx'] . ");\n");
    }
    if ($scenario['pbauth'] ?? true) {
        mkdir(MODX_CORE_PATH . 'components/pbauth/src/Database/migrations', 0777, true);
    }
    // Тексты резолверов - тема `pbauth:setup` с диска: лексикона MODX у
    // заглушки нет, как его нет в кеше на первой установке.
    foreach (glob(__DIR__ . '/../core/components/pbauth/lexicon/*/setup.inc.php') as $file) {
        $dir = MODX_CORE_PATH . 'components/pbauth/lexicon/' . basename(dirname($file));
        is_dir($dir) || mkdir($dir, 0777, true);
        copy($file, $dir . '/setup.inc.php');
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
            public array $sql = [];

            public function log($level, $message): void
            {
                $this->logged[] = ['level' => (int) $level, 'message' => (string) $message];
            }

            public function getOption($key, $options = null, $default = null)
            {
                return match ($key) {
                    'table_prefix'     => 'modx_',
                    'manager_language' => $GLOBALS['pbaLanguage'],
                    default            => $default,
                };
            }

            public function errorInfo(): array
            {
                return ['42000', 1142, 'DROP command denied'];
            }

            public function quote($value): string
            {
                return "'" . str_replace("'", "''", (string) $value) . "'";
            }

            public function escape($value): string
            {
                return '`' . trim((string) $value, '`') . '`';
            }

            /** Журнал Phinx по сценарию: есть ли таблица, сколько в ней строк. */
            public function query($sql)
            {
                $this->sql[] = $sql;
                $journal = $GLOBALS['pbaJournal'];
                $value = str_contains($sql, 'information_schema')
                    ? (int) ($journal['exists'] && str_contains($sql, "'modx_pba_migrations'"))
                    : (int) $journal['rows'];

                return new class ($value) {
                    public function __construct(private int $value)
                    {
                    }

                    public function fetchColumn()
                    {
                        return $this->value;
                    }
                };
            }

            public function exec($sql)
            {
                $this->sql[] = $sql;

                return $GLOBALS['pbaJournal']['drop'] ? 0 : false;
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
    $GLOBALS['pbaLanguage'] = (string) ($scenario['language'] ?? 'ru');
    $GLOBALS['pbaJournal'] = ((array) ($scenario['journal'] ?? [])) + ['exists' => false, 'rows' => 0, 'drop' => true];

    $actions = ['install' => 0, 'upgrade' => 1, 'uninstall' => 2];
    $transport = new xPDOTransport(new modX());
    $options = [xPDOTransport::PACKAGE_ACTION => $actions[$scenario['action'] ?? 'install']];

    $files = [
        'migrations' => __DIR__ . '/../_build/resolvers/migrations.php',
        'validator'  => __DIR__ . '/../_build/validators/uninstall.php',
    ];
    $resolver = (string) ($scenario['resolver'] ?? 'migrations');
    if (!isset($files[$resolver])) {
        fwrite(STDERR, "Неизвестный резолвер: {$resolver}\n");
        exit(1);
    }

    $all = [];
    for ($i = 0, $n = max(1, (int) ($scenario['repeat'] ?? 1)); $i < $n; $i++) {
        $all[] = require $files[$resolver];
    }
    $returned = end($all);

    echo json_encode([
        'returned' => $returned,
        'all'      => $all,
        'calls'    => $GLOBALS['pbaCalls'],
        'log'      => implode("\n", array_column($transport->xpdo->logged, 'message')),
        'levels'   => array_column($transport->xpdo->logged, 'level'),
        'sql'      => $transport->xpdo->sql,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
