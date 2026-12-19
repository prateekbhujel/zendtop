<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$vendorAutoload = $root.'/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;

    return;
}

spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'ZendTop\\Tests\\')) {
        $path = $root.'/tests/'.str_replace('\\', '/', substr($class, 14)).'.php';
    } elseif (str_starts_with($class, 'ZendTop\\')) {
        $path = $root.'/src/'.str_replace('\\', '/', substr($class, 8)).'.php';
    } else {
        return;
    }

    if (is_file($path)) {
        require_once $path;
    }
});
