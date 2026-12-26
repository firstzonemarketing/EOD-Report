<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/api/') || $path === '/up') {
    require __DIR__.'/../backend/public/index.php';
    return true;
}
return false;
