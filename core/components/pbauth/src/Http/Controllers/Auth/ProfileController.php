<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PageBlocks\Support\Mail;
use Boshnik\PbAuth\Models\PbaSocialAccount;
use Boshnik\PbAuth\Support\AfterResponse;
use Boshnik\PbAuth\Support\Avatar;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\EmailChange;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\Token;
use Boshnik\PbAuth\Support\UserState;

class ProfileController extends AuthController
{
    public function show()
    {
        return $this->page('profile', 'profile', [
            'title' => lang('auth.profile_title'),
            // Какие сети уже привязаны — чтобы чанк показал «отвязать» вместо
            // «привязать». Ключ провайдера => true.
            'social_linked' => $this->linkedProviders(),
            // Новый адрес, ждущий подтверждения, и исход перехода по ссылке.
            // Сайт, рисующий форму сам, берёт то же из EmailChange::status().
            'email_change' => EmailChange::status((int)($this->modx->user->id ?? 0)),
        ]);
    }

    protected function linkedProviders(): array
    {
        $user = $this->modx->user;
        if (!$user || !$user->id) {
            return [];
        }

        $linked = [];
        foreach (PbaSocialAccount::forUser((int)$user->id) as $account) {
            $linked[$account->provider] = true;
        }

        return $linked;
    }

    /**
     * Новый логин совпадает с адресом почты другого пользователя.
     *
     * Вход ищет сначала по логину, потом по почте, поэтому такой логин
     * перехватил бы вход владельцу адреса: он вводит свою почту и попадает на
     * чужой аккаунт с чужим паролем, то есть не входит вовсе. Свой адрес
     * логином взять можно — так у многих перенесённых пользователей. Прежний
     * логин не проверяется: запрет мешает занимать чужое, а не сохранять
     * профиль с тем, что уже есть.
     */
    protected function usernameIsOthersEmail(string $username, $user): bool
    {
        if ($username === '' || strpos($username, '@') === false) {
            return false;
        }

        if (strcasecmp($username, (string)$user->get('username')) === 0) {
            return false;
        }

        $profiles = $this->modx->getIterator($this->profileClassKey, [
            'email' => $username,
            'internalKey:!=' => (int)$user->get('id'),
        ]);

        foreach ($profiles as $profile) {
            // Профиль без пользователя остался от удалённого аккаунта: войти
            // по его почте некому.
            if ($profile->getOne('User')) {
                return true;
            }
        }

        return false;
    }

    public function updateProfile(Request $request)
    {
        $user = $this->modx->user;
        $profile = $user->getOne('Profile');

        // Своё сообщение на `regex`: общее у валидатора говорит «неверный
        // формат», и набравший `Иван & Co` не узнает, что мешает амперсанд.
        $validated = $request->validate(
            Config::rules('profile', [
                ':user_id' => $user->id,
                ':profile_id' => $profile->id,
            ]),
            ['username.regex' => lang('auth.username_forbidden_chars')]
        );

        if ($this->usernameIsOthersEmail((string)($validated['username'] ?? ''), $user)) {
            return response()->error('', [
                'username' => lang('auth.username_is_others_email'),
            ]);
        }

        // Новая почта в профиль сразу не пишется: она ждёт подтверждения
        // ссылкой, ушедшей на неё. Проверяем ДО сохранения файла аватара,
        // иначе при отказе (занята/лимит) загруженный файл остался бы сиротой.
        $requestedEmail = '';
        if (array_key_exists('email', $validated)
            && EmailChange::differs((string)$profile->get('email'), (string)$validated['email'])) {
            if ($refusal = $this->impersonationDenial()) {
                return $refusal;
            }

            $requestedEmail = trim((string)$validated['email']);
            $validated['email'] = $profile->get('email');

            if ($error = $this->emailChangeDenial($requestedEmail, (int)$user->id)) {
                return $error;
            }
        }

        // Путь к аватару ставит сервер, и только он. Форма присылает намерение
        // - файл или отметку «удалить», - а не путь: присланный путь означал
        // бы, что картинку в чужом профиле выбирает тот, кто отправил запрос.
        // Третий случай - не трогать: ключа в `$validated` нет, и `fromArray()`
        // оставляет сохранённое как есть.
        $oldPhoto = (string)$profile->get('photo');
        if ($request->hasFile('newphoto')) {
            $path = strtr(Config::get('avatar_path'), [':user_id' => $user->id]);
            $photo = $request->file('newphoto')->store($path);
            $validated['photo'] = $photo['url'];
        } elseif ($request->input('delete_photo')) {
            $validated['photo'] = '';
        }

        $user->fromArray($validated);
        $profile->fromArray($validated);

        // Поля, которых нет среди колонок modUserProfile, сайт раскладывает сам
        // — обычно в `extended`. Событие для того и стоит перед save().
        Dispatcher::fire(Dispatcher::USER_SAVING, [
            'user' => $user,
            'profile' => $profile,
            'validated' => $validated,
            'action' => 'profile',
        ]);

        $user->save();
        $saved = $profile->save();

        // Прежний файл заменён или удалён - убираем его с диска, иначе он
        // копится навсегда и после «удалить фото» открывается по прямой
        // ссылке. Только из каталога аватаров этого пользователя
        // (Avatar::removablePath): перенесённые фото и общие заглушки живут в
        // других местах и не трогаются.
        if ($saved && array_key_exists('photo', $validated) && (string)$profile->get('photo') !== $oldPhoto) {
            Avatar::remove($oldPhoto, (string)Config::get('avatar_path'), (int)$user->id, MODX_BASE_PATH);
        }

        Dispatcher::fire(Dispatcher::AFTER_PROFILE_UPDATE, [
            'user' => $user,
            'profile' => $profile,
            'validated' => $validated,
        ]);

        if ($requestedEmail !== '') {
            $this->requestEmailChange($user, $profile, $requestedEmail);

            // Через перезагрузку: форма должна показать ожидающий адрес, а в
            // поле вернуть прежний — новый ещё не принят.
            EmailChange::flash('success', $this->withEmail('auth.email_change_sent', $requestedEmail));

            return response()->success('', route('pageProfile'));
        }

        return response()->success(lang('auth.update_profile_success'));
    }

    /**
     * Отказ в смене почты или null. Занятость проверяется и здесь, и при
     * подтверждении: за сутки адрес мог занять кто-то другой.
     */
    protected function emailChangeDenial(string $email, int $userId)
    {
        if ($this->emailTaken($email, $userId)) {
            return response()->error('', ['email' => lang('auth.email_taken')]);
        }

        // Тот же адрес уже ждёт — новое письмо не шлём: форма возвращает
        // введённое, и каждое сохранение прочих полей иначе слало бы ссылку
        // заново, обесценивая предыдущую.
        $pending = EmailChange::pending(UserState::row($userId), time());
        if ($pending && strcasecmp($pending['email'], $email) === 0) {
            return null;
        }

        $limit = (int)Config::get('email_change_limit', 5);
        if ($limit > 0 && $this->throttled('pbauth_email_change:' . $userId, $limit, 3600)) {
            return response()->error(lang('auth.email_change_rate_limited'), [], 429);
        }

        return null;
    }

    /**
     * Занят ли адрес другим живым аккаунтом. Профиль без пользователя остался
     * от удалённого аккаунта и адрес не держит.
     */
    protected function emailTaken(string $email, int $userId): bool
    {
        $profiles = $this->modx->getIterator($this->profileClassKey, [
            'email' => $email,
            'internalKey:!=' => $userId,
        ]);

        foreach ($profiles as $profile) {
            if ($profile->getOne('User')) {
                return true;
            }
        }

        return false;
    }

    protected function requestEmailChange($user, $profile, string $email): void
    {
        $userId = (int)$user->id;
        $pending = EmailChange::pending(UserState::row($userId), time());
        if ($pending && strcasecmp($pending['email'], $email) === 0) {
            return;
        }

        $token = Token::generate();
        $ttl = EmailChange::ttl(Config::get('email_change_ttl', EmailChange::DEFAULT_TTL));
        UserState::requestEmailChange($userId, $email, Token::hash($token), time() + $ttl);

        $data = [
            'username' => (string)$user->get('username'),
            'email' => $email,
            'old_email' => (string)$profile->get('email'),
            'confirmUrl' => MODX_SITE_URL . 'profile/email/confirm/' . $token,
            'profileUrl' => MODX_SITE_URL . 'profile',
        ];

        $oldEmail = filter_var($data['old_email'], FILTER_VALIDATE_EMAIL);

        AfterResponse::run(static function () use ($email, $oldEmail, $data): void {
            $confirm = Mail::to($email, $data['username'])
                ->subject(lang('auth.email_change_subject'))
                ->view('file:auth/chunks/email.confirmEmailChange', $data);
            if (method_exists($confirm, 'context')) {
                $confirm->context('pbauth.email_change');
            }
            $confirm->send();

            // Владелец прежнего адреса должен узнать о попытке: если менял не он,
            // у него есть сутки, чтобы войти и отменить.
            if ($oldEmail) {
                $notice = Mail::to($oldEmail, $data['username'])
                    ->subject(lang('auth.email_change_notice_subject'))
                    ->view('file:auth/chunks/email.emailChangeRequested', $data);
                if (method_exists($notice, 'context')) {
                    $notice->context('pbauth.email_change_notice');
                }
                $notice->send();
            }
        });
    }

    /**
     * Переход по ссылке из письма. Ссылка одноразовая и годится только в
     * сессии того, кто запросил смену.
     */
    public function confirmEmailChange(string $token)
    {
        $user = $this->modx->user;
        $userId = (int)($user->id ?? 0);
        $hash = Token::wellFormed($token) ? Token::hash($token) : '';
        $row = $hash !== '' ? UserState::findEmailChange($hash) : null;

        $state = EmailChange::check($row, $userId, time());

        if ($state === EmailChange::EXPIRED) {
            UserState::takeEmailChange($userId, $hash);
            EmailChange::flash('error', lang('auth.email_change_expired'));

            return redirect(route('pageProfile'));
        }

        if ($state !== EmailChange::VALID) {
            EmailChange::flash('error', lang('auth.email_change_invalid'));

            return redirect(route('pageProfile'));
        }

        $email = trim((string)$row['pending_email']);

        if ($this->emailTaken($email, $userId)) {
            UserState::takeEmailChange($userId, $hash);
            EmailChange::flash('error', lang('auth.email_taken'));

            return redirect(route('pageProfile'));
        }

        // Забрать запрос до записи: второй переход по той же ссылке, пришедший
        // одновременно, сюда уже не пройдёт.
        if (!UserState::takeEmailChange($userId, $hash)) {
            EmailChange::flash('error', lang('auth.email_change_invalid'));

            return redirect(route('pageProfile'));
        }

        $profile = $user->getOne('Profile');
        $oldEmail = (string)$profile->get('email');
        $profile->set('email', $email);
        $profile->save();

        Dispatcher::fire(Dispatcher::AFTER_EMAIL_CHANGE, [
            'user' => $user,
            'profile' => $profile,
            'old_email' => $oldEmail,
            'email' => $email,
        ]);

        // На прежний адрес: если почту сменил не владелец, новый ящик уже
        // чужой, и узнать об этом он может только из старого.
        SecurityNotice::send($user, SecurityNotice::EMAIL_CHANGED, ['email' => $email], $oldEmail);

        EmailChange::flash('success', $this->withEmail('auth.email_change_done', $email));

        return redirect(route('pageProfile'));
    }

    public function cancelEmailChange()
    {
        UserState::cancelEmailChange((int)($this->modx->user->id ?? 0));
        EmailChange::flash('success', lang('auth.email_change_cancelled'));

        return response()->success('', route('pageProfile'));
    }

    /**
     * Текст с адресом — для сообщения в сессии. Шаблон печатает его через
     * `|escape`, поэтому адрес здесь не экранируется.
     */
    protected function withEmail(string $key, string $email): string
    {
        return lang($key, ['email' => $email]);
    }
}
