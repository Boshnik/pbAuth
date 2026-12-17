<?php
/**
 * Подставной построитель запросов для `Support\UserState`, `Support\LoginLog` и
 * соседей (`TrustedDevices`, `EmailLogin`, `Passkeys`):
 * таблицы в памяти и счёт запросов. Подключается тестом вместо Illuminate —
 * пакета в зависимостях тестов нет, и классы берут `DB::table()` отсюда.
 *
 * Понимает ровно то, что они пишут: `where` с `=`, `<` и `>`, `whereNull`,
 * `whereNotNull`, `orderBy`, `limit`, `first`, `get`, `update`, `increment`,
 * `insert`, `insertGetId`, `insertOrIgnore`, `delete`. `update` возвращает число изменённых строк, как MySQL: строка,
 * где значения уже такие, не считается. `insert` нумерует строки сам, как
 * автоинкремент; `insertOrIgnore` — по `user_id`, как первичный ключ
 * `pba_user_state`. Таблица из `FakeDb::$missing` бросает исключение, как
 * база без таблицы: файлы залиты, миграция ещё нет.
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

        /** @var string[] таблицы, которых «нет в базе» */
        public static array $missing = [];

        public static function reset(): void
        {
            static::$tables = [];
            static::$missing = [];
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
        private array $orders = [];
        private ?int $limit = null;

        public function __construct(string $table)
        {
            if (in_array($table, FakeDb::$missing, true)) {
                throw new \RuntimeException("Table '{$table}' doesn't exist");
            }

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

        public function whereIn(string $column, array $values): self
        {
            $this->wheres[] = [$column, 'in', array_values($values)];

            return $this;
        }

        public function whereNotNull(string $column): self
        {
            $this->wheres[] = [$column, 'not null', null];

            return $this;
        }

        public function whereNull(string $column): self
        {
            $this->wheres[] = [$column, 'null', null];

            return $this;
        }

        public function orderBy(string $column, string $direction = 'asc'): self
        {
            $this->orders[] = [$column, strtolower($direction) === 'desc' ? -1 : 1];

            return $this;
        }

        public function limit(int $limit): self
        {
            $this->limit = $limit;

            return $this;
        }

        public function count(): int
        {
            FakeDb::$queries['select']++;

            return count($this->matching());
        }

        public function get(): array
        {
            FakeDb::$queries['select']++;
            $rows = array_values($this->matching());
            usort($rows, function (array $a, array $b): int {
                foreach ($this->orders as [$column, $sign]) {
                    $cmp = ($a[$column] ?? null) <=> ($b[$column] ?? null);
                    if ($cmp !== 0) {
                        return $cmp * $sign;
                    }
                }

                return 0;
            });

            return array_map(static fn(array $row) => (object)$row, $this->limited($rows));
        }

        public function insert(array $values): bool
        {
            FakeDb::$queries['insert']++;
            $rows = FakeDb::$tables[$this->table];
            $id = $rows ? max(array_keys($rows)) + 1 : 1;
            FakeDb::$tables[$this->table][$id] = ['id' => $id] + $values;

            return true;
        }

        public function insertGetId(array $values): int
        {
            $this->insert($values);

            return (int)max(array_keys(FakeDb::$tables[$this->table]));
        }

        /**
         * Как MySQL: число строк, которые условие нашло и увеличило.
         */
        public function increment(string $column, int $amount = 1): int
        {
            FakeDb::$queries['update']++;
            $changed = 0;
            foreach (array_keys($this->matching()) as $key) {
                FakeDb::$tables[$this->table][$key][$column] = (int)(FakeDb::$tables[$this->table][$key][$column] ?? 0) + $amount;
                $changed++;
            }

            return $changed;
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
                'sessions_valid_after' => 0,
                'password_leak_fingerprint' => null,
                'password_leaked' => 0,
                'passkey_handle' => null,
            ], $values);

            return 1;
        }

        public function upsert(array $rows, array $uniqueBy, array $update): int
        {
            $affected = 0;
            foreach ($rows as $values) {
                $id = (int)($values['user_id'] ?? 0);
                if (isset(FakeDb::$tables[$this->table][$id])) {
                    FakeDb::$queries['update']++;
                    $existing = FakeDb::$tables[$this->table][$id];
                    $patch = [];
                    foreach ($update as $col) {
                        if (array_key_exists($col, $values)) {
                            $patch[$col] = $values[$col];
                        }
                    }
                    $new = array_merge($existing, $patch);
                    if ($new != $existing) {
                        FakeDb::$tables[$this->table][$id] = $new;
                        $affected++;
                    }
                } else {
                    $this->insertOrIgnore($values);
                    $affected++;
                }
            }

            return $affected;
        }

        public function delete(): int
        {
            FakeDb::$queries['delete']++;
            $keys = $this->limited(array_keys($this->matching()));
            foreach ($keys as $key) {
                unset(FakeDb::$tables[$this->table][$key]);
            }

            return count($keys);
        }

        private function limited(array $items): array
        {
            return $this->limit === null ? $items : array_slice($items, 0, $this->limit);
        }

        private function matching(): array
        {
            return array_filter(FakeDb::$tables[$this->table], function (array $row) {
                foreach ($this->wheres as [$column, $operator, $value]) {
                    $current = $row[$column] ?? null;
                    if ($operator === 'not null') {
                        $ok = $current !== null;
                    } elseif ($operator === 'null') {
                        $ok = $current === null;
                    } elseif ($operator === 'in') {
                        $ok = in_array($current, $value, false);
                    } elseif ($operator === '<') {
                        $ok = $current < $value;
                    } elseif ($operator === '>') {
                        $ok = $current > $value;
                    } else {
                        $ok = (string)$current === (string)$value && $current !== null;
                    }
                    if (!$ok) {
                        return false;
                    }
                }

                return true;
            });
        }
    }
}
