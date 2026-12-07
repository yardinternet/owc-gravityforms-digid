<?php

declare(strict_types=1);

namespace Yard\DigiD\Foundation\Helpers;

use Yard\DigiD\Foundation\Plugin;

function app(): Plugin
{
    return resolve('app');
}

function storage_path($path): string
{
    return \ABSPATH . '../../storage/' . $path;
}

function resolve($container, $arguments = [])
{
    return \Yard\DigiD\Foundation\Plugin::getInstance()->getContainer()->get($container, $arguments);
}

function make($name, $container)
{
    return \Yard\DigiD\Foundation\Plugin::getInstance()->getContainer()->set($name, $container);
}

/**
 * @param string $setting
 * @param string $default
 *
 * @return string
 */
function config(string $setting, string $default = ''): ?string
{
    return resolve('config')->get($setting, $default);
}

function session_lifetime_in_seconds(): int
{
    return (int) config('digid.session.lifetime', GF_DIGID_DEFAULT_SESSION_LIFETIME_SECONDS);
}

/**
 * Dump the passed variables and end the script.
 *
 * @param  array|string|int  ...$args
 *
 * @return void
 */
function dd(...$args): void
{
    echo '<pre>';
    foreach ($args as $x) {
        var_dump($x);
    }
    echo '</pre>';
    die(1);
}

function view(string $template, array $vars = []): string
{
    return resolve(\Yard\DigiD\Foundation\View::class)->render($template, $vars);
}

function encrypt($string): string
{
    if (is_bool($string)) {
        return (string) $string;
    }

    if (empty($string)) {
        return '';
    }

    return resolve(\Yard\DigiD\Foundation\Cryptor::class)->encrypt($string);
}

function decrypt($string): ?string
{
    return resolve(\Yard\DigiD\Foundation\Cryptor::class)->decrypt($string) ?: null;
}

/**
 * Return the default value of the given value.
 *
 * @param  mixed  $value
 *
 * @return mixed
 */
function value($value)
{
    return $value instanceof \Closure ? $value() : $value;
}

/**
 * Gets the value of an environment variable.
 *
 * @param  string  $key
 * @param  mixed   $default
 *
 * @return mixed
 */
function env($key, $default = null)
{
    $value = $_ENV[$key] ?? false;

    if (false === $value) {
        return value($default);
    }

    switch (strtolower($value)) {
        case 'true':
        case '(true)':
            return true;
        case 'false':
        case '(false)':
            return false;
        case 'empty':
        case '(empty)':
            return '';
        case 'null':
        case '(null)':
            return;
    }

    if (1 < strlen($value) && startsWith($value, '"') && endsWith($value, '"')) {
        return substr($value, 1, -1);
    }

    return $value;
}

/**
 * Determine if a given string starts with a given substring.
 *
 * @param  string  $haystack
 * @param  string|array  $needles
 *
 * @return bool
 */
function startsWith($haystack, $needles)
{
    foreach ((array) $needles as $needle) {
        if ('' !== $needle && substr($haystack, 0, strlen($needle)) === (string) $needle) {
            return true;
        }
    }

    return false;
}

/**
 * Determine if a given string ends with a given substring.
 *
 * @param  string  $haystack
 * @param  string|array  $needles
 *
 * @return bool
 */
function endsWith($haystack, $needles)
{
    foreach ((array) $needles as $needle) {
        if (substr($haystack, -strlen($needle)) === (string) $needle) {
            return true;
        }
    }

    return false;
}

function rootCertificate(): ?string
{
    $root = config('digid.certificate.root');

    if ('' === $root || 'no-certificate' === $root) {
        return null;
    }

    return $root;
}

/**
 * Get the directory the log files are written to, or null when logs cannot be written safely.
 *
 * The directory is GF_DIGID_LOG_DIR, or the logs directory in the project storage, and can be
 * changed with the owc_gravityforms_digid_log_directory filter. The log files can hold personal
 * data, so a directory inside the document root is never used: in a setup where WordPress lives
 * in a subdirectory, such as Bedrock, dirname(ABSPATH) is the public webroot.
 *
 * @since NEXT
 */
function log_directory(): ?string
{
    $constant = defined('GF_DIGID_LOG_DIR') ? constant('GF_DIGID_LOG_DIR') : null;
    $directory = is_string($constant) && '' !== $constant ? $constant : storage_path('logs');
    $directory = \apply_filters('owc_gravityforms_digid_log_directory', $directory);

    if (! is_string($directory) || '' === $directory || ! is_dir($directory) || ! is_writable($directory)) {
        return null;
    }

    $directory = (string) realpath($directory);

    if (is_inside_document_root($directory)) {
        return null;
    }

    return $directory;
}

/**
 * Whether the path is a public directory: a document root or inside one.
 *
 * @since NEXT
 */
function is_inside_document_root(string $path): bool
{
    $documentRoots = document_roots();

    // When no document root can be established, no path is known to be safe.
    if ([] === $documentRoots) {
        return true;
    }

    return is_inside_directory($path, $documentRoots);
}

/**
 * Whether the path is one of the directories or inside one of them.
 *
 * Both / and \ count as separators, because realpath() returns paths with \ on Windows.
 * File systems on Windows ignore case, so there the comparison ignores case as well.
 *
 * @since NEXT
 *
 * @param string[] $directories
 */
function is_inside_directory(string $path, array $directories, bool $ignoreCase = PHP_OS_FAMILY === 'Windows'): bool
{
    $normalize = static function (string $path) use ($ignoreCase): string {
        $path = rtrim(str_replace('\\', '/', $path), '/') . '/';

        return $ignoreCase ? strtolower($path) : $path;
    };

    $path = $normalize($path);

    foreach ($directories as $directory) {
        if (str_starts_with($path, $normalize($directory))) {
            return true;
        }
    }

    return false;
}

/**
 * Get the document roots that may serve files to the public.
 *
 * Both DOCUMENT_ROOT and the document root derived from the WordPress installation are
 * used. Without a web server, for example in WP-CLI or a cron job, DOCUMENT_ROOT is not
 * set or does not point at the document root: WP-CLI sets it to ABSPATH.
 *
 * @since NEXT
 *
 * @return string[]
 */
function document_roots(): array
{
    $documentRoots = [];
    $serverRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';

    if (is_string($serverRoot) && '' !== $serverRoot && false !== ($resolved = realpath($serverRoot))) {
        $documentRoots[] = $resolved;
    }

    $wordpressRoot = wordpress_document_root(defined('ABSPATH') ? (string) \ABSPATH : '');

    if (null !== $wordpressRoot) {
        $documentRoots[] = $wordpressRoot;
    }

    return array_values(array_unique($documentRoots));
}

/**
 * Get the document root that serves the WordPress installation at the path, or null.
 *
 * In a setup where WordPress lives in a subdirectory, such as Bedrock, the document root
 * is the parent directory, which holds the index.php that loads WordPress. Otherwise the
 * WordPress directory is the document root itself.
 *
 * @since NEXT
 */
function wordpress_document_root(string $abspath): ?string
{
    $abspath = rtrim($abspath, '/');

    if ('' === $abspath) {
        return null;
    }

    $parent = dirname($abspath);
    $documentRoot = file_exists($parent . '/index.php') ? $parent : $abspath;
    $resolved = realpath($documentRoot);

    return false === $resolved ? null : $resolved;
}

/**
 * Get the BSN of the fake DigiD session for local development.
 *
 * The fake session logs in every visitor as this BSN without DigiD, so it is only
 * used in a local or development environment, never because DIGID_FAKE_SESSION
 * happens to be set in an environment that can be reached by others.
 *
 * @since NEXT
 */
function fake_session_bsn(): string
{
    if (! in_array(\wp_get_environment_type(), ['local', 'development'], true)) {
        return '';
    }

    $bsn = env('DIGID_FAKE_SESSION', '');

    return is_string($bsn) ? trim($bsn) : '';
}
