<?php
/**
 * Plugin Name: Prophetic Search Engine
 * Description: Administrator-only Prophetic Search Engine for private transcripts.
 * Version: 1.0.0
 */

defined('ABSPATH') || exit;

function dhd_prayer_authorize() {
    if (!current_user_can('manage_options')) {
        wp_die('Administrator access is required.', 'Forbidden', ['response' => 403]);
    }
    nocache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

function dhd_prayer_request($operation, $body) {
    if (!defined('DHD_PRAYER_SEARCH_URL') || !defined('DHD_PRAYER_SEARCH_TOKEN')
        || strlen(DHD_PRAYER_SEARCH_TOKEN) < 32) {
        return new WP_Error('prayer_configuration', 'Prayer search is not configured.');
    }
    $base = untrailingslashit(DHD_PRAYER_SEARCH_URL);
    $scheme = wp_parse_url($base, PHP_URL_SCHEME);
    $host = wp_parse_url($base, PHP_URL_HOST);
    if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true))) {
        return new WP_Error('prayer_transport', 'Prayer search requires HTTPS or a loopback connection.');
    }
    $response = wp_remote_post($base . '/' . $operation, [
        'timeout' => 120,
        'redirection' => 0,
        'headers' => [
            'Authorization' => 'Bearer ' . DHD_PRAYER_SEARCH_TOKEN,
            'Content-Type' => 'application/json',
        ],
        'body' => wp_json_encode($body),
    ]);
    if (!is_wp_error($response) && $operation === 'sources-add'
        && in_array(wp_remote_retrieve_response_code($response), [400, 409, 403, 503], true)) {
        $failure = json_decode(wp_remote_retrieve_body($response), true);
        if (is_array($failure) && is_string($failure['error'] ?? null)) {
            $message = sanitize_text_field($failure['error']);
            $message = preg_replace('~[\x00-\x1f\x7f]~', '', $message);
            if ($message !== '' && strlen($message) <= 1000) {
                return new WP_Error('prayer_source_add', $message);
            }
        }
    }
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return new WP_Error('prayer_unavailable', 'Prayer transcripts are temporarily unavailable.');
    }
    return wp_remote_retrieve_body($response);
}

add_action('admin_menu', function () {
    add_menu_page('Prophetic Search Engine', 'Prophetic Search Engine', 'manage_options', 'dhd-prayer-search',
        'dhd_prayer_page', 'dashicons-search', 81);
});

add_action('admin_init', function () {
    if (isset($_GET['page']) && $_GET['page'] === 'dhd-prayer-search') {
        dhd_prayer_authorize();
    }
});

function dhd_prayer_highlight($text, $query, $whole_word = false) {
    $terms = array_values(array_filter(array_map('trim', explode(',', $query)), function ($term) {
        return $term !== '';
    }));
    if (!$terms) {
        return esc_html($text);
    }
    usort($terms, function ($left, $right) { return strlen($right) <=> strlen($left); });
    $pattern = implode('|', array_map(function ($term) use ($whole_word) {
        if (!$whole_word) return preg_quote($term, '~');
        return implode('\\s+', array_map(function ($word) { return preg_quote($word, '~'); }, preg_split('~\s+~u', $term)));
    }, $terms));
    $pattern = $whole_word ? '~(?<![\p{L}\p{M}\p{N}_])(' . $pattern . ')(?![\p{L}\p{M}\p{N}_])~iu' : '~(' . $pattern . ')~iu';
    $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return esc_html($text);
    }
    $html = '';
    foreach ($parts as $index => $part) {
        $escaped = esc_html($part);
        $html .= $index % 2 === 1 ? '<mark style="background-color:#fff1a8;color:#1e1e1e;">' . $escaped . '</mark>' : $escaped;
    }
    return $html;
}

function dhd_prayer_key_in_catalog($key, $bucket) {
    if (!is_string($bucket) || !is_string($key) || $key === ''
        || preg_match('~[\\\\\x00-\x1f\x7f]~', $key)) {
        return false;
    }
    $segments = explode('/', $key);
    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
        }
    }
    foreach (dhd_prayer_catalog() as $source) {
        if ($source['bucket'] !== $bucket || strpos($key, $source['prefix']) !== 0) continue;
        $relative = substr($key, strlen($source['prefix']));
        if ($relative !== '' && ($source['recursive'] || strpos($relative, '/') === false)) return true;
    }
    return false;
}

function dhd_prayer_valid_key($key, $bucket = 'desert-heartdwellers') {
    return is_string($key) && preg_match('~\.(txt|docx)$~iD', $key) === 1
        && dhd_prayer_key_in_catalog($key, $bucket);
}

function dhd_prayer_sort($sort) {
    return in_array($sort, ['newest', 'oldest', 'title', 'hits'], true) ? $sort : 'newest';
}

function dhd_prayer_recorded_date($date, $month = null) {
    $months = ['January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December'];
    if (is_string($date) && preg_match('~^([0-9]{4})-([0-9]{2})-([0-9]{2})$~D', $date, $parts)
        && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
        return $months[(int) $parts[2] - 1] . ' ' . (int) $parts[3] . ', ' . $parts[1];
    }
    if (is_string($month) && preg_match('~^([0-9]{4})-([0-9]{2})$~D', $month, $parts)
        && checkdate((int) $parts[2], 1, (int) $parts[1])) {
        return $months[(int) $parts[2] - 1] . ' ' . $parts[1];
    }
    return 'Unknown';
}

function dhd_prayer_download_name($key, $docx) {
    return sanitize_file_name(preg_replace('~\.(txt|docx)$~iD', '', basename($key)) . ($docx ? '.docx' : '.txt'));
}

function dhd_prayer_valid_playback_url($url, $bucket) {
    if (!is_string($url) || !is_string($bucket) || $bucket === ''
        || preg_match('~[\x00-\x20\x7f\\\\]~', $url)) {
        return false;
    }
    $parts = wp_parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
        return false;
    }
    $decoded_path = rawurldecode($parts['path'] ?? '');
    if (preg_match('~[\x00-\x1f\x7f\\\\]~', $decoded_path)) {
        return false;
    }
    foreach (explode('/', $decoded_path) as $segment) {
        if ($segment === '.' || $segment === '..') {
            return false;
        }
    }
    $host = strtolower($parts['host'] ?? '');
    $s3 = 's3(?:[.-](?:dualstack\.)?[a-z]{2}(?:-gov)?-[a-z]+-[0-9]+)?\.amazonaws\.com';
    if (preg_match('~^' . preg_quote($bucket, '~') . '\.' . $s3 . '$~D', $host)) {
        return strpos($decoded_path, '/') === 0 && dhd_prayer_key_in_catalog(substr($decoded_path, 1), $bucket);
    }
    return preg_match('~^' . $s3 . '$~D', $host) === 1
        && strpos($decoded_path, '/' . $bucket . '/') === 0
        && dhd_prayer_key_in_catalog(substr($decoded_path, strlen($bucket) + 2), $bucket);
}

function dhd_prayer_topic_summary_html($summary) {
    if (!is_array($summary)) {
        return '';
    }
    $status = isset($summary['status']) && is_string($summary['status']) ? $summary['status'] : '';
    if ($status === 'disabled') {
        return '';
    }
    if ($status === 'pending') {
        return '<section class="notice notice-info"><h2>Topic overview</h2><p>Preparing topic overview...</p></section>';
    }
    $text = isset($summary['text']) && is_string($summary['text']) ? trim($summary['text']) : '';
    if ($status === 'no_matches') {
        return '<section class="notice notice-info"><h2>Topic overview</h2><p>No matching transcripts to summarize.</p></section>';
    }
    if ($status !== 'ready' || $text === '') {
        return '<section class="notice notice-info"><h2>Topic overview</h2><p>A topic overview is temporarily unavailable.</p></section>';
    }
    $html = '<section class="notice notice-info"><h2>Topic overview</h2><p>' . esc_html($text) . '</p>';
    $sources = isset($summary['sourceTitles']) && is_array($summary['sourceTitles']) ? $summary['sourceTitles'] : [];
    $sources = array_slice(array_values(array_filter($sources, 'is_string')), 0, 5);
    if ($sources) {
        $html .= '<p><strong>Based on:</strong> ' . esc_html(implode('; ', $sources)) . '</p>';
    }
    return $html . '</section>';
}

function dhd_prayer_rows($results, $query, $whole_word = false) {
    ob_start();
    foreach ($results as $result) :
        if (!is_array($result)) {
            continue;
        }
        $bucket = $result['bucket'] ?? 'desert-heartdwellers';
        $valid_key = dhd_prayer_valid_key($result['key'] ?? null, $bucket);
        $source_label = dhd_prayer_source_label($bucket, $result['key'] ?? null);
        $media_type = $result['mediaType'] ?? null;
        ?>
        <tr>
            <td>
                <?php echo esc_html($result['title']); ?>
                <?php if ($valid_key && in_array($media_type, ['video', 'audio'], true)) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="dhd_prayer_playback">
                        <input type="hidden" name="key" value="<?php echo esc_attr($result['key']); ?>">
                        <input type="hidden" name="bucket" value="<?php echo esc_attr($bucket); ?>">
                        <?php wp_nonce_field('dhd_prayer_playback'); ?>
                        <button type="submit" class="button"><?php echo $media_type === 'video' ? 'Play Video (MP4)' : 'Play Audio (MP3)'; ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($media_type !== 'video' && !empty($result['youtubeURL']) && preg_match('~^https://www\.youtube\.com/watch\?v=[A-Za-z0-9_-]{11}&t=[0-9]+s$~D', $result['youtubeURL'])) : ?>
                    <p><a href="<?php echo esc_url($result['youtubeURL']); ?>" target="_blank" rel="noopener noreferrer">Watch on YouTube</a></p>
                <?php endif; ?>
            </td>
            <td><?php echo esc_html($source_label); ?></td>
            <td><?php echo esc_html(dhd_prayer_recorded_date($result['recordedDate'] ?? null, $result['recordedMonth'] ?? null)); ?></td>
            <td><?php echo isset($result['hits']) && is_int($result['hits']) ? esc_html(number_format_i18n($result['hits'])) : '&mdash;'; ?></td>
            <td><?php echo dhd_prayer_highlight($result['preview'], $query, $whole_word); ?></td>
            <td>
                <?php if ($valid_key) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="dhd_prayer_download">
                    <input type="hidden" name="key" value="<?php echo esc_attr($result['key']); ?>">
                    <input type="hidden" name="bucket" value="<?php echo esc_attr($bucket); ?>">
                    <?php wp_nonce_field('dhd_prayer_download'); ?>
                    <button type="submit" class="button">Download TXT</button>
                    <?php if (!array_key_exists('hasDocx', $result) || $result['hasDocx'] === true) : ?>
                        <button type="submit" class="button" name="format" value="docx">Download DOCX</button>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    endforeach;
    return ob_get_clean();
}

function dhd_prayer_page_number($value) {
    if ((!is_string($value) && !is_int($value)) || !preg_match('~^[1-9][0-9]*$~D', (string) $value)) {
        return false;
    }
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
}

function dhd_prayer_valid_snapshot($value) {
    return is_string($value) && $value !== '' && strlen($value) <= 512
        && !preg_match('~[\x00-\x20\x7f]~', $value);
}

function dhd_prayer_search_results($body) {
    $response = dhd_prayer_request('search', $body);
    if (is_wp_error($response)) {
        return $response;
    }
    $results = json_decode($response, true);
    if (!is_array($results) || !isset($results['results']) || !is_array($results['results'])
        || count($results['results']) > 100 || !isset($results['total']) || !is_int($results['total'])
        || $results['total'] < 0 || ($results['page'] ?? null) !== $body['page']
        || ($results['pageSize'] ?? null) !== 100 || !isset($results['hasMore']) || !is_bool($results['hasMore'])
        || (array_key_exists('wholeWord', $results) && !is_bool($results['wholeWord']))
        || !dhd_prayer_valid_snapshot($results['snapshotId'] ?? null)
        || (isset($body['snapshotId']) && $results['snapshotId'] !== $body['snapshotId'])) {
        return new WP_Error('prayer_response', 'Prayer search returned an invalid response.');
    }
    return $results;
}

function dhd_prayer_page_results() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Administrator access is required.'], 403);
        return;
    }
    dhd_prayer_authorize();
    if (!check_ajax_referer('dhd_prayer_page_results', 'nonce', false)) {
        wp_send_json_error(['message' => 'Security check failed. Reload the search page.'], 403);
        return;
    }
    $query = isset($_POST['query']) && is_string($_POST['query'])
        ? sanitize_text_field(wp_unslash($_POST['query'])) : '';
    $sort = isset($_POST['sort']) && is_string($_POST['sort']) ? wp_unslash($_POST['sort']) : '';
    $page = dhd_prayer_page_number($_POST['page'] ?? null);
    $snapshot = isset($_POST['snapshotId']) && is_string($_POST['snapshotId']) ? wp_unslash($_POST['snapshotId']) : null;
    $whole_word = array_key_exists('wholeWord', $_POST) ? $_POST['wholeWord'] : '0';
    if ($query === '' || strlen($query) > 300 || !in_array($sort, ['newest', 'oldest', 'title', 'hits'], true)
        || !in_array($whole_word, ['0', '1'], true)
        || $page === false || !dhd_prayer_valid_snapshot($snapshot)) {
        wp_send_json_error(['message' => 'Invalid pagination request. Start a new search.'], 400);
        return;
    }
    $sources = isset($_POST['sourcesPresent']) ? dhd_prayer_source_selection($_POST['sources'] ?? []) : null;
    if (isset($_POST['sourcesPresent']) && ($_POST['sourcesPresent'] !== '1' || $sources === false || !$sources)) {
        wp_send_json_error(['message' => 'Select at least one valid source before searching.'], 400);
        return;
    }
    $results = dhd_prayer_search_results([
        'query' => $query, 'sort' => $sort, 'summarize' => false, 'page' => $page, 'snapshotId' => $snapshot,
    ] + ($sources !== null ? ['sources' => $sources] : []) + ($whole_word === '1' ? ['wholeWord' => true] : []));
    if (is_wp_error($results)) {
        wp_send_json_error(['message' => $results->get_error_message() . ' Start a new search to try again.'], 502);
        return;
    }
    wp_send_json_success([
        'rows' => dhd_prayer_rows($results['results'], $query, $results['wholeWord'] ?? false), 'total' => $results['total'],
        'page' => $results['page'], 'hasMore' => $results['hasMore'], 'snapshotId' => $results['snapshotId'],
    ]);
}

add_action('wp_ajax_dhd_prayer_page_results', 'dhd_prayer_page_results');
add_action('wp_ajax_nopriv_dhd_prayer_page_results', 'dhd_prayer_page_results');

function dhd_prayer_builtin_sources() {
    return [
        'prayers' => ['id' => 'prayers', 'label' => 'Come Pray With Me', 'bucket' => 'desert-heartdwellers', 'prefix' => 'come-pray-with-me/', 'recursive' => false],
        'shorts' => ['id' => 'shorts', 'label' => 'Shorts', 'bucket' => 'desert-heartdwellers', 'prefix' => 'Shorts/', 'recursive' => false],
        'videos' => ['id' => 'videos', 'label' => 'YouTube videos', 'bucket' => 'desert-heartdwellers', 'prefix' => 'YT-videos/', 'recursive' => false],
        'heartdweller-videos' => ['id' => 'heartdweller-videos', 'label' => 'Heartdweller videos', 'bucket' => 'heartdweller-videos', 'prefix' => '', 'recursive' => true],
    ];
}

function dhd_prayer_valid_source($source) {
    if (!is_array($source) || !is_string($source['id'] ?? null)
        || (!isset(dhd_prayer_builtin_sources()[$source['id']]) && !preg_match('~^custom-[a-f0-9]{32}$~D', $source['id']))
        || !is_string($source['label'] ?? null) || trim($source['label']) === ''
        || !is_string($source['bucket'] ?? null)
        || !preg_match('~^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$~D', $source['bucket'])
        || strpos($source['bucket'], '..') !== false
        || !is_string($source['prefix'] ?? null) || !is_bool($source['recursive'] ?? null)
        || preg_match('~[\\\\\x00-\x1f\x7f]~', $source['prefix'])) return false;
    if ($source['prefix'] === '') return true;
    if (substr($source['prefix'], -1) !== '/') return false;
    foreach (explode('/', substr($source['prefix'], 0, -1)) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') return false;
    }
    return true;
}

function dhd_prayer_catalog() {
    if (isset($GLOBALS['dhd_prayer_source_catalog'])) return $GLOBALS['dhd_prayer_source_catalog'];
    $response = dhd_prayer_request('sources', []);
    $data = is_wp_error($response) ? null : json_decode($response);
    $catalog = [];
    $valid = is_object($data) && is_array($data->sources ?? null);
    if ($valid) {
        foreach ($data->sources as $record) {
            $source = is_object($record) ? get_object_vars($record) : null;
            if (!dhd_prayer_valid_source($source) || isset($catalog[$source['id']])) {
                $valid = false;
                break;
            }
            $catalog[$source['id']] = $source;
        }
    }
    $GLOBALS['dhd_prayer_catalog_unavailable'] = !$valid;
    $GLOBALS['dhd_prayer_source_catalog'] = $valid ? $catalog : dhd_prayer_builtin_sources();
    return $GLOBALS['dhd_prayer_source_catalog'];
}

function dhd_prayer_sources() {
    return array_map(function ($source) { return $source['label']; }, dhd_prayer_catalog());
}

function dhd_prayer_source_label($bucket, $key) {
    if (!is_string($key)) return '';
    $matched = null;
    foreach (dhd_prayer_catalog() as $source) {
        if ($source['bucket'] !== $bucket || strpos($key, $source['prefix']) !== 0) continue;
        $relative = substr($key, strlen($source['prefix']));
        if ($relative === '' || (!$source['recursive'] && strpos($relative, '/') !== false)) continue;
        if ($matched === null || strlen($source['prefix']) > strlen($matched['prefix'])) $matched = $source;
    }
    return $matched['label'] ?? '';
}

function dhd_prayer_source_selection($value) {
    if (!is_array($value) || array_values($value) !== $value) return false;
    foreach ($value as $source) {
        if (!is_string($source) || !array_key_exists($source, dhd_prayer_sources())) return false;
    }
    return array_values(array_unique($value));
}

function dhd_prayer_saved_sources() {
    $saved = get_user_meta(get_current_user_id(), 'dhd_prayer_sources', true);
    return $saved === '' ? array_keys(dhd_prayer_sources()) : dhd_prayer_source_selection($saved);
}

function dhd_prayer_cursor($value) {
    if ((!is_string($value) && !is_int($value)) || !preg_match('~^(0|[1-9][0-9]*)$~D', (string) $value)) return false;
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 9007199254740991]]);
}

function dhd_prayer_live_valid_status($data, $body) {
    if (!is_array($data) || ($data['jobId'] ?? null) !== $body['jobId']
    || (array_key_exists('wholeWord', $data) && !is_bool($data['wholeWord']))
        || !is_string($data['query'] ?? null) || trim($data['query']) === '' || strlen($data['query']) > 300
        || !in_array($data['state'] ?? null, ['searching', 'complete', 'failed', 'cancelled'], true)
        || !array_key_exists('error', $data) || ($data['error'] !== null && !is_string($data['error']))
        || ($data['cursor'] ?? null) !== $body['cursor'] || ($data['sort'] ?? null) !== $body['sort']
        || !is_array($data['results'] ?? null) || array_values($data['results']) !== $data['results']
        || count($data['results']) > 100 || !is_int($data['nextCursor'] ?? null)
        || $data['nextCursor'] !== $body['cursor'] + count($data['results'])
        || !is_int($data['total'] ?? null) || $data['total'] < $data['nextCursor']
        || !is_int($data['indexed'] ?? null) || $data['indexed'] < 0
        || !is_bool($data['hasMore'] ?? null) || $data['hasMore'] !== ($data['nextCursor'] < $data['total'])
        || !is_array($data['warnings'] ?? null) || array_values($data['warnings']) !== $data['warnings']
        || !is_array($data['summary'] ?? null)
        || !in_array($data['summary']['status'] ?? null, ['pending', 'disabled', 'ready', 'unavailable', 'no_matches'], true)
        || !array_key_exists('text', $data['summary'])
        || ($data['summary']['text'] !== null && !is_string($data['summary']['text']))
        || !is_array($data['summary']['sourceTitles'] ?? null)
        || ($body['sort'] !== 'found' && $data['state'] !== 'complete')) return false;
    foreach (array_merge($data['warnings'], $data['summary']['sourceTitles']) as $text) {
        if (!is_string($text)) return false;
    }
    foreach ($data['results'] as $row) {
        if (!is_array($row) || !is_string($row['title'] ?? null) || !is_string($row['preview'] ?? null)
            || !is_string($row['key'] ?? null) || !is_string($row['bucket'] ?? null)
            || !dhd_prayer_valid_key($row['key'], $row['bucket'])) return false;
        foreach (['youtubeURL', 'recordedDate', 'recordedMonth', 'mediaType'] as $field) {
            if (isset($row[$field]) && !is_string($row[$field])) return false;
        }
        if (isset($row['hasDocx']) && !is_bool($row['hasDocx'])) return false;
        if (isset($row['hits']) && (!is_int($row['hits']) || $row['hits'] < 0)) return false;
    }
    return true;
}

function dhd_prayer_live() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Administrator access is required.'], 403);
        return;
    }
    dhd_prayer_authorize();
    if (!check_ajax_referer('dhd_prayer_live', 'nonce', false)) {
        wp_send_json_error(['message' => 'Security check failed. Reload the search page.'], 403);
        return;
    }
    $operation = $_POST['operation'] ?? null;
    $body = ['owner' => (string) get_current_user_id()];
    $explicit_sort = $_POST['explicitSort'] ?? '0';
    if (!in_array($operation, ['start', 'status', 'cancel'], true) || !in_array($explicit_sort, ['0', '1'], true)) {
        wp_send_json_error(['message' => 'Invalid live search request.'], 400);
        return;
    }
    if ($operation === 'start') {
        $query = is_string($_POST['query'] ?? null) ? sanitize_text_field(wp_unslash($_POST['query'])) : '';
        $sources = dhd_prayer_source_selection($_POST['sources'] ?? (($_POST['sourcesPresent'] ?? null) === '1' ? [] : null));
        $summary = $_POST['summarize'] ?? null;
        $whole_word = array_key_exists('wholeWord', $_POST) ? $_POST['wholeWord'] : '0';
        if ($query === '' || strlen($query) > 300 || $sources === false || !in_array($summary, ['0', '1'], true)
            || !in_array($whole_word, ['0', '1'], true)) {
            wp_send_json_error(['message' => 'Enter a query of 1 to 300 characters and valid search settings.'], 400);
            return;
        }
        update_user_meta(get_current_user_id(), 'dhd_prayer_sources', $sources);
        update_user_meta(get_current_user_id(), 'dhd_prayer_summary_enabled', $summary);
        update_user_meta(get_current_user_id(), 'dhd_prayer_whole_word', $whole_word);
        update_user_meta(get_current_user_id(), 'dhd_prayer_query', $query);
        if (!$sources) {
            wp_send_json_error(['message' => 'Select at least one source before searching.'], 400);
            return;
        }
        $body += ['query' => $query, 'sources' => $sources, 'summarize' => $summary === '1'];
        if ($whole_word === '1') $body['wholeWord'] = true;
    } else {
        $job = $_POST['jobId'] ?? null;
        if (!is_string($job) || !preg_match('~^[a-f0-9]{32}$~D', $job)) {
            wp_send_json_error(['message' => 'Invalid search job. Start a new search.'], 400);
            return;
        }
        $body['jobId'] = $job;
        if ($operation === 'status') {
            $cursor = dhd_prayer_cursor($_POST['cursor'] ?? null);
            $sort = $_POST['sort'] ?? null;
            if ($cursor === false || !in_array($sort, ['found', 'newest', 'oldest', 'title', 'hits'], true)) {
                wp_send_json_error(['message' => 'Invalid search cursor or sort.'], 400);
                return;
            }
            $body += ['cursor' => $cursor, 'sort' => $sort];
        }
    }
    $response = dhd_prayer_request('search-' . $operation, $body);
    $data = is_wp_error($response) ? null : json_decode($response, true);
    $valid = is_array($data);
    if ($operation === 'start') $valid = $valid && is_string($data['jobId'] ?? null) && preg_match('~^[a-f0-9]{32}$~D', $data['jobId']);
    elseif ($operation === 'cancel') $valid = $valid && ($data['cancelled'] ?? null) === true;
    else $valid = dhd_prayer_live_valid_status($data, $body);
    if (!$valid) {
        wp_send_json_error(['message' => 'Search is unavailable or expired. Start a new search to try again.'], 502);
        return;
    }
    if ($operation === 'status') {
        if ($explicit_sort === '1' && $body['sort'] !== 'found' && $data['state'] === 'complete') {
            update_user_meta(get_current_user_id(), 'dhd_prayer_sort', $body['sort']);
        }
        $data['wholeWord'] = $data['wholeWord'] ?? false;
        $data['rows'] = dhd_prayer_rows($data['results'], $data['query'], $data['wholeWord']);
        $data['summaryHtml'] = dhd_prayer_topic_summary_html($data['summary']);
        unset($data['results']);
    }
    wp_send_json_success($data);
}

add_action('wp_ajax_dhd_prayer_live', 'dhd_prayer_live');
add_action('wp_ajax_nopriv_dhd_prayer_live', 'dhd_prayer_live');

function dhd_prayer_page() {
    dhd_prayer_authorize();
    $adding_source = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['prayer_add_source']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_admin_referer($adding_source ? 'dhd_prayer_add_source' : 'dhd_prayer_search');
    }
    dhd_prayer_catalog();
    $saved_query = get_user_meta(get_current_user_id(), 'dhd_prayer_query', true);
    $query = is_string($saved_query) ? $saved_query : '';
    $results = null;
    $error = '';
    $summary_setting = get_user_meta(get_current_user_id(), 'dhd_prayer_summary_enabled', true);
    $summary_enabled = $summary_setting === '1';
    $whole_word = get_user_meta(get_current_user_id(), 'dhd_prayer_whole_word', true) === '1';
    $sources = dhd_prayer_saved_sources();
    if ($sources === false) $sources = [];
    $sort = dhd_prayer_sort(get_user_meta(get_current_user_id(), 'dhd_prayer_sort', true));
    $source_label = '';
    $source_path = '';
    $source_recursive = false;
    $source_error = '';
    $source_added = false;
    if ($adding_source) {
        $source_label = is_string($_POST['prayer_source_label'] ?? null) ? wp_unslash($_POST['prayer_source_label']) : '';
        $source_path = is_string($_POST['prayer_source_path'] ?? null) ? wp_unslash($_POST['prayer_source_path']) : '';
        $source_recursive = ($_POST['prayer_source_recursive'] ?? '') === '1';
        $valid_path = preg_match('~^s3://([^/]+)(?:/([^?#]*))?$~D', trim($source_path), $source_parts);
        $source_prefix = $source_parts[2] ?? '';
        if ($source_prefix !== '' && substr($source_prefix, -1) !== '/') $source_prefix .= '/';
        if (($_POST['prayer_add_source'] ?? null) !== '1' || trim($source_label) === ''
            || !$valid_path
            || !dhd_prayer_valid_source(['id' => 'custom-' . str_repeat('0', 32), 'label' => $source_label,
                'bucket' => $source_parts[1], 'prefix' => $source_prefix, 'recursive' => $source_recursive])
            || !in_array($_POST['prayer_source_recursive'] ?? '0', ['0', '1'], true)) {
            $source_error = 'Enter a label and a valid S3 path such as s3://bucket/prefix/.';
        } else {
            $response = dhd_prayer_request('sources-add', ['label' => trim($source_label),
                'path' => trim($source_path), 'recursive' => $source_recursive]);
            $data = is_wp_error($response) ? null : json_decode($response, true);
            $source = is_array($data) ? ($data['source'] ?? null) : null;
            if (is_wp_error($response)) {
                $source_error = $response->get_error_message();
            } elseif (!dhd_prayer_valid_source($source) || !preg_match('~^custom-[a-f0-9]{32}$~D', $source['id'])) {
                $source_error = 'Adding the source returned an invalid response. Reload the page before trying again.';
            } else {
                $GLOBALS['dhd_prayer_source_catalog'][$source['id']] = $source;
                $stored_selection = get_user_meta(get_current_user_id(), 'dhd_prayer_sources', true);
                $saved_selection = is_array($stored_selection) ? array_values(array_filter($stored_selection, function ($id) {
                    return is_string($id) && (isset(dhd_prayer_builtin_sources()[$id]) || preg_match('~^custom-[a-f0-9]{32}$~D', $id));
                })) : $sources;
                $saved_selection = array_values(array_unique(array_merge($saved_selection, [$source['id']])));
                update_user_meta(get_current_user_id(), 'dhd_prayer_sources', $saved_selection);
                $sources = array_values(array_intersect($saved_selection, array_keys(dhd_prayer_sources())));
                $source_added = true;
                $source_label = '';
                $source_path = '';
                $source_recursive = false;
            }
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $whole_word_setting = array_key_exists('prayer_whole_word', $_POST) ? $_POST['prayer_whole_word'] : '0';
        $whole_word = $whole_word_setting === '1';
        $summary_enabled = isset($_POST['prayer_summary_enabled'])
            && is_string($_POST['prayer_summary_enabled'])
            && sanitize_text_field(wp_unslash($_POST['prayer_summary_enabled'])) === '1';
        update_user_meta(get_current_user_id(), 'dhd_prayer_summary_enabled', $summary_enabled ? '1' : '0');
        $sort = dhd_prayer_sort(isset($_POST['prayer_sort']) && is_string($_POST['prayer_sort'])
            ? wp_unslash($_POST['prayer_sort']) : 'newest');
        if (isset($_POST['prayer_sort'])) update_user_meta(get_current_user_id(), 'dhd_prayer_sort', $sort);
        $raw_query = isset($_POST['prayer_query']) && is_string($_POST['prayer_query']) ? $_POST['prayer_query'] : '';
        $query = sanitize_text_field(wp_unslash($raw_query));
        update_user_meta(get_current_user_id(), 'dhd_prayer_query', $query);
        $source_posted = isset($_POST['prayer_sources_present']);
        if ($source_posted) {
            $sources = $_POST['prayer_sources_present'] === '1' ? dhd_prayer_source_selection($_POST['prayer_sources'] ?? []) : false;
            if ($sources !== false) update_user_meta(get_current_user_id(), 'dhd_prayer_sources', $sources);
        }
        $page = dhd_prayer_page_number($_POST['prayer_page'] ?? '1');
        $snapshot = isset($_POST['prayer_snapshot_id']) && is_string($_POST['prayer_snapshot_id'])
            ? wp_unslash($_POST['prayer_snapshot_id']) : null;
        if (in_array($whole_word_setting, ['0', '1'], true) && $query !== '' && strlen($query) <= 300
            && $sources !== false && $page === 1 && !array_key_exists('prayer_snapshot_id', $_POST)) {
            update_user_meta(get_current_user_id(), 'dhd_prayer_whole_word', $whole_word_setting);
        }
        if (!in_array($whole_word_setting, ['0', '1'], true)) {
            $error = 'Invalid search settings.';
        } elseif ($sources === false || !$sources) {
            $error = 'Select at least one valid source before searching.';
            if ($sources === false) $sources = [];
        } elseif ($query === '' || strlen($query) > 300) {
            $error = 'Enter a search query of 1 to 300 characters.';
        } elseif ($page === false || (isset($_POST['prayer_snapshot_id']) && !dhd_prayer_valid_snapshot($snapshot))
            || ($page > 1 && $snapshot === null)) {
            $error = 'Invalid pagination request. Start a new search.';
        } else {
            $body = ['query' => $query, 'summarize' => $summary_enabled, 'sort' => $sort, 'page' => $page];
            if ($whole_word) $body['wholeWord'] = true;
            if ($source_posted) $body['sources'] = $sources;
            if ($snapshot !== null) {
                $body['snapshotId'] = $snapshot;
            }
            $results = dhd_prayer_search_results($body);
            if (is_wp_error($results)) {
                $error = $results->get_error_message();
                $results = null;
            }
        }
    }
    ?>
    <div class="wrap">
        <h1>Prophetic Search Engine</h1>
        <style>
            .dhd-prayer-summary-toggle{display:inline-flex;align-items:center;gap:9px;margin:10px 12px 0 0;vertical-align:middle;cursor:pointer}
            .dhd-prayer-summary-toggle input{position:absolute;opacity:0;width:1px;height:1px}
            .dhd-prayer-summary-track{position:relative;width:38px;height:22px;border-radius:11px;background:#787c82;transition:background .15s}
            .dhd-prayer-summary-track:after{content:"";position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:#fff;transition:transform .15s}
            .dhd-prayer-summary-toggle input:checked + .dhd-prayer-summary-track{background:#2271b1}
            .dhd-prayer-summary-toggle input:checked + .dhd-prayer-summary-track:after{transform:translateX(16px)}
            .dhd-prayer-summary-toggle input:focus-visible + .dhd-prayer-summary-track{outline:2px solid #1d2327;outline-offset:2px}
            .dhd-prayer-table-scroll{max-width:100%;overflow-x:auto}
            .dhd-prayer-table-scroll table{min-width:920px}
            .dhd-prayer-table-scroll .button{white-space:nowrap}
        </style>
        <form id="dhd-prayer-search-form" method="post" action="<?php echo esc_url(admin_url('admin.php?page=dhd-prayer-search')); ?>">
            <?php wp_nonce_field('dhd_prayer_search'); ?>
            <label class="screen-reader-text" for="prayer-query">Prophetic Search Engine query</label>
            <input type="search" id="prayer-query" name="prayer_query" value="<?php echo esc_attr($query); ?>" maxlength="300" class="regular-text" required>
            <label for="prayer-sort">Sort by</label>
            <select id="prayer-sort" name="prayer_sort">
                <option value="newest" <?php selected($sort, 'newest'); ?>>Recorded On: newest first</option>
                <option value="oldest" <?php selected($sort, 'oldest'); ?>>Recorded On: oldest first</option>
                <option value="title" <?php selected($sort, 'title'); ?>>Title A-Z</option>
                <option value="hits" <?php selected($sort, 'hits'); ?>>Hits: most first</option>
            </select>
            <label class="dhd-prayer-summary-toggle">
                <input type="checkbox" name="prayer_summary_enabled" value="1" role="switch" aria-label="AI-generated topic overview" <?php checked($summary_enabled); ?>>
                <span class="dhd-prayer-summary-track" aria-hidden="true"></span>
                <span>AI summary</span>
            </label>
            <label><input type="checkbox" name="prayer_whole_word" value="1" <?php checked($whole_word); ?>> Whole word or phrase only</label>
            <?php submit_button('Search', 'primary', 'submit', false); ?>
            <fieldset style="margin:12px 0;display:flex;flex-wrap:wrap;gap:12px;align-items:center;">
                <legend>Sources</legend>
                <input type="hidden" name="prayer_sources_present" value="1">
                <?php foreach (dhd_prayer_sources() as $source_id => $catalog_label) : ?>
                    <label><input type="checkbox" name="prayer_sources[]" value="<?php echo esc_attr($source_id); ?>" <?php checked(in_array($source_id, $sources, true)); ?>> <?php echo esc_html($catalog_label); ?></label>
                <?php endforeach; ?>
                <button type="button" class="button" id="dhd-prayer-all"><span class="dashicons dashicons-yes" aria-hidden="true"></span> All</button>
                <button type="button" class="button" id="dhd-prayer-none"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span> None</button>
            </fieldset>
        </form>
        <details id="dhd-prayer-add-source" <?php echo $source_error !== '' ? 'open' : ''; ?>>
            <summary>Add S3 source</summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=dhd-prayer-search')); ?>">
                <?php wp_nonce_field('dhd_prayer_add_source'); ?>
                <input type="hidden" name="prayer_add_source" value="1">
                <p><label for="prayer-source-label">Label</label><br>
                    <input id="prayer-source-label" name="prayer_source_label" type="text" class="regular-text" value="<?php echo esc_attr($source_label); ?>" required></p>
                <p><label for="prayer-source-path">S3 path</label><br>
                    <input id="prayer-source-path" name="prayer_source_path" type="text" class="regular-text" placeholder="s3://bucket/prefix/" value="<?php echo esc_attr($source_path); ?>" required></p>
                <p><label><input name="prayer_source_recursive" type="checkbox" value="1" <?php checked($source_recursive); ?>> Include subfolders</label></p>
                <button type="submit" class="button"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> Add source</button>
            </form>
        </details>
        <?php if (!empty($GLOBALS['dhd_prayer_catalog_unavailable'])) : ?>
            <div class="notice notice-warning"><p>Source catalog unavailable. Only built-in sources and sources just added on this page are available; reload to retry.</p></div>
        <?php endif; ?>
        <?php if ($source_error !== '') : ?>
            <div class="notice notice-error" role="alert"><p><?php echo esc_html($source_error); ?></p></div>
        <?php elseif ($source_added) : ?>
            <div class="notice notice-success"><p>S3 source added and selected.</p></div>
        <?php endif; ?>
        <?php if ($error !== '') : ?>
            <div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div>
        <?php endif; ?>
        <?php if (is_array($results)) : ?>
            <div id="dhd-prayer-fallback">
            <p><?php echo esc_html((string) ($results['total'] ?? 0)); ?> matching transcripts;
                <?php echo esc_html((string) ($results['indexed'] ?? 0)); ?> indexed</p>
            <?php foreach (is_array($results['warnings'] ?? null) ? $results['warnings'] : [] as $warning) : ?>
                <?php if (is_string($warning)) : ?>
                    <div class="notice notice-warning"><p><?php echo esc_html($warning); ?></p></div>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php echo dhd_prayer_topic_summary_html($results['summary'] ?? null); ?>
            <div id="dhd-prayer-results">
            <p id="dhd-prayer-range" role="status" aria-live="polite"><?php
                $start = $results['total'] > 0 ? ($results['page'] - 1) * 100 + 1 : 0;
                $end = min($results['page'] * 100, $results['total']);
                echo esc_html('Showing ' . $start . '-' . $end . ' of ' . $results['total'] . ' matching transcripts');
            ?></p>
            <table class="widefat striped">
                <thead><tr><th>Transcript</th><th>Source</th><th>Recorded On</th><th>Hits</th><th>Matching Passage</th><th>Download</th></tr></thead>
                <tbody id="dhd-prayer-rows">
                <?php echo dhd_prayer_rows($results['results'], $query, $results['wholeWord'] ?? false); ?>
                </tbody>
            </table>
            <p id="dhd-prayer-page-position" role="status"><?php echo esc_html('Page ' . $results['page'] . ' of ' . max(1, (int) ceil($results['total'] / 100))); ?></p>
            <nav aria-label="Transcript results pages" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:12px;">
                <?php
                $total_pages = max(1, (int) ceil($results['total'] / 100));
                $group_start = (int) floor(($results['page'] - 1) / 5) * 5 + 1;
                foreach (['previous' => 'Previous', '0' => '', '1' => '', '2' => '', '3' => '', '4' => '', 'next' => 'Next'] as $direction => $label) :
                    $numbered = $label === '';
                    $target = $numbered ? $group_start + (int) $direction : $results['page'] + ($direction === 'next' ? 1 : -1);
                    $is_current = $numbered && $target === $results['page'];
                    ?>
                    <form method="post" data-direction="<?php echo esc_attr((string) $direction); ?>" <?php echo $numbered && $target > $total_pages ? 'hidden' : ''; ?> action="<?php echo esc_url(admin_url('admin.php?page=dhd-prayer-search')); ?>">
                        <?php wp_nonce_field('dhd_prayer_search'); ?>
                        <input type="hidden" name="prayer_query" value="<?php echo esc_attr($query); ?>">
                        <input type="hidden" name="prayer_sort" value="<?php echo esc_attr($sort); ?>">
                        <input type="hidden" name="prayer_summary_enabled" value="<?php echo $summary_enabled ? '1' : '0'; ?>">
                        <input type="hidden" name="prayer_snapshot_id" value="<?php echo esc_attr($results['snapshotId']); ?>">
                        <input type="hidden" name="prayer_whole_word" value="<?php echo !empty($results['wholeWord']) ? '1' : '0'; ?>">
                        <input type="hidden" name="prayer_page" value="<?php echo esc_attr((string) $target); ?>">
                        <input type="hidden" name="prayer_sources_present" value="1">
                        <?php foreach ($sources as $source_id) : ?>
                            <input type="hidden" name="prayer_sources[]" value="<?php echo esc_attr($source_id); ?>">
                        <?php endforeach; ?>
                        <button type="submit" class="button<?php echo $is_current ? ' button-primary' : ''; ?>" <?php echo $is_current ? 'aria-current="page"' : ''; ?> <?php echo ($target < 1 || $target > $total_pages || $is_current) ? 'disabled' : ''; ?>><?php echo esc_html($numbered ? (string) $target : $label); ?></button>
                    </form>
                <?php endforeach; ?>
            </nav>
            <p id="dhd-prayer-page-error" role="alert" style="color:#b32d2e;"></p>
            </div>
            <script>
            (() => {
                if (!window.fetch || !window.Map || !window.URLSearchParams) return;
                const config = <?php echo wp_json_encode([
                    'url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('dhd_prayer_page_results'),
                    'query' => $query, 'sort' => $sort, 'snapshotId' => $results['snapshotId'],
                    'page' => $results['page'], 'total' => $results['total'], 'hasMore' => $results['hasMore'],
                    'sources' => $sources,
                    'wholeWord' => $results['wholeWord'] ?? false,
                ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
                const root = document.getElementById('dhd-prayer-results');
                const tbody = root.querySelector('#dhd-prayer-rows');
                const range = root.querySelector('#dhd-prayer-range');
                const error = root.querySelector('#dhd-prayer-page-error');
                const position = root.querySelector('#dhd-prayer-page-position');
                const forms = [...root.querySelectorAll('form[data-direction]')];
                const pages = new Map([[config.page, {...config, rows: tbody.innerHTML}]]);
                const requests = new Map();
                let current = config.page;
                let displayed = pages.get(current);
                let generation = 0;
                let pending = false;
                let active = true;
                function controls() {
                    if (!active) {
                        forms.forEach(form => { form.querySelector('button').disabled = true; });
                        tbody.setAttribute('aria-busy', 'false');
                        return;
                    }
                    const data = pages.get(current);
                    const totalPages = Math.max(1, Math.ceil(data.total / 100));
                    const groupStart = Math.floor((current - 1) / 5) * 5 + 1;
                    position.textContent = `Page ${current} of ${totalPages}`;
                    forms.forEach(form => {
                        const direction = form.dataset.direction;
                        const numbered = direction !== 'previous' && direction !== 'next';
                        const target = numbered ? groupStart + Number(direction) : current + (direction === 'next' ? 1 : -1);
                        const button = form.querySelector('button');
                        form.hidden = numbered && target > totalPages;
                        form.elements.prayer_page.value = target;
                        if (numbered) button.textContent = String(target);
                        button.classList.toggle('button-primary', numbered && target === current);
                        if (numbered && target === current) button.setAttribute('aria-current', 'page');
                        else button.removeAttribute('aria-current');
                        button.disabled = pending || !active || target < 1 || target > totalPages || target === current;
                    });
                    tbody.setAttribute('aria-busy', pending ? 'true' : 'false');
                }
                function load(target) {
                    if (pages.has(target)) return Promise.resolve(pages.get(target));
                    if (requests.has(target)) return requests.get(target);
                    const requestGeneration = generation;
                    const body = new URLSearchParams({action: 'dhd_prayer_page_results', nonce: config.nonce,
                        query: config.query, sort: config.sort, page: String(target), snapshotId: config.snapshotId});
                    body.set('sourcesPresent', '1');
                    body.set('wholeWord', config.wholeWord ? '1' : '0');
                    config.sources.forEach(source => body.append('sources[]', source));
                    const request = fetch(config.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store', body})
                        .then(async response => {
                            const payload = await response.json();
                            if (!response.ok || !payload.success) {
                                throw new Error(payload.data && payload.data.message || 'Unable to load results. Please try again.');
                            }
                            const data = payload.data;
                            if (!data || data.page !== target || data.snapshotId !== config.snapshotId
                                || typeof data.rows !== 'string' || !Number.isInteger(data.total) || data.total < 0
                                || typeof data.hasMore !== 'boolean') {
                                throw new Error('Invalid page response. Start a new search.');
                            }
                            if (active && generation === requestGeneration) pages.set(target, data);
                            return data;
                        }).finally(() => {
                            if (requests.get(target) === request) requests.delete(target);
                        });
                    requests.set(target, request);
                    return request;
                }
                function preload() {
                    if (active && pages.get(current).hasMore) load(current + 1).catch(() => {});
                }
                forms.forEach(form => form.addEventListener('submit', async event => {
                    event.preventDefault();
                    const target = Number(form.elements.prayer_page.value);
                    if (!active || pending || target < 1 || target > Math.ceil(pages.get(current).total / 100) || target === current) return;
                    const origin = current;
                    const navigationGeneration = generation;
                    pending = true;
                    error.textContent = '';
                    controls();
                    try {
                        const data = await load(target);
                        if (!active || generation !== navigationGeneration || current !== origin) return;
                        current = target;
                        displayed = data;
                        tbody.innerHTML = data.rows;
                        const start = data.total ? (current - 1) * 100 + 1 : 0;
                        range.textContent = `Showing ${start}-${Math.min(current * 100, data.total)} of ${data.total} matching transcripts`;
                        preload();
                    } catch (failure) {
                        if (active && generation === navigationGeneration && current === origin) {
                            error.textContent = failure.message || 'Unable to load results. Please try again.';
                        }
                    } finally {
                        if (active && generation === navigationGeneration) pending = false;
                        controls();
                    }
                }));
                document.getElementById('dhd-prayer-search-form').addEventListener('submit', () => {
                    active = false;
                    generation++;
                    pages.clear();
                    requests.clear();
                    forms.forEach(form => { form.querySelector('button').disabled = true; });
                });
                window.addEventListener('pagehide', () => { active = false; generation++; });
                window.addEventListener('pageshow', event => {
                    if (!event.persisted) return;
                    generation++;
                    active = true;
                    pending = false;
                    requests.clear();
                    pages.clear();
                    pages.set(current, displayed);
                    controls();
                    preload();
                });
                controls();
                preload();
            })();
            </script>
            </div>
        <?php endif; ?>
        <div id="dhd-prayer-live-results" hidden>
            <p id="dhd-prayer-live-progress" role="status" aria-live="polite"></p>
            <button type="button" class="button" id="dhd-prayer-cancel"><span class="dashicons dashicons-no" aria-hidden="true"></span> Cancel</button>
            <p id="dhd-prayer-live-error" role="alert"></p>
            <div id="dhd-prayer-live-warnings"></div>
            <div id="dhd-prayer-live-summary"></div>
            <div class="dhd-prayer-table-scroll" role="region" aria-label="Matching transcripts" tabindex="0">
            <table class="widefat striped"><thead><tr><th>Transcript</th><th>Source</th><th>Recorded On</th><th>Hits</th><th>Matching Passage</th><th>Download</th></tr></thead>
                <tbody id="dhd-prayer-live-rows"></tbody>
            </table>
            </div>
        </div>
        <script id="dhd-prayer-live-controller">
        (() => {
            if (!window.fetch || !window.AbortController || !window.URLSearchParams) return;
            const liveConfig = <?php echo wp_json_encode(['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('dhd_prayer_live')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const form = document.getElementById('dhd-prayer-search-form');
            const sort = document.getElementById('prayer-sort');
            const root = document.getElementById('dhd-prayer-live-results');
            const rows = document.getElementById('dhd-prayer-live-rows');
            const progress = document.getElementById('dhd-prayer-live-progress');
            const error = document.getElementById('dhd-prayer-live-error');
            const warnings = document.getElementById('dhd-prayer-live-warnings');
            const summary = document.getElementById('dhd-prayer-live-summary');
            const cancelButton = document.getElementById('dhd-prayer-cancel');
            const sourceInputs = [...form.querySelectorAll('input[name="prayer_sources[]"]')];
            const foundOption = document.createElement('option');
            foundOption.value = 'found';
            foundOption.textContent = 'Found order';
            sort.prepend(foundOption);
            sort.value = 'found';
            sort.disabled = true;
            let generation = 0;
            let job = null;
            let controller = null;
            let timer = null;
            let complete = false;
            let summaryPending = false;
            let stopped = false;
            let sorting = false;
            let cursor = 0;
            let view = 'found';
            let buffered = '';
            let retries = 0;
            async function request(operation, fields, signal, keepalive = false) {
                const body = new URLSearchParams({action: 'dhd_prayer_live', nonce: liveConfig.nonce, operation});
                Object.entries(fields).forEach(([name, value]) => {
                    if (Array.isArray(value)) value.forEach(item => body.append(`${name}[]`, item));
                    else body.set(name, String(value));
                });
                const response = await fetch(liveConfig.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store', body, signal, keepalive});
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    const failure = new Error(payload.data && payload.data.message || 'Search is unavailable. Try again.');
                    failure.retryable = response.status >= 500;
                    throw failure;
                }
                return payload.data;
            }
            function cancelJob(jobId) {
                if (jobId) request('cancel', {jobId}, undefined, true).catch(() => {});
            }
            function invalidate() {
                generation++;
                clearTimeout(timer);
                if (controller) controller.abort();
                controller = null;
            }
            function fail(message) {
                error.textContent = message;
                progress.textContent = complete ? 'Results retained.' : 'Search incomplete. Partial results retained.';
                sort.disabled = !complete;
                sorting = false;
                sort.value = view;
                cancelButton.hidden = true;
                rows.setAttribute('aria-busy', 'false');
            }
            async function poll(epoch, targetSort, explicit = false) {
                if (generation !== epoch || !job || stopped) return;
                controller = new AbortController();
                try {
                    const data = await request('status', {jobId: job, cursor, sort: targetSort, explicitSort: explicit ? '1' : '0'}, controller.signal);
                    if (generation !== epoch || stopped) return;
                    if (data.jobId !== job || data.cursor !== cursor || data.sort !== targetSort || typeof data.rows !== 'string'
                        || !Number.isSafeInteger(data.nextCursor) || data.nextCursor < cursor
                        || !Number.isSafeInteger(data.total) || data.total < data.nextCursor || typeof data.hasMore !== 'boolean') {
                        throw new Error('Invalid search response. Start a new search.');
                    }
                    retries = 0;
                    cursor = data.nextCursor;
                    if (sorting) buffered += data.rows;
                    else rows.insertAdjacentHTML('beforeend', data.rows);
                    warnings.replaceChildren();
                    data.warnings.forEach(text => {
                        const notice = document.createElement('div');
                        notice.className = 'notice notice-warning';
                        const paragraph = document.createElement('p');
                        paragraph.textContent = text;
                        notice.append(paragraph);
                        warnings.append(notice);
                    });
                    summary.innerHTML = data.summaryHtml;
                    summaryPending = data.summary.status === 'pending';
                    if (data.state === 'failed' || data.state === 'cancelled') {
                        fail(data.error || 'Search stopped before completion.');
                        return;
                    }
                    const drained = data.state === 'complete' && !data.hasMore;
                    if (drained) {
                        if (sorting) {
                            rows.innerHTML = buffered;
                            buffered = '';
                            sorting = false;
                        }
                        complete = true;
                        view = targetSort;
                        sort.value = view;
                        sort.disabled = false;
                    }
                    progress.textContent = drained ? `${data.total} matching transcripts; ${data.indexed} indexed`
                        : `${cursor} of ${data.total} matches found so far; ${data.indexed} indexed`;
                    rows.setAttribute('aria-busy', drained ? 'false' : 'true');
                    cancelButton.hidden = drained;
                    if (!drained || data.summary.status === 'pending') {
                        timer = setTimeout(() => poll(epoch, targetSort), data.hasMore ? 0 : 400);
                    }
                } catch (failure) {
                    if (generation !== epoch || stopped || failure.name === 'AbortError') return;
                    if (failure.retryable !== false && retries < 3) {
                        retries++;
                        timer = setTimeout(() => poll(epoch, targetSort, explicit), 400 * (2 ** retries));
                    } else fail(failure.message);
                }
            }
            form.addEventListener('submit', async event => {
                event.preventDefault();
                invalidate();
                cancelJob(job);
                job = null;
                complete = false;
                summaryPending = false;
                stopped = false;
                sorting = false;
                buffered = '';
                cursor = 0;
                view = 'found';
                retries = 0;
                sort.value = 'found';
                sort.disabled = true;
                root.hidden = false;
                const fallback = document.getElementById('dhd-prayer-fallback');
                if (fallback) fallback.hidden = true;
                rows.replaceChildren();
                warnings.replaceChildren();
                summary.replaceChildren();
                error.textContent = '';
                progress.textContent = 'Searching...';
                cancelButton.hidden = false;
                const epoch = generation;
                try {
                    const data = await request('start', {query: form.elements.prayer_query.value,
                        sourcesPresent: '1', sources: sourceInputs.filter(input => input.checked).map(input => input.value),
                        summarize: form.elements.prayer_summary_enabled.checked ? '1' : '0',
                        wholeWord: form.elements.prayer_whole_word.checked ? '1' : '0'}, undefined, true);
                    if (generation !== epoch || stopped) { cancelJob(data.jobId); return; }
                    job = data.jobId;
                    poll(epoch, 'found');
                } catch (failure) {
                    if (generation === epoch && failure.name !== 'AbortError') fail(failure.message);
                }
            });
            sort.addEventListener('change', () => {
                if (!complete || sorting || !job || stopped) return;
                const selectedSort = sort.value;
                invalidate();
                sorting = true;
                buffered = '';
                cursor = 0;
                retries = 0;
                sort.disabled = true;
                error.textContent = '';
                progress.textContent = 'Sorting...';
                poll(generation, selectedSort, true);
            });
            document.getElementById('dhd-prayer-all').addEventListener('click', () => sourceInputs.forEach(input => { input.checked = true; }));
            document.getElementById('dhd-prayer-none').addEventListener('click', () => sourceInputs.forEach(input => { input.checked = false; }));
            cancelButton.addEventListener('click', () => {
                invalidate();
                cancelJob(job);
                stopped = true;
                fail('Search cancelled.');
            });
            window.addEventListener('pagehide', () => {
                invalidate();
                if (!complete) cancelJob(job);
                sorting = false;
                buffered = '';
                sort.value = view;
                sort.disabled = !complete;
                rows.setAttribute('aria-busy', 'false');
                stopped = true;
            });
            window.addEventListener('pageshow', event => {
                if (!event.persisted) return;
                stopped = false;
                if (job && !complete) fail('Search interrupted. Start a new search.');
                else if (job && summaryPending) poll(generation, view);
            });
        })();
        </script>
    </div>
    <?php
}

function dhd_prayer_download() {
    dhd_prayer_authorize();
    check_admin_referer('dhd_prayer_download');
    $key = isset($_POST['key']) && is_string($_POST['key']) ? wp_unslash($_POST['key']) : '';
    $bucket = isset($_POST['bucket']) ? (is_string($_POST['bucket']) ? wp_unslash($_POST['bucket']) : '') : 'desert-heartdwellers';
    if (!dhd_prayer_valid_key($key, $bucket)) {
        wp_die('Invalid transcript.', 'Invalid request', ['response' => 400]);
    }
    $docx = isset($_POST['format']) && $_POST['format'] === 'docx';
    $text = dhd_prayer_request($docx ? 'download-docx' : 'download', ['key' => $key, 'bucket' => $bucket]);
    if (is_wp_error($text)) {
        wp_die(esc_html($text->get_error_message()), 'Unavailable', ['response' => 502]);
    }
    header('Content-Type: ' . ($docx ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'text/plain; charset=utf-8'));
    $name = dhd_prayer_download_name($key, $docx);
    header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '"');
    echo $text;
    exit;
}

add_action('admin_post_dhd_prayer_download', 'dhd_prayer_download');
add_action('admin_post_nopriv_dhd_prayer_download', function () {
    wp_die('Administrator access is required.', 'Forbidden', ['response' => 403]);
});

function dhd_prayer_playback() {
    dhd_prayer_authorize();
    check_admin_referer('dhd_prayer_playback');
    $key = isset($_POST['key']) && is_string($_POST['key']) ? wp_unslash($_POST['key']) : '';
    $bucket = isset($_POST['bucket']) && is_string($_POST['bucket']) ? wp_unslash($_POST['bucket']) : '';
    if (!dhd_prayer_valid_key($key, $bucket)) {
        wp_die('Invalid transcript.', 'Invalid request', ['response' => 400]);
    }
    $response = dhd_prayer_request('playback', ['key' => $key, 'bucket' => $bucket]);
    if (is_wp_error($response)) {
        wp_die(esc_html($response->get_error_message()), 'Unavailable', ['response' => 502]);
    }
    $media = json_decode($response, true);
    if (!is_array($media) || !in_array($media['mediaType'] ?? null, ['video', 'audio'], true)
        || !dhd_prayer_valid_playback_url($media['url'] ?? null, $bucket)) {
        wp_die('Playback is temporarily unavailable.', 'Unavailable', ['response' => 502]);
    }
    wp_redirect($media['url'], 302, 'Prophetic Search Engine');
    exit;
}

add_action('admin_post_dhd_prayer_playback', 'dhd_prayer_playback');
add_action('admin_post_nopriv_dhd_prayer_playback', function () {
    wp_die('Administrator access is required.', 'Forbidden', ['response' => 403]);
});