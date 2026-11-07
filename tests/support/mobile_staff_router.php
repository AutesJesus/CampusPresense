<?php
// Only the dedicated local HTTP test server may use this router, never Apache/production.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$prefix = '/CampusPresense_2.0/';
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = realpath(dirname(__DIR__, 2));
$relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
$file = $relative !== '' ? realpath($root . '/' . $relative) : false;
if (!$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file) || pathinfo($file, PATHINFO_EXTENSION) !== 'php') {
    http_response_code(404); exit;
}
$_SERVER['SCRIPT_NAME'] = $path;
$_SERVER['PHP_SELF'] = $path;
$_SERVER['SCRIPT_FILENAME'] = $file;
require $file;
return true;
