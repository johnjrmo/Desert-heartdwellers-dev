<?php
/**
 * Plugin Name: DHD Mobile Menu Left
 * Description: Left-aligns the mobile menu overlay (items and close button), which the theme right-justifies.
 */

if (!defined('ABSPATH')) {
    exit;
}

function dhd_mobile_menu_left_css() {
    // 599px matches the core Navigation block's mobile overlay breakpoint (600px).
    return '@media (max-width:599px){'
        . 'header.wp-block-template-part .wp-block-navigation__responsive-container-close{right:auto;left:0}'
        . 'header.wp-block-template-part .wp-block-navigation.items-justified-right{--navigation-layout-justification-setting:flex-start;--navigation-layout-justify:flex-start;--navigation-layout-align:flex-start}'
        . '}';
}

add_action('wp_head', function () {
    echo '<style id="dhd-mobile-menu-left">' . dhd_mobile_menu_left_css() . '</style>' . "\n";
}, 99);
