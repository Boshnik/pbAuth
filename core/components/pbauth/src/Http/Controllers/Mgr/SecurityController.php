<?php

namespace Boshnik\PbAuth\Http\Controllers\Mgr;

use Boshnik\PageBlocks\Http\Controllers\Controller;
use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Models\PbaSocialAccount;
use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\EmailLogin;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\Passkeys;
use Boshnik\PbAuth\Support\PasswordLeak;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\TrustedDevices;
use Boshnik\PbAuth\Support\TwoFactor;
use Boshnik\PbAuth\Support\UserAgent;

/**
 * API вкладки «Безопасность (pbAuth)» на странице редактирования пользователя
 * в менеджере MODX.
 *
 * Маршруты лежат в наборе `mgr` (`routes/mgr/security.php`), поэтому PageBlocks
 * автоматически защищает их middleware `modauth` (сессия менеджера + HTTP_MODAUTH).
 * Дополнительно контроллер требует активного менеджера с флагом `sudo` — по той
 * же планке, что и ImpersonateController.
 */
class SecurityController extends Controller
{
    public const LOG_LIMIT = 10;

    protected string $userClassKey = \modUser::class;

    public function summary(int $id)
    {
        $manager = $this->requireManager();
        if ($manager === null) {
            return response()->error($this->lex('pbauth_security_denied'), [], 403);
        }

        $user = $this->findUser($id);
        if (!$user) {
            return response()->error($this->lex('pbauth_security_user_not_found'), [], 404);
        }

        $totpState = TwoFactor::state($user);
        $twoFactorEnabled = TwoFactor::isEnabled($user);
        $backupLeft = is_array($totpState['backup'] ?? null) ? count($totpState['backup']) : 0;

        $passkeys = array_map(static function (array $row): array {
            $used = (int)($row['last_used_at'] ?? 0);

            return [
                'id' => (int)($row['id'] ?? 0),
                'name' => (string)($row['name'] ?? ''),
                'added' => date('d.m.Y H:i', (int)($row['created_at'] ?? 0)),
                'used' => $used > 0 ? date('d.m.Y H:i', $used) : '',
                'synced' => !empty($row['backed_up']),
            ];
        }, Passkeys::listFor($id, true));

        $social = [];
        try {
            foreach (PbaSocialAccount::forUser($id) as $account) {
                $social[] = [
                    'id' => (int)$account->id,
                    'provider' => (string)$account->provider,
                    'email' => (string)($account->email ?? ''),
                    'nickname' => (string)($account->nickname ?? ''),
                    'added' => $account->created_at ? $account->created_at->format('d.m.Y H:i') : '',
                ];
            }
        } catch (\Throwable $e) {
            // Таблица соцсетей может быть ещё не создана.
        }

        $trustedRows = TrustedDevices::listFor($id);
        $trustedDevices = array_map(static function (array $row): array {
            return [
                'id' => (int)($row['id'] ?? 0),
                'device' => UserAgent::describe((string)($row['user_agent'] ?? '')),
                'ip' => (string)($row['ip'] ?? ''),
                'added' => date('d.m.Y H:i', (int)($row['created_at'] ?? 0)),
                'used' => date('d.m.Y H:i', (int)($row['last_used_at'] ?? 0)),
            ];
        }, $trustedRows);

        $loginLog = array_map(static function (array $row): array {
            $event = (string)($row['event'] ?? '');

            return [
                'date' => date('d.m.Y H:i', (int)($row['created_at'] ?? 0)),
                'event' => $event,
                'method' => (string)($row['method'] ?? ''),
                'ip' => (string)($row['ip'] ?? ''),
                'device' => UserAgent::describe((string)($row['user_agent'] ?? '')),
                'failed' => in_array($event, [LoginLog::LOGIN_FAILED, LoginLog::TWO_FACTOR_FAILED], true),
            ];
        }, LoginLog::recent($id, static::LOG_LIMIT));

        return response()->success('', null, [
            'two_factor' => [
                'enabled' => $twoFactorEnabled,
                'backup_codes_left' => $backupLeft,
            ],
            'password_leaked' => PasswordLeak::flagged($user),
            'passkeys' => $passkeys,
            'social' => $social,
            'trusted_devices' => $trustedDevices,
            'login_log' => $loginLog,
        ]);
    }

    public function resetTwoFactor(int $id)
    {
        $manager = $this->requireManager();
        if ($manager === null) {
            return response()->error($this->lex('pbauth_security_denied'), [], 403);
        }

        $user = $this->findUser($id);
        if (!$user) {
            return response()->error($this->lex('pbauth_security_user_not_found'), [], 404);
        }

        TwoFactor::disable($user);
        TrustedDevices::forgetAll($id);

        $this->modx->logManagerAction('pbauth_reset_two_factor', $this->userClassKey, $id, (int)$manager->get('id'));
        Dispatcher::fire(Dispatcher::TWO_FACTOR_DISABLED, ['user' => $user, 'manager' => $manager]);
        SecurityNotice::send($user, SecurityNotice::TWO_FACTOR_DISABLED);

        return response()->success($this->lex('pbauth_security_2fa_reset_done'));
    }

    public function logoutEverywhere(int $id)
    {
        $manager = $this->requireManager();
        if ($manager === null) {
            return response()->error($this->lex('pbauth_security_denied'), [], 403);
        }

        $user = $this->findUser($id);
        if (!$user) {
            return response()->error($this->lex('pbauth_security_user_not_found'), [], 404);
        }

        LogoutEverywhere::revokeAll($id);
        TrustedDevices::forgetAll($id);
        EmailLogin::forgetAll($id, true);

        $managerId = (int)$manager->get('id');
        $this->modx->logManagerAction('pbauth_logout_everywhere', $this->userClassKey, $id, $managerId);
        LoginLog::record($id, LoginLog::LOGOUT_EVERYWHERE, 'manager:' . $managerId);
        Dispatcher::fire(Dispatcher::LOGOUT_EVERYWHERE, ['user' => $user, 'manager' => $manager]);
        SecurityNotice::send($user, SecurityNotice::LOGOUT_EVERYWHERE);

        return response()->success($this->lex('pbauth_security_logout_done'));
    }

    public function forgetTrustedDevices(int $id)
    {
        $manager = $this->requireManager();
        if ($manager === null) {
            return response()->error($this->lex('pbauth_security_denied'), [], 403);
        }

        $user = $this->findUser($id);
        if (!$user) {
            return response()->error($this->lex('pbauth_security_user_not_found'), [], 404);
        }

        TrustedDevices::forgetAll($id);

        $managerId = (int)$manager->get('id');
        $this->modx->logManagerAction('pbauth_forget_trusted_devices', $this->userClassKey, $id, $managerId);
        LoginLog::record($id, LoginLog::TRUSTED_DEVICES_FORGOTTEN, 'manager:' . $managerId);
        Dispatcher::fire(Dispatcher::TRUSTED_DEVICES_FORGOTTEN, ['user' => $user, 'manager' => $manager]);
        SecurityNotice::send($user, SecurityNotice::TRUSTED_DEVICES_FORGOTTEN);

        return response()->success($this->lex('pbauth_security_trusted_forgotten'));
    }

    public function deletePasskey(int $id, Request $request)
    {
        $manager = $this->requireManager();
        if ($manager === null) {
            return response()->error($this->lex('pbauth_security_denied'), [], 403);
        }

        $user = $this->findUser($id);
        if (!$user) {
            return response()->error($this->lex('pbauth_security_user_not_found'), [], 404);
        }

        $keyId = (int)$request->input('key_id', 0);
        if ($keyId <= 0) {
            return response()->error($this->lex('pbauth_security_passkey_not_found'), [], 404);
        }

        $removed = Passkeys::remove($id, $keyId, true);
        if ($removed === null) {
            return response()->error($this->lex('pbauth_security_passkey_not_found'), [], 404);
        }

        $managerId = (int)$manager->get('id');
        $this->modx->logManagerAction('pbauth_delete_passkey', $this->userClassKey, $id, $managerId);
        LoginLog::record($id, LoginLog::PASSKEY_REMOVED, 'manager:' . $managerId);
        Dispatcher::fire(Dispatcher::PASSKEY_REMOVED, [
            'user' => $user,
            'manager' => $manager,
            'passkey_id' => $keyId,
            'name' => (string)($removed['name'] ?? ''),
        ]);
        SecurityNotice::send($user, SecurityNotice::PASSKEY_REMOVED);

        return response()->success($this->lex('pbauth_security_passkey_deleted'));
    }

    public function unlinkSocial(int $id, Request $request)
    {
        $manager = $this->requireManager();
        if ($manager === null) {
            return response()->error($this->lex('pbauth_security_denied'), [], 403);
        }

        $user = $this->findUser($id);
        if (!$user) {
            return response()->error($this->lex('pbauth_security_user_not_found'), [], 404);
        }

        $provider = trim((string)$request->input('provider', ''));
        if ($provider === '') {
            return response()->error($this->lex('pbauth_security_social_not_found'), [], 404);
        }

        $deleted = 0;
        try {
            $deleted = (int)PbaSocialAccount::query()
                ->where('user_id', $id)
                ->where('provider', $provider)
                ->delete();
        } catch (\Throwable $e) {
            $deleted = 0;
        }

        if ($deleted < 1) {
            return response()->error($this->lex('pbauth_security_social_not_found'), [], 404);
        }

        $managerId = (int)$manager->get('id');
        $this->modx->logManagerAction('pbauth_unlink_social', $this->userClassKey, $id, $managerId);
        Dispatcher::fire(Dispatcher::SOCIAL_UNLINKED, [
            'user' => $user,
            'manager' => $manager,
            'provider' => $provider,
        ]);
        SecurityNotice::send($user, SecurityNotice::SOCIAL_UNLINKED, ['provider' => $provider]);

        return response()->success($this->lex('pbauth_security_social_unlinked'));
    }

    /**
     * @return \modUser|null
     */
    protected function requireManager()
    {
        if (!Config::get('manager_security_panel', true)) {
            return null;
        }

        $mgrUserId = (int)($_SESSION['modx.user.contextTokens']['mgr'] ?? 0);
        if ($mgrUserId <= 0) {
            return null;
        }

        $manager = $this->modx->getObject($this->userClassKey, $mgrUserId);
        if (!$manager || !$manager->get('sudo') || AccountAccess::check($manager) !== null) {
            return null;
        }

        return $manager;
    }

    /**
     * @return \modUser|null
     */
    protected function findUser(int $id)
    {
        if ($id <= 0) {
            return null;
        }

        return $this->modx->getObject($this->userClassKey, $id) ?: null;
    }

    protected function lex(string $key): string
    {
        if (isset($this->modx->lexicon) && is_object($this->modx->lexicon)) {
            $this->modx->lexicon->load('pbauth:default');
            $value = (string)$this->modx->lexicon($key);
            if ($value !== '' && $value !== $key) {
                return $value;
            }
        }

        return $key;
    }
}
