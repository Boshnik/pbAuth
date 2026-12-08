<?php
/**
 * Резолверы `*_before.php` встают в пакет раньше файловых, остальные - после.
 *
 * Резолверы vehicle исполняются в порядке добавления, а файловый на удалении
 * сносит core/components/pbauth. Что должно успеть раньше, называется
 * `*_before.php`. Откат миграций в этом порядке больше не участвует: он в
 * валидаторе удаления, который идёт раньше любого резолвера (сторож -
 * `tests/build-validators.php`), и резолвера `migrations_before.php` в
 * поставке быть не должно.
 *
 * Порядок строит `pbauth_resolver_order()` из `_build/resolver_order.php`:
 * build.php при подключении сразу собирает пакет и без MODX не грузится,
 * поэтому решение вынесено в чистую функцию, а build.php её зовёт.
 *
 *   php tests/resolver-order.php
 */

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

require __DIR__ . '/../_build/resolver_order.php';

$order = pbauth_resolver_order((array) scandir(__DIR__ . '/../_build/resolvers'));

check('поставка: резолвера отката нет', !in_array('migrations_before.php', $order['before'], true), json_encode($order));
check('поставка: symlinks_before до файловых', in_array('symlinks_before.php', $order['before'], true));
check('поставка: migrations после файловых', in_array('migrations.php', $order['after'], true));
check(
    'поставка: ни одного «before» после файловых',
    array_filter($order['after'], static fn (string $file): bool => str_ends_with($file, '_before.php')) === []
);

$order = pbauth_resolver_order([
    'symlinks_before.php',
    'files_before.php',
    'a_before.php',
    'migrations_before.php',
    'migrations.php',
    'files.php',
]);

check(
    '«before» по алфавиту',
    $order['before'] === ['a_before.php', 'files_before.php', 'migrations_before.php', 'symlinks_before.php'],
    json_encode($order['before'])
);
check('остальные по алфавиту', $order['after'] === ['files.php', 'migrations.php'], json_encode($order['after']));

$order = pbauth_resolver_order(['.', '..', '_setup.php', '.swp_before.php', 'notes.txt', 'files.php']);
check('служебное и не-php пропущены', $order === ['before' => [], 'after' => ['files.php']], json_encode($order));

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
