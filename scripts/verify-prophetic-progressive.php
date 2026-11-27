<?php
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if (!$admins || !function_exists('dhd_prayer_live')) {
    WP_CLI::error('Administrator or progressive search plugin unavailable.');
}
$admin_id = (int) $admins[0];
$settings = ['dhd_prayer_summary_enabled', 'dhd_prayer_sort', 'dhd_prayer_sources', 'dhd_prayer_query', 'dhd_prayer_whole_word'];
$saved = [];
foreach ($settings as $setting) {
    $saved[$setting] = ['exists' => metadata_exists('user', $admin_id, $setting),
        'value' => get_user_meta($admin_id, $setting, true)];
}
$sessions = WP_Session_Tokens::get_instance($admin_id);
$expires = time() + 900;
$session_token = $sessions->create($expires);
$logged_in = wp_generate_auth_cookie($admin_id, $expires, 'logged_in', $session_token);
$secure_auth = wp_generate_auth_cookie($admin_id, $expires, 'secure_auth', $session_token);
$_COOKIE[LOGGED_IN_COOKIE] = $logged_in;
wp_set_current_user($admin_id);
$nonce = wp_create_nonce('dhd_prayer_live');
$cookie_header = LOGGED_IN_COOKIE . '=' . $logged_in . '; ' . SECURE_AUTH_COOKIE . '=' . $secure_auth;
$ajax_url = admin_url('admin-ajax.php');
$jobs = [];
$failure = null;

function dhd_progressive_check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

$ajax_request = function ($body, $expected = 200, $authenticated = true) use ($nonce, $cookie_header, $ajax_url) {
    $response = wp_remote_post($ajax_url, [
        'timeout' => 30, 'redirection' => 0,
        'headers' => $authenticated ? ['Cookie' => $cookie_header] : [],
        'body' => ['action' => 'dhd_prayer_live', 'nonce' => $nonce] + $body,
    ]);
    dhd_progressive_check(!is_wp_error($response), 'AJAX transport failed.');
    dhd_progressive_check(wp_remote_retrieve_response_code($response) === $expected, 'Unexpected AJAX HTTP status.');
    $payload = json_decode(wp_remote_retrieve_body($response), true);
    dhd_progressive_check(is_array($payload) && ($payload['success'] ?? null) === ($expected === 200), 'Invalid AJAX envelope.');
    wp_cache_delete(get_current_user_id(), 'user_meta');
    return $payload['data'];
};

try {
    dhd_progressive_check(wp_parse_url($ajax_url, PHP_URL_SCHEME) === 'https'
        && wp_parse_url($ajax_url, PHP_URL_HOST) === 'www.desertheartdwellers.org', 'Unexpected production AJAX URL.');
    $ajax_request(['operation' => 'status'], 403, false);
    $ajax_request(['operation' => 'start', 'query' => 'mercy', 'sourcesPresent' => '1', 'summarize' => '0'], 400);
    dhd_progressive_check(get_user_meta($admin_id, 'dhd_prayer_sources', true) === [], 'None was not saved.');

    $started = microtime(true);
    $start = $ajax_request(['operation' => 'start', 'query' => 'mercy', 'sourcesPresent' => '1',
        'sources' => array_keys(dhd_prayer_sources()), 'summarize' => '0']);
    $job = $start['jobId'];
    $jobs[] = $job;
    WP_CLI::log('Live background search accepted in ' . number_format(microtime(true) - $started, 2) . 's; AI disabled.');
    $cursor = 0;
    $first_match = null;
    $saw_partial = false;
    $last_report = microtime(true);
    do {
        dhd_progressive_check(microtime(true) - $started < 1800, 'Progressive search timed out.');
        $status = $ajax_request(['operation' => 'status', 'jobId' => $job, 'cursor' => (string) $cursor, 'sort' => 'found']);
        dhd_progressive_check(in_array($status['state'], ['searching', 'complete'], true), 'Progressive search failed.');
        dhd_progressive_check($status['summary']['status'] === 'disabled', 'Unselected AI summary ran.');
        dhd_progressive_check($status['cursor'] === $cursor && $status['nextCursor'] >= $cursor, 'Cursor did not advance safely.');
        dhd_progressive_check(substr_count($status['rows'], '<tr>') === $status['nextCursor'] - $cursor, 'Rows and cursor disagree.');
        if ($status['nextCursor'] > 0 && $first_match === null) {
            $first_match = microtime(true) - $started;
            WP_CLI::log('First matching rows returned after ' . number_format($first_match, 2) . 's; state=' . $status['state'] . '.');
        }
        if ($status['state'] === 'searching' && $status['nextCursor'] > 0) $saw_partial = true;
        $cursor = $status['nextCursor'];
        if (microtime(true) - $last_report > 10) {
            WP_CLI::log('Search progress: ' . $status['indexed'] . ' indexed; ' . $status['total'] . ' matches found.');
            $last_report = microtime(true);
        }
        if ($status['state'] === 'searching' && !$status['hasMore']) usleep(400000);
    } while ($status['state'] === 'searching' || $status['hasMore']);
    dhd_progressive_check($cursor === $status['total'] && $cursor > 0, 'Final result count is invalid.');
    foreach ($status['warnings'] as $warning) {
        dhd_progressive_check(strpos($warning, 'Source unavailable:') !== 0, 'A selected source is unavailable.');
        WP_CLI::warning($warning);
    }
    WP_CLI::log('Search complete: ' . $status['indexed'] . ' indexed, ' . $cursor . ' matches in '
        . number_format(microtime(true) - $started, 2) . 's; partial results observed=' . ($saw_partial ? 'yes' : 'no') . '.');
    $total = $cursor;
    $cursor = 0;
    do {
        $sorted = $ajax_request(['operation' => 'status', 'jobId' => $job, 'cursor' => (string) $cursor,
            'sort' => 'title', 'explicitSort' => '1']);
        dhd_progressive_check($sorted['state'] === 'complete' && $sorted['total'] === $total, 'Sorting changed the result set.');
        $cursor = $sorted['nextCursor'];
    } while ($sorted['hasMore']);
    dhd_progressive_check($cursor === $total && get_user_meta($admin_id, 'dhd_prayer_sort', true) === 'title', 'Explicit sorting failed.');
    $denied = dhd_prayer_request('search-status', ['jobId' => $job, 'owner' => (string) ($admin_id + 1000000), 'cursor' => 0]);
    dhd_progressive_check(is_wp_error($denied), 'Cross-administrator job access was allowed.');
    $filtered = $ajax_request(['operation' => 'start', 'query' => 'mercy', 'sourcesPresent' => '1',
        'sources' => ['prayers'], 'summarize' => '0']);
    $jobs[] = $filtered['jobId'];
    $filtered_started = microtime(true);
    do {
        dhd_progressive_check(microtime(true) - $filtered_started < 30, 'Selected-source search timed out.');
        $single = $ajax_request(['operation' => 'status', 'jobId' => $filtered['jobId'], 'cursor' => '0', 'sort' => 'found']);
        dhd_progressive_check(strpos($single['rows'], 'Heartdweller videos') === false, 'Excluded source label appeared.');
    } while ($single['state'] === 'searching');
    dhd_progressive_check($single['state'] === 'complete' && $single['total'] > 0, 'Selected-source search failed.');
    WP_CLI::success('Live authenticated AJAX: progressive rows, manual sorting, source selection/None, AI off, ownership and anonymous denial passed.');
} catch (Throwable $error) {
    $failure = $error;
} finally {
    foreach ($jobs as $job_id) {
        dhd_prayer_request('search-cancel', ['jobId' => $job_id, 'owner' => (string) $admin_id]);
    }
    foreach ($saved as $setting => $entry) {
        if ($entry['exists']) update_user_meta($admin_id, $setting, $entry['value']);
        else delete_user_meta($admin_id, $setting);
    }
    $sessions->destroy($session_token);
    unset($_COOKIE[LOGGED_IN_COOKIE]);
}
if ($failure) WP_CLI::error($failure->getMessage());