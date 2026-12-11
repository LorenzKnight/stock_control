<?php
/**
 * Router for the PHP built-in server used by LegalPagesHttpTest.
 *
 * Emulates the production nginx routing from .conf/nginx/default.conf
 * WITHOUT the dedicated legal-page location added in this PR, to prove
 * that /{lang}/terms and /{lang}/gdpr already work on the current
 * production config thanks to the public/terms.php and public/gdpr.php
 * entry points:
 *
 *   location ~ ^/(es|en|sv)/?$                  -> /stock.php?lang=$1
 *   location ~ ^/(es|en|sv)/([a-zA-Z0-9_-]+)/?$ -> /$2.php?lang=$1
 *   location / { try_files $uri $uri/ $uri.php /stock.php?$args; }
 *   location ~ \.php$ { try_files $uri =404; ... }
 *
 * REQUEST_URI is left untouched, exactly like nginx rewrites.
 */

$docroot = $_SERVER['DOCUMENT_ROOT'];
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (strpos($path, '..') !== false) {
	http_response_code(404);
	echo '404 Not Found';
	return true;
}

// Relative includes in the app (inc/..., components/...) resolve from
// public/, the same working directory PHP-FPM uses in production.
chdir($docroot);

// Idiomas: /en -> /stock.php?lang=en
if (preg_match('#^/(es|en|sv)/?$#', $path, $matches)) {
	$_GET['lang'] = $matches[1];
	require $docroot . '/stock.php';
	return true;
}

// Idiomas: /en/profile -> /profile.php?lang=en
// This generic rule is what rewrote /sv/terms to the then-missing
// /terms.php and produced the raw nginx 404.
if (preg_match('#^/(es|en|sv)/([a-zA-Z0-9_-]+)/?$#', $path, $matches)) {
	$_GET['lang'] = $matches[1];
	$target = $docroot . '/' . $matches[2] . '.php';
	if (!is_file($target)) {
		http_response_code(404);
		echo '404 Not Found';
		return true;
	}
	require $target;
	return true;
}

// try_files $uri $uri/ $uri.php /stock.php?$args
$file = $docroot . $path;
if (is_file($file) && substr($file, -4) === '.php') {
	require $file;
	return true;
}
if (is_file($file)) {
	return false; // static file, let the built-in server serve it
}
if (is_file($file . '.php')) {
	require $file . '.php';
	return true;
}

require $docroot . '/stock.php';
return true;
