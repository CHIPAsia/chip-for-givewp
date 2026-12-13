<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package GiveWPCHIP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	die;
}

global $wpdb;

delete_option( 'chip-for-givewp-webhook' );

/*
 * Records that the stored keys were migrated to encrypted form; it only means
 * something while the plugin is installed.
 */
delete_option( 'chip_givewp_secrets_encrypted' );

/*
 * The CHIP secret keys are plugin configuration: leaving them behind keeps a
 * usable credential in the database after the plugin is gone.
 *
 * The settings are read and rewritten directly, without give_get_settings() and
 * give_delete_option(), so the cleanup also runs when GiveWP is no longer
 * loaded at uninstall time.
 */
$chip_give_settings = get_option( 'give_settings', null );

if ( is_array( $chip_give_settings ) ) {
	foreach ( array_keys( $chip_give_settings ) as $chip_setting_key ) {
		if ( preg_match( '/^chip-(test-)?secret-key$/', $chip_setting_key ) ) {
			unset( $chip_give_settings[ $chip_setting_key ] );
		}
	}

	update_option( 'give_settings', $chip_give_settings );
}

/*
 * The per-form overrides are stored as _give_chip-secret-key and
 * _give_chip-test-secret-key. GiveWP keeps form meta in its own
 * {prefix}give_formmeta table and routes get_post_meta()/update_post_meta() on
 * a donation form to it, so deleting postmeta rows alone leaves the credentials
 * behind on GiveWP 4.x. Both tables are cleaned: postmeta for installs that
 * still hold them there, give_formmeta for the current layout.
 */
$chip_meta_keys   = array( '_give_chip-secret-key', '_give_chip-test-secret-key' );
$chip_meta_tables = array(
	$wpdb->postmeta,
	$wpdb->prefix . 'give_formmeta',
);

foreach ( $chip_meta_tables as $chip_meta_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup; no cache entry to invalidate.
	$chip_table_exists = $wpdb->get_var(
		$wpdb->prepare( 'SHOW TABLES LIKE %s', $chip_meta_table )
	);

	if ( $chip_table_exists !== $chip_meta_table ) {
		continue;
	}

	$chip_placeholders = implode( ',', array_fill( 0, count( $chip_meta_keys ), '%s' ) );
	$chip_delete_sql   = 'DELETE FROM ' . $chip_meta_table . ' WHERE meta_key IN (' . $chip_placeholders . ')';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Statement is built from a $wpdb table name plus %s placeholders, then prepared.
	$wpdb->query( $wpdb->prepare( $chip_delete_sql, $chip_meta_keys ) );
}

/*
 * Cached CHIP public keys are keyed by company uid and are only useful while
 * the plugin is installed.
 */
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup; no cache entry to invalidate.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( 'gwp_chip_public_key_' ) . '%'
	)
);
