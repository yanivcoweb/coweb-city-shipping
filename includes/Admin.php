<?php
declare(strict_types=1);

namespace Coweb\CityShipping;

defined('ABSPATH') || exit;

/**
 * WooCommerce > משלוח לפי עיר: the delivery regions, the region of every locality, and
 * moving the whole setup between sites.
 */
final class Admin
{
    private const CAP  = 'manage_woocommerce';
    private const PAGE = 'coweb-city-shipping';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 60);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_coweb_city_shipping_regions', [self::class, 'save_regions']);
        add_action('admin_post_coweb_city_shipping_map', [self::class, 'save_map']);
        add_action('admin_post_coweb_city_shipping_export', [self::class, 'export']);
        add_action('admin_post_coweb_city_shipping_import', [self::class, 'import']);
        add_filter('plugin_action_links_' . plugin_basename(COWEB_CITY_SHIPPING_FILE), [self::class, 'action_links']);
    }

    public static function menu(): void
    {
        add_submenu_page('woocommerce', 'משלוח לפי עיר', 'משלוח לפי עיר', self::CAP, self::PAGE, [self::class, 'render']);
    }

    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::url()) . '">הגדרות</a>');
        return $links;
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::PAGE) === false) {
            return;
        }
        $ver = static fn(string $file): string => COWEB_CITY_SHIPPING_VERSION . '.' . (string) @filemtime(COWEB_CITY_SHIPPING_DIR . $file);
        wp_enqueue_style('coweb-city-shipping-admin', COWEB_CITY_SHIPPING_URL . 'assets/admin.css', [], $ver('assets/admin.css'));
        wp_enqueue_script('coweb-city-shipping-admin', COWEB_CITY_SHIPPING_URL . 'assets/admin.js', [], $ver('assets/admin.js'), true);
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('admin.php'));
    }

    /**
     * The shipping methods a region can point at: every method of every shipping zone,
     * except pickup.
     *
     * @return array<string,array{title:string,label:string}> Rate id ("flat_rate:25") => method.
     */
    private static function methods(): array
    {
        $out   = [];
        $zones = [];
        foreach (\WC_Shipping_Zones::get_zones() as $zone) {
            $zones[] = new \WC_Shipping_Zone((int) $zone['id']);
        }
        $zones[] = new \WC_Shipping_Zone(0);
        foreach ($zones as $zone) {
            foreach ($zone->get_shipping_methods(false) as $method) {
                if (in_array($method->id, ['local_pickup', 'pickup_location'], true)) {
                    continue;
                }
                $cost  = trim((string) $method->get_option('cost', ''));
                $label = $zone->get_zone_name() . ' › ' . $method->get_title();
                if ($cost !== '') {
                    $label .= ' (' . $cost . ')';
                }
                if (!$method->is_enabled()) {
                    $label .= ' — כבויה';
                }
                $out[$method->get_rate_id()] = ['title' => (string) $method->get_title(), 'label' => $label];
            }
        }
        return $out;
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $tabs = ['regions' => 'אזורים והגדרות', 'localities' => 'יישובים', 'transfer' => 'ייבוא וייצוא'];
        $tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'regions'; // phpcs:ignore WordPress.Security.NonceVerification
        if (!isset($tabs[$tab])) {
            $tab = 'regions';
        }
        echo '<div class="wrap coweb-ccs"><h1>משלוח לפי עיר</h1>';
        self::notice();
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            printf('<a class="nav-tab%s" href="%s">%s</a>', $key === $tab ? ' nav-tab-active' : '', esc_url(self::url(['tab' => $key])), esc_html($label));
        }
        echo '</nav>';
        if ($tab === 'localities') {
            self::tab_localities();
        } elseif ($tab === 'transfer') {
            self::tab_transfer();
        } else {
            self::tab_regions();
        }
        echo '</div>';
    }

    private static function notice(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification
        $code = isset($_GET['ccs_msg']) ? sanitize_key(wp_unslash($_GET['ccs_msg'])) : '';
        $n    = static fn(string $key): int => isset($_GET[$key]) ? (int) $_GET[$key] : 0;
        // phpcs:enable
        $messages = [
            'saved'        => ['success', 'ההגדרות נשמרו.'],
            'map_saved'    => ['success', sprintf('נשמרו שינויים ב-%d יישובים.', $n('ccs_n'))],
            'map_none'     => ['info', 'לא היו שינויים לשמור.'],
            'imported'     => ['success', 'ההגדרות יובאו: האזורים, שיוך היישובים והטקסטים הוחלפו.'],
            'csv_imported' => ['success', sprintf('הקובץ יובא: %d יישובים עודכנו. %d שורות דולגו כי היישוב לא נמצא ברשימה, %d כי שם האזור לא מוכר.', $n('ccs_n'), $n('ccs_u'), $n('ccs_r'))],
            'bad_file'     => ['error', 'לא ניתן לקרוא את הקובץ. צריך קובץ JSON שיוצא מהתוסף, או קובץ CSV במבנה של קובץ הייצוא.'],
        ];
        if (isset($messages[$code])) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($messages[$code][0]), esc_html($messages[$code][1]));
        }
    }

    private static function tab_regions(): void
    {
        $settings = Store::settings();
        $regions  = Store::regions();
        $methods  = self::methods();
        $counts   = array_count_values(Store::map());

        $row = static function (string $id, array $region, int $count) use ($methods): string {
            $options = '<option value="">— בחרו שיטת משלוח —</option>';
            foreach ($methods as $rate_id => $method) {
                $options .= sprintf('<option value="%s"%s>%s</option>', esc_attr($rate_id), selected($region['rate'], $rate_id, false), esc_html($method['label']));
            }
            if ($region['rate'] !== '' && !isset($methods[$region['rate']])) {
                $options .= sprintf('<option value="%s" selected>%s</option>', esc_attr($region['rate']), esc_html('לא נמצאה באתר הזה: ' . ($region['rate_title'] ?: $region['rate'])));
            }
            $is_new = strpos($id, 'new') === 0;
            return '<tr>'
                . sprintf('<td><input type="text" class="regular-text" name="regions[%s][name]" value="%s" placeholder="שם האזור"></td>', esc_attr($id), esc_attr($region['name']))
                . sprintf('<td><select name="regions[%s][rate]">%s</select></td>', esc_attr($id), $options)
                . '<td>' . ($is_new ? '' : (int) $count) . '</td>'
                . '<td>' . ($is_new ? '' : sprintf('<label><input type="checkbox" name="regions[%s][delete]" value="1"> מחיקה</label>', esc_attr($id))) . '</td>'
                . '</tr>';
        };

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="coweb_city_shipping_regions">';
        wp_nonce_field('coweb_city_shipping_regions');

        echo '<h2>אזורי חלוקה</h2>';
        echo '<p class="description">כל אזור מצביע על שיטת משלוח אחת של WooCommerce, והמחיר שלה הוא מחיר המשלוח לאזור. את המחיר עצמו משנים ב-<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=shipping')) . '">WooCommerce › הגדרות › משלוח</a>. שיטות משלוח שאף אזור לא מצביע עליהן (למשל איסוף עצמי) מוצגות לכל הלקוחות כרגיל.</p>';
        if (!$methods) {
            echo '<div class="notice notice-warning inline"><p>לא נמצאו שיטות משלוח באזורי המשלוח של WooCommerce. צריך להוסיף שם שיטת משלוח (למשל "תעריף קבוע") לכל אזור חלוקה.</p></div>';
        }
        echo '<table class="widefat striped coweb-ccs-regions"><thead><tr><th>שם האזור</th><th>שיטת משלוח</th><th>יישובים</th><th></th></tr></thead><tbody id="ccs-regions-body">';
        foreach ($regions as $id => $region) {
            echo $row($id, $region, $counts[$id] ?? 0); // phpcs:ignore WordPress.Security.EscapeOutput
        }
        if (!$regions) {
            echo $row('new0', ['name' => '', 'rate' => '', 'rate_title' => ''], 0); // phpcs:ignore WordPress.Security.EscapeOutput
        }
        echo '</tbody></table>';
        echo '<template id="ccs-region-template">' . $row('new__i__', ['name' => '', 'rate' => '', 'rate_title' => ''], 0) . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '<p><button type="button" class="button" id="ccs-add-region">הוספת אזור</button></p>';
        echo '<p class="description">מחיקת אזור משאירה את היישובים שלו בלי אזור.</p>';

        echo '<h2>הגדרות</h2><table class="form-table" role="presentation">';
        printf('<tr><th scope="row">הפעלה</th><td><label><input type="checkbox" name="enabled" value="1"%s> בחירת עיר מרשימה בקופה, ומחיר משלוח לפי האזור של העיר</label><p class="description">כשהתיבה לא מסומנת, או כשאין אף אזור, הקופה מתנהגת כאילו התוסף לא מותקן.</p></td></tr>', checked($settings['enabled'], true, false));
        printf('<tr><th scope="row">ברירת מחדל</th><td><label><input type="checkbox" name="preselect" value="1"%s> כשלעיר יש מחיר משלוח, המשלוח מסומן מראש (ולא איסוף עצמי)</label></td></tr>', checked($settings['preselect'], true, false));
        printf('<tr><th scope="row"><label for="ccs-msg-no-city">לפני שנבחרה עיר</label></th><td><input type="text" class="large-text" id="ccs-msg-no-city" name="msg_no_city" value="%s"><p class="description">השורה שמוצגת מתחת לאפשרויות המשלוח כל עוד הלקוח לא בחר עיר.</p></td></tr>', esc_attr($settings['msg_no_city']));
        printf('<tr><th scope="row"><label for="ccs-msg-no-region">עיר בלי אזור</label></th><td><textarea class="large-text" rows="2" id="ccs-msg-no-region" name="msg_no_region">%s</textarea><p class="description">מוצגת כשהלקוח בחר יישוב שלא משויך לאף אזור. במקום <code>{city}</code> יופיע שם היישוב.</p></td></tr>', esc_textarea($settings['msg_no_region']));
        printf('<tr><th scope="row"><label for="ccs-extra">יישובים נוספים</label></th><td><textarea class="large-text" rows="4" id="ccs-extra" name="extra">%s</textarea><p class="description">שמות שלא נמצאים ברשימה המובנית (%d יישובים), אחד בכל שורה. אחרי השמירה הם יופיעו בלשונית "יישובים".</p></td></tr>', esc_textarea(implode("\n", $settings['extra'])), count(Store::localities()) - count($settings['extra']));
        echo '</table>';
        submit_button('שמירה');
        echo '</form>';
    }

    private static function tab_localities(): void
    {
        $regions = Store::regions();
        if (!$regions) {
            echo '<div class="notice notice-warning inline"><p>עדיין אין אזורי חלוקה. צריך להגדיר אותם קודם בלשונית "אזורים והגדרות".</p></div>';
            return;
        }
        $all       = Store::localities();
        $map       = Store::map();
        $districts = array_values(array_unique(array_filter(array_column($all, 0))));
        sort($districts);

        $region_options = '<option value="">ללא אזור</option>';
        foreach ($regions as $id => $region) {
            $region_options .= sprintf('<option value="%s">%s</option>', esc_attr($id), esc_html($region['name']));
        }

        printf('<p>%d יישובים, מתוכם %d משויכים לאזור ו-%d ללא אזור. יישוב ללא אזור לא מקבל מחיר משלוח בקופה.</p>', count($all), count(array_intersect_key($map, $all)), count($all) - count(array_intersect_key($map, $all)));

        echo '<div class="coweb-ccs-toolbar">';
        echo '<input type="search" id="ccs-search" placeholder="חיפוש יישוב" autocomplete="off"> ';
        echo '<select id="ccs-filter-region"><option value="*">כל האזורים</option>' . $region_options . '</select> '; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '<select id="ccs-filter-district"><option value="*">כל המחוזות</option>';
        foreach ($districts as $district) {
            printf('<option value="%1$s">%1$s</option>', esc_attr($district));
        }
        echo '<option value="">ללא מחוז</option></select> ';
        echo '<span id="ccs-shown" class="description"></span>';
        echo '</div>';

        echo '<div class="coweb-ccs-toolbar">';
        echo '<label>להעביר את היישובים המסומנים אל <select id="ccs-bulk-region">' . $region_options . '</select></label> '; // phpcs:ignore WordPress.Security.EscapeOutput
        echo '<button type="button" class="button" id="ccs-bulk-apply">החלה על המסומנים</button>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="ccs-map-form">';
        echo '<input type="hidden" name="action" value="coweb_city_shipping_map">';
        echo '<input type="hidden" name="changes" id="ccs-changes" value="{}">';
        wp_nonce_field('coweb_city_shipping_map');
        echo '<p class="coweb-ccs-save"><button type="submit" class="button button-primary">שמירת השינויים</button> <span id="ccs-pending" class="description"></span></p>';

        echo '<table class="widefat striped coweb-ccs-localities"><thead><tr><th class="check-column"><input type="checkbox" id="ccs-check-all" aria-label="סימון כל היישובים המוצגים"></th><th>יישוב</th><th>מחוז</th><th>נפה</th><th>אזור חלוקה</th></tr></thead><tbody id="ccs-rows">';
        foreach ($all as $name => $info) {
            $name    = (string) $name;
            $current = $map[$name] ?? '';
            $options = $current === '' || !isset($regions[$current])
                ? $region_options
                : str_replace('value="' . esc_attr($current) . '"', 'value="' . esc_attr($current) . '" selected', $region_options);
            printf(
                '<tr data-n="%s" data-d="%s"><th class="check-column"><input type="checkbox" class="ccs-check"></th><td>%s</td><td>%s</td><td>%s</td><td><select class="ccs-region" data-name="%s">%s</select></td></tr>',
                esc_attr(Store::normalize($name)),
                esc_attr((string) $info[0]),
                esc_html($name),
                esc_html((string) $info[0]),
                esc_html((string) $info[1]),
                esc_attr($name),
                $options // phpcs:ignore WordPress.Security.EscapeOutput
            );
        }
        echo '</tbody></table>';
        echo '<p class="coweb-ccs-save"><button type="submit" class="button button-primary">שמירת השינויים</button></p>';
        echo '</form>';
    }

    private static function tab_transfer(): void
    {
        $export = static fn(string $format): string => wp_nonce_url(admin_url('admin-post.php?action=coweb_city_shipping_export&format=' . $format), 'coweb_city_shipping_export');

        echo '<h2>ייצוא</h2>';
        echo '<p><a class="button" href="' . esc_url($export('json')) . '">ייצוא כל ההגדרות (JSON)</a> <span class="description">אזורים, שיוך היישובים והטקסטים. מתאים להעברה לאתר אחר, למשל מאתר הבדיקות לאתר החי.</span></p>';
        echo '<p><a class="button" href="' . esc_url($export('csv')) . '">ייצוא שיוך היישובים (CSV)</a> <span class="description">טבלה שנפתחת באקסל: יישוב, מחוז, נפה, אזור חלוקה.</span></p>';

        echo '<h2>ייבוא</h2>';
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="coweb_city_shipping_import">';
        wp_nonce_field('coweb_city_shipping_import');
        echo '<p><input type="file" name="file" accept=".json,.csv" required></p>';
        echo '<ul class="ul-disc"><li><strong>קובץ JSON</strong> מחליף את כל ההגדרות: האזורים, שיוך היישובים והטקסטים. אזור מזוהה מול שיטת המשלוח לפי המזהה שלה, ואם המזהה לא קיים באתר הזה, לפי שם שיטת המשלוח.</li>';
        echo '<li><strong>קובץ CSV</strong> מעדכן רק את שיוך היישובים שמופיעים בו. העמודה הראשונה היא שם היישוב והאחרונה היא שם האזור, כפי שהוא מוגדר כאן. תא אזור ריק מסיר את היישוב מהאזור שלו.</li></ul>';
        submit_button('ייבוא', 'secondary');
        echo '</form>';
    }

    private static function guard(string $action): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die('אין הרשאה.', '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private static function back(string $tab, array $args): void
    {
        wp_safe_redirect(self::url(array_merge(['tab' => $tab], $args)));
        exit;
    }

    public static function save_regions(): void
    {
        self::guard('coweb_city_shipping_regions');
        $methods = self::methods();
        $old     = Store::regions();
        $posted  = isset($_POST['regions']) && is_array($_POST['regions']) ? wp_unslash($_POST['regions']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $regions = [];
        $next    = 1;
        foreach ($posted as $id => $row) {
            $id   = sanitize_key((string) $id);
            $name = sanitize_text_field((string) ($row['name'] ?? ''));
            if ($name === '' || !empty($row['delete'])) {
                continue;
            }
            $rate = sanitize_text_field((string) ($row['rate'] ?? ''));
            if (!isset($old[$id])) {
                while (isset($old['r' . $next]) || isset($regions['r' . $next])) {
                    $next++;
                }
                $id = 'r' . $next;
            }
            $regions[$id] = [
                'name'       => $name,
                'rate'       => $rate,
                // A method that is not on this site (imported settings) keeps the title it came with.
                'rate_title' => isset($methods[$rate]) ? $methods[$rate]['title'] : (($old[$id]['rate'] ?? null) === $rate ? $old[$id]['rate_title'] : ''),
            ];
        }
        Store::save_regions($regions);

        $extra = [];
        foreach (preg_split('/\R/u', (string) wp_unslash($_POST['extra'] ?? '')) ?: [] as $line) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            $line = sanitize_text_field($line);
            if ($line !== '') {
                $extra[$line] = $line;
            }
        }
        Store::save_settings([
            'enabled'       => !empty($_POST['enabled']),
            'preselect'     => !empty($_POST['preselect']),
            'msg_no_city'   => sanitize_text_field((string) wp_unslash($_POST['msg_no_city'] ?? '')), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'msg_no_region' => sanitize_textarea_field((string) wp_unslash($_POST['msg_no_region'] ?? '')), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'extra'         => array_values($extra),
        ]);
        Store::save_map(Store::map()); // Drops localities of deleted regions and of removed extra names.
        self::flush_rates();
        self::back('regions', ['ccs_msg' => 'saved']);
    }

    public static function save_map(): void
    {
        self::guard('coweb_city_shipping_map');
        $changes = json_decode((string) wp_unslash($_POST['changes'] ?? '{}'), true); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if (!is_array($changes) || !$changes) {
            self::back('localities', ['ccs_msg' => 'map_none']);
        }
        $map     = Store::map();
        $regions = Store::regions();
        $all     = Store::localities();
        $count   = 0;
        foreach ($changes as $name => $region) {
            $name   = (string) $name;
            $region = (string) $region;
            if (!isset($all[$name]) || ($region !== '' && !isset($regions[$region]))) {
                continue;
            }
            if (($map[$name] ?? '') === $region) {
                continue;
            }
            if ($region === '') {
                unset($map[$name]);
            } else {
                $map[$name] = $region;
            }
            $count++;
        }
        Store::save_map($map);
        self::flush_rates();
        self::back('localities', $count ? ['ccs_msg' => 'map_saved', 'ccs_n' => $count] : ['ccs_msg' => 'map_none']);
    }

    public static function export(): void
    {
        self::guard('coweb_city_shipping_export');
        $format = isset($_GET['format']) ? sanitize_key(wp_unslash($_GET['format'])) : 'json';
        $host   = sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $file   = 'coweb-city-shipping-' . $host . '-' . gmdate('Y-m-d');
        nocache_headers();
        if ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $file . '.csv"');
            $regions = Store::regions();
            $map     = Store::map();
            $out     = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['יישוב', 'מחוז', 'נפה', 'אזור חלוקה']);
            foreach (Store::localities() as $name => $info) {
                $region = $map[$name] ?? '';
                fputcsv($out, [(string) $name, (string) $info[0], (string) $info[1], isset($regions[$region]) ? $regions[$region]['name'] : '']);
            }
            fclose($out);
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file . '.json"');
        echo wp_json_encode(Store::export(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    public static function import(): void
    {
        self::guard('coweb_city_shipping_import');
        $tmp  = isset($_FILES['file']['tmp_name']) ? (string) $_FILES['file']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $name = isset($_FILES['file']['name']) ? strtolower((string) $_FILES['file']['name']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            self::back('transfer', ['ccs_msg' => 'bad_file']);
        }
        $raw = (string) file_get_contents($tmp);
        if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
            $raw = substr($raw, 3);
        }
        if (substr($name, -5) === '.json') {
            self::import_json($raw);
        }
        self::import_csv($raw);
    }

    private static function import_json(string $raw): void
    {
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['plugin'] ?? '') !== Plugin::SLUG || !is_array($data['regions'] ?? null) || !is_array($data['map'] ?? null)) {
            self::back('transfer', ['ccs_msg' => 'bad_file']);
        }
        $regions = [];
        foreach ($data['regions'] as $id => $region) {
            $id   = sanitize_key((string) $id);
            $name = sanitize_text_field((string) ($region['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            $regions[$id] = [
                'name'       => $name,
                'rate'       => sanitize_text_field((string) ($region['rate'] ?? '')),
                'rate_title' => sanitize_text_field((string) ($region['rate_title'] ?? '')),
            ];
        }
        $in       = is_array($data['settings'] ?? null) ? $data['settings'] : [];
        $defaults = Store::defaults();
        Store::save_settings([
            'enabled'       => (bool) ($in['enabled'] ?? $defaults['enabled']),
            'preselect'     => (bool) ($in['preselect'] ?? $defaults['preselect']),
            'msg_no_city'   => sanitize_text_field((string) ($in['msg_no_city'] ?? $defaults['msg_no_city'])),
            'msg_no_region' => sanitize_textarea_field((string) ($in['msg_no_region'] ?? $defaults['msg_no_region'])),
            'extra'         => array_values(array_filter(array_map('sanitize_text_field', array_map('strval', (array) ($in['extra'] ?? []))))),
        ]);
        Store::save_regions($regions);
        $map = [];
        foreach ($data['map'] as $locality => $region) {
            $map[(string) $locality] = sanitize_key((string) $region);
        }
        Store::save_map($map);
        self::flush_rates();
        self::back('transfer', ['ccs_msg' => 'imported']);
    }

    private static function import_csv(string $raw): void
    {
        $by_name = [];
        foreach (Store::regions() as $id => $region) {
            $by_name[trim($region['name'])] = $id;
        }
        $map     = Store::map();
        $updated = 0;
        $unknown = 0;
        $bad     = 0;
        $rows    = 0;
        foreach (preg_split('/\R/u', $raw) ?: [] as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, strpos($line, "\t") !== false ? "\t" : (substr_count($line, ';') > substr_count($line, ',') ? ';' : ','), '"', '');
            if (count($cells) < 2) {
                continue;
            }
            $city   = trim((string) $cells[0]);
            $region = trim((string) end($cells));
            if ($i === 0 && $city === 'יישוב') {
                continue;
            }
            $rows++;
            $name = Store::match($city);
            if ($name === '') {
                $unknown++;
                continue;
            }
            if ($region !== '' && !isset($by_name[$region])) {
                $bad++;
                continue;
            }
            $target = $region === '' ? '' : $by_name[$region];
            if (($map[$name] ?? '') === $target) {
                continue;
            }
            if ($target === '') {
                unset($map[$name]);
            } else {
                $map[$name] = $target;
            }
            $updated++;
        }
        if ($rows === 0) {
            self::back('transfer', ['ccs_msg' => 'bad_file']);
        }
        Store::save_map($map);
        self::flush_rates();
        self::back('transfer', ['ccs_msg' => 'csv_imported', 'ccs_n' => $updated, 'ccs_u' => $unknown, 'ccs_r' => $bad]);
    }

    /** WooCommerce caches the rates of a cart; a changed mapping must not wait for the cart to change. */
    private static function flush_rates(): void
    {
        if (class_exists('\WC_Cache_Helper')) {
            \WC_Cache_Helper::get_transient_version('shipping', true);
        }
    }
}
