<?php
/**
 * The add-on image builds on whichever PHP Home Assistant's Alpine has
 * (1.4.1). Up to 1.4.0 the Dockerfile asked for PHP 8.3 by name (php83,
 * php83-fpm, /etc/php83 and a php-fpm83 service), so the day Alpine drops
 * PHP 8.3, as Alpine 3.23 dropped 8.2, every install's update would fail to
 * build. Now it takes PHP 8.4, then 8.3, then 8.5, and nothing else in the
 * image names a PHP version. CI builds the image with each of them.
 */

$addonDir = __DIR__ . '/../grace_addon';
$etcDir = $addonDir . '/files/general/etc';

$failures = 0;
function check($label, $actual, $expected)
{
    global $failures;
    if ($actual === $expected) {
        echo "[PASS] $label\n";
    } else {
        echo "[FAIL] $label, expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
        $failures++;
    }
}

/** Every file under $dir, sorted. */
function filesUnder($dir)
{
    $files = [];
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($items as $item) {
        if ($item->isFile()) {
            $files[] = $item->getPathname();
        }
    }
    sort($files);
    return $files;
}

$dockerfile = file_get_contents($addonDir . '/Dockerfile');

// --- Picking a PHP -----------------------------------------------------------
check('Builds on Home Assistant\'s base image unless told otherwise', preg_match('/^ARG BUILD_FROM=ghcr\.io\/home-assistant\/base:latest$/m', $dockerfile), 1);
check('Tries PHP 8.4, then 8.3, then 8.5', preg_match('/^ARG PHP_VERSIONS="84 83 85"$/m', $dockerfile), 1);
check('...stopping at the first one Alpine has', preg_match('/for v in \$PHP_VERSIONS; do \\\\\s+if apk add --no-cache [^;]+; then \\\\\s+echo "php\$v" > \/etc\/grace-php; \\\\\s+break; \\\\/', $dockerfile), 1);
check('...and failing the build if it has none of them', strpos($dockerfile, 'test -s /etc/grace-php || {') !== false, true);

// --- The same extensions as before ---------------------------------------------
preg_match('/if apk add --no-cache ([^;]+); then/', $dockerfile, $install);
check('Installs the command line, PHP-FPM, pdo, pdo_sqlite and session, and nothing more',
    preg_split('/\s+/', trim($install[1] ?? '')),
    ['"php$v"', '"php$v-fpm"', '"php$v-pdo"', '"php$v-pdo_sqlite"', '"php$v-session"']);
check('Clears the PHP version\'s own extension list', strpos($dockerfile, '"/etc/$php/conf.d"/*') !== false, true);
preg_match_all('/printf \'extension=%s\\\\n\' ([^>]+) >/', $dockerfile, $loads);
check('...then loads only pdo, pdo_sqlite and session',
    preg_split('/\s+/', trim(implode(' ', $loads[1]))),
    ['pdo.so', 'pdo_sqlite.so', 'session.so']);

// --- Nothing else names a PHP version --------------------------------------------
$named = [];
foreach (array_merge([$addonDir . '/Dockerfile'], filesUnder($etcDir)) as $file) {
    if (preg_match('/php-?(fpm)?8\d|\/etc\/php8/i', file_get_contents($file))) {
        $named[] = substr($file, strlen($addonDir) + 1);
    }
}
check('No PHP version names in the Dockerfile or the image\'s settings and services', $named, []);
check('The old files/php83 folder is gone', file_exists($addonDir . '/files/php83'), false);
check('The image gets files/general', preg_match('/^COPY files\/general \/$/m', $dockerfile), 1);

// --- PHP-FPM ---------------------------------------------------------------------
check('PHP-FPM is linked without its version', strpos($dockerfile, 'ln -sf "/usr/sbin/php-fpm${php#php}" /usr/local/sbin/php-fpm;') !== false, true);
check('...in a folder the Dockerfile makes (the base image has no /usr/local/sbin)', preg_match('/mkdir -p [^;]*\/usr\/local\/sbin;/', $dockerfile), 1);
$fpmRun = (string) @file_get_contents($etcDir . '/services.d/php-fpm/run');
check('The PHP-FPM service starts it with GRACe\'s own settings', preg_match('/^exec \/usr\/local\/sbin\/php-fpm -R -F -y \/etc\/grace\/php-fpm\.conf$/m', $fpmRun), 1);
$fpmConf = (string) @file_get_contents($etcDir . '/grace/php-fpm.conf');
$nginx = file_get_contents($etcDir . '/nginx/nginx.conf');
check('PHP-FPM listens where nginx sends pages', [preg_match('/^listen = 127\.0\.0\.1:9000$/m', $fpmConf), substr_count($nginx, 'fastcgi_pass 127.0.0.1:9000;')], [1, 2]);
check('...answers nginx\'s health check', [preg_match('/^ping\.path = \/php-fpm-ping$/m', $fpmConf), strpos($nginx, 'location ~ ^/php-fpm-ping$') !== false], [1, true]);
check('...stays in the foreground, as root like before', [preg_match('/^daemonize\s*=\s*no$/m', $fpmConf), preg_match('/^user = root$/m', $fpmConf)], [1, 1]);
check('...and reads no other settings files', preg_match('/^\s*include\s*=/m', $fpmConf), 0);

// --- The services ------------------------------------------------------------------
$services = [];
foreach (glob($etcDir . '/services.d/*/run') as $run) {
    $services[basename(dirname($run))] = [is_executable($run), strpos(file_get_contents($run), "#!/usr/bin/with-contenv sh\n") === 0];
}
check('The services are nginx, PHP-FPM and the report reminders', array_keys($services), ['nginx', 'php-fpm', 'report-reminders']);
check('...and each one can start', array_values(array_unique(array_map('json_encode', $services))), [json_encode([true, true])]);

if ($failures > 0) {
    echo "[FAIL] Add-on image tests: $failures failure(s)\n";
    exit(1);
}
echo "[PASS] Add-on Image Test Completed Successfully\n";
exit(0);
