<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Журнал входов: удачные входы всеми путями, неверный пароль и неверный код
 * второго фактора у существующего пользователя, «выйти на всех устройствах»
 * и смена пароля. Читает и пишет его только `Support\LoginLog`.
 *
 * Время — unix-секундами, как прочие сроки pbAuth (`pending_email_expires`,
 * `totp_confirmed_at`): чистка по сроку сравнивает число с числом.
 *
 * Индекс по `user_id` отдельно не заводится: его роль играет составной
 * `(user_id, created_at)`, левая часть которого и есть `user_id`. Он же
 * отдаёт страницу «Безопасность» — последние записи пользователя — без
 * сортировки. `created_at` — для чистки старых строк.
 */
final class CreatePbaLoginLogTable extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('pba_login_log')) {
            return;
        }

        $this->table('pba_login_log', ['id' => true, 'primary_key' => ['id']])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('event', 'string', ['limit' => 32, 'null' => false, 'default' => ''])
            ->addColumn('method', 'string', ['limit' => 64, 'null' => false, 'default' => ''])
            ->addColumn('ip', 'string', ['limit' => 45, 'null' => false, 'default' => ''])
            ->addColumn('user_agent', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addIndex(['user_id', 'created_at'], ['name' => 'user_created'])
            ->addIndex(['created_at'], ['name' => 'created_at'])
            ->create();
    }

    public function down(): void
    {
        if ($this->hasTable('pba_login_log')) {
            $this->table('pba_login_log')->drop()->save();
        }
    }
}
