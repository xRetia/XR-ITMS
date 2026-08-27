<?php
/**
 * Moe PHP Framework Loader
 * unstable version
 */

// Turn off all error reporting temporarily
error_reporting(0);
ini_set('display_errors', 0);

$projectRoot = dirname(__DIR__);

// Serve bundled static files when this front controller is used as the router
// (for example, with PHP's built-in server or a catch-all rewrite rule).
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (str_starts_with($requestPath, '/static/')) {
    $assetRoot = realpath(__DIR__ . '/static');
    $assetPath = realpath(__DIR__ . $requestPath);
    if ($assetRoot && $assetPath && str_starts_with($assetPath, $assetRoot . DIRECTORY_SEPARATOR) && is_file($assetPath)) {
        $extension = strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
        $contentTypes = [
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp'
        ];
        header('Content-Type: ' . ($contentTypes[$extension] ?? 'application/octet-stream'));
        header('Content-Length: ' . filesize($assetPath));
        header('Cache-Control: public, max-age=604800');
        readfile($assetPath);
        exit;
    }
}

ini_set('session.save_path', $projectRoot . '/storage/tmp');
date_default_timezone_set('Asia/Shanghai');
session_start();

// Load Libraries
foreach (glob($projectRoot . "/lib/*.php") as $filename) {
    require_once $filename;
}

// Register custom error handlers after loading libraries
// Set custom error handler
set_error_handler('mf_error_handler');

// Set custom exception handler
set_exception_handler('mf_exception_handler');

// Set custom shutdown function
register_shutdown_function('mf_shutdown_function');

// Set error reporting level (show all errors except notices)
error_reporting(E_ALL & ~E_NOTICE);

// Do not display errors directly (they will be handled by our custom handler)
ini_set('display_errors', 0);

// Load Apps
foreach (glob($projectRoot . "/app/*.php") as $filename) {
    require_once $filename;
}

// Load Configuration files
// Load other configuration files before route.inc.php
foreach (glob($projectRoot . "/conf/*.php") as $filename) {
    if (basename($filename) != 'route.inc.php') {
        require_once $filename;
    }
}
// Create Router instance and load routes from route.inc.php
global $MoeRouter;
$MoeRouter = new MoeRouter();
require_once $projectRoot . "/conf/route.inc.php";

$MoeApps = new MoeApps();
$MoeApps->abort(404, '', 'Route Not Found!');
?>