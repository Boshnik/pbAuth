<?php

/**
 * Конфиг Phinx для консоли: `php core/components/pageblocks/vendor/bin/phinx
 * migrate -c core/components/pbauth/src/phinx.php`.
 *
 * Установка пакета этим файлом не пользуется, если PageBlocks умеет прогон
 * внутри процесса: резолвер зовёт `pageblocks_run_migrations()` с набором
 * `pbauth`. Файл нужен консоли и запасному пути резолвера через `exec()`.
 *
 * MODX и подключение к базе даёт PageBlocks (`console-modx.php`,
 * `ConnectionConfig`): хост, порт и сокет берутся у MODX, а не вшитым
 * стандартным портом, и `config.core.php` не обязан лежать на фиксированной
 * высоте над файлом. Каталог core - `dirname(__DIR__, 3)`: файл лежит в
 * core/components/pbauth/src, где бы ни стоял сам core.
 *
 * Журнал свой, `<префикс>pba_migrations`: версии pbAuth двигаются независимо
 * от PageBlocks. Префикс к нему приклеивает `PhinxConfig::build()`, как раньше
 * приклеивал этот файл, - имя таблицы то же.
 */

$coreDir = dirname(__DIR__, 3);
$pageblocksSrc = $coreDir . '/components/pageblocks/src/';
$paths = [
    'migrations' => '%%PHINX_CONFIG_DIR%%/Database/migrations',
    'seeds'      => '%%PHINX_CONFIG_DIR%%/Database/seeds',
];

if (is_readable($pageblocksSrc . 'Database/console-modx.php') && is_readable($pageblocksSrc . 'Database/PhinxConfig.php')) {
    require_once $pageblocksSrc . 'Database/console-modx.php';

    $modx = pageblocks_console_modx($coreDir);

    require_once $coreDir . '/components/pageblocks/vendor/autoload.php';

    // `migrate`, `rollback` и `breakpoint` из консоли берут ту же блокировку
    // MySQL, что прогон внутри процесса: две записи схемы в одну базу
    // одновременно - и журнал Phinx расходится с таблицами. PageBlocks без
    // функции - прежний прогон без блокировки.
    if (function_exists('pageblocks_console_lock')) {
        pageblocks_console_lock($modx);
    }

    return \Boshnik\PageBlocks\Database\PhinxConfig::build(
        \Boshnik\PageBlocks\Database\ConnectionConfig::fromModx($modx),
        $paths,
        'pba_migrations'
    );
}

// PageBlocks без `console-modx.php` и `PhinxConfig` - прежняя сборка конфига.

$configPath = dirname(__DIR__, 4) . '/config.core.php';
// Не `die()`: со строкой он завершает процесс с кодом 0, и резолвер установки,
// который смотрит на код выхода, принял бы это за успешный прогон миграций.
if (!file_exists($configPath)) {
    fwrite(STDERR, "config.core.php not found at: {$configPath}\n");
    exit(1);
}

require_once $configPath;
require_once MODX_CORE_PATH . 'model/modx/modx.class.php';
require_once MODX_CORE_PATH . 'components/pageblocks/vendor/autoload.php';

/** @var MODX\Revolution\modX $modx */
$modx = new modX();
$modx->initialize('mgr');

$config = $modx->getConnection()->config;
$environment = 'production';
$database = [
    'adapter' => $config['dbtype'],
    'host'    => $config['host'],
    'name'    => $config['dbname'],
    'user'    => $config['username'],
    'pass'    => $config['password'],
    'port'    => '3306',
    'charset' => $config['charset'] ?? 'utf8mb4',
    'table_prefix' => $config['table_prefix'],
];

return [
    'paths' => $paths,
    'environments' => [
        'default_migration_table' => $config['table_prefix'] . 'pba_migrations',
        'default_environment' => $environment,
        'development' => $database,
        'production' => $database,
    ],
    'version_order' => 'creation',
];
