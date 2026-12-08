<?php
/** @var xPDOTransport $transport */
/** @var array $options */
/** @var modX $modx */

if (!$transport->xpdo) {
    return false;
}

$modx =& $transport->xpdo;
$action = $options[xPDOTransport::PACKAGE_ACTION];

// Откат на удалении - в валидаторе `_build/validators/uninstall.php`: он идёт
// раньше любого резолвера и при неудаче останавливает удаление, а этот
// резолвер стоит после файлового, и каталога компонента с миграциями здесь уже
// нет. Проверки ниже на удалении тоже не нужны - о PageBlocks валидатор уже
// сказал, второе сообщение об одном и том же журналу ни к чему.
if ($action === xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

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

/**
 * Текст из темы `pbauth:setup`. Лексикон MODX в установке ненадёжен: на
 * первой установке темы может не оказаться в кеше, на обновлении там лежит
 * прежняя версия без новых ключей. Поэтому вслед за `$modx->lexicon()` файл
 * темы читается с диска (язык менеджера, за ним английский) и запоминается
 * на весь запрос в `$GLOBALS['pbauth_lexicon_cache']`. Копия кода в каждом
 * резолвере и валидаторе неизбежна: xPDO кладёт их в пакет по одному файлу.
 */
$text = static function (string $key, array $params = []) use ($modx): string {
    try {
        if (isset($modx->lexicon) && is_object($modx->lexicon)) {
            $modx->lexicon->load('pbauth:setup');
            $value = $modx->lexicon($key, $params);
            if (is_string($value) && $value !== '' && $value !== $key) {
                return $value;
            }
        }
    } catch (\Throwable $e) {
    }

    $language = 'en';
    try {
        $language = (string) ($_SESSION['manager_language']
            ?? $modx->getOption('manager_language', null, $modx->getOption('cultureKey', null, 'en')));
    } catch (\Throwable $e) {
    }

    $replace = [];
    foreach ($params as $name => $value) {
        $replace['[[+' . $name . ']]'] = (string) $value;
    }

    foreach (array_unique([$language, 'en']) as $lang) {
        if (!preg_match('/^[a-z]{2,3}(?:[_-][a-z0-9]{2,8})?$/i', $lang)) {
            continue;
        }
        if (!isset($GLOBALS['pbauth_lexicon_cache'][$lang])) {
            $_lang = [];
            $file = MODX_CORE_PATH . 'components/pbauth/lexicon/' . $lang . '/setup.inc.php';
            if (is_readable($file)) {
                include $file;
            }
            $GLOBALS['pbauth_lexicon_cache'][$lang] = array_filter($_lang, 'is_string');
        }
        if (isset($GLOBALS['pbauth_lexicon_cache'][$lang][$key])) {
            return strtr($GLOBALS['pbauth_lexicon_cache'][$lang][$key], $replace);
        }
    }

    return $key . ($params !== [] ? ' ' . json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '');
};

foreach ([$runnerFile, $autoload] as $required) {
    if (!is_readable($required)) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[pbAuth] ' . $text('pbauth_setup_pageblocks_missing', ['path' => $required]));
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
$runPhinx = static function (string $title, string $command, string $manual) use ($modx, $text): bool {
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (!function_exists('exec') || in_array('exec', $disabled, true)) {
        $modx->log(
            modX::LOG_LEVEL_ERROR,
            '[pbAuth] ' . $text('pbauth_setup_migrate_no_exec', ['title' => $title, 'command' => $manual])
        );
        return false;
    }

    $lines = [];
    $code  = 0;
    exec($command . ' 2>&1', $lines, $code);
    $output = trim(implode("\n", $lines));

    if ($code !== 0) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[pbAuth] ' . $text('pbauth_setup_phinx_failed', [
            'title'  => $title,
            'code'   => $code,
            'output' => $output,
        ]));
        return false;
    }

    $modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] ' . $title . ': ' . $output);

    return true;
};

$phinxManual = static function (string $arguments): string {
    return 'php core/components/pageblocks/vendor/bin/phinx ' . $arguments
        . ' --configuration=core/components/pbauth/src/phinx.php --environment=production';
};

$migrate = static function () use ($modx, $inprocess, $runPhinx, $phinxManual, $phpBin, $phinxBin, $phinxConfig): bool {
    if ($inprocess) {
        return pageblocks_run_migrations($modx, 'pbauth', 'migrate');
    }

    $command = sprintf(
        '%s %s migrate --configuration=%s --environment=production',
        escapeshellarg($phpBin),
        escapeshellarg($phinxBin),
        escapeshellarg($phinxConfig)
    );

    return $runPhinx('Phinx migrate', $command, $phinxManual('migrate'));
};

switch ($action) {
    case xPDOTransport::ACTION_INSTALL:
    case xPDOTransport::ACTION_UPGRADE:
        if (!$migrate()) {
            return false;
        }
        break;
}

return true;
