<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package GiveWPCHIP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	die;
}

if ( ! function_exists( 'chip_givewp_uninstall_site' ) ) {
	/**
	 * Removes the CHIP data of the current site.
	 *
	 * Kept in a function so the network loop below can run it once per site: on
	 * multisite, WordPress includes uninstall.php once, for the site the request
	 * runs on, so without the loop every other site keeps its secret keys.
	 *
	 * @return void
	 */
	function chip_givewp_uninstall_site() {
		global $wpdb;

		delete_option( 'chip-for-givewp-webhook' );

		/*
		 * Records that the stored keys were migrated to encrypted form; it only
		 * means something while the plugin is installed.
		 */
		delete_option( 'chip_givewp_secrets_encrypted' );

		/*
		 * The CHIP secret keys are plugin configuration: leaving them behind
		 * keeps a usable credential in the database after the plugin is gone.
		 *
		 * The settings are read and rewritten directly, without
		 * give_get_settings() and give_delete_option(), so the cleanup also runs
		 * when GiveWP is no longer loaded at uninstall time.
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
		 * {prefix}give_formmeta table and routes get_post_meta() and
		 * update_post_meta() on a donation form to it, so deleting postmeta rows
		 * alone leaves the credentials behind on GiveWP 4.x. Both tables are
		 * cleaned: postmeta for installs that still hold them there,
		 * give_formmeta for the current layout.
		 */
		$chip_meta_keys = array( '_give_chip-secret-key', '_give_chip-test-secret-key' );

		// postmeta: where older GiveWP versions kept the per-form values.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup; no cache entry to invalidate.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s)",
				$chip_meta_keys[0],
				$chip_meta_keys[1]
			)
		);

		// give_formmeta: where GiveWP 4.x keeps them, when the table exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup; no cache entry to invalidate.
		$chip_formmeta_exists = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'give_formmeta' )
		);

		if ( $wpdb->prefix . 'give_formmeta' === $chip_formmeta_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup; no cache entry to invalidate.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}give_formmeta WHERE meta_key IN (%s,%s)",
					$chip_meta_keys[0],
					$chip_meta_keys[1]
				)
			);
		}

		/*
		 * Cached CHIP public keys are keyed by company uid and are only useful
		 * while the plugin is installed.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup; no cache entry to invalidate.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'gwp_chip_public_key_' ) . '%'
			)
		);
	}
}

/*
 * On a network, WordPress runs uninstall.php once, for the site the request
 * happens to run on, so every site is cleaned explicitly. On a very large
 * network this loops over every site id in one request; a site-option marker
 * and a cron job would be the alternative, at the cost of leaving the keys in
 * place until the job runs.
 */
if ( is_multisite() && function_exists( 'get_sites' ) ) {
	$chip_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $chip_site_ids as $chip_site_id ) {
		switch_to_blog( $chip_site_id );
		chip_givewp_uninstall_site();
		restore_current_blog();
	}
} else {
	chip_givewp_uninstall_site();
}
