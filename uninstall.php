<?php
// Removes the plugin's settings when the plugin is deleted (not when it is only deactivated).
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'coweb_city_shipping_settings' );
delete_option( 'coweb_city_shipping_regions' );
delete_option( 'coweb_city_shipping_map' );
