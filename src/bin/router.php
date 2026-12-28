<?php
// Router for the PHP built-in web server. Never hand arbitrary paths to it.
if (PHP_SAPI !== 'cli-server') {
    exit;
}
$prefix = rtrim(getenv('DOSKA_BASE') ?: '', '/');
$path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
if ($prefix !== '' && $path === $prefix) {
    header('Location: '.$prefix.'/');
    exit;
}
if (!str_starts_with($path, $prefix.'/')) {
    http_response_code(404);
    exit;
}
$path = substr($path, strlen($prefix));
$root = dirname(__DIR__, 2);
if (preg_match('~^/assets/[a-zA-Z0-9_/-]+\.(js|css|woff2|jpg|svg|webp|png|ico)$~D', $path, $match)
    && is_file($root.$path)) {
    $types = ['js'=>'text/javascript', 'css'=>'text/css', 'woff2'=>'font/woff2', 'jpg'=>'image/jpeg',
        'svg'=>'image/svg+xml', 'webp'=>'image/webp', 'png'=>'image/png', 'ico'=>'image/x-icon'];
    header('Content-Type: '.$types[$match[1]]);
    readfile($root.$path);
    exit;
}
if (!in_array($path, ['/', '/index.php'], true) && !str_starts_with($path, '/api/')) {
    http_response_code(404);
    exit;
}
$_SERVER['SCRIPT_FILENAME'] = $root.'/index.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $prefix.'/index.php';
require $root.'/index.php';
