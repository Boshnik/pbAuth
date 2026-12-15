<?php
/**
 * Токены ссылок из писем: хеш в базе и срок у ссылки подтверждения.
 *
 * В `modx_users.remote_key` лежал сам токен - утёкший дамп давал готовые
 * ссылки сброса пароля и подтверждения. Теперь там sha256, в письмо уходит
 * исходный (`Support\Token`). Ссылка подтверждения была бессрочной - теперь
 * срок `verify_expires` в `remote_data` (`Support\VerifyToken`); ключ другой,
 * чем `expires` у сброса, чтобы токены не подменяли друг друга.
 *
 *   php tests/tokens.php
 */

$support = __DIR__ . '/../core/components/pbauth/src/Support/';
require $support . 'Token.php';
require $support . 'VerifyToken.php';
require $support . 'ResetToken.php';

use Boshnik\PbAuth\Support\ResetToken;
use Boshnik\PbAuth\Support\Token;
use Boshnik\PbAuth\Support\VerifyToken;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 56 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

echo '--- Token ---', PHP_EOL;

$token = Token::generate();
check('токен - 64 шестнадцатеричных знака', Token::wellFormed($token), $token);
check('два токена не совпадают', Token::generate() !== $token);
check('хеш - sha256', Token::hash($token) === hash('sha256', $token));
check('хеш не равен токену', Token::hash($token) !== $token);
check('хеш стабилен', Token::hash($token) === Token::hash($token));
check('wellFormed: короткий код старого сайта - нет', !Token::wellFormed('12345'));
check('wellFormed: заглавные - нет', !Token::wellFormed(strtoupper($token)));
check('wellFormed: с переводом строки - нет', !Token::wellFormed($token . "\n"));
check('wellFormed: не строка - нет', !Token::wellFormed([$token]));

echo PHP_EOL, '--- VerifyToken::state ---', PHP_EOL;

$now = 1_800_000_000;
$fresh = VerifyToken::remoteData($now + 100);

$cases = [
    'неактивен, срок впереди' => [false, $fresh, VerifyToken::VALID],
    'неактивен, срок ровно сейчас' => [false, VerifyToken::remoteData($now), VerifyToken::VALID],
    'неактивен, срок вышел' => [false, VerifyToken::remoteData($now - 1), VerifyToken::EXPIRED],
    'срок массивом (так отдаёт xPDO)' => [false, ['verify_expires' => $now + 5], VerifyToken::VALID],
    'старый токен: remote_data null' => [false, null, VerifyToken::INVALID],
    'старый токен: remote_data ""' => [false, '', VerifyToken::INVALID],
    'старый токен: remote_data []' => [false, [], VerifyToken::INVALID],
    'активен - подтверждать нечего' => [true, $fresh, VerifyToken::INVALID],
    'активен, старый токен' => [true, null, VerifyToken::INVALID],
    'срок сброса пароля - не подтверждение' => [false, json_encode(['expires' => $now + 100]), VerifyToken::INVALID],
    'оба срока - не подтверждение' => [false, ['expires' => $now + 1, 'verify_expires' => $now + 1], VerifyToken::INVALID],
    'чужие данные без срока' => [false, ['foo' => 1], VerifyToken::INVALID],
    'verify_expires = 0' => [false, ['verify_expires' => 0], VerifyToken::INVALID],
    'испорченный json' => [false, '{not json', VerifyToken::INVALID],
];

foreach ($cases as $name => [$active, $data, $expected]) {
    $got = VerifyToken::state($active, $data, $now);
    check($name, $got === $expected, "получено {$got}, ждали {$expected}");
}

echo PHP_EOL, '--- Токены не подменяют друг друга ---', PHP_EOL;

check('сброс не принимает токен подтверждения', !ResetToken::usable(true, $fresh, $now));
check('сброс не принимает старый токен подтверждения', !ResetToken::usable(true, null, $now));
check('сброс принимает свой токен', ResetToken::usable(true, json_encode(['expires' => $now + 10]), $now));
check('legacy(): только пустой remote_data', VerifyToken::legacy(null) && VerifyToken::legacy('') && !VerifyToken::legacy($fresh));

echo PHP_EOL, '--- В базу уходит хеш ---', PHP_EOL;

$controllers = __DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/';
$all = '';
foreach (glob($controllers . '*.php') as $file) {
    $all .= file_get_contents($file);
}

check('нигде не пишется remote_key = $token', !preg_match("/'remote_key',\s*\\\$token\b/", $all) && !preg_match("/'remote_key'\s*=>\s*\\\$token\s*,/", $all));
check('сброс ищет по хешу', str_contains((string) file_get_contents($controllers . 'ResetPasswordController.php'), "['remote_key' => Token::hash(\$token)]"));
check('подтверждение ищет по хешу', str_contains((string) file_get_contents($controllers . 'AuthController.php'), "['remote_key' => Token::hash(\$token)]"));
check('переходный путь только для токена нашего вида', str_contains((string) file_get_contents($controllers . 'AuthController.php'), 'Token::wellFormed($token)'));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
