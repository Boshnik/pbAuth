<?php
/**
 * У каждого vehicle пакета есть валидатор удаления.
 *
 * Валидатор `_build/validators/uninstall.php` откатывает миграции pbAuth до
 * того, как с пакета снято хоть что-то, и при неудаче не пропускает ни один
 * vehicle. Держит пакет целым он только тогда, когда висит на каждом: vehicle
 * без проверки снимется и при упавшем откате. Поэтому здесь собирается
 * настоящий `_build/build.php`, а не читается его текст: MODX и сборщик
 * пакетов - заглушки, записывающие, что положено в пакет и с какими
 * валидаторами и резолверами.
 *
 * Сборка идёт дочерним процессом (этот же файл с `--child`): build.php при
 * подключении сразу собирает пакет, а `MODX_CORE_PATH` должен смотреть на
 * временный каталог с заглушкой `modx.class.php`.
 *
 *   php tests/build-validators.php
 */

if (($argv[1] ?? '') === '--child') {
    pbaBuildChild((string) $argv[2]);
    exit(0);
}

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    // Не printf: %-56s считает байты, и кириллица разъезжается по столбцам.
    $pad = str_repeat(' ', max(1, 60 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

$stand = sys_get_temp_dir() . '/pbauth-build-' . bin2hex(random_bytes(6));
mkdir($stand . '/core/model/modx', 0777, true);

$out = shell_exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($stand) . ' 2>&1'
);

array_map('unlink', glob($stand . '/core/model/modx/*'));
rmdir($stand . '/core/model/modx');
rmdir($stand . '/core/model');
rmdir($stand . '/core');
rmdir($stand);

$start = strrpos((string) $out, "\n{");
$manifest = json_decode($start === false ? (string) $out : substr((string) $out, $start + 1), true);
if (!is_array($manifest)) {
    echo "сборка отдала не манифест:\n", $out, PHP_EOL;
    exit(1);
}

$vehicles = $manifest['vehicles'];
$validator = realpath(__DIR__ . '/../_build/validators/uninstall.php');

$classes = array_count_values(array_column($vehicles, 'class'));
check('пакет: пространство имён', ($classes['modNamespace'] ?? 0) === 1, json_encode($classes));
check('пакет: системные настройки', ($classes['modSystemSetting'] ?? 0) > 0, json_encode($classes));
check('пакет: категория с плагином и файлами', ($classes['modCategory'] ?? 0) === 1, json_encode($classes));
check('пакет: registerNamespace не кладёт vehicle сам', $manifest['namespacePackaged'] === false);

$bare = array_filter($vehicles, static fn (array $v): bool => count($v['validate']) !== 1);
check(
    'у каждого vehicle ровно один валидатор',
    $bare === [],
    implode(', ', array_map(static fn (array $v): string => $v['class'] . '=' . count($v['validate']), $bare))
);

$sources = array_unique(array_map(
    static fn (array $v): string => isset($v['validate'][0]['source']) ? (string) realpath((string) $v['validate'][0]['source']) : '',
    $vehicles
));
check('валидатор - uninstall.php, и он на диске', $validator !== false && $sources === [$validator], json_encode($sources));
check(
    'валидатор молчит сам: silent_fail',
    array_filter($vehicles, static fn (array $v): bool => empty($v['validate'][0]['silent_fail'])) === []
);

$category = array_values(array_filter($vehicles, static fn (array $v): bool => $v['class'] === 'modCategory'))[0] ?? [];
$resolvers = array_map(static fn (array $r): string => $r['type'] . ':' . basename((string) $r['source']), $category['resolve'] ?? []);
check(
    'резолверы категории: отката среди них нет',
    !in_array('php:migrations_before.php', $resolvers, true),
    implode(', ', $resolvers)
);
check(
    'резолверы категории: миграции после файловых',
    array_search('php:migrations.php', $resolvers, true) > array_search('file:pbauth', $resolvers, true),
    implode(', ', $resolvers)
);

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);

/**
 * Дочерний процесс: заглушки MODX и сборщика, затем настоящий build.php.
 */
function pbaBuildChild(string $stand): void
{
    define('MODX_CORE_PATH', $stand . '/core/');
    define('XPDO_CLI_MODE', true);

    file_put_contents(MODX_CORE_PATH . 'model/modx/modx.class.php', <<<'PHP'
<?php
final class xPDOTransport
{
    public const UNIQUE_KEY = 'unique_key';
    public const PRESERVE_KEYS = 'preserve_keys';
    public const UPDATE_OBJECT = 'update_object';
    public const RESOLVE_FILES = 'resolve_files';
    public const RESOLVE_PHP = 'resolve_php';
    public const RELATED_OBJECTS = 'related_objects';
    public const RELATED_OBJECT_ATTRIBUTES = 'related_object_attributes';
}

final class pbaStubObject
{
    public array $fields = [];

    public function __construct(public string $class)
    {
    }

    public function set($key, $value): void
    {
        $this->fields[$key] = $value;
    }

    public function get($key)
    {
        return $this->fields[$key] ?? null;
    }

    public function fromArray(array $data): void
    {
        $this->fields = array_merge($this->fields, $data);
    }

    public function addMany(array $objects): void
    {
    }
}

final class pbaStubVehicle
{
    public array $validate = [];
    public array $resolve = [];

    public function __construct(public string $class)
    {
    }

    public function validate(string $type, array $options): bool
    {
        $this->validate[] = ['type' => $type] + $options;

        return true;
    }

    public function resolve(string $type, array $options): bool
    {
        $this->resolve[] = ['type' => $type, 'source' => $options['source'] ?? ''];

        return true;
    }
}

final class pbaStubBuilder
{
    public $namespace;
    public bool $namespacePackaged = false;
    public array $vehicles = [];

    public function createPackage(...$args): void
    {
    }

    public function registerNamespace($ns, $autoincludes = true, $packageNamespace = true, $path = '')
    {
        $this->namespace = new pbaStubObject('modNamespace');
        $this->namespace->set('name', $ns);
        if ($packageNamespace) {
            $this->namespacePackaged = true;
            $this->putVehicle($this->createVehicle($this->namespace, []));
        }

        return true;
    }

    public function createVehicle($object, array $attributes): pbaStubVehicle
    {
        return new pbaStubVehicle($object->class);
    }

    public function putVehicle(pbaStubVehicle $vehicle): bool
    {
        $this->vehicles[] = $vehicle;

        return true;
    }

    public function setPackageAttributes(array $attributes): void
    {
    }

    public function pack(): bool
    {
        return true;
    }

    public function getSignature(): string
    {
        return 'pbauth-0.0.0-test';
    }
}

class modX
{
    public const LOG_LEVEL_ERROR = 1;
    public const LOG_LEVEL_WARN = 2;
    public const LOG_LEVEL_INFO = 3;

    public static ?pbaStubBuilder $builder = null;

    public function initialize(string $context): void
    {
    }

    public function getService(string $name, string $class = '')
    {
        return $name === 'transport.modPackageBuilder' ? (self::$builder = new pbaStubBuilder()) : null;
    }

    public function setLogLevel($level): void
    {
    }

    public function setLogTarget($target): void
    {
    }

    public function log($level, $message): void
    {
    }

    public function newObject(string $class): pbaStubObject
    {
        return new pbaStubObject($class);
    }
}
PHP);

    ob_start();
    require __DIR__ . '/../_build/build.php';
    ob_end_clean();

    $builder = modX::$builder;
    echo "\n", json_encode([
        'namespacePackaged' => $builder->namespacePackaged,
        'vehicles' => array_map(static fn (pbaStubVehicle $v): array => [
            'class'    => $v->class,
            'validate' => $v->validate,
            'resolve'  => $v->resolve,
        ], $builder->vehicles),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}
