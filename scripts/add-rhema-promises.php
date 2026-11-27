<?php

$postId = 41;
$post = get_post($postId);
if (!$post || $post->post_title !== 'Rhema') {
    WP_CLI::error('Expected the published Rhema page (post 41). No change made.');
}

$content = $post->post_content;
$marker = 'id="rhema-promise-result"';
$fragment = <<<'HTML'

<!-- wp:separator -->
<hr class="wp-block-separator"/>
<!-- /wp:separator -->

<!-- wp:heading {"textAlign":"center"} -->
<h2 class="has-text-align-center">Bible Promise of the Day</h2>
<!-- /wp:heading -->

<!-- wp:paragraph {"align":"center"} -->
<p class="has-text-align-center">A promise section with its related scripture verses, selected at random.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->
<div class="wp-block-buttons is-content-justification-center"><!-- wp:button -->
<div class="wp-block-button"><form action="/video-search/api/rhema/random-promise" method="get" target="rhema-promise-result" style="display:flex;justify-content:center"><button type="submit" class="wp-block-button__link">SHOW A RANDOM BIBLE PROMISE</button></form></div>
<!-- /wp:button --></div>
<!-- /wp:buttons -->

<!-- wp:html -->
<iframe name="rhema-promise-result" id="rhema-promise-result" title="Random Bible Promise and verses" src="/video-search/api/rhema/random-promise" width="100%" height="440" loading="lazy" referrerpolicy="no-referrer" style="display:block;width:100%;height:440px;border:1px solid #d8d8d8;margin:16px auto;background:#fff;"></iframe>
<!-- /wp:html -->

HTML;

if (!str_contains($content, $marker)) {
    $anchor = '<!-- /wp:columns -->';
    if (substr_count($content, $anchor) !== 1) {
        WP_CLI::error('Expected one Rhema video columns block. No change made.');
    }
    $content = str_replace($anchor, $anchor . $fragment, $content, $count);
    if ($count !== 1) {
        WP_CLI::error('Could not add the promise section safely. No change made.');
    }
}

$oldFrameIds = 'var frameIds = ["rhema-image-result", "rhema-youtube-result", "rhema-short-result"];';
$newFrameIds = 'var frameIds = ["rhema-image-result", "rhema-youtube-result", "rhema-short-result", "rhema-promise-result"];';
if (str_contains($content, $oldFrameIds)) {
    $content = str_replace($oldFrameIds, $newFrameIds, $content, $count);
    if ($count !== 1) {
        WP_CLI::error('Could not register the promise iframe resize handler. No change made.');
    }
} elseif (!str_contains($content, $newFrameIds)) {
    WP_CLI::error('Could not find the Rhema iframe resize handler. No change made.');
}

if ($content !== $post->post_content) {
    $result = wp_update_post(['ID' => $postId, 'post_content' => $content], true);
    if (is_wp_error($result)) {
        WP_CLI::error($result->get_error_message());
    }
    WP_CLI::success('Added the random Bible Promise section to the Rhema page.');
} else {
    WP_CLI::success('The Bible Promise section is already installed on the Rhema page.');
}