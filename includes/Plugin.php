<?php
declare(strict_types=1);

namespace Coweb\CityShipping;

defined('ABSPATH') || exit;

/**
 * Delivery price by the customer's city.
 *
 * The prices stay in WooCommerce: every delivery region points at one shipping method of a
 * shipping zone. This plugin only decides which of those methods a city gets to see.
 */
final class Plugin
{
    public const SLUG = 'coweb-city-shipping';

    public static function init(): void
    {
        Checkout::init();
        if (is_admin()) {
            Admin::init();
        }
    }
}
