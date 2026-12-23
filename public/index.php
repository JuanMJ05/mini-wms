<?php

declare(strict_types=1);

use MiniWms\Core\App;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Request;
use MiniWms\Core\Router;
use MiniWms\Core\Session;

// Errors raised before App can catch them must not reach the browser.
ini_set('display_errors', '0');

require dirname(__DIR__) . '/vendor/autoload.php';

$config = Config::fromEnv(dirname(__DIR__));

/** @var Closure(Config): Container $buildContainer */
$buildContainer = require $config->rootPath . '/config/container.php';
/** @var Closure(Router): void $registerRoutes */
$registerRoutes = require $config->rootPath . '/config/routes.php';

$container = $buildContainer($config);
$router = new Router();
$registerRoutes($router);

$container->get(Session::class)->start();
(new App($container, $router))->handle(Request::fromGlobals())->send();
