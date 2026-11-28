<?php
/**
 * Plugin Name: Coweb City Shipping
 * Description: מחיר משלוח לפי עיר: שדה העיר בקופה הופך לרשימה עם חיפוש של יישובי ישראל, כל יישוב משויך לאזור חלוקה, ולכל אזור שיטת משלוח של WooCommerce עם המחיר שלה.
 * Version:     1.0.0
 * Author:      Coweb
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Text Domain: coweb-city-shipping
 * Update URI:  false
 */

defined( 'ABSPATH' ) || exit;

define( 'COWEB_CITY_SHIPPING_VERSION', '1.0.0' );
define( 'COWEB_CITY_SHIPPING_FILE', __FILE__ );
define( 'COWEB_CITY_SHIPPING_DIR', plugin_dir_path( __FILE__ ) );
define( 'COWEB_CITY_SHIPPING_URL', plugin_dir_url( __FILE__ ) );

// PSR-4 for the plugin namespace: Coweb\CityShipping\Foo → includes/Foo.php
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Coweb\\CityShipping\\';
		if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}
		$file = COWEB_CITY_SHIPPING_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>Coweb City Shipping דורש את WooCommerce פעיל.</p></div>';
				}
			);
			return;
		}
		\Coweb\CityShipping\Plugin::init();
	}
);
