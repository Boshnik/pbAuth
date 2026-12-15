<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Ключи доступа (WebAuthn): открытые ключи, которыми человек входит без
 * пароля. Читает и пишет таблицу только `Support\Passkeys`.
 *
 * Закрытый ключ никогда не покидает устройство человека, здесь — открытый
 * (PEM) и алгоритм (-7 ES256, -257 RS256): утёкший дамп войти не даёт.
 *
 * Идентификатор ключа бывает до 1023 байт и в индекс не влезает, поэтому
 * лежит дважды: base64url целиком в `credential_id` и sha256 в
 * `credential_hash` — по нему уникальный индекс и поиск при входе. `user_id` —
 * список в профиле и удаление вместе с пользователем. `sign_count` —
 * последний счётчик подписей; `backup_eligible` и `backed_up` — ключ может
 * синхронизироваться между устройствами и синхронизируется; `rp_id` — под
 * каким rpId заведён; `name` — как его назвал человек. Время — unix-секундами,
 * как у прочих сроков pbAuth; `last_used_at` 0 — ещё не входили.
 *
 * Вторая часть — `pba_user_state.passkey_handle`: случайный идентификатор
 * пользователя для WebAuthn (`user.id`), один на пользователя, base64url.
 */
final class CreatePbaPasskeysTable extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('pba_passkeys')) {
            $this->table('pba_passkeys', ['id' => true, 'primary_key' => ['id']])
                ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('credential_hash', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('credential_id', 'string', ['limit' => 1400, 'null' => false])
                ->addColumn('public_key', 'text', ['null' => false])
                ->addColumn('alg', 'integer', ['null' => false])
                ->addColumn('sign_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
                ->addColumn('transports', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
                ->addColumn('backup_eligible', 'boolean', ['null' => false, 'default' => false])
                ->addColumn('backed_up', 'boolean', ['null' => false, 'default' => false])
                ->addColumn('aaguid', 'string', ['limit' => 36, 'null' => false, 'default' => ''])
                ->addColumn('rp_id', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
                ->addColumn('name', 'string', ['limit' => 64, 'null' => false, 'default' => ''])
                ->addColumn('created_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
                ->addColumn('last_used_at', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
                ->addIndex(['credential_hash'], ['name' => 'credential_hash', 'unique' => true])
                ->addIndex(['user_id'], ['name' => 'user_id'])
                ->create();
        }

        $state = $this->table('pba_user_state');
        if (!$state->hasColumn('passkey_handle')) {
            $state->addColumn('passkey_handle', 'string', ['limit' => 64, 'null' => true, 'default' => null])
                ->update();
        }
    }

    public function down(): void
    {
        $state = $this->table('pba_user_state');
        if ($state->hasColumn('passkey_handle')) {
            $state->removeColumn('passkey_handle')->update();
        }

        if ($this->hasTable('pba_passkeys')) {
            $this->table('pba_passkeys')->drop()->save();
        }
    }
}
