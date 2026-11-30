<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

$autoload = getenv('MCP_CONTRACT_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('Install module dependencies or provide MCP_CONTRACT_AUTOLOAD.');
}
require_once $autoload;

$frameworkAutoload = getenv('MCP_FRAMEWORK_AUTOLOAD');
if ($frameworkAutoload !== false) {
    if (!is_file($frameworkAutoload)) {
        throw new RuntimeException('MCP_FRAMEWORK_AUTOLOAD does not exist.');
    }
    require_once $frameworkAutoload;
}

$loader = new ClassLoader();
$loader->addPsr4('Clesson\\MCP\\', dirname(__DIR__) . '/src');
$loader->addPsr4('Clesson\\MCP\\Tests\\', __DIR__);
$loader->register(true);
