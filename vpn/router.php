<?php
// Local development router:  php -S localhost:3000 -t vpn vpn/router.php
// Maps clean /api/... URLs onto api.php, /admin onto the admin page, and
// serves static files as-is. Production hosting can keep using
// api.php?path=/api/... directly (see vpn/.htaccess for Apache hosts).
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (str_starts_with($path, '/api/')) {
    $_GET['path'] = $path;
    require __DIR__ . '/api.php';
    return true;
}
if ($path === '/admin' || $path === '/admin/') {
    require __DIR__ . '/admin.html';
    return true;
}
if ($path === '/') {
    header('Location: /preview.html');
    return true;
}
return false; // let the built-in server serve the static file
