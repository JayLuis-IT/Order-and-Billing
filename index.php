<?php
require_once __DIR__ . '/core/Config.php';
\App\Core\Config::init();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

spl_autoload_register(function ($class) {
    $paths = [
        __DIR__ . '\core' => 'App\Core',
        __DIR__ . '\app\helpers' => 'App\Helpers',
        __DIR__ . '\admin\controllers' => 'App\Controllers',
        __DIR__ . '\admin\models' => 'App\Models',
        __DIR__ . '\auth\controllers' => 'App\Controllers',
        __DIR__ . '\auth\models' => 'App\Models',
        __DIR__ . '\warehouse\controllers' => 'App\Controllers',
        __DIR__ . '\warehouse\models' => 'App\Models',
        __DIR__ . '\production\controllers' => 'App\Controllers',
        __DIR__ . '\production\models' => 'App\Models',
        __DIR__ . '\finance\controllers' => 'App\Controllers',
        __DIR__ . '\finance\models' => 'App\Models',
        __DIR__ . '\qc\controllers' => 'App\Controllers',
        __DIR__ . '\qc\models' => 'App\Models',
        __DIR__ . '\qa\controllers' => 'App\Controllers',
        __DIR__ . '\qa\models' => 'App\Models'
    ];
    
    foreach ($paths as $baseDir => $prefix) {
        $len = strlen($prefix);
        if (strncmp($prefix, $class, $len) === 0) {
            $relativeClass = substr($class, $len);
            $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';
            if (file_exists($file)) {
                require $file;
                return;
            }
        }
    }
});

$controller = $_GET['controller'] ?? 'auth';
$action = $_GET['action'] ?? 'login';

$authControllers = ['auth'];
$warehouseControllers = ['warehouse'];
$productionControllers = ['production'];
$financeControllers = ['finance'];
$qcControllers = ['qc'];
$qaControllers = ['qa'];

if (in_array($controller, $authControllers)) {
    $controllerFile = __DIR__ . "/auth/controllers/{$controller}Controller.php";
} elseif (in_array($controller, $warehouseControllers)) {
    $controllerFile = __DIR__ . "/warehouse/controllers/{$controller}Controller.php";
} elseif (in_array($controller, $productionControllers)) {
    $controllerFile = __DIR__ . "/production/controllers/{$controller}Controller.php";
} elseif (in_array($controller, $financeControllers)) {
    $controllerFile = __DIR__ . "/finance/controllers/{$controller}Controller.php";
} elseif (in_array($controller, $qcControllers)) {
    $controllerFile = __DIR__ . "/qc/controllers/{$controller}Controller.php";
} elseif (in_array($controller, $qaControllers)) {
    $controllerFile = __DIR__ . "/qa/controllers/{$controller}Controller.php";
} else {
    $controllerFile = __DIR__ . "/admin/controllers/{$controller}Controller.php";
}

if (file_exists($controllerFile)) {
    require_once $controllerFile;
    $className = "App\\Controllers\\" . ucfirst($controller) . "Controller";
    $instance = new $className();
    if (method_exists($instance, $action)) {
        $instance->$action();
    } else {
        $instance->index();
    }
} else {
    echo "<h1>404 - Controller Not Found</h1>";
}