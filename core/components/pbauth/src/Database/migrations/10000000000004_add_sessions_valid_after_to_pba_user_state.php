<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * «Выйти на всех устройствах» без таблицы сессий: у пользователя хранится
 * момент, раньше которого открытые сессии недействительны. Каждая сессия
 * помнит у себя время входа, и проверка на каждом запросе (`Events\
 * OnHandleRequest`) закрывает ту, что вошла раньше.
 *
 * 0 — никто ничего не закрывал, проверка никого не трогает.
 */
final class AddSessionsValidAfterToPbaUserState extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('pba_user_state');

        if (!$table->hasColumn('sessions_valid_after')) {
            $table->addColumn('sessions_valid_after', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
                ->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('pba_user_state');

        if ($table->hasColumn('sessions_valid_after')) {
            $table->removeColumn('sessions_valid_after')->update();
        }
    }
}
