<?php
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if (!$admins || !function_exists('dhd_prayer_page')) {
    WP_CLI::error('Administrator or Prophetic Search plugin unavailable.');
}
wp_set_current_user($admins[0]);
$old_summary = get_user_meta($admins[0], 'dhd_prayer_summary_enabled', true);
$old_sort = get_user_meta($admins[0], 'dhd_prayer_sort', true);
$old_sources = get_user_meta($admins[0], 'dhd_prayer_sources', true);
$old_query = get_user_meta($admins[0], 'dhd_prayer_query', true);
$whole_word_exists = metadata_exists('user', $admins[0], 'dhd_prayer_whole_word');
$old_whole_word = get_user_meta($admins[0], 'dhd_prayer_whole_word', true);
try {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_REQUEST = [];
    ob_start();
    dhd_prayer_page();
    $initial_html = ob_get_clean();
    foreach (['id="dhd-prayer-live-controller"', 'dhd_prayer_live', 'dhd-prayer-live-results',
        'name="prayer_sources_present"', 'dhd-prayer-all', 'dhd-prayer-none', "sort.value = 'found'",
        "data.state === 'complete' && !data.hasMore", "rows.insertAdjacentHTML('beforeend', data.rows)"] as $required) {
        if (strpos($initial_html, $required) === false) throw new RuntimeException('Missing progressive bootstrap: ' . $required);
    }
    foreach (array_keys(dhd_prayer_sources()) as $source) {
        if (strpos($initial_html, 'value="' . esc_attr($source) . '"') === false) throw new RuntimeException('Missing source: ' . $source);
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = [
        '_wpnonce' => wp_create_nonce('dhd_prayer_search'),
        'prayer_query' => 'mercy',
        'prayer_sort' => 'oldest',
        'prayer_sources_present' => '1',
        'prayer_sources' => array_keys(dhd_prayer_sources()),
    ];
    $_REQUEST = $_POST;
    ob_start();
    dhd_prayer_page();
    $html = ob_get_clean();
    $unknown_prophet = null;
    foreach (dhd_prayer_catalog() as $source) {
        if ($source['bucket'] === 'desert-heartdwellers' && $source['prefix'] === 'unknown-prophet/'
            && $source['label'] === 'Unknown Prophet') {
            $unknown_prophet = $source;
            break;
        }
    }
    if (!$unknown_prophet) throw new RuntimeException('Live Unknown Prophet source is missing.');
    $sample = ['key' => 'unknown-prophet/Source label verification.txt', 'bucket' => 'desert-heartdwellers',
        'title' => 'Source label verification', 'preview' => 'mercy', 'recordedDate' => null, 'mediaType' => null];
    $sample_rows = dhd_prayer_rows([$sample], 'mercy');
    if (!preg_match('~<tr>.*?</td>\s*<td>(.*?)</td>~s', $sample_rows, $source_cell)
        || $source_cell[1] !== $unknown_prophet['label']) {
        throw new RuntimeException('Result source cell did not use the configured checkbox label.');
    }
    foreach (['Prophetic Search Engine', 'Source', 'Recorded On', 'Come Pray With Me', 'Play Video', 'Play Audio', 'Download DOCX'] as $required) {
        if (strpos($html, $required) === false) {
            throw new RuntimeException('Missing live page element: ' . $required);
        }
    }
    if (strpos($html, 'PRAYER_SEARCH_TOKEN') !== false || strpos($html, 'X-Amz-Signature') !== false) {
        throw new RuntimeException('Unexpected credential or signed URL in rendered search.');
    }
    foreach (['id="dhd-prayer-fallback"', 'Showing 1-', 'Page 1 of', 'data-direction="4"', 'Previous', 'Next', 'dhd_prayer_page_results', 'prayer_snapshot_id'] as $required) {
        if (strpos($html, $required) === false) {
            throw new RuntimeException('Missing live pagination element: ' . $required);
        }
    }
    foreach ([$initial_html, $html] as $rendered) {
        if (strpos($rendered, DHD_PRAYER_SEARCH_TOKEN) !== false || strpos($rendered, 'X-Amz-Signature') !== false) {
            throw new RuntimeException('Credentials or signed URL exposed to browser.');
        }
    }
    $_POST = ['_wpnonce' => wp_create_nonce('dhd_prayer_search'), 'prayer_query' => 'mercy', 'prayer_sources_present' => '1'];
    $_REQUEST = $_POST;
    ob_start();
    dhd_prayer_page();
    $none_html = ob_get_clean();
    if (get_user_meta($admins[0], 'dhd_prayer_sources', true) !== [] || strpos($none_html, 'Select at least one') === false) {
        throw new RuntimeException('Explicit None was not persisted and rejected.');
    }
    WP_CLI::success('Progressive GET bootstrap, four source controls, explicit None, and synchronous POST fallback verified.');
} finally {
    if ($whole_word_exists) update_user_meta($admins[0], 'dhd_prayer_whole_word', $old_whole_word);
    else delete_user_meta($admins[0], 'dhd_prayer_whole_word');
    if ($old_summary === '') delete_user_meta($admins[0], 'dhd_prayer_summary_enabled');
    else update_user_meta($admins[0], 'dhd_prayer_summary_enabled', $old_summary);
    if ($old_sort === '') delete_user_meta($admins[0], 'dhd_prayer_sort');
    else update_user_meta($admins[0], 'dhd_prayer_sort', $old_sort);
    if ($old_sources === '') delete_user_meta($admins[0], 'dhd_prayer_sources');
    else update_user_meta($admins[0], 'dhd_prayer_sources', $old_sources);
    if ($old_query === '') delete_user_meta($admins[0], 'dhd_prayer_query');
    else update_user_meta($admins[0], 'dhd_prayer_query', $old_query);
}