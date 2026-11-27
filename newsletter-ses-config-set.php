<?php
/**
 * Tag Email Subscribers confirmation messages for SES event publishing.
 */
function dhd_is_newsletter_confirmation_mail( $subject ) {
    return stripos( (string) $subject, 'Confirm your subscription to ' ) === 0;
}

add_filter( 'pre_wp_mail', function ( $return, $atts ) {
    if ( null !== $return || ! dhd_is_newsletter_confirmation_mail( $atts['subject'] ?? '' ) || ! function_exists( 'icegram_mailer' ) ) {
        return $return;
    }

    $client = icegram_mailer()->client ?? null;
    if ( ! is_object( $client ) || ! method_exists( $client, 'send' ) ) {
        return $return;
    }

    $icegram_callback = array( $client, 'send' );
    if ( false === has_filter( 'pre_wp_mail', $icegram_callback ) ) {
        return $return;
    }

    remove_filter( 'pre_wp_mail', $icegram_callback, 10 );

    $restore_icegram = function () use ( $icegram_callback ) {
        if ( false === has_filter( 'pre_wp_mail', $icegram_callback ) ) {
            add_filter( 'pre_wp_mail', $icegram_callback, 10, 2 );
        }
    };

    add_action( 'phpmailer_init', $restore_icegram, PHP_INT_MAX );
    add_action( 'shutdown', $restore_icegram, PHP_INT_MAX );

    return $return;
}, 9, 2 );

add_filter( 'wp_mail', function ( $args ) {
    $subject = isset( $args['subject'] ) ? (string) $args['subject'] : '';
    if ( ! dhd_is_newsletter_confirmation_mail( $subject ) ) {
        return $args;
    }

    $header = 'X-SES-CONFIGURATION-SET: dhd-newsletter-delivery-events';
    $headers = $args['headers'] ?? array();
    if ( is_string( $headers ) ) {
        if ( stripos( $headers, 'X-SES-CONFIGURATION-SET:' ) === false ) {
            $headers = trim( $headers . "\n" . $header );
        }
    } else {
        $has_configuration_set = false;
        foreach ( $headers as $existing_header ) {
            if ( stripos( (string) $existing_header, 'X-SES-CONFIGURATION-SET:' ) === 0 ) {
                $has_configuration_set = true;
                break;
            }
        }
        if ( ! $has_configuration_set ) {
            $headers[] = $header;
        }
    }

    $args['headers'] = $headers;
    return $args;
}, 20 );
