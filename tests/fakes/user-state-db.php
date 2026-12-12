<?php
/**
 * Подставной построитель запросов для `Support\UserState`: таблица в памяти и
 * счёт запросов. Подключается тестом вместо Illuminate — пакета в зависимостях
 * тестов нет, и UserState берёт `DB::table()` отсюда.
 *
 * Понимает ровно то, что пишет UserState: `where` с `=` и `<`, `whereNotNull`,
 * `first`, `update`, `insertOrIgnore`, `delete`. `update` возвращает число
 * изменённых строк, как MySQL: строка, где значения уже такие, не считается.
 */

namespace Illuminate\Database\Capsule {
    class Manager
    {
        public static function table(string $table): \FakeQuery
        {
            return new \FakeQuery($table);
        }
    }
}

namespace {
    class FakeDb
    {
        /** @var array<string, array<int, array>> */
        public static array $tables = [];

        /** @var array<string, int> */
        public static array $queries = ['select' => 0, 'update' => 0, 'insert' => 0, 'delete' => 0];

        public static function reset(): void
        {
            static::$tables = [];
            static::resetCounts();
        }

        public static function resetCounts(): void
        {
            static::$queries = ['select' => 0, 'update' => 0, 'insert' => 0, 'delete' => 0];
        }
    }

    class FakeQuery
    {
        private string $table;
        private array $wheres = [];

        public function __construct(string $table)
        {
            $this->table = $table;
            FakeDb::$tables[$table] = FakeDb::$tables[$table] ?? [];
        }

        public function where(string $column, $operator, $value = null): self
        {
            if (func_num_args() === 2) {
                [$operator, $value] = ['=', $operator];
            }
            $this->wheres[] = [$column, $operator, $value];

            return $this;
        }

        public function whereNotNull(string $column): self
        {
            $this->wheres[] = [$column, 'not null', null];

            return $this;
        }

        public function first()
        {
            FakeDb::$queries['select']++;
            foreach ($this->matching() as $row) {
                return (object)$row;
            }

            return null;
        }

        public function update(array $values): int
        {
            FakeDb::$queries['update']++;
            $changed = 0;
            foreach (array_keys($this->matching()) as $key) {
                $row = FakeDb::$tables[$this->table][$key];
                $new = array_merge($row, $values);
                if ($new != $row) {
                    FakeDb::$tables[$this->table][$key] = $new;
                    $changed++;
                }
            }

            return $changed;
        }

        public function insertOrIgnore(array $values): int
        {
            FakeDb::$queries['insert']++;
            $id = (int)$values['user_id'];
            if (isset(FakeDb::$tables[$this->table][$id])) {
                return 0;
            }

            FakeDb::$tables[$this->table][$id] = array_merge([
                'user_id' => $id,
                'totp_secret' => null,
                'totp_enabled' => 0,
                'totp_confirmed_at' => 0,
                'totp_last_counter' => 0,
                'backup_codes' => null,
                'session_hash' => null,
                'social_only' => 0,
                'pending_email' => null,
                'pending_email_token' => null,
                'pending_email_expires' => 0,
            ], $values);

            return 1;
        }

        public function delete(): int
        {
            FakeDb::$queries['delete']++;
            $keys = array_keys($this->matching());
            foreach ($keys as $key) {
                unset(FakeDb::$tables[$this->table][$key]);
            }

            return count($keys);
        }

        private function matching(): array
        {
            return array_filter(FakeDb::$tables[$this->table], function (array $row) {
                foreach ($this->wheres as [$column, $operator, $value]) {
                    $current = $row[$column] ?? null;
                    $ok = $operator === 'not null' ? $current !== null
                        : ($operator === '<' ? $current < $value : (string)$current === (string)$value && $current !== null);
                    if (!$ok) {
                        return false;
                    }
                }

                return true;
            });
        }
    }
}
