<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Отложенная смена почты: новый адрес ждёт подтверждения ссылкой из письма,
 * а в профиль попадает только после перехода по ней.
 *
 * В таблице — сам адрес, sha256 токена (исходный уходит только в письмо) и
 * срок. Индекс по хешу — поиск идёт по нему.
 */
final class AddPendingEmailToPbaUserState extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('pba_user_state');

        // DDL в MySQL без транзакции: оборвись прогон посередине, повторный
        // не должен падать на уже добавленной колонке.
        if (!$table->hasColumn('pending_email')) {
            $table->addColumn('pending_email', 'string', ['limit' => 191, 'null' => true, 'default' => null]);
        }
        if (!$table->hasColumn('pending_email_token')) {
            $table->addColumn('pending_email_token', 'string', ['limit' => 64, 'null' => true, 'default' => null]);
        }
        if (!$table->hasColumn('pending_email_expires')) {
            $table->addColumn('pending_email_expires', 'integer', ['signed' => false, 'null' => false, 'default' => 0]);
        }
        $table->update();

        $table = $this->table('pba_user_state');
        if (!$table->hasIndex(['pending_email_token'])) {
            $table->addIndex(['pending_email_token'], ['name' => 'pending_email_token'])->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('pba_user_state');

        if ($table->hasIndex(['pending_email_token'])) {
            $table->removeIndex(['pending_email_token'])->update();
            $table = $this->table('pba_user_state');
        }

        foreach (['pending_email', 'pending_email_token', 'pending_email_expires'] as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
            }
        }
        $table->update();
    }
}
