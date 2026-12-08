<?php
/**
 * Removes plugin options when the plugin is deleted from the Plugins screen.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'relatable_api_key' );
delete_option( 'relatable_person_ids' );
