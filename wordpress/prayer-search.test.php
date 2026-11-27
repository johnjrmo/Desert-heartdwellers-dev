<?php
define('ABSPATH', __DIR__);
$GLOBALS['allow_admin'] = false;
$GLOBALS['nonce_checked'] = false;
$GLOBALS['request_sent'] = false;
$GLOBALS['actions'] = [];
$GLOBALS['user_meta'] = [];
$GLOBALS['nonce_valid'] = false;
$GLOBALS['requests'] = [];
$GLOBALS['api_response'] = '{}';
define('DHD_PRAYER_SEARCH_URL', 'http://127.0.0.1:3001/api/prayer');
define('DHD_PRAYER_SEARCH_TOKEN', str_repeat('test', 16));
function add_action($hook, $callback) { $GLOBALS['actions'][$hook] = $callback; }
function add_menu_page(...$args) { $GLOBALS['menu'] = $args; }
function current_user_can($capability) { return $capability === 'manage_options' && $GLOBALS['allow_admin']; }
function get_current_user_id() { return $GLOBALS['current_user_id'] ?? 7; }
function get_user_meta($user_id, $key, $single = false) { return $GLOBALS['user_meta'][$user_id][$key] ?? ''; }
function update_user_meta($user_id, $key, $value) { $GLOBALS['user_meta'][$user_id][$key] = $value; }
function wp_die($message, $title = '', $args = []) { throw new RuntimeException($message, $args['response'] ?? 500); }
function nocache_headers() {}
function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function number_format_i18n($number) { return number_format($number); }
function esc_attr($text) { return esc_html($text); }
function esc_url($text) { return esc_attr($text); }
function admin_url($endpoint) { return 'https://wordpress.example/wp-admin/' . $endpoint; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">'; }
function wp_create_nonce($action) { return 'nonce-' . $action; }
function check_ajax_referer($action, $field, $stop = true) {
    $GLOBALS['ajax_nonce_checked'] = [$action, $field, $stop];
    return $GLOBALS['nonce_valid'] && ($_POST[$field] ?? '') === wp_create_nonce($action) ? 1 : false;
}
class PrayerJsonResponse extends RuntimeException {
    public $payload;
    function __construct($success, $data, $status) {
        parent::__construct('JSON response', $status);
        $this->payload = ['success' => $success, 'data' => $data];
    }
}
function wp_send_json_error($data, $status = 200) { throw new PrayerJsonResponse(false, $data, $status); }
function wp_send_json_success($data, $status = 200) { throw new PrayerJsonResponse(true, $data, $status); }
function ajax_response($status = 200, $action = 'dhd_prayer_page_results') {
    try {
        $GLOBALS['actions']['wp_ajax_' . $action]();
    } catch (PrayerJsonResponse $response) {
        expect_true($response->getCode() === $status, 'Unexpected AJAX status');
        return $response->payload;
    }
    throw new RuntimeException('Expected AJAX JSON response');
}
function checked($value) { if ($value) echo 'checked="checked"'; }
function selected($value, $expected) { if ($value === $expected) echo 'selected="selected"'; }
function submit_button(...$args) { echo '<button type="submit">Search</button>'; }
function wp_unslash($text) { return stripslashes($text); }
function sanitize_text_field($text) { return trim(strip_tags($text)); }
function sanitize_file_name($name) { return str_replace('"', '', $name); }
function untrailingslashit($url) { return rtrim($url, '/'); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
class WP_Error {
    private $message;
    function __construct($code, $message) { $this->message = $message; }
    function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_remote_post($url, $args) {
    if (substr($url, -8) === '/sources') {
        $GLOBALS['catalog_requests'] = ($GLOBALS['catalog_requests'] ?? 0) + 1;
        return ['response' => ['code' => $GLOBALS['catalog_status'] ?? 200],
            'body' => $GLOBALS['catalog_response'] ?? json_encode(['sources' => array_values(dhd_prayer_builtin_sources())])];
    }
    $GLOBALS['requests'][] = ['url' => $url, 'body' => json_decode($args['body'], true), 'args' => $args];
    return ['response' => ['code' => $GLOBALS['api_status'] ?? 200], 'body' => $GLOBALS['api_response']];
}
function wp_remote_retrieve_response_code($response) { return $response['response']['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_redirect($url, $status, $by) {
    $GLOBALS['redirect'] = [$url, $status, $by];
    throw new RuntimeException('redirect', 302);
}
function check_admin_referer($action) {
    $GLOBALS['nonce_checked'] = $action;
    if (!$GLOBALS['nonce_valid']) throw new RuntimeException('nonce check', 401);
}
function expect_true($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function expect_failure($handler, $code) {
    try {
        $handler();
    } catch (RuntimeException $error) {
        if ($error->getCode() !== $code) throw $error;
        return;
    }
    throw new RuntimeException('Expected failure: ' . $code);
}
function render_page() {
    ob_start();
    try {
        dhd_prayer_page();
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
require __DIR__ . '/prayer-search.php';
if (defined('PRAYER_TEST_BOOTSTRAP_ONLY')) return;
foreach (['dhd_prayer_page', 'dhd_prayer_download', 'dhd_prayer_playback'] as $handler) {
    try {
        $handler();
        throw new RuntimeException('Expected access denial');
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 403) throw $error;
    }
}
$validKeys = [
    'come-pray-with-me/Prayer.txt',
    'come-pray-with-me/Look...WOW.txt',
    'come-pray-with-me/Prayer.docx',
    'Shorts/Public.txt',
    'YT-videos/Message.DOCX',
];
foreach ($validKeys as $key) {
    if (!dhd_prayer_valid_key($key)) throw new RuntimeException('Valid transcript key rejected: ' . $key);
}
$invalidKeys = [
    '',
    'Other/Prayer.txt',
    'shorts/Prayer.txt',
    'come-pray-with-me/Prayer.mp4',
    'come-pray-with-me/Prayer.txt/extra',
    'come-pray-with-me/../Prayer.txt',
    'come-pray-with-me//Prayer.txt',
    '/come-pray-with-me/Prayer.txt',
    "come-pray-with-me/Bad\x7fname.txt",
    'come-pray-with-me/subfolder/Prayer.txt',
    "come-pray-with-me/Bad\\name.txt",
    "come-pray-with-me/Bad\nname.txt",
];
foreach ($invalidKeys as $key) {
    if (dhd_prayer_valid_key($key)) throw new RuntimeException('Invalid transcript key accepted');
}
$summaryHtml = dhd_prayer_topic_summary_html([
    'status' => 'ready',
    'text' => '<script>alert(1)</script> The transcript topic.',
    'sourceTitles' => ['Prayer <one>', 'Prayer two'],
]);
if (strpos($summaryHtml, '<script>') !== false || strpos($summaryHtml, '&lt;script&gt;') === false
    || strpos($summaryHtml, 'Prayer &lt;one&gt;') === false) {
    throw new RuntimeException('Topic summary output was not safely escaped');
}
if (strpos(dhd_prayer_topic_summary_html(['status' => 'unavailable']), 'temporarily unavailable') === false) {
    throw new RuntimeException('Unavailable summary fallback is missing');
}
if (dhd_prayer_topic_summary_html(['status' => 'disabled']) !== '') {
    throw new RuntimeException('Disabled topic summary should not render a placeholder');
}
$GLOBALS['allow_admin'] = true;
$_SERVER['REQUEST_METHOD'] = 'POST';
foreach (['dhd_prayer_page', 'dhd_prayer_download', 'dhd_prayer_playback'] as $handler) {
    $GLOBALS['nonce_checked'] = false;
    try {
        $handler();
        throw new RuntimeException('Expected nonce verification');
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 401 || !$GLOBALS['nonce_checked']) throw $error;
    }
}
$mark = '<mark style="background-color:#fff1a8;color:#1e1e1e;">';
$cases = [
    ['Mercy and hope, mercy.', 'mercy, hope', $mark . 'Mercy</mark> and ' . $mark . 'hope</mark>, ' . $mark . 'mercy</mark>.'],
    ['A (prayer) and a prayer.', '(prayer)', 'A ' . $mark . '(prayer)</mark> and a prayer.'],
    ['<script>alert(1)</script> & mercy', 'mercy', '&lt;script&gt;alert(1)&lt;/script&gt; &amp; ' . $mark . 'mercy</mark>'],
    ['<b>mercy</b>', '<b>', $mark . '&lt;b&gt;</mark>mercy&lt;/b&gt;'],
    ['mercy & hope', ' , ', 'mercy &amp; hope'],
    ['prayer meeting', 'prayer, prayer meeting', $mark . 'prayer meeting</mark>'],
];
foreach ($cases as [$text, $query, $expected]) {
    if (dhd_prayer_highlight($text, $query) !== $expected) {
        throw new RuntimeException('Highlight test failed: ' . $query);
    }
}
$whole_cases = [
    ['mercy merciful unmercy MERCY.', 'mercy', $mark . 'mercy</mark> merciful unmercy ' . $mark . 'MERCY</mark>.'],
    ["mercy_mercy mercy2 2mercy \u{00e9}mercy mercy\u{0301} mercy", 'mercy', "mercy_mercy mercy2 2mercy \u{00e9}mercy mercy\u{0301} " . $mark . 'mercy</mark>'],
    ["\u{00c9}lan \u{00e9}lans \u{4fe1}\u{671b} \u{4fe1}\u{671b}\u{4eba}", "\u{00e9}lan, \u{4fe1}\u{671b}", $mark . "\u{00c9}lan</mark> \u{00e9}lans " . $mark . "\u{4fe1}\u{671b}</mark> \u{4fe1}\u{671b}\u{4eba}"],
    ["hope\n\tand   mercy hopeful and mercy", 'hope and mercy', $mark . "hope\n\tand   mercy</mark> hopeful and mercy"],
    ['(mercy) mercy-hope & <b>hope</b>', 'mercy, hope', '(' . $mark . 'mercy</mark>) ' . $mark . 'mercy</mark>-' . $mark . 'hope</mark> &amp; &lt;b&gt;' . $mark . 'hope</mark>&lt;/b&gt;'],
    ['a+b aab [hope] hope.*', 'a+b, [hope], hope.*', $mark . 'a+b</mark> aab ' . $mark . '[hope]</mark> ' . $mark . 'hope.*</mark>'],
    ['mercy & hope', ' , ', 'mercy &amp; hope'],
];
foreach ($whole_cases as [$text, $query, $expected]) {
    expect_true(dhd_prayer_highlight($text, $query, true) === $expected, 'Whole-word Unicode/literal highlight failed: ' . $query);
}
expect_true(dhd_prayer_highlight('merciful', 'mercy') === 'merciful', 'Nonmatching partial changed');
expect_true(dhd_prayer_highlight('unmercy', 'mercy') === 'un' . $mark . 'mercy</mark>', 'Legacy substring matching changed');
expect_true(dhd_prayer_valid_key('Prayer.txt', 'heartdweller-videos'), 'Root-level new bucket document rejected');
expect_true(dhd_prayer_valid_key('2026/November/Prayer.docx', 'heartdweller-videos'), 'Recursive new bucket document rejected');
foreach (['', '.', '..', '/Prayer.txt', 'folder//Prayer.txt', 'folder/./Prayer.txt', 'folder/../Prayer.docx',
    'folder/Prayer.mp3', "folder/Bad\x00name.txt", "folder/Bad\rname.docx", "folder/Bad\\name.txt", "folder/Prayer.txt\n"] as $key) {
    expect_true(!dhd_prayer_valid_key($key, 'heartdweller-videos'), 'Unsafe new bucket key accepted');
}
foreach (['', 'heartdwellers-videos', 'arbitrary', [], null] as $bucket) {
    expect_true(!dhd_prayer_valid_key('come-pray-with-me/Prayer.txt', $bucket), 'Unknown bucket accepted');
}
foreach (['newest', 'oldest', 'title', 'hits'] as $sort) {
    expect_true(dhd_prayer_sort($sort) === $sort, 'Valid sort rejected');
}
foreach (['', 'NEWEST', 'random', '<script>', [], null] as $sort) {
    expect_true(dhd_prayer_sort($sort) === 'newest', 'Invalid sort did not default to newest');
}
foreach ([null, '', '2025-02-29', '2026-04-31', '0000-01-01', '2026-13-01', '2026-1-01',
    '2026-01-01T00:00:00Z', "2026-01-01\n", '<script>alert(1)</script>', []] as $date) {
    expect_true(dhd_prayer_recorded_date($date) === 'Unknown', 'Unsafe or invalid date accepted');
}
foreach ([null, '', [], 202601, '0000-01', '2026-00', '2026-13', '2026-1', '26-01',
    '2026-01-01', "2026-01\n", '<script>alert(1)</script>'] as $month) {
    expect_true(dhd_prayer_recorded_date(null, $month) === 'Unknown', 'Unsafe or invalid month accepted');
}
expect_true(dhd_prayer_recorded_date('2024-02-29', '2026-03') === 'February 29, 2024', 'Month overrode full date');
expect_true(dhd_prayer_recorded_date('2026-02-30', '2026-03') === 'March 2026', 'Invalid date blocked valid month');
expect_true(dhd_prayer_recorded_date(null, '2026-12') === 'December 2026', 'December month display failed');
$original_timezone = date_default_timezone_get();
foreach (['Pacific/Kiritimati', 'America/Los_Angeles', 'UTC'] as $timezone) {
    date_default_timezone_set($timezone);
    expect_true(dhd_prayer_recorded_date('2024-02-29') === 'February 29, 2024', 'Leap date or timezone display failed');
    expect_true(dhd_prayer_recorded_date('2026-01-01') === 'January 1, 2026', 'Date shifted with timezone');
    expect_true(dhd_prayer_recorded_date(null, '2026-01') === 'January 2026', 'Month shifted with timezone or invented a day');
}
date_default_timezone_set($original_timezone);
foreach (['txt', 'docx', 'TXT', 'DOCX'] as $extension) {
    foreach ([true, false] as $docx) {
        expect_true(dhd_prayer_download_name('folder/Prayer.' . $extension, $docx) === 'Prayer.' . ($docx ? 'docx' : 'txt'), 'Wrong download filename');
    }
}
$valid_urls = [
    'https://desert-heartdwellers.s3.amazonaws.com/Shorts/Prayer.mp4?X-Amz-Signature=test',
    'https://desert-heartdwellers.s3.us-east-2.amazonaws.com/Shorts/Prayer.mp4',
    'https://desert-heartdwellers.s3-us-east-2.amazonaws.com/Shorts/Prayer.mp3',
    'https://desert-heartdwellers.s3.dualstack.us-east-2.amazonaws.com/Shorts/Prayer.mp4',
    'https://s3.amazonaws.com/desert-heartdwellers/Shorts/Prayer.mp4',
    'https://s3.us-east-2.amazonaws.com/desert-heartdwellers/Shorts/Prayer.mp4',
    'https://s3-us-east-2.amazonaws.com/desert-heartdwellers/Shorts/Prayer.mp4',
];
foreach ($valid_urls as $url) {
    expect_true(dhd_prayer_valid_playback_url($url, 'desert-heartdwellers'), 'Valid S3 URL rejected: ' . $url);
}
expect_true(dhd_prayer_valid_playback_url('https://heartdweller-videos.s3.eu-west-1.amazonaws.com/folder/Prayer.mp3', 'heartdweller-videos'), 'New bucket S3 URL rejected');
$unsafe_urls = [
    'https://example.com/Prayer.mp4',
    'http://desert-heartdwellers.s3.amazonaws.com/Prayer.mp4',
    'https://other-bucket.s3.amazonaws.com/Prayer.mp4',
    'https://heartdweller-videos.s3.amazonaws.com/Prayer.mp4',
    'https://desert-heartdwellers.s3.amazonaws.com.evil.example/Prayer.mp4',
    'https://desert-heartdwellers.s3.amazonaws.com@evil.example/Prayer.mp4',
    'https://user@desert-heartdwellers.s3.amazonaws.com/Prayer.mp4',
    'https://desert-heartdwellers.s3.amazonaws.com:444/Prayer.mp4',
    'https://s3.amazonaws.com/other-bucket/Prayer.mp4',
    'https://s3.amazonaws.com/desert-heartdwellers-other/Prayer.mp4',
    'https://s3.amazonaws.com/desert-heartdwellers/../other-bucket/Prayer.mp4',
    'https://s3.amazonaws.com/desert-heartdwellers/%2e%2e/other-bucket/Prayer.mp4',
    'https://s3.amazonaws.com/desert-heartdwellers/%5cother/Prayer.mp4',
    "https://desert-heartdwellers.s3.amazonaws.com/Prayer.mp4\r\nLocation:evil",
    'https://desert-heartdwellers.s3.amazonaws.com/Prayer.mp4#fragment',
    '//desert-heartdwellers.s3.amazonaws.com/Prayer.mp4',
    '', [],
];
foreach ($unsafe_urls as $url) {
    expect_true(!dhd_prayer_valid_playback_url($url, 'desert-heartdwellers'), 'Unsafe redirect URL accepted');
}
expect_true(!dhd_prayer_valid_playback_url($valid_urls[0], 'other-bucket'), 'Unsafe redirect bucket accepted');
foreach (['download', 'playback'] as $operation) {
    $GLOBALS['allow_admin'] = false;
    expect_failure($GLOBALS['actions']['admin_post_nopriv_dhd_prayer_' . $operation], 403);
}
$GLOBALS['allow_admin'] = true;
$GLOBALS['nonce_valid'] = true;
$GLOBALS['actions']['admin_menu']();
expect_true(array_slice($GLOBALS['menu'], 0, 4) === ['Prophetic Search Engine', 'Prophetic Search Engine', 'manage_options', 'dhd-prayer-search'], 'Menu name, capability, or legacy slug changed');
foreach (['dhd_prayer_download', 'dhd_prayer_playback'] as $handler) {
    foreach ([['key' => '../Prayer.txt', 'bucket' => 'heartdweller-videos'],
        ['key' => 'Shorts/Prayer.txt', 'bucket' => 'other'],
        ['key' => ['Shorts/Prayer.txt'], 'bucket' => 'desert-heartdwellers'],
        ['key' => 'Shorts/Prayer.txt', 'bucket' => []]] as $post) {
        $_POST = $post;
        $before = count($GLOBALS['requests']);
        expect_failure($handler, 400);
        expect_true(count($GLOBALS['requests']) === $before, 'Invalid key reached API');
    }
}
$_POST = ['key' => 'folder/Prayer.docx', 'bucket' => 'heartdweller-videos'];
$GLOBALS['api_status'] = 503;
foreach (['' => 'download', 'docx' => 'download-docx'] as $format => $operation) {
    $_POST['format'] = $format;
    expect_failure('dhd_prayer_download', 502);
    $request = end($GLOBALS['requests']);
    expect_true($request['body'] === ['key' => 'folder/Prayer.docx', 'bucket' => 'heartdweller-videos']
        && substr($request['url'], -strlen($operation)) === $operation, 'Download contract mismatch');
}
expect_failure('dhd_prayer_playback', 502);
unset($GLOBALS['api_status']);
$_POST = ['key' => 'Shorts/Prayer.txt', 'bucket' => 'desert-heartdwellers'];
foreach ($unsafe_urls as $url) {
    $GLOBALS['api_response'] = json_encode(['url' => $url, 'mediaType' => 'video']);
    expect_failure('dhd_prayer_playback', 502);
}
foreach (['video', 'audio'] as $media_type) {
    $GLOBALS['api_response'] = json_encode(['url' => $valid_urls[0], 'mediaType' => $media_type]);
    expect_failure('dhd_prayer_playback', 302);
    expect_true($GLOBALS['redirect'][0] === $valid_urls[0], 'Validated URL was not redirected');
    $request = end($GLOBALS['requests']);
    expect_true($request['body'] === $_POST && substr($request['url'], -9) === '/playback', 'Playback contract mismatch');
    expect_true($request['args']['redirection'] === 0, 'API redirects must not be followed');
}
foreach (['{}', 'null', 'not json', json_encode(['url' => $valid_urls[0], 'mediaType' => 'text'])] as $response) {
    $GLOBALS['api_response'] = $response;
    expect_failure('dhd_prayer_playback', 502);
}
$youtube = 'https://www.youtube.com/watch?v=abcdefghijk&t=12s';
$fixture = ['key' => 'Shorts/Prayer.txt', 'bucket' => 'desert-heartdwellers', 'title' => 'Prayer <one>',
    'preview' => '<script>alert(1)</script> mercy', 'recordedDate' => '2024-02-29', 'hasDocx' => false,
    'mediaType' => 'video', 'youtubeURL' => $youtube];
$audio = array_merge($fixture, ['key' => 'folder/Audio.docx', 'bucket' => 'heartdweller-videos',
    'title' => 'Audio', 'recordedDate' => null, 'hasDocx' => true, 'mediaType' => 'audio']);
$month_rows = dhd_prayer_rows([
    array_merge($audio, ['recordedMonth' => '2026-03']),
    array_merge($fixture, ['recordedMonth' => '2026-03']),
    array_merge($audio, ['recordedMonth' => '2026-13']),
    $audio
], 'mercy');
expect_true(substr_count($month_rows, '<td>March 2026</td>') === 1, 'Month-only row display missing or full date overwritten');
expect_true(strpos($month_rows, '<td>February 29, 2024</td>') !== false, 'Full date row lost precedence');
expect_true(substr_count($month_rows, '<td>Unknown</td>') === 2, 'Invalid or missing month row not unknown');
expect_true(strpos($month_rows, 'March 1, 2026') === false, 'Month-only row invented a day');
$hit_rows = dhd_prayer_rows([array_merge($fixture, ['hits' => 1234]), array_merge($fixture, ['title' => 'NoHits'])], 'mercy');
expect_true(strpos($hit_rows, '<td>1,234</td>') !== false, 'Hit count not rendered');
expect_true(strpos($hit_rows, '<td>&mdash;</td>') !== false, 'Missing hit count not blank');
$GLOBALS['catalog_response'] = json_encode(['sources' => array_merge(array_values(dhd_prayer_builtin_sources()), [[
    'id' => 'custom-' . str_repeat('f', 32), 'label' => 'Unknown Prophet',
    'bucket' => 'desert-heartdwellers', 'prefix' => 'unknown-prophet/', 'recursive' => false,
]])]);
reset_source_catalog();
$prophet_rows = dhd_prayer_rows([array_merge($fixture, ['bucket' => 'desert-heartdwellers',
    'key' => 'unknown-prophet/GIVEAWAY 3-Year Anniversary Livestream.txt'])], 'mercy');
preg_match('~<tr>.*?</td>\s*<td>(.*?)</td>~s', $prophet_rows, $source_cell);
expect_true(($source_cell[1] ?? null) === 'Unknown Prophet', 'Configured source checkbox label was not displayed alone');
unset($GLOBALS['catalog_response']);
reset_source_catalog();
$legacy = array_merge($fixture, ['key' => 'come-pray-with-me/Legacy.txt', 'title' => 'Legacy', 'mediaType' => null]);
unset($legacy['bucket'], $legacy['hasDocx']);
$unsafe = array_merge($fixture, ['bucket' => '<script>bucket</script>', 'recordedDate' => '<script>date</script>', 'mediaType' => null, 'youtubeURL' => 'https://evil.example']);
$GLOBALS['api_response'] = json_encode(['results' => [$fixture, $audio, $legacy, $unsafe],
    'warnings' => ['Source <unavailable>'], 'total' => 4, 'indexed' => 42,
    'page' => 1, 'pageSize' => 100, 'hasMore' => false, 'snapshotId' => 'snapshot-one',
    'summary' => ['status' => 'ready', 'text' => 'A <summary>']]);
foreach (['newest', 'oldest', 'title', 'hits', 'invalid', []] as $sort) {
    $_POST = ['prayer_query' => 'mercy', 'prayer_summary_enabled' => '1', 'prayer_sort' => $sort];
    $html = render_page();
    $expected_sort = dhd_prayer_sort($sort);
    $request = end($GLOBALS['requests']);
    expect_true($request['body'] === ['query' => 'mercy', 'summarize' => true, 'sort' => $expected_sort, 'page' => 1], 'Initial search pagination contract mismatch');
    expect_true(strpos($html, 'value="' . $expected_sort . '" selected="selected"') !== false, 'POST sort selection lost');
    expect_true(get_user_meta(7, 'dhd_prayer_sort', true) === $expected_sort, 'Sort preference not saved');
    expect_true(get_user_meta(7, 'dhd_prayer_summary_enabled', true) === '1', 'Summary preference not saved');
}
foreach (['Prophetic Search Engine', 'Source', 'Recorded On', 'February 29, 2024', 'Unknown',
    'Come Pray With Me', 'Shorts', 'Heartdweller videos',
    'heartdweller-videos', '42 indexed', 'Source &lt;unavailable&gt;', 'Prayer &lt;one&gt;',
    '&lt;script&gt;alert(1)&lt;/script&gt;', 'A &lt;summary&gt;'] as $expected) {
    expect_true(strpos($html, $expected) !== false, 'Page rendering missing: ' . $expected);
}
expect_true(strpos($html, '<script>alert(1)</script>') === false, 'Unsafe HTML rendered');
expect_true(substr_count($html, 'Play Video (MP4)') === 1 && substr_count($html, 'Play Audio (MP3)') === 1, 'Wrong playback controls');
expect_true(substr_count($html, 'Watch on YouTube') === 2, 'Validated YouTube links must appear alongside MP3 playback or without S3 media, but not with MP4 playback');
expect_true(substr_count($html, 'Download DOCX') === 2, 'DOCX availability or legacy fallback failed');
expect_true(substr_count($html, 'Download TXT') === 3, 'Invalid sources must not have download controls');
expect_true(substr_count($html, 'name="bucket"') === 5, 'Download/playback bucket fields missing');
expect_true(substr_count($html, 'value="dhd_prayer_playback"') === 4, 'Playback actions and nonces missing');
$_POST = ['prayer_query' => 'mercy', 'prayer_sort' => 'oldest'];
render_page();
expect_true(end($GLOBALS['requests'])['body']['summarize'] === false, 'Disabled summary not passed to API');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$html = render_page();
expect_true(strpos($html, 'value="oldest" selected="selected"') !== false, 'Saved sort not restored on GET');
expect_true(!preg_match('~name="prayer_summary_enabled"[^>]*checked="checked"~', $html), 'Disabled summary not restored on GET');
$GLOBALS['user_meta'] = [];
$html = render_page();
expect_true(strpos($html, 'value="newest" selected="selected"') !== false, 'Initial sort not newest');
expect_true(!preg_match('~name="prayer_summary_enabled"[^>]*checked="checked"~', $html), 'AI summary must require explicit selection');
expect_true(strpos($html, 'Whole word or phrase only') !== false
    && !preg_match('~name="prayer_whole_word"[^>]*checked~', $html), 'Whole-word checkbox must default off');
expect_true(preg_match_all('~<input[^>]*name="prayer_sources\[\]"[^>]*checked="checked"~', $html) === 4, 'Absent source preference must select all four sources');
expect_true($GLOBALS['nonce_checked'] === 'dhd_prayer_search', 'Search nonce action changed');

$first_page = ['results' => array_fill(0, 100, $fixture), 'total' => 205, 'page' => 1,
    'pageSize' => 100, 'hasMore' => true, 'snapshotId' => 'snapshot-pages',
    'summary' => ['status' => 'ready', 'text' => 'Cached topic overview']];
$second_page = array_merge($first_page, ['results' => [$fixture, $audio, $legacy, $unsafe], 'page' => 2]);
$last_page = array_merge($first_page, ['results' => array_fill(0, 5, $audio), 'page' => 3, 'hasMore' => false]);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['prayer_query' => 'mercy', 'prayer_sort' => 'oldest', 'prayer_summary_enabled' => '1'];
$GLOBALS['api_response'] = json_encode($first_page);
$html = render_page();
expect_true(end($GLOBALS['requests'])['body'] === ['query' => 'mercy', 'summarize' => true, 'sort' => 'oldest', 'page' => 1], 'Initial search must explicitly request page 1 without a snapshot');
preg_match('~<tbody id="dhd-prayer-rows">(.*?)</tbody>~s', $html, $fallback_rows);
expect_true(substr_count($fallback_rows[1], '<tr>') === 100, 'Fallback first page must render 100 result rows');
expect_true(strpos($html, 'Showing 1-100 of 205 matching transcripts') !== false, 'Initial range missing');
expect_true(strpos($html, DHD_PRAYER_SEARCH_TOKEN) === false, 'Service token exposed to browser');
expect_true(strpos($html, 'id="dhd-prayer-rows"') !== false, 'Scoped table body missing');
foreach (['previous' => ['0', true], 'next' => ['2', false]] as $direction => [$target, $disabled]) {
    expect_true(preg_match('~<form method="post" data-direction="' . $direction . '".*?</form>~s', $html, $matches) === 1, 'Pagination form missing');
    $form = $matches[0];
    foreach (['prayer_query' => 'mercy', 'prayer_sort' => 'oldest', 'prayer_summary_enabled' => '1',
        'prayer_snapshot_id' => 'snapshot-pages', 'prayer_page' => $target, '_wpnonce' => 'dhd_prayer_search'] as $name => $value) {
        expect_true(strpos($form, 'name="' . $name . '" value="' . $value . '"') !== false, 'POST fallback lost ' . $name);
    }
    expect_true((strpos($form, 'disabled') !== false) === $disabled, 'Initial pagination button state incorrect');
}
foreach (['const pages = new Map', 'const requests = new Map', 'load(current + 1)', 'preload();',
    'generation !== navigationGeneration', 'current !== origin', 'pages.clear()', 'error.textContent',
    'requests.get(target) === request', 'pages.set(current, displayed)', "window.addEventListener('pageshow'",
    "form.elements.prayer_page.value", "credentials: 'same-origin'", "cache: 'no-store'"] as $fragment) {
    expect_true(strpos($html, $fragment) !== false, 'Pagination enhancement missing: ' . $fragment);
}
expect_true(preg_match('~const config = (.*?);~', $html, $matches) === 1, 'Browser config missing');
$config = json_decode($matches[1], true);
expect_true($config === ['url' => admin_url('admin-ajax.php'), 'nonce' => 'nonce-dhd_prayer_page_results',
    'query' => 'mercy', 'sort' => 'oldest', 'snapshotId' => 'snapshot-pages', 'page' => 1, 'total' => 205,
    'hasMore' => true, 'sources' => array_keys(dhd_prayer_sources()), 'wholeWord' => false], 'Browser search state mismatch');

foreach ([2 => $second_page, 3 => $last_page, 1 => $first_page] as $page => $response) {
    $_POST['prayer_page'] = (string) $page;
    $_POST['prayer_snapshot_id'] = 'snapshot-pages';
    $GLOBALS['api_response'] = json_encode($response);
    $html = render_page();
    expect_true(end($GLOBALS['requests'])['body'] === ['query' => 'mercy', 'summarize' => true, 'sort' => 'oldest',
        'page' => $page, 'snapshotId' => 'snapshot-pages'], 'POST navigation must reuse snapshot and summary preference');
    expect_true(strpos($html, 'Cached topic overview') !== false, 'Cached summary missing on POST navigation');
    expect_true(strpos($html, 'Showing ' . (($page - 1) * 100 + 1) . '-' . min($page * 100, 205) . ' of 205') !== false, 'POST navigation range incorrect');
    foreach (['previous' => $page === 1, 'next' => !$response['hasMore']] as $direction => $disabled) {
        preg_match('~<form method="post" data-direction="' . $direction . '".*?</form>~s', $html, $matches);
        expect_true((strpos($matches[0], 'disabled') !== false) === $disabled, 'POST navigation button state incorrect');
    }
}
$_POST['prayer_summary_enabled'] = '0';
render_page();
expect_true(end($GLOBALS['requests'])['body']['summarize'] === false, 'POST navigation lost disabled summary');
$valid_post = $_POST;
foreach ([1 => [1, 2, 3, 4, 5], 5 => [1, 2, 3, 4, 5], 6 => [6, 7, 8, 9, 10], 12 => [11, 12]] as $page => $visible_pages) {
    $_POST = ['prayer_query' => 'mercy', 'prayer_sort' => 'oldest', 'prayer_page' => (string) $page,
        'prayer_snapshot_id' => 'snapshot-pages'];
    $GLOBALS['api_response'] = json_encode(array_merge($first_page, ['total' => 1150, 'page' => $page, 'hasMore' => $page < 12]));
    $numbered_html = render_page();
    expect_true(strpos($numbered_html, 'Page ' . $page . ' of 12') !== false, 'Current page indicator missing');
    preg_match_all('~<form[^>]*data-direction="[0-4]"[^>]*>.*?</form>~s', $numbered_html, $numbered_forms);
    expect_true(count($numbered_forms[0]) === 5, 'Expected exactly five numbered page slots');
    $visible_targets = [];
    foreach ($numbered_forms[0] as $form) {
        if (preg_match('~<form[^>]*\bhidden\b~', $form)) continue;
        preg_match('~name="prayer_page" value="([0-9]+)"~', $form, $target);
        $visible_targets[] = (int) $target[1];
        if ((int) $target[1] === $page) {
            expect_true(strpos($form, 'aria-current="page"') !== false, 'Current numbered page not marked');
            expect_true(strpos($form, 'button-primary') !== false, 'Current numbered page not highlighted');
        }
    }
    expect_true($visible_targets === $visible_pages, 'Wrong five-page navigation group');
}

foreach ([['prayer_page' => '0'], ['prayer_page' => '-1'], ['prayer_page' => '1.5'], ['prayer_page' => []],
    ['prayer_page' => str_repeat('9', 30)], ['prayer_page' => '2', 'prayer_snapshot_id' => null],
    ['prayer_snapshot_id' => []], ['prayer_snapshot_id' => ''], ['prayer_snapshot_id' => "bad\nsnapshot"]] as $invalid) {
    $_POST = array_merge($valid_post, $invalid);
    $before = count($GLOBALS['requests']);
    expect_true(strpos(render_page(), 'Invalid pagination request') !== false, 'Invalid POST pagination accepted');
    expect_true(count($GLOBALS['requests']) === $before, 'Invalid POST pagination reached API');
}
$_POST = ['prayer_query' => 'mercy', 'prayer_sort' => 'title', 'prayer_page' => '1'];
$GLOBALS['api_response'] = json_encode(array_merge($first_page, ['results' => [], 'total' => 0, 'hasMore' => false]));
expect_true(strpos(render_page(), 'Showing 0-0 of 0 matching transcripts') !== false, 'Empty result range incorrect');
expect_true(!isset(end($GLOBALS['requests'])['body']['snapshotId']), 'Fresh search reused a previous snapshot');

$ajax_post = ['query' => 'mercy', 'sort' => 'oldest', 'page' => '2', 'snapshotId' => 'snapshot-pages',
    'nonce' => 'nonce-dhd_prayer_page_results'];
$_POST = $ajax_post;
$before = count($GLOBALS['requests']);
$GLOBALS['allow_admin'] = false;
expect_true(ajax_response(403)['success'] === false, 'Non-admin AJAX request accepted');
expect_failure($GLOBALS['actions']['wp_ajax_nopriv_dhd_prayer_page_results'], 403);
expect_true(count($GLOBALS['requests']) === $before, 'Unauthorized AJAX request reached API');
$GLOBALS['allow_admin'] = true;
foreach ([null, '', 'wrong-nonce', []] as $nonce) {
    $_POST['nonce'] = $nonce;
    expect_true(ajax_response(403)['success'] === false, 'Invalid AJAX nonce accepted');
}
expect_true($GLOBALS['ajax_nonce_checked'] === ['dhd_prayer_page_results', 'nonce', false], 'AJAX nonce action or field mismatch');
expect_true(count($GLOBALS['requests']) === $before, 'Invalid AJAX nonce reached API');
foreach ([['query' => []], ['query' => ''], ['query' => str_repeat('a', 301)], ['sort' => []], ['sort' => 'invalid'],
    ['page' => []], ['page' => '0'], ['page' => '-2'], ['page' => '2.5'], ['page' => '2e1'], ['page' => str_repeat('9', 30)],
    ['snapshotId' => []], ['snapshotId' => ''], ['snapshotId' => null], ['snapshotId' => "bad\nsnapshot"],
    ['snapshotId' => str_repeat('a', 513)]] as $invalid) {
    $_POST = array_merge($ajax_post, $invalid);
    expect_true(ajax_response(400)['success'] === false, 'Invalid AJAX pagination accepted');
    expect_true(count($GLOBALS['requests']) === $before, 'Invalid AJAX pagination reached API');
}
foreach ([1 => $first_page, 2 => $second_page, 3 => $last_page] as $page => $response) {
    $_POST = array_merge($ajax_post, ['page' => (string) $page, 'summarize' => 'true']);
    $GLOBALS['api_response'] = json_encode($response);
    $payload = ajax_response();
    expect_true(end($GLOBALS['requests'])['body'] === ['query' => 'mercy', 'sort' => 'oldest', 'summarize' => false,
        'page' => $page, 'snapshotId' => 'snapshot-pages'], 'AJAX must always request the snapshot page without summary generation');
    expect_true($payload === ['success' => true, 'data' => ['rows' => dhd_prayer_rows($response['results'], 'mercy'),
        'total' => 205, 'page' => $page, 'hasMore' => $response['hasMore'], 'snapshotId' => 'snapshot-pages']], 'AJAX response contract mismatch');
    expect_true(strpos($payload['data']['rows'], '<table') === false && strpos($payload['data']['rows'], '<tbody') === false
        && strpos($payload['data']['rows'], '<script>') === false, 'AJAX must return escaped rows only');
    if ($page === 2) {
        foreach (['February 29, 2024', 'Unknown', 'Heartdweller videos',
            'Prayer &lt;one&gt;', '&lt;script&gt;alert(1)&lt;/script&gt;',
            'name="_wpnonce" value="dhd_prayer_playback"', 'name="_wpnonce" value="dhd_prayer_download"',
            'name="key" value="folder/Audio.docx"', 'name="bucket" value="heartdweller-videos"', $mark . 'mercy</mark>'] as $expected) {
            expect_true(strpos($payload['data']['rows'], $expected) !== false, 'AJAX row rendering missing: ' . $expected);
        }
        expect_true(substr_count($payload['data']['rows'], 'Download TXT') === 3
            && substr_count($payload['data']['rows'], 'Download DOCX') === 2, 'AJAX download availability changed');
    }
}
$_POST = $ajax_post;
foreach (['not json', '{}', json_encode(array_merge($second_page, ['page' => 1])),
    json_encode(array_merge($second_page, ['pageSize' => 50])), json_encode(array_merge($second_page, ['hasMore' => 'true'])),
    json_encode(array_merge($second_page, ['total' => -1])), json_encode(array_merge($second_page, ['snapshotId' => 'other'])),
    json_encode(array_merge($second_page, ['results' => array_fill(0, 101, $fixture)]))] as $response) {
    $GLOBALS['api_response'] = $response;
    expect_true(ajax_response(502)['success'] === false, 'Malformed API pagination response accepted');
}
$GLOBALS['api_status'] = 409;
$GLOBALS['api_response'] = json_encode(['error' => 'snapshot_expired']);
$payload = ajax_response(502);
expect_true(!$payload['success'] && strpos($payload['data']['message'], 'temporarily unavailable') !== false
    && strpos($payload['data']['message'], 'Start a new search') !== false, 'Expired snapshot must produce a readable AJAX error');
$_POST = array_merge($valid_post, ['prayer_page' => '2']);
expect_true(strpos(render_page(), 'temporarily unavailable') !== false, 'Expired snapshot POST error missing');
unset($GLOBALS['api_status']);
$live_post = ['nonce' => 'nonce-dhd_prayer_live', 'operation' => 'start', 'query' => 'mercy',
    'sources' => ['shorts'], 'summarize' => '0', 'owner' => 'another-admin'];
$job_id = str_repeat('a', 32);
$GLOBALS['api_response'] = json_encode(['jobId' => $job_id]);
$_POST = $live_post;
$before = count($GLOBALS['requests']);
$GLOBALS['allow_admin'] = false;
expect_true(!ajax_response(403, 'dhd_prayer_live')['success'], 'Live search allowed non-admin');
expect_failure($GLOBALS['actions']['wp_ajax_nopriv_dhd_prayer_live'], 403);
$GLOBALS['allow_admin'] = true;
foreach (['start', 'status', 'cancel'] as $operation) {
    foreach ([null, [], '', 'wrong'] as $nonce) {
        $_POST = array_merge($live_post, ['operation' => $operation, 'nonce' => $nonce]);
        expect_true(!ajax_response(403, 'dhd_prayer_live')['success'], 'Live operation accepted bad nonce');
    }
}
expect_true(count($GLOBALS['requests']) === $before, 'Unauthorized live requests reached backend');
expect_true($GLOBALS['ajax_nonce_checked'] === ['dhd_prayer_live', 'nonce', false], 'Live nonce action mismatch');
foreach ([['operation' => []], ['operation' => 'delete'], ['query' => []], ['query' => ''], ['query' => str_repeat('x', 301)],
    ['sources' => 'shorts'], ['sources' => ['unknown']], ['sources' => [[]]], ['sources' => [1 => 'shorts']],
    ['summarize' => []], ['summarize' => true], ['explicitSort' => []]] as $invalid) {
    $_POST = array_merge($live_post, $invalid);
    expect_true(!ajax_response(400, 'dhd_prayer_live')['success'], 'Live start accepted invalid raw field');
    expect_true(count($GLOBALS['requests']) === $before, 'Invalid start reached backend');
}
$_POST = array_merge($live_post, ['sources' => []]);
expect_true(!ajax_response(400, 'dhd_prayer_live')['success'], 'None started a search');
expect_true(get_user_meta(7, 'dhd_prayer_sources', true) === [], 'Explicit None was not saved');
expect_true(count($GLOBALS['requests']) === $before, 'None reached backend');
unset($_POST['sources']);
$_POST['sourcesPresent'] = '1';
expect_true(!ajax_response(400, 'dhd_prayer_live')['success'], 'Browser empty checkbox encoding accepted as all');
$_SERVER['REQUEST_METHOD'] = 'GET';
$html = render_page();
expect_true(!preg_match('~name="prayer_sources\[\]"[^>]*checked~', $html), 'Saved [] defaulted to all');
foreach (['id="dhd-prayer-live-controller"', "form.addEventListener('submit'", "rows.insertAdjacentHTML('beforeend', data.rows)",
    "data.state === 'complete' && !data.hasMore", "data.summary.status === 'pending'", "sort.value = 'found'", 'dhd-prayer-all', 'dhd-prayer-none'] as $fragment) {
    expect_true(strpos($html, $fragment) !== false, 'Initial GET missing progressive bootstrap: ' . $fragment);
}
expect_true(strpos($html, DHD_PRAYER_SEARCH_TOKEN) === false && strpos($html, '"owner"') === false, 'Browser received service credentials or owner');
$_POST = $live_post;
expect_true(ajax_response(200, 'dhd_prayer_live')['data']['jobId'] === $job_id, 'Live start missing job');
expect_true(end($GLOBALS['requests'])['body'] === ['owner' => '7', 'query' => 'mercy', 'sources' => ['shorts'], 'summarize' => false], 'Live start did not forward trusted owner and selection');
expect_true(get_user_meta(7, 'dhd_prayer_query', true) === 'mercy' && get_user_meta(7, 'dhd_prayer_summary_enabled', true) === '0', 'Live start preferences missing');
$status_post = ['operation' => 'status', 'nonce' => 'nonce-dhd_prayer_live', 'jobId' => $job_id, 'cursor' => '0', 'sort' => 'found', 'owner' => []];
$live_status = ['jobId' => $job_id, 'query' => 'mercy', 'state' => 'searching', 'error' => null,
    'results' => [$fixture], 'cursor' => 0, 'nextCursor' => 1, 'total' => 1, 'indexed' => 1,
    'warnings' => ['Source <warning>'], 'summary' => ['status' => 'pending', 'text' => '', 'sourceTitles' => []], 'hasMore' => false, 'sort' => 'found'];
$GLOBALS['api_response'] = json_encode($live_status);
$_POST = $status_post;
$response = ajax_response(200, 'dhd_prayer_live')['data'];
expect_true(substr_count($response['rows'], '<tr>') === 1 && strpos($response['rows'], $mark . 'mercy</mark>') !== false, 'Single available row was withheld or unhighlighted');
expect_true(!isset($response['results']) && strpos($response['summaryHtml'], 'Preparing') !== false, 'Live response must render rows and independent pending summary');
expect_true(strpos($response['rows'], '<script>alert') === false && strpos($response['rows'], '&lt;script&gt;') !== false, 'Live rows were not escaped');
expect_true(end($GLOBALS['requests'])['body'] === ['owner' => '7', 'jobId' => $job_id, 'cursor' => 0, 'sort' => 'found'], 'Status owner/cursor contract mismatch');
foreach ([0, 1, 99, 100] as $available) {
    $chunk = array_merge($live_status, ['results' => array_fill(0, $available, $fixture), 'total' => $available,
        'nextCursor' => $available, 'summary' => ['status' => 'pending', 'text' => null, 'sourceTitles' => []]]);
    $GLOBALS['api_response'] = json_encode($chunk);
    $payload = ajax_response(200, 'dhd_prayer_live')['data'];
    expect_true(substr_count($payload['rows'], '<tr>') === $available && $payload['state'] === 'searching', 'Available rows were held for a batch threshold');
}
$GLOBALS['api_response'] = '{"jobId":"invalid"}';
$_POST = $live_post;
expect_true(!ajax_response(502, 'dhd_prayer_live')['success'], 'Invalid backend job ID accepted');
$_POST = $status_post;
$before = count($GLOBALS['requests']);
foreach ([['jobId' => []], ['jobId' => str_repeat('g', 32)], ['jobId' => $job_id . "\n"], ['cursor' => []], ['cursor' => '-1'],
    ['cursor' => '01'], ['cursor' => '1.0'], ['cursor' => '9007199254740992'], ['sort' => []], ['sort' => 'unknown']] as $invalid) {
    $_POST = array_merge($status_post, $invalid);
    expect_true(!ajax_response(400, 'dhd_prayer_live')['success'], 'Invalid live cursor/job accepted');
    expect_true(count($GLOBALS['requests']) === $before, 'Invalid status reached backend');
}
$_POST = $status_post;
foreach ([['jobId' => str_repeat('b', 32)], ['cursor' => 1], ['nextCursor' => 0], ['total' => -1], ['hasMore' => true],
    ['state' => 'invalid'], ['indexed' => []], ['warnings' => [[]]], ['results' => array_fill(0, 101, $fixture)],
    ['results' => [array_merge($fixture, ['title' => []])]], ['results' => [array_merge($fixture, ['hits' => -1])]], ['results' => [array_merge($fixture, ['hits' => '3'])]], ['summary' => ['status' => 'invalid']], ['sort' => 'title']] as $invalid) {
    $GLOBALS['api_response'] = json_encode(array_merge($live_status, $invalid));
    expect_true(!ajax_response(502, 'dhd_prayer_live')['success'], 'Malformed live backend status accepted');
}
$_POST = array_merge($status_post, ['sort' => 'title', 'explicitSort' => '1']);
$GLOBALS['api_response'] = json_encode(array_merge($live_status, ['sort' => 'title']));
expect_true(!ajax_response(502, 'dhd_prayer_live')['success'], 'Sort while searching accepted');
$GLOBALS['api_response'] = json_encode(array_merge($live_status, ['sort' => 'title', 'state' => 'complete']));
expect_true(ajax_response(200, 'dhd_prayer_live')['success'], 'Completed explicit sort failed');
expect_true(get_user_meta(7, 'dhd_prayer_sort', true) === 'title', 'Explicit sort preference not saved');
$_POST = array_merge($status_post, ['sort' => 'oldest']);
$GLOBALS['api_response'] = json_encode(array_merge($live_status, ['sort' => 'oldest', 'state' => 'complete']));
ajax_response(200, 'dhd_prayer_live');
expect_true(get_user_meta(7, 'dhd_prayer_sort', true) === 'title', 'Ordinary polling changed sort preference');
$_POST = array_merge($status_post, ['operation' => 'cancel']);
$GLOBALS['api_response'] = '{"cancelled":true}';
expect_true(ajax_response(200, 'dhd_prayer_live')['success'], 'Cancel failed');
expect_true(end($GLOBALS['requests'])['body'] === ['owner' => '7', 'jobId' => $job_id], 'Cancel owner was untrusted');
$GLOBALS['api_response'] = '{"cancelled":"true"}';
expect_true(!ajax_response(502, 'dhd_prayer_live')['success'], 'Malformed cancellation accepted');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['prayer_query' => 'mercy', 'prayer_sources_present' => '1'];
$before = count($GLOBALS['requests']);
expect_true(strpos(render_page(), 'Select at least one') !== false && count($GLOBALS['requests']) === $before, 'Fallback None reached backend');
$_POST['prayer_sources'] = ['shorts'];
$GLOBALS['api_response'] = json_encode($first_page);
render_page();
expect_true(end($GLOBALS['requests'])['body']['sources'] === ['shorts'], 'Fallback search lost source selection');
$_POST = ['nonce' => 'nonce-dhd_prayer_page_results', 'query' => 'mercy', 'sort' => 'oldest', 'page' => '1',
    'snapshotId' => 'snapshot-pages', 'sourcesPresent' => '1', 'sources' => ['shorts']];
$GLOBALS['api_response'] = json_encode($first_page);
ajax_response();
expect_true(end($GLOBALS['requests'])['body']['sources'] === ['shorts'], 'Fallback AJAX lost snapshot source selection');
$_POST['sources'] = [];
$before = count($GLOBALS['requests']);
expect_true(!ajax_response(400)['success'] && count($GLOBALS['requests']) === $before, 'Fallback AJAX accepted None');

$saved_mode_test_meta = $GLOBALS['user_meta'];
$mode_row = array_merge($fixture, ['preview' => '<b>mercy unmercy</b>']);
$_POST = array_merge($live_post, ['wholeWord' => '1']);
$GLOBALS['api_response'] = json_encode(['jobId' => $job_id]);
ajax_response(200, 'dhd_prayer_live');
expect_true(end($GLOBALS['requests'])['body']['wholeWord'] === true
    && get_user_meta(7, 'dhd_prayer_whole_word', true) === '1', 'Live checked mode not forwarded/saved');
$_SERVER['REQUEST_METHOD'] = 'GET';
expect_true(preg_match('~name="prayer_whole_word"[^>]*checked~', render_page()) === 1, 'Checked mode not restored');
$GLOBALS['current_user_id'] = 8;
expect_true(!preg_match('~name="prayer_whole_word"[^>]*checked~', render_page()), 'Mode leaked across administrators');
unset($GLOBALS['current_user_id']);
$before = count($GLOBALS['requests']);
foreach ([null, true, false, 0, 1, [], 'true', 'false', '01', ''] as $invalid_mode) {
    $_POST = array_merge($live_post, ['wholeWord' => $invalid_mode]);
    expect_true(!ajax_response(400, 'dhd_prayer_live')['success'], 'Invalid live whole-word type accepted');
    expect_true(get_user_meta(7, 'dhd_prayer_whole_word', true) === '1', 'Invalid mode changed preference');
}
foreach ([['query' => ''], ['sources' => ['unknown']], ['summarize' => true]] as $invalid_setting) {
    $_POST = array_merge($live_post, ['wholeWord' => '0'], $invalid_setting);
    ajax_response(400, 'dhd_prayer_live');
    expect_true(get_user_meta(7, 'dhd_prayer_whole_word', true) === '1', 'Invalid settings changed mode preference');
}
$_POST = array_merge($live_post, ['wholeWord' => '0', 'nonce' => 'wrong']);
ajax_response(403, 'dhd_prayer_live');
$GLOBALS['allow_admin'] = false;
$_POST = array_merge($live_post, ['wholeWord' => '0']);
ajax_response(403, 'dhd_prayer_live');
$GLOBALS['allow_admin'] = true;
expect_true(count($GLOBALS['requests']) === $before && get_user_meta(7, 'dhd_prayer_whole_word', true) === '1', 'Invalid or unauthorized mode requests had side effects');
$_POST = array_merge($live_post, ['sources' => [], 'wholeWord' => '0']);
ajax_response(400, 'dhd_prayer_live');
expect_true(get_user_meta(7, 'dhd_prayer_whole_word', true) === '0', 'None did not save validated mode');
$_POST = array_merge($live_post, ['wholeWord' => '1']);
ajax_response(200, 'dhd_prayer_live');
$_POST = $live_post;
ajax_response(200, 'dhd_prayer_live');
expect_true(get_user_meta(7, 'dhd_prayer_whole_word', true) === '0'
    && empty(end($GLOBALS['requests'])['body']['wholeWord']), 'Omitted mode must reset preference and retain legacy false');
expect_true(!preg_match('~name="prayer_whole_word"[^>]*checked~', render_page()), 'Unchecked mode not restored');
foreach ([true, false] as $job_mode) {
    $GLOBALS['user_meta'][7]['dhd_prayer_whole_word'] = $job_mode ? '0' : '1';
    $_POST = array_merge($status_post, ['wholeWord' => $job_mode ? '0' : '1']);
    $GLOBALS['api_response'] = json_encode(array_merge($live_status, ['wholeWord' => $job_mode, 'results' => [$mode_row]]));
    $mode_payload = ajax_response(200, 'dhd_prayer_live')['data'];
    expect_true($mode_payload['wholeWord'] === $job_mode
        && $mode_payload['rows'] === dhd_prayer_rows([$mode_row], 'mercy', $job_mode), 'Status highlights followed mutable mode instead of returned job mode');
    expect_true(get_user_meta(7, 'dhd_prayer_whole_word', true) === ($job_mode ? '0' : '1'), 'Status changed mode preference');
}
foreach ([null, '1', 1, []] as $invalid_mode) {
    $GLOBALS['api_response'] = json_encode(array_merge($live_status, ['wholeWord' => $invalid_mode]));
    ajax_response(502, 'dhd_prayer_live');
}
$_POST = $status_post;
$GLOBALS['api_response'] = json_encode($live_status);
expect_true(ajax_response(200, 'dhd_prayer_live')['data']['wholeWord'] === false, 'Legacy status mode must default false');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['prayer_query' => 'mercy', 'prayer_sort' => 'oldest', 'prayer_whole_word' => '1',
    'prayer_sources_present' => '1', 'prayer_sources' => ['shorts']];
$mode_page = array_merge($first_page, ['results' => [$mode_row], 'wholeWord' => true]);
$GLOBALS['api_response'] = json_encode($mode_page);
$mode_html = render_page();
expect_true(end($GLOBALS['requests'])['body']['wholeWord'] === true
    && get_user_meta(7, 'dhd_prayer_whole_word', true) === '1', 'Fallback new search lost mode');
preg_match('~<tbody id="dhd-prayer-rows">(.*?)</tbody>~s', $mode_html, $mode_rows);
expect_true(trim($mode_rows[1]) === trim(dhd_prayer_rows([$mode_row], 'mercy', true)), 'Fallback response mode not highlighted');
preg_match_all('~<form[^>]*data-direction=.*?</form>~s', $mode_html, $mode_forms);
expect_true(count($mode_forms[0]) === 7, 'Missing snapshot forms');
foreach ($mode_forms[0] as $mode_form) {
    expect_true(strpos($mode_form, 'name="prayer_whole_word" value="1"') !== false, 'Snapshot form lost whole-word mode');
}
preg_match('~const config = (.*?);~', $mode_html, $mode_config);
expect_true(json_decode($mode_config[1], true)['wholeWord'] === true
    && strpos($mode_html, "body.set('wholeWord', config.wholeWord ? '1' : '0')") !== false, 'Prefetch lost snapshot mode');
$GLOBALS['user_meta'][7]['dhd_prayer_whole_word'] = '0';
foreach ([2, 3] as $mode_page_number) {
    $_POST['prayer_page'] = (string) $mode_page_number;
    $_POST['prayer_snapshot_id'] = 'snapshot-pages';
    $GLOBALS['api_response'] = json_encode(array_merge($mode_page, ['page' => $mode_page_number, 'hasMore' => $mode_page_number < 3]));
    render_page();
    expect_true(end($GLOBALS['requests'])['body']['wholeWord'] === true
        && end($GLOBALS['requests'])['body']['snapshotId'] === 'snapshot-pages', 'Fallback POST snapshot page lost mode');
    expect_true(get_user_meta(7, 'dhd_prayer_whole_word', true) === '0', 'Snapshot navigation changed preference');
}
$_POST = array_merge($ajax_post, ['wholeWord' => '1']);
$GLOBALS['api_response'] = json_encode(array_merge($mode_page, ['page' => 2]));
$mode_payload = ajax_response()['data'];
expect_true(end($GLOBALS['requests'])['body']['wholeWord'] === true
    && $mode_payload['rows'] === dhd_prayer_rows([$mode_row], 'mercy', true), 'AJAX snapshot lost mode or highlighting');
$GLOBALS['api_response'] = json_encode(array_merge($mode_page, ['page' => 2, 'wholeWord' => false]));
expect_true(ajax_response()['data']['rows'] === dhd_prayer_rows([$mode_row], 'mercy', false), 'Fallback must render returned mode, not posted mode');
foreach ([null, '1', 1, []] as $invalid_mode) {
    $GLOBALS['api_response'] = json_encode(array_merge($mode_page, ['page' => 2, 'wholeWord' => $invalid_mode]));
    ajax_response(502);
}
foreach ([null, true, false, 1, [], 'true'] as $invalid_mode) {
    $_POST = array_merge($ajax_post, ['wholeWord' => $invalid_mode]);
    ajax_response(400);
}
$GLOBALS['user_meta'][7]['dhd_prayer_whole_word'] = '1';
foreach ([['prayer_query' => ''], ['prayer_sources_present' => '1', 'prayer_sources' => ['unknown']],
    ['prayer_whole_word' => []], ['prayer_whole_word' => null]] as $invalid_settings) {
    $_POST = array_merge(['prayer_query' => 'mercy', 'prayer_whole_word' => '0'], $invalid_settings);
    $before = count($GLOBALS['requests']);
    render_page();
    expect_true(count($GLOBALS['requests']) === $before && get_user_meta(7, 'dhd_prayer_whole_word', true) === '1', 'Invalid fallback changed mode or reached backend');
}
$_POST = ['prayer_query' => 'mercy', 'prayer_sources_present' => '1'];
render_page();
expect_true(get_user_meta(7, 'dhd_prayer_whole_word', true) === '0', 'Fallback None must save unchecked mode');
$GLOBALS['user_meta'] = $saved_mode_test_meta;

function reset_source_catalog() {
    unset($GLOBALS['dhd_prayer_source_catalog'], $GLOBALS['dhd_prayer_catalog_unavailable']);
}
$custom_id = 'custom-' . str_repeat('c', 32);
$custom_source = ['id' => $custom_id, 'label' => 'Archive <script>alert(1)</script>',
    'bucket' => 'private-archive', 'prefix' => 'messages/', 'recursive' => false];
$recursive_source = ['id' => 'custom-' . str_repeat('d', 32), 'label' => 'Recursive archive',
    'bucket' => 'recursive-archive', 'prefix' => 'recordings/', 'recursive' => true];
$catalog_fixture = array_merge(array_values(dhd_prayer_builtin_sources()), [$custom_source, $recursive_source]);
$GLOBALS['catalog_response'] = json_encode(['sources' => $catalog_fixture]);
reset_source_catalog();
$catalog_before = $GLOBALS['catalog_requests'];
expect_true(dhd_prayer_source_selection([$custom_id, $custom_id]) === [$custom_id], 'Dynamic source selection rejected or duplicated');
expect_true(dhd_prayer_source_selection(['custom-' . str_repeat('e', 32)]) === false, 'Unknown custom source selection accepted');
expect_true(dhd_prayer_valid_key('messages/Prayer.txt', 'private-archive'), 'Configured dynamic bucket rejected');
expect_true(dhd_prayer_valid_key('recordings/year/month/Prayer.docx', 'recursive-archive'), 'Recursive dynamic source rejected');
foreach (['Prayer.txt', 'messages-other/Prayer.txt', 'messages/nested/Prayer.txt', 'messages/../Prayer.txt',
    'messages//Prayer.txt', 'messages/./Prayer.txt', '/messages/Prayer.txt', "messages/Bad\\name.txt"] as $key) {
    expect_true(!dhd_prayer_valid_key($key, 'private-archive'), 'Dynamic prefix or traversal boundary bypassed: ' . $key);
}
expect_true(!dhd_prayer_valid_key('elsewhere/Prayer.txt', 'recursive-archive'), 'Recursive source escaped its prefix');
$custom_media_url = 'https://private-archive.s3.us-east-2.amazonaws.com/messages/Prayer.mp4?X-Amz-Signature=test';
foreach ([$custom_media_url, 'https://s3.amazonaws.com/private-archive/messages/Prayer.mp3',
    'https://private-archive.s3.amazonaws.com/messages/Prayer%20one.mp4'] as $url) {
    expect_true(dhd_prayer_valid_playback_url($url, 'private-archive'), 'Dynamic playback URL rejected');
}
foreach (['https://private-archive.s3.amazonaws.com/elsewhere/Prayer.mp4',
    'https://private-archive.s3.amazonaws.com/messages-other/Prayer.mp4',
    'https://private-archive.s3.amazonaws.com/messages/nested/Prayer.mp4',
    'https://private-archive.s3.amazonaws.com/messages/%2e%2e/Prayer.mp4',
    'https://private-archive.s3.amazonaws.com/messages/%2fnested/Prayer.mp4',
    'https://private-archive.s3.amazonaws.com/messages/%5cPrayer.mp4',
    'https://s3.amazonaws.com/private-archive/messages/../Prayer.mp4',
    'https://unconfigured.s3.amazonaws.com/messages/Prayer.mp4'] as $url) {
    expect_true(!dhd_prayer_valid_playback_url($url, 'private-archive'), 'Unsafe dynamic playback accepted: ' . $url);
}
expect_true(dhd_prayer_valid_playback_url('https://recursive-archive.s3.amazonaws.com/recordings/year/Prayer.mp3', 'recursive-archive'), 'Recursive playback rejected');
$custom_row = array_merge($fixture, ['key' => 'messages/Prayer.txt', 'bucket' => 'private-archive']);
$custom_rows = dhd_prayer_rows(array_fill(0, 100, $custom_row), 'mercy');
expect_true(substr_count($custom_rows, 'Download TXT') === 100 && substr_count($custom_rows, 'Play Video (MP4)') === 100, 'Dynamic row controls missing');
expect_true(substr_count($custom_rows, 'Archive &lt;script&gt;alert(1)&lt;/script&gt;') === 100,
    'Configured dynamic source labels were not displayed and escaped');
expect_true($GLOBALS['catalog_requests'] === $catalog_before + 1, 'Catalog fetched more than once for rows and validations');
$_POST = ['key' => 'messages/Prayer.txt', 'bucket' => 'private-archive'];
$GLOBALS['api_response'] = json_encode(['url' => $custom_media_url, 'mediaType' => 'video']);
expect_failure('dhd_prayer_playback', 302);
expect_true($GLOBALS['redirect'][0] === $custom_media_url, 'Dynamic playback did not redirect');
foreach (['' => 'download', 'docx' => 'download-docx'] as $format => $operation) {
    $_POST['format'] = $format;
    $GLOBALS['api_status'] = 503;
    expect_failure('dhd_prayer_download', 502);
    expect_true(end($GLOBALS['requests'])['body'] === ['key' => 'messages/Prayer.txt', 'bucket' => 'private-archive']
        && substr(end($GLOBALS['requests'])['url'], -strlen($operation)) === $operation, 'Dynamic download contract mismatch');
    unset($GLOBALS['api_status']);
    $download_code = 'define("PRAYER_TEST_BOOTSTRAP_ONLY", true); require ' . var_export(__FILE__, true) . ';'
        . '$GLOBALS["allow_admin"] = true; $GLOBALS["nonce_valid"] = true;'
        . '$GLOBALS["catalog_response"] = ' . var_export($GLOBALS['catalog_response'], true) . ';'
        . '$GLOBALS["api_response"] = "download fixture bytes"; $_POST = ' . var_export($_POST, true) . '; dhd_prayer_download();';
    $download_process = proc_open([PHP_BINARY, '-r', $download_code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $download_pipes);
    expect_true(is_resource($download_process), 'Could not launch download handler test');
    fclose($download_pipes[0]);
    $download_output = stream_get_contents($download_pipes[1]);
    $download_error = stream_get_contents($download_pipes[2]);
    fclose($download_pipes[1]);
    fclose($download_pipes[2]);
    expect_true(proc_close($download_process) === 0 && $download_output === 'download fixture bytes' && $download_error === '', 'Dynamic download did not stream the backend bytes');
}
$_POST = array_merge($live_post, ['sources' => [$custom_id]]);
$GLOBALS['api_response'] = json_encode(['jobId' => $job_id]);
expect_true(ajax_response(200, 'dhd_prayer_live')['success'], 'Dynamic live source selection failed');
expect_true(end($GLOBALS['requests'])['body']['sources'] === [$custom_id], 'Dynamic live source not forwarded');
$_POST = $status_post;
$GLOBALS['api_response'] = json_encode(array_merge($live_status, ['results' => [$custom_row]]));
expect_true(strpos(ajax_response(200, 'dhd_prayer_live')['data']['rows'],
    'Archive &lt;script&gt;alert(1)&lt;/script&gt;') !== false, 'Dynamic status row source label missing');

$source_post = ['prayer_add_source' => '1', 'prayer_source_label' => 'Archive <one>',
    'prayer_source_path' => 's3://private-archive/messages/', 'prayer_source_recursive' => '1'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $source_post;
$GLOBALS['allow_admin'] = false;
$before = count($GLOBALS['requests']);
reset_source_catalog();
$catalog_before = $GLOBALS['catalog_requests'];
expect_failure('render_page', 403);
$GLOBALS['allow_admin'] = true;
$GLOBALS['nonce_valid'] = false;
expect_failure('render_page', 401);
expect_true($GLOBALS['nonce_checked'] === 'dhd_prayer_add_source', 'Add source used the search nonce');
expect_true(count($GLOBALS['requests']) === $before && $GLOBALS['catalog_requests'] === $catalog_before, 'Unauthorized source creation contacted backend');
$GLOBALS['nonce_valid'] = true;
$GLOBALS['user_meta'][7] = ['dhd_prayer_sources' => [], 'dhd_prayer_query' => 'saved mercy',
    'dhd_prayer_sort' => 'oldest', 'dhd_prayer_summary_enabled' => '1', 'dhd_prayer_whole_word' => '1'];
$GLOBALS['user_meta'][8] = ['dhd_prayer_sources' => []];
$saved_preferences = $GLOBALS['user_meta'][7];
foreach ([['prayer_source_label' => []], ['prayer_source_label' => ' '], ['prayer_source_path' => []],
    ['prayer_source_path' => 'https://example.com/archive'], ['prayer_source_path' => 's3://private-archive/messages/../'],
    ['prayer_source_path' => 's3://private-archive//'], ['prayer_source_recursive' => []], ['prayer_add_source' => []]] as $invalid) {
    $_POST = array_merge($source_post, $invalid);
    expect_true(strpos(render_page(), 'Enter a label and a valid S3 path') !== false, 'Malformed source form accepted');
    expect_true(count($GLOBALS['requests']) === $before && $GLOBALS['user_meta'][7] === $saved_preferences, 'Invalid source form searched or changed preferences');
}
foreach ([400 => 'Invalid S3 prefix.', 409 => 'This source already exists.',
    403 => 'S3 AccessDenied: ListBucket denied for private-archive & messages/',
    503 => 'Source persistence/configuration unavailable.'] as $code => $message) {
    $_POST = $source_post;
    $GLOBALS['api_status'] = $code;
    $GLOBALS['api_response'] = json_encode(['error' => $message]);
    $html = render_page();
    expect_true(strpos($html, esc_html($message)) !== false, 'Useful source failure message missing');
    expect_true(strpos($html, 'value="Archive &lt;one&gt;"') !== false
        && strpos($html, 'value="s3://private-archive/messages/"') !== false
        && preg_match('~name="prayer_source_recursive"[^>]*checked~', $html), 'Failed add lost form fields');
    expect_true($GLOBALS['user_meta'][7] === $saved_preferences, 'Failed addition changed search preferences');
    $request = end($GLOBALS['requests']);
    expect_true(substr($request['url'], -12) === '/sources-add' && $request['body'] === ['label' => 'Archive <one>',
        'path' => 's3://private-archive/messages/', 'recursive' => true], 'Source creation backend contract mismatch');
}
$GLOBALS['api_response'] = '{"error":{"secret":"must not render"}}';
expect_true(strpos(render_page(), 'temporarily unavailable') !== false, 'Malformed source error exposed backend payload');
$GLOBALS['api_response'] = '{"error":"private backend detail"}';
expect_true(dhd_prayer_request('search', []) instanceof WP_Error
    && strpos(dhd_prayer_request('search', [])->get_error_message(), 'private backend detail') === false, 'Other operations exposed backend errors');
unset($GLOBALS['api_status']);
foreach (['{}', '{"source":null}', json_encode(['source' => array_merge($custom_source, ['recursive' => 'true'])]),
    json_encode(['source' => dhd_prayer_builtin_sources()['shorts']])] as $response) {
    $GLOBALS['api_response'] = $response;
    expect_true(strpos(render_page(), 'invalid response') !== false && $GLOBALS['user_meta'][7] === $saved_preferences, 'Invalid add response accepted');
}
$GLOBALS['catalog_response'] = json_encode(['sources' => array_values(dhd_prayer_builtin_sources())]);
reset_source_catalog();
$GLOBALS['api_response'] = json_encode(['source' => $custom_source]);
unset($_POST['prayer_source_recursive']);
$before = count($GLOBALS['requests']);
$catalog_before = $GLOBALS['catalog_requests'];
$html = render_page();
expect_true(count($GLOBALS['requests']) === $before + 1 && $GLOBALS['catalog_requests'] === $catalog_before + 1, 'Add triggered search or repeated catalog calls');
expect_true(end($GLOBALS['requests'])['body']['recursive'] === false, 'Unchecked recursion not sent as boolean false');
expect_true(strpos($html, 'S3 source added and selected.') !== false
    && strpos($html, 'Archive &lt;script&gt;alert(1)&lt;/script&gt;') !== false
    && strpos($html, 'Archive <script>') === false, 'Added label not escaped or success missing');
expect_true(preg_match('~name="prayer_sources\[\]" value="' . $custom_id . '"[^>]*checked~', $html) === 1, 'Added source not checked on same response');
expect_true(preg_match_all('~<input[^>]*name="prayer_sources\[\]"~', $html) === 5, 'Adding with saved None lost built-in catalog');
expect_true($GLOBALS['user_meta'][7] === array_merge($saved_preferences, ['dhd_prayer_sources' => [$custom_id]])
    && $GLOBALS['user_meta'][8]['dhd_prayer_sources'] === [], 'Addition changed unrelated preferences or another admin selection');
expect_true(preg_match('~id="dhd-prayer-search-form".*?</form>\s*<details id="dhd-prayer-add-source"~s', $html) === 1, 'Add form is nested in search form');
expect_true(dhd_prayer_valid_key('messages/Prayer.txt', 'private-archive'), 'Returned source did not refresh request cache');
$GLOBALS['catalog_response'] = json_encode(['sources' => $catalog_fixture]);
reset_source_catalog();
$_SERVER['REQUEST_METHOD'] = 'GET';
$GLOBALS['current_user_id'] = 8;
$html = render_page();
expect_true(strpos($html, 'value="' . $custom_id . '"') !== false
    && !preg_match('~name="prayer_sources\[\]"[^>]*checked~', $html), 'Shared source not visible or another admin saved None overwritten');
unset($GLOBALS['current_user_id']);
$authoritative_source = array_merge($custom_source, ['prefix' => 'replacement/']);
$GLOBALS['catalog_response'] = json_encode(['sources' => [$authoritative_source]]);
reset_source_catalog();
expect_true(!dhd_prayer_valid_key('messages/Prayer.txt', 'private-archive')
    && dhd_prayer_valid_key('replacement/Prayer.txt', 'private-archive')
    && !dhd_prayer_valid_key('Shorts/Prayer.txt'), 'Successful full catalog was not authoritative');
foreach (['not json', '{}', '{"sources":{}}', json_encode(['sources' => [$custom_source, $custom_source]]),
    json_encode(['sources' => [array_merge($custom_source, ['prefix' => '../'])]]),
    json_encode(['sources' => [array_merge($custom_source, ['recursive' => 'false'])]])] as $response) {
    $GLOBALS['catalog_response'] = $response;
    reset_source_catalog();
    expect_true(!dhd_prayer_valid_key('messages/Prayer.txt', 'private-archive')
        && dhd_prayer_valid_key('Shorts/Prayer.txt'), 'Malformed catalog did not fail closed to built-ins');
    expect_true(strpos(render_page(), 'Source catalog unavailable') !== false, 'Catalog failure warning missing');
}
$GLOBALS['catalog_status'] = 503;
$GLOBALS['catalog_response'] = json_encode(['sources' => $catalog_fixture]);
reset_source_catalog();
expect_true(dhd_prayer_source_selection([$custom_id]) === false
    && !dhd_prayer_valid_playback_url($custom_media_url, 'private-archive'), 'Catalog outage allowed custom selection or playback');
$_POST = ['key' => 'messages/Prayer.txt', 'bucket' => 'private-archive'];
$before = count($GLOBALS['requests']);
expect_failure('dhd_prayer_download', 400);
expect_failure('dhd_prayer_playback', 400);
expect_true(count($GLOBALS['requests']) === $before, 'Unknown custom key reached backend during catalog outage');
$existing_custom_id = 'custom-' . str_repeat('b', 32);
$GLOBALS['user_meta'][7]['dhd_prayer_sources'] = ['shorts', $existing_custom_id];
$GLOBALS['api_response'] = json_encode(['source' => $custom_source]);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $source_post;
$html = render_page();
expect_true(get_user_meta(7, 'dhd_prayer_sources', true) === ['shorts', $existing_custom_id, $custom_id],
    'Adding during catalog outage erased previously saved custom selections');
expect_true(strpos($html, 'S3 source added and selected.') !== false, 'Addition during catalog outage failed');
unset($GLOBALS['catalog_status']);
foreach (['s3://private-archive', 's3://private-archive/messages'] as $normalized_input) {
    reset_source_catalog();
    $_POST = array_merge($source_post, ['prayer_source_path' => $normalized_input]);
    $before = count($GLOBALS['requests']);
    $html = render_page();
    expect_true(count($GLOBALS['requests']) === $before + 1
        && end($GLOBALS['requests'])['body']['path'] === $normalized_input
        && strpos($html, 'S3 source added and selected.') !== false, 'Valid root or non-trailing-slash path rejected');
}
unset($GLOBALS['catalog_status'], $GLOBALS['catalog_response']);
reset_source_catalog();
$GLOBALS['user_meta'] = [];
$GLOBALS['catalog_response'] = json_encode(['sources' => $catalog_fixture]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$controller_html = render_page();
expect_true(preg_match('~<script id="dhd-prayer-live-controller">(.*?)</script>~s', $controller_html, $controller_match) === 1, 'Inline controller extraction failed');
$browser_harness = 'const controllerSource = ' . json_encode($controller_match[1]) . ";\n"
    . 'const renderedSources = ' . json_encode(array_keys(dhd_prayer_sources())) . ";\n" . <<<'JS'
const vm = require('node:vm');
const assert = require('node:assert/strict');
class Element {
    constructor() { this.listeners = {}; this.innerHTML = ''; this.textContent = ''; this.hidden = false; this.disabled = false; this.value = ''; this.checked = false; this.insertions = []; }
    addEventListener(name, callback) { this.listeners[name] = callback; }
    setAttribute() {}
    prepend() {}
    append() {}
    replaceChildren() { this.innerHTML = ''; }
    insertAdjacentHTML(position, html) { assert.equal(position, 'beforeend'); this.insertions.push(html); this.innerHTML += html; }
    async emit(name, event = {}) { await this.listeners[name]({preventDefault() {}, ...event}); await flush(); }
}
const elements = new Map();
const element = id => { if (!elements.has(id)) elements.set(id, new Element()); return elements.get(id); };
const sourceInputs = renderedSources.map(value => Object.assign(new Element(), {value, checked: true}));
const form = element('dhd-prayer-search-form');
form.elements = {prayer_query: {value: 'mercy'}, prayer_summary_enabled: {checked: false}, prayer_whole_word: {checked: false}};
form.querySelectorAll = () => sourceInputs;
const events = {};
let timers = [];
let nextTimer = 0;
let statuses = [];
const calls = [];
const jobId = 'a'.repeat(32);
let startReply = null;
const status = (cursor, rows, nextCursor, total, state = 'searching', summaryStatus = 'pending', sort = 'found') => ({
    jobId, query: 'mercy', cursor, rows, nextCursor, total, indexed: total, state, sort,
    error: null, hasMore: nextCursor < total, warnings: ['Source <warning>'],
    summary: {status: summaryStatus}, summaryHtml: summaryStatus
});
async function flush() { for (let turn = 0; turn < 20; turn++) await Promise.resolve(); }
async function tick() { const timer = timers.shift(); assert.ok(timer, 'Expected another poll'); timer.callback(); await flush(); }
async function fetchStub(url, options) {
    const fields = Object.fromEntries(options.body);
    calls.push({fields, options});
    assert.equal(fields.owner, undefined, 'Browser must never send owner');
    assert.equal(fields.nonce, 'nonce-dhd_prayer_live');
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.cache, 'no-store');
    if (fields.operation === 'start') {
        if (startReply) return startReply;
        return {ok: true, json: async () => ({success: true, data: {jobId}})};
    }
    if (fields.operation === 'cancel') return {ok: true, json: async () => ({success: true, data: {cancelled: true}})};
    assert.ok(statuses.length, 'Unexpected status request');
    const reply = statuses.shift();
    assert.equal(Number(fields.cursor), reply.cursor);
    assert.equal(fields.sort, reply.sort);
    if (reply.failure) return {ok: false, status: 400, json: async () => ({success: false, data: {message: 'Sort failed'}})};
    return {ok: true, json: async () => ({success: true, data: reply})};
}
const window = {fetch: fetchStub, AbortController, URLSearchParams, addEventListener: (name, callback) => { events[name] = callback; }};
vm.runInNewContext(controllerSource, {
    window, fetch: fetchStub, AbortController, URLSearchParams,
    document: {getElementById: element, createElement: () => new Element()},
    setTimeout: (callback, delay) => { const id = ++nextTimer; timers.push({id, callback, delay}); return id; },
    clearTimeout: id => { timers = timers.filter(timer => timer.id !== id); }
});
(async () => {
    const sort = element('prayer-sort');
    const rows = element('dhd-prayer-live-rows');
    assert.equal(sort.disabled, true);
    assert.equal(sort.value, 'found');
    await element('dhd-prayer-none').emit('click');
    assert.ok(sourceInputs.every(input => !input.checked));
    await element('dhd-prayer-all').emit('click');
    assert.ok(sourceInputs.every(input => input.checked));
    statuses.push(status(0, '<tr>first</tr>', 1, 1));
    await form.emit('submit');
    assert.equal(calls.find(call => call.fields.operation === 'start').fields.summarize, '0', 'AI must be opt-in');
    assert.equal(calls.find(call => call.fields.operation === 'start').fields.wholeWord, '0', 'Whole-word must be opt-in');
    form.elements.prayer_whole_word.checked = true;
    form.elements.prayer_query.value = 'changed query';
    assert.deepEqual(calls.find(call => call.fields.operation === 'start').options.body.getAll('sources[]'), renderedSources, 'Rendered dynamic sources must be included in browser search');
    assert.equal(rows.innerHTML, '<tr>first</tr>', 'First row must display while searching');
    assert.equal(sort.disabled, true);
    statuses.push(status(1, '', 1, 1));
    await tick();
    assert.equal(rows.innerHTML, '<tr>first</tr>', 'Empty status must not replace earlier rows');
    statuses.push(status(1, '<tr>second</tr>', 2, 3, 'complete'));
    await tick();
    assert.equal(sort.disabled, true, 'Completion with undrained rows must not unlock sort');
    statuses.push(status(2, '<tr>third</tr>', 3, 3, 'complete'));
    await tick();
    const discovery = '<tr>first</tr><tr>second</tr><tr>third</tr>';
    assert.equal(rows.innerHTML, discovery);
    assert.ok(calls.filter(call => call.fields.operation === 'status').every(call => !('wholeWord' in call.fields) && !('query' in call.fields)), 'Polling must use immutable job settings, not edited controls');
    assert.equal(sort.disabled, false, 'Pending summary must not block sorting');
    assert.equal(sort.value, 'found', 'Completion must not apply saved sort');
    statuses.push(status(3, '', 3, 3, 'complete', 'ready'));
    events.pagehide();
    await flush();
    events.pageshow({persisted: true});
    await flush();
    assert.equal(statuses.length, 0, 'Returning to completed results must resume a pending summary');
    assert.equal(timers.length, 0, 'Ready summary must end polling');
    assert.equal(element('dhd-prayer-live-summary').innerHTML, 'ready');
    sort.value = 'title';
    statuses.push(status(0, '<tr>sorted first</tr>', 1, 3, 'complete', 'ready', 'title'));
    await sort.emit('change');
    assert.equal(rows.innerHTML, discovery, 'Sorted chunks must not partially replace found rows');
    assert.equal(sort.disabled, true);
    assert.equal(calls.at(-1).fields.explicitSort, '1');
    statuses.push(status(1, '<tr>sorted remainder</tr>', 3, 3, 'complete', 'ready', 'title'));
    await tick();
    assert.equal(rows.innerHTML, '<tr>sorted first</tr><tr>sorted remainder</tr>');
    assert.equal(sort.disabled, false);
    assert.equal(sort.value, 'title');
    const sorted = rows.innerHTML;
    sort.value = 'oldest';
    statuses.push({...status(0, '', 0, 0, 'complete', 'ready', 'oldest'), failure: true});
    await sort.emit('change');
    assert.equal(rows.innerHTML, sorted, 'Failed sort must retain the visible results');
    assert.equal(sort.value, 'title');
    let resolveStart;
    startReply = new Promise(resolve => { resolveStart = resolve; });
    const starting = form.emit('submit');
    await flush();
    assert.equal(calls.filter(call => call.fields.operation === 'start').at(-1).fields.wholeWord, '1', 'Checked mode missing from next submission');
    assert.equal(calls.filter(call => call.fields.operation === 'start').at(-1).fields.query, 'changed query', 'Query must be captured on submission');
    await element('dhd-prayer-cancel').emit('click');
    resolveStart({ok: true, json: async () => ({success: true, data: {jobId: 'b'.repeat(32)}})});
    await starting;
    assert.ok(calls.some(call => call.fields.operation === 'cancel' && call.fields.jobId === 'b'.repeat(32)), 'Late start must be cancelled');
    startReply = null;
    statuses.push(status(0, '<tr>partial</tr>', 1, 1));
    await form.emit('submit');
    events.pagehide();
    await flush();
    assert.equal(timers.length, 0);
    events.pageshow({persisted: true});
    assert.equal(sort.disabled, true, 'Interrupted discovery must not enable sort');
    assert.equal(rows.innerHTML, '<tr>partial</tr>');
    assert.match(element('dhd-prayer-live-error').textContent, /interrupted/);
    statuses.push({...status(0, '<tr>last partial</tr>', 1, 1, 'failed'), error: 'Source failure'});
    await form.emit('submit');
    assert.equal(rows.innerHTML, '<tr>last partial</tr>', 'Failure must retain all available partial rows');
    assert.equal(sort.disabled, true, 'Failure must not enable sort');
    assert.match(element('dhd-prayer-live-progress').textContent, /incomplete/);
    assert.equal(timers.length, 0, 'Terminal failure must stop polling');
    assert.equal(statuses.length, 0);
    console.log('Inline browser controller: immediate append, drain-gated sort, independent summary, atomic sorting, failure retention, late cancellation and bfcache passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
JS;
$process = proc_open(['node'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
expect_true(is_resource($process), 'Node is required for the inline browser controller harness');
fwrite($pipes[0], $browser_harness);
fclose($pipes[0]);
$browser_output = stream_get_contents($pipes[1]);
$browser_error = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
expect_true(proc_close($process) === 0, 'Inline controller harness failed: ' . $browser_error);
echo "WordPress dynamic catalog, isolated source creation, per-admin selections, scoped media/downloads and fail-closed boundaries passed.\n";
echo $browser_output;
echo "WordPress legacy fallback and progressive live search capability/nonce, ownership, filters, incremental rows, validation and explicit sort tests passed.\n";