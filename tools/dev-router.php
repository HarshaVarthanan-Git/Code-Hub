<?php
// Development-only router. Never expose the repository root as an unrestricted document root.
$root = dirname(__DIR__);
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if ($path === '/') { $path = '/index.php'; }
$file = realpath($root . $path);
$extension = $file ? strtolower(pathinfo($file, PATHINFO_EXTENSION)) : '';
$relative = $file ? substr($file, strlen($root) + 1) : '';
$rootPage = $file && dirname($file) === $root && $extension === 'php'
    && !in_array(basename($file), ['db.php', 'config.php', 'footer.php', 'responsive.php'], true);
$static = $file && preg_match('~^(?:css/|images/|assets/|style[^/]*\.css$)~', $relative)
    && in_array($extension, ['css', 'js', 'jpg', 'jpeg', 'png', 'svg', 'webp', 'ico'], true);
if (!$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || (!$rootPage && !$static)) {
    http_response_code(404);
    exit('Not found');
}
return false;
