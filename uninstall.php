<?php
/**
 * Uninstall handler for the Gravity Forms Sender Add-On.
 *
 * Runs only when the plugin is deleted from the plugins screen, and only when
 * Gravity Forms itself is not also being removed from the site.
 *
 * @package GravityFormsSender
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Feed definitions belong to the add-on table shared by every GF feed add-on.
// Deleting rows here is the framework's own contract (GFAddOn::uninstall does the
// same), never a DROP of the shared table.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->delete( $wpdb->prefix . 'gf_addon_feed', array( 'addon_slug' => 'sender' ), array( '%s' ) );
// phpcs:enable

delete_option( 'gravityformsaddon_sender_settings' );

delete_transient( 'gfsender_groups' );
delete_transient( 'gfsender_fields' );

// Per-entry delivery records.
$feed_meta_keys = $wpdb->get_col(
	$wpdb->prepare( "SELECT DISTINCT meta.meta_key FROM {$wpdb->prefix}gf_entry_meta AS meta WHERE meta.meta_key LIKE %s", 'gfsender_feed_%' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
);

if ( $feed_meta_keys ) {
	$placeholders = implode( ',', array_fill( 0, count( $feed_meta_keys ), '%s' ) );
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->prefix}gf_entry_meta WHERE meta_key IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$feed_meta_keys
		)
	);
}
