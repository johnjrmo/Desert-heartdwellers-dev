<?php
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if (!$admins || !function_exists('dhd_prayer_catalog')) {
    WP_CLI::error('Administrator or source-management plugin unavailable.');
}
$admin = (int) $admins[0];
wp_set_current_user($admin);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$_REQUEST = [];
ob_start();
dhd_prayer_page();
$html = ob_get_clean();
foreach (['Add S3 source', 'prayer_source_label', 'prayer_source_path', 'Include subfolders',
    'name="prayer_add_source"', 'dhd-prayer-live-controller'] as $required) {
    if (strpos($html, $required) === false) WP_CLI::error('Missing source page control: ' . $required);
}
if (!empty($GLOBALS['dhd_prayer_catalog_unavailable']) || count(dhd_prayer_catalog()) < 4) {
    WP_CLI::error('Live source catalog unavailable.');
}
if (strpos($html, DHD_PRAYER_SEARCH_TOKEN) !== false) WP_CLI::error('Service token exposed.');
$url = admin_url('admin.php?page=dhd-prayer-search');
if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https'
    || wp_parse_url($url, PHP_URL_HOST) !== 'www.desertheartdwellers.org') {
    WP_CLI::error('Unexpected production WordPress URL.');
}
$manager = WP_Session_Tokens::get_instance($admin);
$expiration = time() + 300;
$session = $manager->create($expiration);
$login = wp_generate_auth_cookie($admin, $expiration, 'logged_in', $session);
$auth = wp_generate_auth_cookie($admin, $expiration, 'secure_auth', $session);
$_COOKIE[LOGGED_IN_COOKIE] = $login;
$cookie = LOGGED_IN_COOKIE . '=' . $login . '; ' . SECURE_AUTH_COOKIE . '=' . $auth;
$failure = null;
try {
    $request = ['prayer_add_source' => '1', 'prayer_source_label' => 'Deployment duplicate check',
        'prayer_source_path' => 's3://desert-heartdwellers/Shorts/'];
    $request['_wpnonce'] = wp_create_nonce('dhd_prayer_add_source');
    $response = wp_remote_post($url, [
        'timeout' => 30, 'redirection' => 0, 'headers' => ['Cookie' => $cookie], 'body' => $request]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200
        || strpos(wp_remote_retrieve_body($response), 'already configured') === false) {
        throw new RuntimeException('Live authenticated duplicate-source form check failed.');
    }
    $request['_wpnonce'] = 'invalid-deployment-nonce';
    $denied = wp_remote_post($url, [
        'timeout' => 30, 'redirection' => 0, 'headers' => ['Cookie' => $cookie], 'body' => $request]);
    if (is_wp_error($denied)
        || !in_array(wp_remote_retrieve_response_code($denied), [200, 403], true)
        || stripos(wp_remote_retrieve_body($denied), 'link you followed has expired') === false
        || strpos(wp_remote_retrieve_body($denied), 'S3 source added and selected.') !== false) {
        throw new RuntimeException('Invalid source-form nonce was not rejected.');
    }
    WP_CLI::success('Live source form, catalog, authenticated duplicate detection, nonce rejection and progressive bootstrap passed. No source was added.');
} catch (Throwable $error) {
    $failure = $error;
} finally {
    $manager->destroy($session);
    unset($_COOKIE[LOGGED_IN_COOKIE]);
}
if ($failure) WP_CLI::error($failure->getMessage());