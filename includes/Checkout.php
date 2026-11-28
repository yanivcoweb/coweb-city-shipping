<?php
declare(strict_types=1);

namespace Coweb\CityShipping;

defined('ABSPATH') || exit;

/**
 * The customer's side: the city field as a searchable list, and only the shipping method
 * of the city's region offered next to the methods the plugin does not manage (pickup…).
 *
 * Fails open: when the method a region points at cannot be found, nothing is hidden.
 */
final class Checkout
{
    public static function init(): void
    {
        add_filter('woocommerce_default_address_fields', [self::class, 'city_field'], 20);
        add_filter('woocommerce_checkout_get_value', [self::class, 'checkout_value'], 10, 2);
        add_action('woocommerce_checkout_update_order_review', [self::class, 'remember_other_address']);
        add_action('woocommerce_calculated_shipping', [self::class, 'calculator_used']);
        add_filter('woocommerce_cart_shipping_packages', [self::class, 'ship_to_billing'], 20);
        add_filter('woocommerce_package_rates', [self::class, 'package_rates'], 20, 2);
        add_filter('woocommerce_shipping_chosen_method', [self::class, 'default_method'], 20, 2);
        add_action('woocommerce_review_order_after_shipping', [self::class, 'note_row']);
        add_action('woocommerce_cart_totals_after_shipping', [self::class, 'note_row']);
        add_action('woocommerce_after_checkout_validation', [self::class, 'validate'], 10, 2);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
    }

    /** Billing and shipping city, on checkout and in My account: a list instead of free text. */
    public static function city_field(array $fields): array
    {
        if (!isset($fields['city']) || !Store::active()) {
            return $fields;
        }
        $names = array_map('strval', array_keys(Store::localities()));
        $fields['city']['type']        = 'select';
        $fields['city']['options']     = ['' => 'בחרו עיר / יישוב'] + array_combine($names, $names);
        $fields['city']['input_class'] = array_merge((array) ($fields['city']['input_class'] ?? []), ['coweb-city-select']);
        $fields['city']['class']       = array_merge((array) ($fields['city']['class'] ?? []), ['update_totals_on_change']);
        return $fields;
    }

    /** A city saved as free text before the list existed ("קריית גת") selects its list entry. */
    public static function checkout_value($value, $input)
    {
        if (($input !== 'billing_city' && $input !== 'shipping_city') || !Store::active()) {
            return $value;
        }
        $customer = WC()->customer;
        if ($value === null && $customer) {
            $value = $input === 'billing_city' ? $customer->get_billing_city() : $customer->get_shipping_city();
        }
        $name = Store::match((string) $value);
        return $name !== '' ? $name : null;
    }

    /** Set while the customer ticked "ship to a different address" (or used the cart's shipping calculator). */
    private const OTHER_ADDRESS = 'coweb_city_shipping_other_address';

    /** The checkout form as it stands on every refresh of the order summary. */
    public static function remember_other_address($post_data): void
    {
        if (!WC()->session) {
            return;
        }
        parse_str((string) $post_data, $form);
        WC()->session->set(self::OTHER_ADDRESS, !empty($form['ship_to_different_address']));
    }

    public static function calculator_used(): void
    {
        if (WC()->session) {
            WC()->session->set(self::OTHER_ADDRESS, true);
        }
    }

    /** True when the delivery goes to the billing address: no other address was asked for. */
    private static function to_billing(): bool
    {
        if (!Store::active() || get_option('woocommerce_ship_to_destination') !== 'billing' || !WC()->customer) {
            return false;
        }
        if (isset($_POST['woocommerce-process-checkout-nonce'])) { // phpcs:ignore WordPress.Security.NonceVerification -- placing the order: WooCommerce verifies it.
            return empty($_POST['ship_to_different_address']); // phpcs:ignore WordPress.Security.NonceVerification
        }
        return !(WC()->session && WC()->session->get(self::OTHER_ADDRESS));
    }

    /**
     * Without "ship to a different address" the delivery is priced by the billing address
     * everywhere, the cart page included. WooCommerce does this on the checkout page only: a
     * returning customer's saved shipping address would otherwise price the cart by another city.
     *
     * @param array<int,array<string,mixed>> $packages
     */
    public static function ship_to_billing($packages)
    {
        if (!is_array($packages) || !self::to_billing()) {
            return $packages;
        }
        $customer = WC()->customer;
        if (trim((string) $customer->get_billing_city()) === '') {
            return $packages;
        }
        foreach ($packages as $i => $package) {
            if (!isset($package['destination']) || !is_array($package['destination'])) {
                continue;
            }
            $packages[$i]['destination'] = array_merge($package['destination'], [
                'country'   => $customer->get_billing_country(),
                'state'     => $customer->get_billing_state(),
                'postcode'  => $customer->get_billing_postcode(),
                'city'      => $customer->get_billing_city(),
                'address'   => $customer->get_billing_address(),
                'address_1' => $customer->get_billing_address(),
                'address_2' => $customer->get_billing_address_2(),
            ]);
        }
        return $packages;
    }

    /** The city the delivery is priced by. */
    private static function destination_city(): string
    {
        $packages = WC()->shipping() ? WC()->shipping()->get_packages() : [];
        $first    = $packages ? reset($packages) : null;
        if (is_array($first) && isset($first['destination']['city'])) {
            return (string) $first['destination']['city'];
        }
        return (string) WC()->customer->get_shipping_city();
    }

    /**
     * Which of the offered rates carry a region's price.
     *
     * A region names its rate by id ("flat_rate:25"). On a site where the ids differ (settings
     * imported from another site) the method's title is used instead.
     *
     * @param array<string,\WC_Shipping_Rate> $rates
     * @return array<string,string[]> Rate id => region ids.
     */
    private static function managed(array $rates): array
    {
        $out = [];
        foreach (Store::regions() as $id => $region) {
            if ($region['rate'] === '') {
                continue;
            }
            if (isset($rates[$region['rate']])) {
                $out[$region['rate']][] = $id;
                continue;
            }
            if ($region['rate_title'] === '') {
                continue;
            }
            foreach ($rates as $rate_id => $rate) {
                if ($rate instanceof \WC_Shipping_Rate && trim($rate->get_label()) === $region['rate_title']) {
                    $out[(string) $rate_id][] = $id;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Leaves the rate of the city's region. No city yet, or a city without a region: no
     * regional rate at all.
     *
     * @param array<string,\WC_Shipping_Rate> $rates
     * @param array<string,mixed>             $package
     */
    public static function package_rates($rates, $package)
    {
        if (!is_array($rates) || !Store::active()) {
            return $rates;
        }
        $managed = self::managed($rates);
        if (!$managed) {
            return $rates;
        }
        $region = Store::region((string) ($package['destination']['city'] ?? ''));
        $keep   = [];
        if ($region !== null && $region !== '') {
            foreach ($managed as $rate_id => $region_ids) {
                if (in_array($region, $region_ids, true)) {
                    $keep[$rate_id] = true;
                }
            }
            if (!$keep) {
                return $rates; // This region's method is missing or renamed: do not hide the others.
            }
        }
        foreach ($managed as $rate_id => $_) {
            if (!isset($keep[$rate_id])) {
                unset($rates[$rate_id]);
            }
        }
        return $rates;
    }

    /**
     * Once a city brings a delivery price, delivery is the preselected option, not pickup.
     * WooCommerce asks for a default whenever the offered options change.
     *
     * @param mixed                           $default
     * @param array<string,\WC_Shipping_Rate> $rates
     */
    public static function default_method($default, $rates)
    {
        if (!is_array($rates) || !Store::active() || !Store::settings()['preselect']) {
            return $default;
        }
        $managed = self::managed($rates);
        return $managed ? (string) array_key_first($managed) : $default;
    }

    /** One line under the shipping options when no delivery price is shown. */
    public static function note_row(): void
    {
        if (!Store::active() || !WC()->customer || !WC()->cart || !WC()->cart->needs_shipping()) {
            return;
        }
        $city   = self::destination_city();
        $region = Store::region($city);
        if ($region !== null && $region !== '') {
            return;
        }
        $settings = Store::settings();
        $text     = $region === null
            ? $settings['msg_no_city']
            : str_replace('{city}', Store::match($city), $settings['msg_no_region']);
        if (trim($text) === '') {
            return;
        }
        echo '<tr class="coweb-city-shipping-note"><td colspan="2">' . esc_html($text) . '</td></tr>';
    }

    /**
     * @param array<string,mixed> $data
     * @param \WP_Error           $errors
     */
    public static function validate($data, $errors): void
    {
        if (!Store::active()) {
            return;
        }
        $keys = ['billing_city'];
        if (!empty($data['ship_to_different_address'])) {
            $keys[] = 'shipping_city';
        }
        foreach ($keys as $key) {
            $city = trim((string) ($data[$key] ?? ''));
            if ($city !== '' && Store::match($city) === '') {
                $errors->add($key . '_list', 'בחרו את העיר / היישוב מתוך הרשימה.');
            }
        }
    }

    public static function enqueue(): void
    {
        if (!Store::active() || !function_exists('is_checkout')) {
            return;
        }
        if (!(is_checkout() || is_cart() || is_wc_endpoint_url('edit-address'))) {
            return;
        }
        $ver = static fn(string $file): string => COWEB_CITY_SHIPPING_VERSION . '.' . (string) @filemtime(COWEB_CITY_SHIPPING_DIR . $file);
        wp_enqueue_style('select2');
        wp_enqueue_style('coweb-city-shipping', COWEB_CITY_SHIPPING_URL . 'assets/city-select.css', ['select2'], $ver('assets/city-select.css'));
        wp_enqueue_script('coweb-city-shipping', COWEB_CITY_SHIPPING_URL . 'assets/city-select.js', ['jquery', 'selectWoo'], $ver('assets/city-select.js'), true);
        wp_localize_script('coweb-city-shipping', 'cowebCityShipping', [
            'rtl'       => is_rtl(),
            'noResults' => 'לא נמצא יישוב בשם הזה',
        ]);
    }
}
