<?php
/** @var xPDOTransport $transport */
/** @var array $options */

/**
 * Откат миграций pbAuth на удалении пакета - валидатором, а не резолвером.
 *
 * Валидатор висит на каждом vehicle пакета (build.php, `put()`). xPDO снимает
 * vehicle в обратном порядке и каждый сперва проверяет, поэтому откат идёт
 * раньше, чем снято хоть что-то: файлы компонента с миграциями и `phinx.php`
 * ещё на диске. Итог запоминается по подписи пакета, и остальные vehicle
 * получают тот же ответ без второго отката.
 *
 * Откат не удался - `false`: ни один vehicle проверку не проходит, и пакет
 * остаётся целым, а не наполовину снятым с таблицами без кода. Откатить нечем
 * (нет PageBlocks, нет миграций на диске, старый PageBlocks без `exec()`) -
 * WARN, что таблица осталась, и `true`: держать удаление из-за того, что
 * на этом сайте не исправить, - значит не дать снять пакет вовсе.
 *
 * Пути те же, что в `migrations.php`: основной - `pageblocks_run_migrations()`
 * внутри процесса, запасной - `exec()` для PageBlocks без функции или без
 * набора `pbauth`. Общий код в отдельный файл не вынести: xPDO кладёт каждый
 * валидатор и резолвер в пакет по одному файлу.
 */

if (($options[xPDOTransport::PACKAGE_ACTION] ?? null) !== xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

if (!$transport->xpdo) {
    return false;
}

$modx = $transport->xpdo;
$signature = (string) ($transport->signature ?? 'pbauth');

if (isset($GLOBALS['pbauth_uninstall_rollback'][$signature])) {
    return $GLOBALS['pbauth_uninstall_rollback'][$signature];
}

$componentPath = MODX_CORE_PATH . 'components/pageblocks/';
$runnerFile    = $componentPath . 'src/Database/phinx-runner.php';
$autoload      = $componentPath . 'vendor/autoload.php';
$phinxConfig   = MODX_CORE_PATH . 'components/pbauth/src/phinx.php';
$manual        = 'php core/components/pageblocks/vendor/bin/phinx rollback --target=0 '
    . '--configuration=core/components/pbauth/src/phinx.php --environment=production';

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

// Тема читается сейчас, пока каталог компонента на диске: `files.php` пишет
// итог удаления уже после файлового резолвера, и его тексты берутся отсюда - из
// загруженной темы MODX или из `$GLOBALS['pbauth_lexicon_cache']`.
$text('pbauth_setup_files_removed');

$leftover = static function (string $reason) use ($modx, $manual, $text): bool {
    $modx->log(
        modX::LOG_LEVEL_WARN,
        '[pbAuth] ' . $text('pbauth_setup_leftover', ['reason' => $reason, 'command' => $manual])
    );

    return true;
};

$stopped = static function () use ($modx, $manual, $text): bool {
    $modx->log(
        modX::LOG_LEVEL_ERROR,
        '[pbAuth] ' . $text('pbauth_setup_uninstall_stopped', ['command' => $manual])
    );

    return false;
};

/**
 * Журнал Phinx `<префикс>pba_migrations` после полного отката пуст, но сам
 * Phinx его не удаляет - таблица осталась бы в базе единственным следом
 * снятого пакета. Удаляется, только если строк в ней нет: строка значит, что
 * какая-то миграция числится применённой, и журнал ещё нужен, чтобы её
 * откатить. Не вышло удалить - WARN, но удаление пакета идёт дальше: схема уже
 * откачена, пустая таблица ничему не мешает.
 */
$dropJournal = static function () use ($modx, $text): void {
    $table = (string) $modx->getOption('table_prefix', null, '') . 'pba_migrations';

    try {
        $found = $modx->query(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '
            . $modx->quote($table)
        );
        if (!$found || (int) $found->fetchColumn() === 0) {
            return;
        }

        $rows = $modx->query('SELECT COUNT(*) FROM ' . $modx->escape($table));
        if (!$rows) {
            throw new \RuntimeException('SELECT COUNT(*): ' . (string) ($modx->errorInfo()[2] ?? ''));
        }
        if ((int) $rows->fetchColumn() > 0) {
            return;
        }

        if ($modx->exec('DROP TABLE ' . $modx->escape($table)) === false) {
            throw new \RuntimeException('DROP TABLE: ' . (string) ($modx->errorInfo()[2] ?? ''));
        }
    } catch (\Throwable $e) {
        $modx->log(
            modX::LOG_LEVEL_WARN,
            '[pbAuth] ' . $text('pbauth_setup_journal_kept', ['table' => $table, 'error' => $e->getMessage()])
        );

        return;
    }

    $modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] ' . $text('pbauth_setup_journal_dropped', ['table' => $table]));
};

$rollback = static function () use ($modx, $componentPath, $runnerFile, $autoload, $phinxConfig, $text, $leftover, $stopped, $dropJournal): bool {
    // Без каталога миграций PageBlocks пропустил бы набор молча: «применять нечего».
    if (!is_dir(MODX_CORE_PATH . 'components/pbauth/src/Database/migrations')) {
        return $leftover($text('pbauth_setup_no_migrations'));
    }

    if (!is_readable($runnerFile) || !is_readable($autoload)) {
        return $leftover($text('pbauth_setup_no_pageblocks', ['path' => $runnerFile]));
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
        // Причину провала PageBlocks уже записал ERROR - здесь только остановка.
        if (!pageblocks_run_migrations($modx, 'pbauth', 'rollback')) {
            return $stopped();
        }
        $dropJournal();

        return true;
    }

    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (!function_exists('exec') || in_array('exec', $disabled, true)) {
        return $leftover($text('pbauth_setup_rollback_no_exec'));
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
        $modx->log(modX::LOG_LEVEL_ERROR, '[pbAuth] ' . $text('pbauth_setup_phinx_failed', [
            'title'  => 'Phinx rollback',
            'code'   => $code,
            'output' => $output,
        ]));

        return $stopped();
    }

    $modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] Phinx rollback: ' . $output);
    $dropJournal();

    return true;
};

return $GLOBALS['pbauth_uninstall_rollback'][$signature] = $rollback();
