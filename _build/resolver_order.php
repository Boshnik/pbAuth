<?php

/**
 * Порядок php-резолверов в vehicle - отдельной функцией, чтобы его проверял
 * тест без MODX (`tests/resolver-order.php`): build.php при
 * подключении сразу собирает пакет.
 *
 * Резолверы исполняются в том порядке, в котором добавлены в vehicle, и на
 * удалении файловый резолвер сносит core/components/pbauth. Поэтому всё, чему
 * в момент удаления нужен код компонента на диске, лежит в `*_before.php` и
 * добавляется до файловых резолверов, остальное - после.
 *
 * Откат миграций на удалении здесь больше не участвует: он в валидаторе
 * (`_build/validators/uninstall.php`), а валидаторы vehicle отрабатывают
 * раньше любого его резолвера. Поэтому порядок внутри «before» - просто
 * алфавит.
 *
 * Файлы на `_` и `.` пропускаются, как и раньше.
 *
 * @param array<int, string> $files содержимое каталога резолверов
 * @return array{before: list<string>, after: list<string>}
 */
function pbauth_resolver_order(array $files): array
{
    $files = array_values(array_filter(
        $files,
        static fn ($file): bool => is_string($file) && $file !== ''
            && !in_array($file[0], ['_', '.'], true)
            && str_ends_with($file, '.php')
    ));
    sort($files, SORT_STRING);

    $before = array_values(array_filter($files, static fn (string $file): bool => str_ends_with($file, '_before.php')));

    return [
        'before' => $before,
        'after'  => array_values(array_diff($files, $before)),
    ];
}
