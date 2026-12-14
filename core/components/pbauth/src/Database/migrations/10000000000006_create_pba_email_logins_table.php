<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Вход из письма: запросы «пришлите ссылку и код». Читает и пишет таблицу
 * только `Support\EmailLogin`.
 *
 * Ни ссылки, ни кода здесь нет: `token_hash` — sha256 токена из ссылки,
 * `code_hash` — HMAC кода на этом хеше. Поиск ссылки идёт по уникальному
 * индексу `token_hash`; `user_id` — «погасить прежние запросы»; `expires_at`
 * — чистка просроченных. `used_at` — когда запрос сработал или погашен
 * (null, пока жив). Время — unix-секундами, как у прочих сроков pbAuth.
 */
final class CreatePbaEmailLoginsTable extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('pba_email_logins')) {
            return;
        }

        $this->table('pba_email_logins', ['id' => true, 'primary_key' => ['id']])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('token_hash', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('code_hash', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('attempts', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => ''])
            ->addColumn('user_agent', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('expires_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('used_at', 'integer', ['signed' => false, 'null' => true, 'default' => null])
            ->addIndex(['token_hash'], ['name' => 'token_hash', 'unique' => true])
            ->addIndex(['user_id'], ['name' => 'user_id'])
            ->addIndex(['expires_at'], ['name' => 'expires_at'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('pba_email_logins')) {
            $this->table('pba_email_logins')->drop()->save();
        }
    }
}
