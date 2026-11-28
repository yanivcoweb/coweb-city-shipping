<?php
declare(strict_types=1);

namespace Coweb\CityShipping;

defined('ABSPATH') || exit;

/**
 * What the plugin knows: the list of localities, the delivery regions, and which locality
 * belongs to which region.
 */
final class Store
{
    public const OPTION_SETTINGS = 'coweb_city_shipping_settings';
    public const OPTION_REGIONS  = 'coweb_city_shipping_regions';
    public const OPTION_MAP      = 'coweb_city_shipping_map';

    /** @var array<string,array{0:string,1:string}>|null */
    private static ?array $localities = null;
    /** @var array<string,string>|null Normalised name => locality name. */
    private static ?array $index = null;

    /** @return array{enabled:bool,preselect:bool,msg_no_city:string,msg_no_region:string,extra:string[]} */
    public static function defaults(): array
    {
        return [
            'enabled'       => true,
            'preselect'     => true,
            'msg_no_city'   => 'בחרו עיר / יישוב כדי לראות את מחיר המשלוח.',
            'msg_no_region' => 'ל{city} אין כרגע משלוח דרך האתר. אפשר לבחור באיסוף עצמי, או ליצור איתנו קשר להצעת מחיר למשלוח.',
            'extra'         => [],
        ];
    }

    public static function settings(): array
    {
        $saved = get_option(self::OPTION_SETTINGS, []);
        $out   = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        $out['enabled']   = (bool) $out['enabled'];
        $out['preselect'] = (bool) $out['preselect'];
        $out['extra']     = array_values(array_filter(array_map('strval', (array) $out['extra'])));
        return $out;
    }

    /** @return array<string,array{name:string,rate:string,rate_title:string}> Region id => region. */
    public static function regions(): array
    {
        $saved = get_option(self::OPTION_REGIONS, []);
        $out   = [];
        foreach (is_array($saved) ? $saved : [] as $id => $region) {
            if (!is_array($region) || ($region['name'] ?? '') === '') {
                continue;
            }
            $out[(string) $id] = [
                'name'       => (string) $region['name'],
                'rate'       => (string) ($region['rate'] ?? ''),
                'rate_title' => (string) ($region['rate_title'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return array<string,string> Locality name => region id. Localities without a region are absent. */
    public static function map(): array
    {
        $saved = get_option(self::OPTION_MAP, []);
        return is_array($saved) ? $saved : [];
    }

    public static function save_settings(array $settings): void
    {
        update_option(self::OPTION_SETTINGS, array_merge(self::defaults(), $settings), true);
        self::$localities = null;
        self::$index      = null;
    }

    public static function save_regions(array $regions): void
    {
        update_option(self::OPTION_REGIONS, $regions, true);
    }

    /** Keeps only real localities and existing regions. */
    public static function save_map(array $map): void
    {
        $regions = self::regions();
        $all     = self::localities();
        $clean   = [];
        foreach ($map as $name => $region) {
            if (isset($all[$name]) && is_string($region) && isset($regions[$region])) {
                $clean[(string) $name] = $region;
            }
        }
        ksort($clean);
        update_option(self::OPTION_MAP, $clean, false);
    }

    /** The plugin changes the checkout only when it is switched on and has a region to work with. */
    public static function active(): bool
    {
        return self::settings()['enabled'] && self::regions() && self::localities();
    }

    /** @return array<string,array{0:string,1:string}> Locality name => [district, sub-district]. */
    public static function localities(): array
    {
        if (self::$localities === null) {
            $file = COWEB_CITY_SHIPPING_DIR . 'data/localities-il.php';
            $data = is_readable($file) ? require $file : [];
            $data = is_array($data) ? $data : [];
            foreach (self::settings()['extra'] as $name) {
                $data[$name] ??= ['', ''];
            }
            $data = (array) apply_filters('coweb_city_shipping_localities', $data);
            if (class_exists('\Collator')) {
                $collator = new \Collator('he_IL');
                uksort($data, static fn($a, $b) => $collator->compare((string) $a, (string) $b));
            } else {
                ksort($data);
            }
            self::$localities = $data;
        }
        return self::$localities;
    }

    /** Spelling differences that should not matter: "קריית"/"קרית", hyphens, quotes, spaces. */
    public static function normalize(string $name): string
    {
        $name = preg_replace('/[\s"\'׳״`\-־–().,]+/u', '', $name) ?? '';
        return str_replace(['יי', 'וו'], ['י', 'ו'], $name);
    }

    /** The locality a typed or saved city stands for, or '' when it is not on the list. */
    public static function match(string $city): string
    {
        $city = trim($city);
        if ($city === '') {
            return '';
        }
        $all = self::localities();
        if (isset($all[$city])) {
            return $city;
        }
        if (self::$index === null) {
            self::$index = [];
            foreach ($all as $name => $_) {
                self::$index[self::normalize((string) $name)] = (string) $name;
            }
            // The everyday names of the two big merged cities.
            foreach (['תל אביב' => 'תל אביב - יפו', 'מודיעין' => 'מודיעין-מכבים-רעות'] as $short => $full) {
                if (isset($all[$full])) {
                    self::$index[self::normalize($short)] ??= $full;
                }
            }
        }
        return self::$index[self::normalize($city)] ?? '';
    }

    /** Region id of a city; '' when it has no region, null when the city is not on the list. */
    public static function region(string $city): ?string
    {
        $name = self::match($city);
        if ($name === '') {
            return null;
        }
        $region = self::map()[$name] ?? '';
        return isset(self::regions()[$region]) ? $region : '';
    }

    /** Everything the admin set up, for moving it to another site. */
    public static function export(): array
    {
        return [
            'plugin'   => Plugin::SLUG,
            'version'  => COWEB_CITY_SHIPPING_VERSION,
            'settings' => self::settings(),
            'regions'  => self::regions(),
            'map'      => self::map(),
        ];
    }
}
