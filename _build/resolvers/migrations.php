<?php
/** @var xPDOTransport $transport */
/** @var array $options */
/** @var modX $modx */

if (!$transport->xpdo) {
    return false;
}

$modx =& $transport->xpdo;
$action = $options[xPDOTransport::PACKAGE_ACTION];

/**
 * Миграции прогоняет PageBlocks: своего vendor с Phinx у pbAuth нет.
 *
 * Основной путь - внутри текущего процесса PHP (`phinx-runner.php` PageBlocks):
 * та же версия PHP, что у сайта, подключение к базе MODX и никакого `exec()`,
 * который на виртуальном хостинге запрещают первым. Итог прогона в журнал пишет
 * сам PageBlocks, поэтому своих сообщений об успехе и провале на этом пути нет.
 *
 * Запасной путь - прежний `exec()` командной строки. Версия PageBlocks до и
 * после перехода называется одинаково (`3.0.0-pl`), и зависимостью пакета её
 * не различить, поэтому старый PageBlocks узнаём по факту, двумя признаками:
 *
 * - после подключения раннера нет функции `pageblocks_run_migrations()`;
 * - функция есть, но набора `pbauth` нет в `PendingMigrations::sets()`. Так
 *   выглядит промежуточная сборка, которая уже стоит на стендах: прогон
 *   внутри процесса там кончился бы ошибкой «неизвестный набор» в журнале,
 *   хотя `exec()` справился бы.
 */
$componentPath = MODX_CORE_PATH . 'components/pageblocks/';
$runnerFile    = $componentPath . 'src/Database/phinx-runner.php';
$autoload      = $componentPath . 'vendor/autoload.php';
$phinxBin      = $componentPath . 'vendor/bin/phinx';
$phinxConfig   = MODX_CORE_PATH . 'components/pbauth/src/phinx.php';

foreach ([$runnerFile, $autoload] as $required) {
    if (!is_readable($required)) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[pbAuth] PageBlocks file not found: ' . $required . '. Is PageBlocks installed?');
        return false;
    }
}

require_once $runnerFile;

$inprocess = false;
if (function_exists('pageblocks_run_migrations')) {
    // Раннер подключает автозагрузчик PageBlocks только внутри своих функций,
    // а ответ нужен до вызова. Повторное подключение безвредно: раннер делает
    // тот же require_once.
    require_once $autoload;
    $sets = 'Boshnik\\PageBlocks\\Database\\PendingMigrations';
    try {
        $inprocess = class_exists($sets) && isset($sets::sets()['pbauth']);
    } catch (\Throwable $e) {
        $inprocess = false;
    }
}

// `php` в PATH есть не на каждом хостинге, а под php-fpm PHP_BINARY указывает на
// сам fpm, которым CLI-скрипт не запустить. Рядом с ним почти всегда лежит
// обычный php, поэтому сначала ищем там и только потом надеемся на PATH.
$phpBin = 'php';
if (defined('PHP_BINDIR') && is_executable(PHP_BINDIR . '/php')) {
    $phpBin = PHP_BINDIR . '/php';
}

/**
 * Запасной путь: прогон phinx командной строкой с проверкой кода выхода.
 *
 * `exec`, а не `shell_exec`, и это не стилистика: второй кода выхода не
 * возвращает вовсе, и упавшая миграция, ненайденный `php` и запрещённая хостером
 * функция приходили в одну точку с успешным прогоном. Текст ошибки при этом
 * писался в журнал на уровне INFO, где его никто не искал, а резолвер отдавал
 * `true`.
 *
 * Цена молчания здесь - вход соцсетью: без `pba_social_accounts` привязка
 * падает на первом же запросе, и выглядит это как «сайт не пускает через
 * Google», а не как непроставленная миграция.
 *
 * `return false` ниже - честный ответ, но на исход установки он не влияет:
 * `xPDOVehicle::resolve()` перезаписывает результат каждым следующим резолвером
 * (`$resolved = include(...)`, не `&&`), а `xPDOObjectVehicle::install()`
 * возвращает `$saved || $exists` независимо от резолверов вообще. Поэтому до
 * человека доходят ERROR в журнале - консоль установки печатает его красным - и
 * баннер PageBlocks о неприменённых миграциях: своих страниц в менеджере у
 * pbAuth нет, но набор `pbauth` PageBlocks проверяет на каждой своей.
 */
$runPhinx = static function (string $title, string $command, string $manual) use ($modx): bool {
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (!function_exists('exec') || in_array('exec', $disabled, true)) {
        $modx->log(
            modX::LOG_LEVEL_ERROR,
            '[pbAuth] ' . $title . ': функция exec() отключена на этом хостинге, а установленный PageBlocks '
            . 'не умеет прогонять миграции pbAuth без неё. Обновите PageBlocks и переустановите pbAuth '
            . 'или выполните из корня сайта вручную: ' . $manual
        );
        return false;
    }

    $lines = [];
    $code  = 0;
    exec($command . ' 2>&1', $lines, $code);
    $output = trim(implode("\n", $lines));

    if ($code !== 0) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[pbAuth] ' . $title . ' завершился с кодом ' . $code . ': ' . $output);
        return false;
    }

    $modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] ' . $title . ': ' . $output);

    return true;
};

$phinxManual = static function (string $arguments): string {
    return 'php core/components/pageblocks/vendor/bin/phinx ' . $arguments
        . ' --configuration=core/components/pbauth/src/phinx.php --environment=production';
};

$migrate = static function (string $phinxAction) use ($modx, $inprocess, $runPhinx, $phinxManual, $phpBin, $phinxBin, $phinxConfig): bool {
    if ($inprocess) {
        return pageblocks_run_migrations($modx, 'pbauth', $phinxAction);
    }

    $arguments = $phinxAction === 'rollback' ? 'rollback --target=0' : 'migrate';
    $command = sprintf(
        '%s %s %s --configuration=%s --environment=production',
        escapeshellarg($phpBin),
        escapeshellarg($phinxBin),
        $arguments,
        escapeshellarg($phinxConfig)
    );

    return $runPhinx('Phinx ' . $phinxAction, $command, $phinxManual($arguments));
};

switch ($action) {
    case xPDOTransport::ACTION_INSTALL:
    case xPDOTransport::ACTION_UPGRADE:
        if (!$migrate('migrate')) {
            return false;
        }
        break;

    case xPDOTransport::ACTION_UNINSTALL:
        // Файловый резолвер стоит в пакете раньше этого и на удалении уже
        // снёс core/components/pbauth вместе с миграциями и phinx.php. Прогон
        // внутри процесса такой набор пропускает молча («применять нечего»),
        // `exec()` падает на ненайденном конфиге - и в обоих случаях таблица
        // привязок соцсетей остаётся в базе. Называем это прямо и с командой.
        if (!is_dir(MODX_CORE_PATH . 'components/pbauth/src/Database/migrations')) {
            $modx->log(
                modX::LOG_LEVEL_WARN,
                '[pbAuth] Файлы компонента уже удалены, откатывать миграции нечем: таблица привязок соцсетей '
                . 'осталась в базе. Чтобы её удалить, верните файлы компонента и выполните из корня сайта: '
                . $phinxManual('rollback --target=0')
            );
            break;
        }

        if (!$migrate('rollback')) {
            return false;
        }
        break;
}

return true;
