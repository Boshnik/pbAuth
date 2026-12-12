<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Служебное состояние pbAuth у пользователя — своей таблицей, а не в
 * `modx_user_attributes.extended`.
 *
 * Под ключом `pbauth` в `extended` лежали секрет TOTP, хеши резервных кодов,
 * последний принятый интервал, идентификатор сессии для `single_session` и
 * признак `social_only`. Всё это видно в менеджере, а форма пользователя при
 * сохранении отправляет `extended` целиком — таким, каким он был при открытии
 * страницы. Сохранил менеджер давно открытую форму — и второй фактор,
 * включённый за это время, выключился, а использованные резервные коды снова
 * стали годными.
 *
 * Миграция переносит существующие данные и убирает ключ `pbauth` из `extended`
 * только у тех строк, где он есть. Идентификатор сессии переезжает хешем
 * sha256 — так он и хранится дальше. Обратный ход возвращает данные в
 * `extended`, кроме сессии: исходного идентификатора у хеша нет, а пустое
 * значение старый код молча закрепляет заново, никого не выкидывая.
 *
 * Секрет TOTP остаётся открытым текстом: для шифрования нужен ключ, которого у
 * компонента нет, а ключ в той же базе ничего не дал бы.
 */
final class CreatePbaUserStateTable extends AbstractMigration
{
    private const KEY = 'pbauth';

    public function up(): void
    {
        // Схема в MySQL без транзакции: оборвись прогон после создания
        // таблицы, повторный не должен падать на «таблица уже есть». Перенос
        // тоже повторяем: REPLACE по ключу и уже вычищенный extended.
        if (!$this->hasTable('pba_user_state')) {
            $this->createTable();
        }

        $moved = 0;
        foreach ($this->rowsWithKey() as $row) {
            $extended = $row['extended'];
            $state = $extended[self::KEY];
            unset($extended[self::KEY]);

            $this->insertState((int) $row['internalKey'], is_array($state) ? $state : []);
            $this->writeExtended((int) $row['id'], $extended);
            $moved++;
        }

        $this->say("<info>pba_user_state: перенесено из extended - {$moved}</info>");
    }

    private function createTable(): void
    {
        $this->table('pba_user_state', ['id' => false, 'primary_key' => ['user_id']])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            // Base32, 32 знака у Totp::generateSecret(); запас на чужие длины.
            ->addColumn('totp_secret', 'string', ['limit' => 128, 'null' => true, 'default' => null])
            ->addColumn('totp_enabled', 'boolean', ['null' => false, 'default' => false])
            ->addColumn('totp_confirmed_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('totp_last_counter', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0])
            // JSON-список sha256 резервных кодов. Текстом, а не json: условное
            // списание кода сравнивает прежнее значение строкой, а сравнение
            // json-колонки со строкой у MySQL и MariaDB ведёт себя по-разному.
            ->addColumn('backup_codes', 'text', ['null' => true, 'default' => null])
            ->addColumn('session_hash', 'string', ['limit' => 64, 'null' => true, 'default' => null])
            ->addColumn('social_only', 'boolean', ['null' => false, 'default' => false])
            ->create();
    }

    public function down(): void
    {
        $restored = 0;

        foreach ($this->fetchAll('SELECT * FROM ' . $this->prefixed('pba_user_state')) as $row) {
            $state = $this->toExtended($row);
            if ($state === []) {
                continue;
            }

            $profile = $this->fetchProfile((int) $row['user_id']);
            if ($profile === null) {
                continue;
            }

            $extended = $profile['extended'];
            $extended[self::KEY] = array_merge(is_array($extended[self::KEY] ?? null) ? $extended[self::KEY] : [], $state);
            $this->writeExtended((int) $profile['id'], $extended);
            $restored++;
        }

        if ($this->hasTable('pba_user_state')) {
            $this->table('pba_user_state')->drop()->save();
        }

        $this->say("<info>pba_user_state: возвращено в extended - {$restored}</info>");
    }

    /**
     * Строки `user_attributes`, у которых в `extended` есть ключ `pbauth`.
     * LIKE отбирает кандидатов, решает разобранный JSON.
     *
     * @return iterable<array{id: int, internalKey: int, extended: array}>
     */
    private function rowsWithKey(): iterable
    {
        $rows = $this->fetchAll(
            'SELECT id, internalKey, extended FROM ' . $this->prefixed('user_attributes')
            . " WHERE extended LIKE '%\"" . self::KEY . "\"%'"
        );

        foreach ($rows as $row) {
            $extended = json_decode((string) $row['extended'], true);
            if (!is_array($extended) || !array_key_exists(self::KEY, $extended)) {
                continue;
            }

            yield ['id' => (int) $row['id'], 'internalKey' => (int) $row['internalKey'], 'extended' => $extended];
        }
    }

    private function insertState(int $userId, array $state): void
    {
        $totp = is_array($state['totp'] ?? null) ? $state['totp'] : [];
        $session = (string) ($state['session'] ?? '');
        $backup = array_values(array_filter((array) ($totp['backup'] ?? []), 'is_string'));

        $values = [
            'user_id' => $userId,
            'totp_secret' => !empty($totp['secret']) ? (string) $totp['secret'] : null,
            'totp_enabled' => !empty($totp['enabled']) ? 1 : 0,
            'totp_confirmed_at' => max(0, (int) ($totp['confirmed_at'] ?? 0)),
            'totp_last_counter' => max(0, (int) ($totp['last_counter'] ?? 0)),
            'backup_codes' => $totp ? json_encode($backup) : null,
            'session_hash' => $session !== '' ? hash('sha256', $session) : null,
            'social_only' => !empty($state['social_only']) ? 1 : 0,
        ];

        // Профиль без пользователя или два профиля на одного - строка одна,
        // последняя запись выигрывает: дубль ключа не должен ронять миграцию.
        $columns = array_keys($values);
        $sql = 'REPLACE INTO ' . $this->prefixed('pba_user_state')
            . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        $this->getAdapter()->getConnection()->prepare($sql)->execute(array_values($values));
    }

    private function toExtended(array $row): array
    {
        $state = [];

        if (!empty($row['totp_secret'])) {
            $backup = json_decode((string) ($row['backup_codes'] ?? ''), true);
            $state['totp'] = [
                'secret' => (string) $row['totp_secret'],
                'enabled' => (bool) $row['totp_enabled'],
                'confirmed_at' => (int) $row['totp_confirmed_at'],
                'last_counter' => (int) $row['totp_last_counter'],
                'backup' => is_array($backup) ? array_values($backup) : [],
            ];
        }

        if (!empty($row['social_only'])) {
            $state['social_only'] = true;
        }

        return $state;
    }

    private function fetchProfile(int $userId): ?array
    {
        $statement = $this->getAdapter()->getConnection()->prepare(
            'SELECT id, extended FROM ' . $this->prefixed('user_attributes') . ' WHERE internalKey = ? ORDER BY id LIMIT 1'
        );
        $statement->execute([$userId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $extended = json_decode((string) $row['extended'], true);

        return ['id' => (int) $row['id'], 'extended' => is_array($extended) ? $extended : []];
    }

    private function writeExtended(int $profileId, array $extended): void
    {
        $this->getAdapter()->getConnection()
            ->prepare('UPDATE ' . $this->prefixed('user_attributes') . ' SET extended = ? WHERE id = ?')
            ->execute([json_encode($extended, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $profileId]);
    }

    private function say(string $message): void
    {
        $this->getOutput()?->writeln($message);
    }

    private function prefixed(string $table): string
    {
        return (string) ($this->getAdapter()->getOption('table_prefix') ?? '') . $table;
    }
}
