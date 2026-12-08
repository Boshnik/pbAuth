<?php
/** @var xPDOTransport $transport */
/** @var array $options */
/** @var modX $modx */

/**
 * Откат миграций pbAuth на удалении пакета.
 *
 * Имя кончается на `_before`, значит build.php кладёт резолвер в vehicle до
 * файлового, и первым среди таких же (`pbauth_resolver_order()`). Это
 * принципиально: файловый резолвер на удалении сносит core/components/pbauth
 * вместе с миграциями и `phinx.php`, и откат из `migrations.php` исполнялся
 * уже по пустому каталогу - таблица привязок соцсетей оставалась в базе.
 *
 * Пути те же, что в `migrations.php`: основной - `pageblocks_run_migrations()`
 * внутри процесса, запасной - `exec()` для PageBlocks без функции или без
 * набора `pbauth`. Общий код с `migrations.php` в отдельный файл не вынести:
 * xPDO копирует каждый php-резолвер в пакет по одному файлу, соседа по
 * `__DIR__` там нет.
 *
 * Не вышло откатить - WARN с командой и прямым текстом, что таблицы остались, и
 * всё равно `true`: упавший откат не повод оставлять пакет наполовину снятым.
 */

if (!$transport->xpdo) {
    return false;
}

$modx =& $transport->xpdo;

if ($options[xPDOTransport::PACKAGE_ACTION] !== xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

$componentPath = MODX_CORE_PATH . 'components/pageblocks/';
$runnerFile    = $componentPath . 'src/Database/phinx-runner.php';
$autoload      = $componentPath . 'vendor/autoload.php';
$phinxConfig   = MODX_CORE_PATH . 'components/pbauth/src/phinx.php';

$leftover = static function (string $reason) use ($modx): bool {
    $modx->log(
        modX::LOG_LEVEL_WARN,
        '[pbAuth] ' . $reason . ' Таблица привязок соцсетей `pba_social_accounts` осталась в базе. Чтобы её удалить, при установленных '
        . 'PageBlocks и pbAuth выполните из корня сайта: php core/components/pageblocks/vendor/bin/phinx '
        . 'rollback --target=0 --configuration=core/components/pbauth/src/phinx.php --environment=production'
    );

    return true;
};

// Без каталога миграций PageBlocks откат пропустил бы молча: «применять нечего».
if (!is_dir(MODX_CORE_PATH . 'components/pbauth/src/Database/migrations')) {
    return $leftover('Миграций pbAuth на диске нет, откатывать нечего.');
}

if (!is_readable($runnerFile) || !is_readable($autoload)) {
    return $leftover('PageBlocks не найден (' . $runnerFile . '), откатывать миграции нечем.');
}

require_once $runnerFile;

$setKnown = false;
if (function_exists('pageblocks_run_migrations')) {
    require_once $autoload;
    $sets = 'Boshnik\\PageBlocks\\Database\\PendingMigrations';
    try {
        $setKnown = class_exists($sets) && isset($sets::sets()['pbauth']);
    } catch (\Throwable $e) {
        $setKnown = false;
    }
}

if ($setKnown) {
    // Причину провала PageBlocks уже записал ERROR - здесь только что осталось.
    return pageblocks_run_migrations($modx, 'pbauth', 'rollback')
        ? true
        : $leftover('Откат миграций не выполнен.');
}

$disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
if (!function_exists('exec') || in_array('exec', $disabled, true)) {
    return $leftover('Функция exec() отключена, а установленный PageBlocks не умеет откатывать миграции pbAuth без неё.');
}

$phpBin = defined('PHP_BINDIR') && is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php';
$lines  = [];
$code   = 0;
exec(sprintf(
    '%s %s rollback --target=0 --configuration=%s --environment=production 2>&1',
    escapeshellarg($phpBin),
    escapeshellarg($componentPath . 'vendor/bin/phinx'),
    escapeshellarg($phinxConfig)
), $lines, $code);
$output = trim(implode("\n", $lines));

if ($code !== 0) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[pbAuth] Phinx rollback завершился с кодом ' . $code . ': ' . $output);

    return $leftover('Откат миграций не выполнен.');
}

$modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] Phinx rollback: ' . $output);

return true;
