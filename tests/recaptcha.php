<?php
/**
 * Одна проверка reCAPTCHA на регистрации, и ответ разбирается без падений.
 *
 * PageBlocks проверяет токен на каждом POST своим middleware
 * (`pageblocks_recaptcha_secret_key`), а `RegisterController::register()`
 * проверял тот же токен второй раз своим ключом (`pbauth_recaptcha_secret_key`).
 * Токен одноразовый: с обоими ключами вторая проверка падала всегда, и
 * зарегистрироваться было нельзя. Ещё ответ без `score` (reCAPTCHA v2)
 * читался как `null >= 0.5`, а `remoteip` брался из голого REMOTE_ADDR.
 *
 *   php tests/recaptcha.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/Recaptcha.php';

use Boshnik\PbAuth\Support\Recaptcha;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 60 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

echo '--- Чья проверка ---', PHP_EOL;

check('только свой ключ - проверяем сами', Recaptcha::ownCheckNeeded('own', ''));
check('оба ключа - уже проверил PageBlocks', !Recaptcha::ownCheckNeeded('own', 'pb'));
check('только ключ PageBlocks - не наше дело', !Recaptcha::ownCheckNeeded('', 'pb'));
check('ни одного - не проверяем', !Recaptcha::ownCheckNeeded('', '') && !Recaptcha::ownCheckNeeded(null, null));
check('ключ из пробелов - всё равно что пусто', Recaptcha::ownCheckNeeded('own', '  '));

echo PHP_EOL, '--- Разбор ответа ---', PHP_EOL;

check('v3 с хорошей оценкой - пройдено', Recaptcha::passed(['success' => true, 'score' => 0.9]));
check('v3 ровно на пороге - пройдено', Recaptcha::passed(['success' => true, 'score' => 0.5]));
check('v3 с низкой оценкой - нет', !Recaptcha::passed(['success' => true, 'score' => 0.1]));
check('v2 без score - пройдено', Recaptcha::passed(['success' => true]));
check('score строкой-числом - читается', Recaptcha::passed(['success' => true, 'score' => '0.7']));
check('score не число - нет', !Recaptcha::passed(['success' => true, 'score' => 'high']));
check('score null - нет', !Recaptcha::passed(['success' => true, 'score' => null]));
check('success false - нет', !Recaptcha::passed(['success' => false, 'score' => 0.9]));
check('success строкой "true" - нет', !Recaptcha::passed(['success' => 'true']));
check('повторный токен - нет', !Recaptcha::passed(['success' => false, 'error-codes' => ['timeout-or-duplicate']]));
check('не массив - нет', !Recaptcha::passed(null) && !Recaptcha::passed('ok'));
check('свой порог', !Recaptcha::passed(['success' => true, 'score' => 0.6], 0.7));

echo PHP_EOL, '--- Контроллер ---', PHP_EOL;

$controller = (string) file_get_contents(__DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/RegisterController.php');
check('смотрит на ключ PageBlocks', str_contains($controller, "Recaptcha::ownCheckNeeded(\$secret_key, (string)config('pageblocks_recaptcha_secret_key'))"));
check('remoteip из Request::ip()', str_contains($controller, '$this->recaptchaIp = $request->ip();'));
check('REMOTE_ADDR напрямую не читается', !str_contains($controller, '$_SERVER[\'REMOTE_ADDR\']'));
check("к \$result['score'] вслепую не обращается", !str_contains($controller, "['score']"));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
