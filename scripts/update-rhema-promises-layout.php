<?php

$postId = 41;
$post = get_post($postId);
if (!$post || $post->post_title !== 'Rhema') {
    WP_CLI::error('Expected Rhema page 41. No change made.');
}

$content = $post->post_content;
$labels = [
    'CLICK TO LOAD RANDOM RHEMA MESSAGE' => ['Load a random Rhema message'],
    'CLICK TO LOAD RANDOM RHEMA' => ['Load a random Rhema'],
    'LOAD A RANDOM RHEMA SHORT' => ['Load a random Rhema Short'],
    'SHOW A RANDOM BIBLE PROMISE' => ['Load a random Bible promise']
];
foreach ($labels as $old => $newValues) {
    $new = $newValues[0];
    $count = substr_count($content, $old);
    if ($count === 1) {
        $content = str_replace($old, $new, $content);
    } elseif (!str_contains($content, $new)) {
        WP_CLI::error("Expected one '$old' label, found $count. No change made.");
    }
}

$oldFrame = 'id="rhema-promise-result" title="Random Bible Promise and verses" src="/video-search/api/rhema/random-promise" width="100%" height="440" loading="lazy" referrerpolicy="no-referrer" style="display:block;width:100%;height:440px;';
$newFrame = 'id="rhema-promise-result" title="Random Bible Promise and verses" src="/video-search/api/rhema/random-promise" width="100%" height="120" loading="lazy" referrerpolicy="no-referrer" style="display:block;width:100%;height:120px;';
$frameCount = substr_count($content, $oldFrame);
if ($frameCount === 1) {
    $content = str_replace($oldFrame, $newFrame, $content);
} elseif (substr_count($content, $newFrame) !== 1) {
    WP_CLI::error('Could not safely update the promise iframe initial height. No change made.');
}

$promiseHeading = '<h2 class="has-text-align-center">Bible Promise of the Day</h2>';
$promiseStart = strrpos(substr($content, 0, strpos($content, $promiseHeading)), '<!-- wp:separator -->');
$promiseIframe = 'id="rhema-promise-result"';
$promiseEndMarker = '<!-- /wp:html -->';
$iframePosition = strpos($content, $promiseIframe);
if ($promiseStart === false || $iframePosition === false) {
    WP_CLI::error('Could not locate the complete Bible Promise section. No change made.');
}
$promiseEnd = strpos($content, $promiseEndMarker, $iframePosition);
if ($promiseEnd === false) {
    WP_CLI::error('Could not locate the end of the Bible Promise embed. No change made.');
}
$promiseEnd += strlen($promiseEndMarker);
$promiseBlock = substr($content, $promiseStart, $promiseEnd - $promiseStart);
$contentWithoutPromise = substr($content, 0, $promiseStart) . substr($content, $promiseEnd);
$choicesHeading = '<!-- wp:heading {"level":3} -->';
$choicesPosition = strpos($contentWithoutPromise, $choicesHeading);
if ($choicesPosition === false) {
    WP_CLI::error('Could not locate the Rhema choices heading. No change made.');
}
$content = substr($contentWithoutPromise, 0, $choicesPosition)
    . $promiseBlock . "\n\n"
    . substr($contentWithoutPromise, $choicesPosition);

if ($content === $post->post_content) {
    WP_CLI::success('Rhema labels and order are already up to date.');
    return;
}
$result = wp_update_post(['ID' => $postId, 'post_content' => $content], true);
if (is_wp_error($result)) {
    WP_CLI::error($result->get_error_message());
}
WP_CLI::success('Updated Rhema buttons and moved Bible Promises above the other choices.');