<?php

/**
 * Fired when the plugin is uninstalled.
 *
 * @since    1.0
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' )){
	exit;
}

//Deletes database tables and all their data on uninstall
global $wpdb;
$cart_table = $wpdb->prefix . "cartbounty";
$email_table = $wpdb->prefix . "cartbounty_emails";

if( preg_match( '/^[a-zA-Z0-9_]+$/D', $cart_table ) && preg_match( '/^[a-zA-Z0-9_]+$/D', $email_table ) ){ //Validating table names
	//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Removes CartBounty's validated custom database table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS `$cart_table`" );

	//phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Removes CartBounty's validated custom database table on uninstall.
	$wpdb->query( "DROP TABLE IF EXISTS `$email_table`" );
}

//Removing Custom options created with the plugin
delete_option( 'cartbounty_main_settings' );
delete_option( 'cartbounty_misc_settings' );
delete_option( 'cartbounty_exit_intent_settings' );
delete_option( 'cartbounty_automation_settings' );
delete_option( 'cartbounty_automation_steps' );
delete_option( 'cartbounty_automation_sends' );
delete_option( 'cartbounty_submitted_notices' );
delete_option( 'cartbounty_submitted_warnings' );
delete_option( 'cartbounty_report_settings' );
delete_option( 'cartbounty_link_secret' );

delete_metadata( 'user', 0, 'cartbounty_carts_per_page', '', true );
delete_metadata( 'user', 0, 'cartbounty_unsupported_plugin_notice', '', true );