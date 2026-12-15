<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Проверка пароля по базе утечек при входе (Support\PasswordLeak), один раз
 * на пароль.
 *
 * `password_leak_fingerprint` — sha256 от сохранённого хеша пароля MODX
 * (колонки `password` и `salt`), не пароль и не его SHA-1: по нему вход
 * узнаёт, что этот пароль уже проверен, и наружу не ходит. Пароль сменили
 * хоть менеджером — отпечаток разошёлся, следующий вход проверит снова.
 * `password_leaked` — результат той проверки; предупреждение на страницах
 * профиля показывается, только пока отпечаток совпадает с текущим хешем.
 */
final class AddPasswordLeakToPbaUserState extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('pba_user_state');

        if (!$table->hasColumn('password_leak_fingerprint')) {
            $table->addColumn('password_leak_fingerprint', 'string', ['limit' => 64, 'null' => true, 'default' => null]);
        }

        if (!$table->hasColumn('password_leaked')) {
            $table->addColumn('password_leaked', 'boolean', ['null' => false, 'default' => false]);
        }

        $table->update();
    }

    public function down(): void
    {
        $table = $this->table('pba_user_state');

        if ($table->hasColumn('password_leaked')) {
            $table->removeColumn('password_leaked');
        }

        if ($table->hasColumn('password_leak_fingerprint')) {
            $table->removeColumn('password_leak_fingerprint');
        }

        $table->update();
    }
}
