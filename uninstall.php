<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

// Drop all plugin tables

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}gv_settings" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}gv_purchases" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}gv_templates" );

// Optionally delete pages
$pages = ['gift-voucher', 'voucher-download'];
foreach ( $pages as $slug ) {
    $page = get_page_by_path( $slug );
    if ( $page ) wp_delete_post( $page->ID, true );
}
