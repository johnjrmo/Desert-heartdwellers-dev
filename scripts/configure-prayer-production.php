<?php
if (PHP_SAPI !== 'cli' || posix_geteuid() !== 0) {
    exit(1);
}
$backup = '/home/bitnami/prayer-production-backup-' . gmdate('Ymd-His');
if (!mkdir($backup, 0700, true)) {
    throw new RuntimeException('Cannot create backup directory.');
}
$token = bin2hex(random_bytes(32));
$anchor = "/* That's all, stop editing! Happy publishing. */";
$configs = ['/opt/bitnami/wordpress/wp-config.php', '/bitnami/wordpress/wp-config.php'];
$updates = [];
foreach ($configs as $index => $config) {
    $text = file_get_contents($config);
    if (substr_count($text, $anchor) !== 1 || strpos($text, 'DHD_PRAYER_SEARCH_') !== false) {
        throw new RuntimeException('Unexpected config layout. Stop and review before deployment.');
    }
    if (!copy($config, $backup . '/wp-config-' . $index . '.php')) {
        throw new RuntimeException('Cannot back up config.');
    }
    chmod($backup . '/wp-config-' . $index . '.php', 0600);
    $definitions = "define('DHD_PRAYER_SEARCH_TOKEN', '" . $token . "');\n"
        . "define('DHD_PRAYER_SEARCH_URL', 'http://127.0.0.1:3001/api/prayer');\n";
    $updates[$config] = str_replace($anchor, $definitions . $anchor, $text);
}
$envFile = '/home/bitnami/video-search/.env';
$env = file_exists($envFile) ? file_get_contents($envFile) : '';
if (file_exists($envFile)) {
    copy($envFile, $backup . '/node.env');
    chmod($backup . '/node.env', 0600);
}
foreach ($updates as $config => $text) {
    if (file_put_contents($config, $text, LOCK_EX) === false) {
        throw new RuntimeException('Cannot update config.');
    }
}
$env = preg_replace('/^PRAYER_SEARCH_TOKEN=.*\R?/m', '', $env);
if (file_put_contents($envFile, rtrim($env) . "\nPRAYER_SEARCH_TOKEN=" . $token . "\n", LOCK_EX) === false) {
    throw new RuntimeException('Cannot write service configuration.');
}
chown($envFile, 'bitnami');
chgrp($envFile, 'bitnami');
chmod($envFile, 0600);
echo 'Production prayer configuration saved. Backup: ' . $backup . "\n";