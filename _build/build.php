<?php
header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/resolver_order.php';

set_time_limit(0);

class pbAuthPackage
{
    public $modx;

    public $config = [];

    public $builder;

    public $category;
    public $category_attributes = [];


    public function __construct($core_path, array $config = [])
    {
        require($core_path . 'model/modx/modx.class.php');
        $this->modx = new modX();
        $this->modx->initialize('mgr');
        $this->modx->getService('error', 'error.modError');

        $root = dirname(__FILE__, 2) . '/';
        $core = $root . 'core/components/' . $config['name_lower'] . '/';
        $this->config = array_merge([
            'root' => $root,
            'core' => $core,
            'assets' => $root . 'assets/components/' . $config['name_lower'] . '/',
            'build' => $root . '_build/',
            'elements' => $root . '_build/elements/',
            'resolvers' => $root . '_build/resolvers/',
            'validators' => $root . '_build/validators/',
            'log_level' => modX::LOG_LEVEL_INFO,
            'log_target' => XPDO_CLI_MODE ? 'ECHO' : 'HTML',
        ], $config);
        unset($root);

        $this->modx->setLogLevel($this->config['log_level']);
        $this->modx->setLogTarget($this->config['log_target']);

        $this->initialize();
    }

    protected function initialize()
    {
        $this->builder = $this->modx->getService('transport.modPackageBuilder');
        $this->builder->createPackage($this->config['name_lower'], $this->config['version'], $this->config['release']);
        $this->builder->registerNamespace($this->config['name_lower'], false, false, '{core_path}components/' . $this->config['name_lower'] . '/');
        // Vehicle пространства имён - свой, а не registerNamespace(): тому не
        // повесить валидатор удаления (put()).
        $this->put($this->builder->createVehicle($this->builder->{'namespace'}, [
            xPDOTransport::UNIQUE_KEY => 'name',
            xPDOTransport::PRESERVE_KEYS => true,
            xPDOTransport::UPDATE_OBJECT => true,
            xPDOTransport::RESOLVE_FILES => true,
            xPDOTransport::RESOLVE_PHP => true,
        ]));
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Created Transport Package and Namespace.');

        $this->category = $this->modx->newObject(modCategory::class);
        $this->category->set('category', $this->config['name']);
        $this->category_attributes = [
            xPDOTransport::UNIQUE_KEY => 'category',
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => true,
            xPDOTransport::RELATED_OBJECTS => true,
            xPDOTransport::RELATED_OBJECT_ATTRIBUTES => [],
        ];
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Created main Category.');
    }

    protected function settings()
    {
        $settings = include($this->config['elements'] . 'settings.php');
        if (!is_array($settings)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in System Settings');

            return;
        }
        $attributes = [
            xPDOTransport::UNIQUE_KEY => 'key',
            xPDOTransport::PRESERVE_KEYS => true,
            xPDOTransport::UPDATE_OBJECT => !empty($this->config['update']['settings']),
            xPDOTransport::RELATED_OBJECTS => false,
        ];
        foreach ($settings as $name => $data) {
            $setting = $this->modx->newObject(modSystemSetting::class);
            $setting->fromArray(array_merge([
                'name' => 'setting_' . $this->config['name_lower'] . '_' . $name,
                'key' => $this->config['name_lower'] . '_' . $name,
                'namespace' => $this->config['name_lower'],
            ], $data), '', true, true);
            $this->put($this->builder->createVehicle($setting, $attributes));
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($settings) . ' System Settings');
    }

    protected function plugins()
    {
        $plugins = include($this->config['elements'] . 'plugins.php');
        if (!is_array($plugins)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not package in Plugins');

            return;
        }

        $this->category_attributes[xPDOTransport::RELATED_OBJECT_ATTRIBUTES]['Plugins'] = [
            xPDOTransport::UNIQUE_KEY => 'name',
            xPDOTransport::PRESERVE_KEYS => false,
            xPDOTransport::UPDATE_OBJECT => true,
            xPDOTransport::RELATED_OBJECTS => true,
            xPDOTransport::RELATED_OBJECT_ATTRIBUTES => [
                'PluginEvents' => [
                    xPDOTransport::PRESERVE_KEYS => true,
                    xPDOTransport::UPDATE_OBJECT => true,
                    xPDOTransport::UNIQUE_KEY => ['pluginid', 'event'],
                ],
            ],
        ];

        $objects = [];
        foreach ($plugins as $name => $data) {
            /** @var modPlugin $plugin */
            $plugin = $this->modx->newObject(modPlugin::class);
            $plugin->fromArray(array_merge([
                'name' => $name,
                'category' => 0,
                'description' => $data['description'] ?? '',
                'plugincode' => $this->getFileContent($this->config['core'] . 'plugins/' . $data['file'] . '.php'),
                'static' => false,
                'source' => 1,
            ], $data), '', true, true);

            $events = [];
            foreach ($data['events'] ?? [] as $eventName => $eventData) {
                /** @var modPluginEvent $event */
                $event = $this->modx->newObject(modPluginEvent::class);
                $event->fromArray(array_merge([
                    'event' => $eventName,
                    'priority' => 0,
                    'propertyset' => 0,
                ], $eventData), '', true, true);
                $events[] = $event;
            }
            if (!empty($events)) {
                $plugin->addMany($events);
            }

            $objects[] = $plugin;
        }

        $this->category->addMany($objects);
        $this->modx->log(modX::LOG_LEVEL_INFO, 'Packaged in ' . count($objects) . ' Plugins');
    }

    /**
     * Положить vehicle в пакет с валидатором удаления.
     *
     * Валидатор откатывает миграции pbAuth до того, как с vehicle что-либо
     * снято, и при неудачном откате не пропускает ни один: xPDO снимает vehicle
     * в обратном порядке и каждый сперва проверяет. Висит на каждом, а не на
     * одном: проверку не прошедший vehicle остаётся, прошедший снимается, и
     * только так неудачный откат держит пакет целым. Откатывает валидатор один
     * раз за удаление, итог помнит по подписи пакета. Сам откат и почему не
     * резолвером - в `_build/validators/uninstall.php`.
     */
    protected function put($vehicle): void
    {
        $vehicle->validate('php', [
            'source' => $this->config['validators'] . 'uninstall.php',
            'silent_fail' => true,
        ]);
        $this->builder->putVehicle($vehicle);
    }

    protected function getFileContent(string $filename): string
    {
        if (!file_exists($filename)) {
            return '';
        }

        $file = trim(file_get_contents($filename));

        return preg_match('#\<\?php(.*)#is', $file, $data)
            ? rtrim(rtrim(trim($data[1]), '?>'))
            : $file;
    }

    protected function install()
    {
        $signature = $this->builder->getSignature();
        $sig = explode('-', $signature);
        $versionSignature = explode('.', $sig[1]);

        if (!$package = $this->modx->getObject('transport.modTransportPackage', ['signature' => $signature])) {
            $package = $this->modx->newObject('transport.modTransportPackage');
            $package->set('signature', $signature);
            $package->fromArray([
                'created' => date('Y-m-d h:i:s'),
                'updated' => null,
                'state' => 1,
                'workspace' => 1,
                'provider' => 0,
                'source' => $signature . '.transport.zip',
                'package_name' => $this->config['name'],
                'version_major' => $versionSignature[0],
                'version_minor' => !empty($versionSignature[1]) ? $versionSignature[1] : 0,
                'version_patch' => !empty($versionSignature[2]) ? $versionSignature[2] : 0,
            ]);
            if (!empty($sig[2])) {
                $r = preg_split('#([0-9]+)#', $sig[2], -1, PREG_SPLIT_DELIM_CAPTURE);
                if (is_array($r) && !empty($r)) {
                    $package->set('release', $r[0]);
                    $package->set('release_index', (isset($r[1]) ? $r[1] : '0'));
                } else {
                    $package->set('release', $sig[2]);
                }
            }
            $package->save();
        }

        if ($package->install()) {
            $this->modx->runProcessor('System/ClearCache');
        }
    }

    /**
     * pack() leaves the archive in the core of the installation the build went
     * through. Put a copy next to the sources, so the release does not have to
     * be fished out of someone's site.
     */
    protected function copyToPackages()
    {
        $name = $this->builder->getSignature() . '.transport.zip';
        $source = MODX_CORE_PATH . 'packages/' . $name;
        $target = $this->config['root'] . '_packages/';

        if (!file_exists($source)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Built package not found at ' . $source);

            return;
        }
        if (!is_dir($target) && !mkdir($target, 0755, true)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not create ' . $target);

            return;
        }
        if (!copy($source, $target . $name)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'Could not copy package to ' . $target . $name);

            return;
        }

        $this->modx->log(modX::LOG_LEVEL_INFO, 'Package is in ' . $target . $name);
    }

    public function process()
    {
        // Add elements
        $elements = scandir($this->config['elements']);
        foreach ($elements as $element) {
            if (in_array($element[0], ['_', '.'])) {
                continue;
            }
            $name = preg_replace('#\.php$#', '', $element);
            if (method_exists($this, $name)) {
                $this->{$name}();
            }
        }

        // Create main vehicle
        $vehicle = $this->builder->createVehicle($this->category, $this->category_attributes);

        // Какие резолверы идут до файловых, а какие после, - в
        // resolver_order.php. Откат миграций на удалении - не резолвер, а
        // валидатор (put()): он идёт раньше всех резолверов vehicle.
        $order = pbauth_resolver_order((array) scandir($this->config['resolvers']));

        foreach ($order['before'] as $resolver) {
            if ($vehicle->resolve('php', ['source' => $this->config['resolvers'] . $resolver])) {
                $this->modx->log(modX::LOG_LEVEL_INFO, 'Added pre-resolver: ' . preg_replace('#\.php$#', '', $resolver));
            }
        }

        // Files resolvers
        $vehicle->resolve('file', [
            'source' => $this->config['core'],
            'target' => "return MODX_CORE_PATH . 'components/';",
        ]);
        $vehicle->resolve('file', [
            'source' => $this->config['assets'],
            'target' => "return MODX_ASSETS_PATH . 'components/';",
        ]);

        // Add resolvers into vehicle
        foreach ($order['after'] as $resolver) {
            if ($vehicle->resolve('php', ['source' => $this->config['resolvers'] . $resolver])) {
                $this->modx->log(modX::LOG_LEVEL_INFO, 'Added resolver: ' . preg_replace('#\.php$#', '', $resolver));
            }
        }

        $this->put($vehicle);

        $this->modx->log(modX::LOG_LEVEL_INFO, 'Adding documentation...');

        $this->builder->setPackageAttributes([
            'changelog' => file_get_contents($this->config['core'] . 'docs/changelog.txt'),
            'license' => file_get_contents($this->config['core'] . 'docs/license.txt'),
            'readme' => file_get_contents($this->config['core'] . 'docs/readme.txt'),
            'requires' => [
                'php' => '>=8.0',
                'modx' => '>=3.0.0',
                'pageblocks' => '>=3.0',
            ],
        ]);

        /* zip up package */
        $this->builder->pack();
        $this->copyToPackages();

        if (!empty($this->config['install'])) {
            $this->install();
        }

        return $this->builder;
    }

}

/** @var array $config */
if (!file_exists(dirname(__FILE__) . '/config.inc.php')) {
    echo 'Could not load build config at ' . dirname(__FILE__) . '/config.inc.php' . PHP_EOL;
    exit(1);
}
$config = require(dirname(__FILE__) . '/config.inc.php');

// config.inc.php finds MODX by walking up from _build, and when there is no
// installation above it the walk still yields a path. Say so here, instead of
// letting initialize('mgr') fail on a path that does not exist.
if (!file_exists(MODX_CORE_PATH . 'model/modx/modx.class.php')) {
    echo 'MODX not found. MODX_CORE_PATH = ' . MODX_CORE_PATH . PHP_EOL;
    echo 'Searched for core/config/config.inc.php upwards from ' . dirname(__FILE__) . ' and found none.' . PHP_EOL;
    echo 'Please specify correct MODX_CORE_PATH constant in _build/config.inc.php,'
        . ' or run the build from a checkout inside a MODX installation.' . PHP_EOL;
    exit(1);
}

$install = new pbAuthPackage(MODX_CORE_PATH, $config);
$builder = $install->process();

if (!empty($config['download'])) {
    $name = $builder->getSignature() . '.transport.zip';
    if ($content = file_get_contents(MODX_CORE_PATH . '/packages/' . $name)) {
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename=' . $name);
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . strlen($content));
        exit($content);
    }
}