<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Доверенные устройства: браузеры, на которых пользователь попросил не
 * спрашивать код второго фактора N дней. Читает и пишет таблицу только
 * `Support\TrustedDevices`.
 *
 * Сам токен живёт в cookie браузера, здесь — его sha256: утёкший дамп не даёт
 * пропустить второй фактор. Поиск идёт по уникальному индексу `token_hash`.
 * `user_id` — список на странице «Безопасность» и «забыть все»; `expires_at`
 * — чистка просроченных. Время — unix-секундами, как у прочих сроков pbAuth.
 */
final class CreatePbaTrustedDevicesTable extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('pba_trusted_devices')) {
            return;
        }

        $this->table('pba_trusted_devices', ['id' => true, 'primary_key' => ['id']])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('token_hash', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('user_agent', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('last_used_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('expires_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addIndex(['token_hash'], ['name' => 'token_hash', 'unique' => true])
            ->addIndex(['user_id'], ['name' => 'user_id'])
            ->addIndex(['expires_at'], ['name' => 'expires_at'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('pba_trusted_devices')) {
            $this->table('pba_trusted_devices')->drop()->save();
        }
    }
}
