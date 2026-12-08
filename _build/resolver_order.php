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
 * Среди «before» `migrations_before.php` первый явно, а не по алфавиту: откату
 * нужны миграции и `phinx.php`, и ни один резолвер, который убирает файлы или
 * ссылки компонента, не должен встать раньше него, как бы его ни назвали.
 * `symlinks_before.php` снимает только ссылки рабочего дерева
 * `Extras/pbAuth/…` - установленного каталога он не касается, но и ему место
 * после отката.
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
    usort(
        $before,
        static fn (string $a, string $b): int => [$a !== 'migrations_before.php', $a] <=> [$b !== 'migrations_before.php', $b]
    );

    return [
        'before' => $before,
        'after'  => array_values(array_diff($files, $before)),
    ];
}
