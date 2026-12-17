<?php
/** @var xPDOTransport $transport */
/** @var array $options */
/** @var modX $modx */

/**
 * Раскладка файлов компонента в site-owned слой core/App/.
 *
 * Правленый сайтом файл в App/ принадлежит сайту, и компонент его не трогает.
 * Чтобы отличить правленый от своего, компонент ведёт манифест — список путей,
 * которые он реально положил, с хешами на момент установки.
 *
 * Своя нетронутая копия — та, что числится в манифесте с прежним хешем, — при
 * upgrade перезаписывается поставочной. Иначе правки компонента доезжают только
 * до чистых установок: рендерится именно копия из App/ (шаблоны зовутся через
 * провайдер `file:`, заведённый на `App/elements/`), а каталог elements/ внутри
 * компонента при рендере не читается никогда. Выпуск 1.1.1-pl на этом и
 * споткнулся — правки экранирования не дошли бы ни до одного обновляемого
 * сайта, то есть ровно до тех, ради которых затевались.
 *
 * Оставленный файл сайта называется в логе по имени: обновление его не
 * исправило, и разобраться с ним придётся вручную. Молча оставить такой файл
 * нельзя — сайт с правленым `form.login.tpl` остался бы с дырой, о которой
 * никто не узнает.
 *
 * Деинсталляция удаляет только те файлы, что с установки не менялись; всё
 * правленое остаётся сайту.
 */

if ($transport->xpdo) {
    $modx =& $transport->xpdo;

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

    // В App/ раскладывается только то, что каждый сайт всё равно рисует по-своему.
    $appFolders = ['elements', 'lang'];
    // Роуты и контроллеры теперь живут в компоненте: роуты подаются через
    // Route::addRoutesPath() из bootstrap.php, контроллеры настраиваются через
    // App/config/pbauth.php. Свои нетронутые копии в App/ компонент убирает.
    // ConfirmPassword из компонента удалён, но в списке остаётся: его копию в
    // App/ разложили прежние версии, и убрать её, нетронутую, должно обновление.
    // По той же причине здесь его форма — компонент её больше не поставляет.
    $retired = array_merge(['routes/auth.php', 'elements/auth/chunks/form.confirmPassword.tpl'], array_map(
        fn($name) => "Http/Controllers/Auth/{$name}Controller.php",
        ['Auth', 'ChangePassword', 'ConfirmPassword', 'ForgotPassword', 'Login', 'Profile', 'Register', 'ResetPassword']
    ));
    $core = MODX_CORE_PATH . 'components/pbauth/';
    $target = MODX_CORE_PATH . 'App/';
    $manifestFile = $target . '.pbauth-installed.json';

    $manifest = pbauthReadManifest($manifestFile);

    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:
            // Перезапись своих копий — только при обновлении. При установке
            // перезаписывать нечего: либо файла нет, либо он сайта.
            $isUpgrade = $options[xPDOTransport::PACKAGE_ACTION] === xPDOTransport::ACTION_UPGRADE;
            $report = ['copied' => 0, 'updated' => 0, 'kept' => [], 'failed' => []];
            foreach ($appFolders as $folder) {
                $source = $core . $folder;
                if (!is_dir($source)) {
                    continue;
                }
                pbauthCopyMissing($source, $target . $folder, $folder, $manifest, $report, $isUpgrade);
            }
            // Пустая заготовка конфига, чтобы сайту не пришлось выяснять, как он
            // называется и где лежит. Все секции в ней закомментированы, так что
            // до первой правки она ничего не меняет.
            pbauthSeedFile(
                $core . 'docs/pbauth.config.example.php',
                $target . 'config/pbauth.php',
                'config/pbauth.php',
                $manifest,
                $report
            );
            $retracted = pbauthRetract($retired, $core, $target, $manifest);
            pbauthWriteManifest($manifestFile, $manifest);
            $modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] ' . $text('pbauth_setup_files_copied', [
                'copied'  => $report['copied'],
                'updated' => $report['updated'],
                'kept'    => count($report['kept']),
            ]));
            // По файлу на строку, и это не болтливость: каждая такая строка —
            // место, куда правки версии не доехали.
            foreach ($report['kept'] as $relative) {
                $modx->log(
                    modX::LOG_LEVEL_WARN,
                    '[pbAuth] ' . $text('pbauth_setup_file_kept', ['file' => $relative])
                );
            }
            foreach ($report['failed'] as $relative) {
                $modx->log(
                    modX::LOG_LEVEL_ERROR,
                    '[pbAuth] ' . $text('pbauth_setup_file_failed', ['file' => $relative])
                );
            }
            foreach ($retracted as $relative) {
                $modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] ' . $text('pbauth_setup_file_retracted', ['file' => $relative]));
            }
            break;

        case xPDOTransport::ACTION_UNINSTALL:
            $removed = 0;
            $kept = 0;
            foreach ($manifest as $relative => $hash) {
                $path = $target . $relative;
                if (!is_file($path)) {
                    continue;
                }
                if (sha1_file($path) !== $hash) {
                    $kept++;
                    continue;
                }
                if (unlink($path)) {
                    $removed++;
                }
            }
            foreach ($appFolders as $folder) {
                pbauthRemoveEmptyDirs($target . $folder);
            }
            if (is_file($manifestFile)) {
                unlink($manifestFile);
            }
            $modx->log(modX::LOG_LEVEL_INFO, '[pbAuth] ' . $text('pbauth_setup_files_removed', [
                'removed' => $removed,
                'kept'    => $kept,
            ]));
            break;
    }
}

function pbauthReadManifest(string $file): array
{
    if (!is_file($file)) {
        return [];
    }

    $data = json_decode((string)file_get_contents($file), true);

    return is_array($data) ? array_filter($data, 'is_string') : [];
}

function pbauthWriteManifest(string $file, array $manifest): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    ksort($manifest);
    file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * Генерирует содержимое переходника для файла в App/, или null, если файл
 * нужно копировать напрямую.
 *
 * - Шаблоны (`elements/auth/*.tpl`) -> `{include 'pbauth:...'}`: сам шаблон
 *   живёт в компоненте и подаётся источником `ElementSources` (`bootstrap.php`).
 *   Сайт может заменить переходник своей разметкой или наследовать обёртку
 *   через `{extends 'pbauth:templates/auth'}`.
 * - Переводы (`lang/<locale>/<file>.php`) -> `array_replace(require ..., [])`:
 *   сайт переопределяет отдельные ключи, а новые ключи из обновлений pbAuth
 *   подхватываются автоматически. `is_file()` защищает сайт при деинсталляции.
 */
function pbauthProxyContent(string $relative): ?string
{
    if (preg_match('#^elements/auth/([a-zA-Z0-9_./-]+)\.tpl\z#', $relative, $m) === 1
        && strpos($m[1], '..') === false
    ) {
        return "{include 'pbauth:" . $m[1] . "'}\n";
    }

    if (preg_match('#^(lang/[a-zA-Z0-9_-]+/[a-zA-Z0-9_.-]+\.php)\z#', $relative, $m) === 1
        && strpos($m[1], '..') === false
    ) {
        $exported = var_export('components/pbauth/' . $m[1], true);

        return "<?php\n\n"
            . "\$pbauthLang = MODX_CORE_PATH . {$exported};\n"
            . "\$base = is_file(\$pbauthLang) ? require \$pbauthLang : [];\n\n"
            . "return array_replace(is_array(\$base) ? \$base : [], [\n"
            . "]);\n";
    }

    return null;
}

/**
 * Записывает в App/ либо переходник (если $content !== null), либо копию файла.
 */
function pbauthWriteAppFile(string $sourcePath, string $targetPath, ?string $content): bool
{
    if ($content !== null) {
        return file_put_contents($targetPath, $content) !== false;
    }

    return copy($sourcePath, $targetPath);
}

/**
 * Раскладывает переходники/файлы и ведёт учёт того, что принадлежит компоненту.
 *
 * Три случая на каждый файл, и они не сводятся друг к другу:
 *
 *   - файла в App/ нет — пишется переходник (или копия), путь с хешем идёт в манифест;
 *   - файл есть и это наш нетронутый файл (хеш совпал с манифестом или с
 *     поставочным файлом) — при upgrade заменяется актуальным переходником/копией,
 *     при install остаётся как есть;
 *   - файл есть и правлен сайтом — остаётся, из манифеста вычёркивается (он
 *     теперь сайта) и попадает в `kept`, чтобы его назвали в логе.
 *
 * Файл, уже совпадающий с актуальным переходником байт в байт, компонент
 * считает своим даже без записи в манифесте — так подхватываются установки,
 * сделанные без манифеста.
 */
function pbauthCopyMissing(
    string $sourceDir,
    string $targetDir,
    string $prefix,
    array &$manifest,
    array &$report,
    bool $isUpgrade
): void {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $relative = $prefix . '/' . str_replace(
            DIRECTORY_SEPARATOR,
            '/',
            ltrim(substr($file->getPathname(), strlen($sourceDir)), DIRECTORY_SEPARATOR)
        );
        $targetPath = $targetDir . substr($relative, strlen($prefix));
        $proxy = pbauthProxyContent($relative);
        $desiredHash = $proxy !== null ? sha1($proxy) : sha1_file($file->getPathname());

        if (!file_exists($targetPath)) {
            $targetFolder = dirname($targetPath);
            if (!is_dir($targetFolder)) {
                mkdir($targetFolder, 0755, true);
            }
            if (pbauthWriteAppFile($file->getPathname(), $targetPath, $proxy)) {
                $manifest[$relative] = $desiredHash;
                $report['copied']++;
            } else {
                $report['failed'][] = $relative;
            }
            continue;
        }

        $targetHash = sha1_file($targetPath);
        $sourceHash = sha1_file($file->getPathname());

        // Уже то же самое: перезаписывать нечего, но файл наш — числим в
        // манифесте, чтобы деинсталляция знала, что его можно унести.
        if ($targetHash === $desiredHash) {
            $manifest[$relative] = $targetHash;
            continue;
        }

        $isOurs = (isset($manifest[$relative]) && $manifest[$relative] === $targetHash)
            || $targetHash === $sourceHash;

        if ($isOurs) {
            if (!$isUpgrade) {
                $manifest[$relative] = $targetHash;
                continue;
            }
            if (pbauthWriteAppFile($file->getPathname(), $targetPath, $proxy)) {
                $manifest[$relative] = $desiredHash;
                $report['updated']++;
            } else {
                // Файл остался прежним, то есть без правок этой версии.
                // Молчать об этом нельзя так же, как о правленом сайтом.
                $report['failed'][] = $relative;
            }
            continue;
        }

        // Правлен сайтом: либо числится в манифесте с другим хешем, либо не
        // числится вовсе и с поставочным не совпадает.
        unset($manifest[$relative]);
        $report['kept'][] = $relative;
    }
}

/**
 * Кладёт один файл под своим именем, если его ещё нет.
 *
 * От pbauthCopyMissing отличается тем, что имя в App/ не совпадает с исходным:
 * образец конфига становится боевым конфигом сайта.
 */
function pbauthSeedFile(
    string $source,
    string $targetPath,
    string $relative,
    array &$manifest,
    array &$report
): void {
    if (!is_file($source) || file_exists($targetPath)) {
        return;
    }

    $folder = dirname($targetPath);
    if (!is_dir($folder)) {
        mkdir($folder, 0755, true);
    }

    if (copy($source, $targetPath)) {
        $manifest[$relative] = sha1_file($targetPath);
        $report['copied']++;
    }
}

/**
 * Убирает из App/ файлы, которые компонент туда больше не кладёт.
 *
 * Удаляется только собственная нетронутая копия: та, что числится в манифесте с
 * прежним хешем, либо совпадает с поставочной байт в байт. Правленый сайтом файл
 * остаётся — bootstrap.php увидит его и уступит ему дорогу.
 *
 * @return string[] пути, которые действительно удалены
 */
function pbauthRetract(array $retired, string $core, string $target, array &$manifest): array
{
    $removed = [];

    foreach ($retired as $relative) {
        $path = $target . $relative;
        if (!is_file($path)) {
            unset($manifest[$relative]);
            continue;
        }

        $hash = sha1_file($path);
        $shipped = $core . $relative;
        $isOurs = (isset($manifest[$relative]) && $manifest[$relative] === $hash)
            || (is_file($shipped) && sha1_file($shipped) === $hash);

        if ($isOurs && unlink($path)) {
            $removed[] = $relative;
        }
        unset($manifest[$relative]);
    }

    return $removed;
}

function pbauthRemoveEmptyDirs(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if ($item->isDir() && !(new FilesystemIterator($item->getPathname()))->valid()) {
            rmdir($item->getPathname());
        }
    }

    if (!(new FilesystemIterator($directory))->valid()) {
        rmdir($directory);
    }
}

return true;
