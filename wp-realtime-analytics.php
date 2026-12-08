<?php
/**
 * Plugin Name: Brink Multimedia Analytics
 * Plugin URI: https://www.brink-multimedia.nl
 * Description: Real-time, privacy-vriendelijke statistieken en marketing dashboard voor WordPress.
 * Version: 5.7.0
 * Author: Brink Multimedia
 * Author URI: https://www.brink-multimedia.nl
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Update URI: false
 */

if (!defined('ABSPATH')) exit;

define('WPA_TABLE_STATS', 'brink_analytics_stats');
define('WPA_TABLE_DAILY', 'brink_analytics_daily_summary');
define('WPA_TABLE_GOALS', 'brink_analytics_goals');
define('WPA_TABLE_FUNNELS', 'brink_analytics_funnel_steps');
define('WPA_DB_VERSION', '5.7.0');
define('WPA_PLUGIN_VERSION', '5.7.0');

require_once __DIR__ . '/includes/dagtotalen.php';
require_once __DIR__ . '/includes/slanker.php';

// ---------------------------------------------------------------------
// GitHub Auto-Updater (lichtgewicht, geen externe library)
// ---------------------------------------------------------------------
define('WPA_GITHUB_OWNER_REPO', 'Brinkmulti/wp-realtime-analytics'); // 'eigenaar/repo'

add_filter('pre_set_site_transient_update_plugins', 'wpa_github_check_update');
function wpa_github_check_update($transient) {
    if (empty($transient->checked) || WPA_GITHUB_OWNER_REPO === '') {
        return $transient;
    }

    $plugin_slug = plugin_basename(__FILE__);
    $release = get_transient('wpa_github_release_cache');

    if (false === $release) {
        $response = wp_remote_get(
            'https://api.github.com/repos/' . WPA_GITHUB_OWNER_REPO . '/releases/latest',
            array(
                'headers' => array('Accept' => 'application/vnd.github.v3+json'),
                'timeout' => 10,
            )
        );

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            set_transient('wpa_github_release_cache', array(), 15 * MINUTE_IN_SECONDS);
            wpa_debug_log('GitHub update-check mislukt: ' . (is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_response_code($response)));
            return $transient;
        }

        $data = json_decode(wp_remote_retrieve_body($response));
        $release = array(
            'tag_name'    => isset($data->tag_name) ? $data->tag_name : '',
            'zipball_url' => isset($data->zipball_url) ? $data->zipball_url : '',
            'html_url'    => isset($data->html_url) ? $data->html_url : '',
            'body'        => isset($data->body) ? $data->body : '',
            'published_at' => isset($data->published_at) ? $data->published_at : '',
        );
        set_transient('wpa_github_release_cache', $release, 12 * HOUR_IN_SECONDS);
    }

    if (!empty($release['tag_name'])) {
        $github_versie = ltrim($release['tag_name'], 'v');

        if (version_compare(WPA_PLUGIN_VERSION, $github_versie, '<')) {
            $plugin_info = new stdClass();
            $plugin_info->slug = current(explode('/', $plugin_slug));
            $plugin_info->plugin = $plugin_slug;
            $plugin_info->new_version = $github_versie;
            $plugin_info->package = $release['zipball_url'];
            $plugin_info->url = $release['html_url'];

            $transient->response[$plugin_slug] = $plugin_info;
        }
    }
    return $transient;
}

add_filter('upgrader_source_selection', 'wpa_github_fix_mapnaam', 10, 3);
function wpa_github_fix_mapnaam($source, $remote_source, $upgrader) {
    global $wp_filesystem;
    if (isset($upgrader->skin->plugin_info) && $upgrader->skin->plugin_info['Name'] === 'Brink Multimedia Analytics') {
        $juiste_mapnaam = dirname(plugin_basename(__FILE__));
        $nieuwe_bron = trailingslashit($remote_source) . $juiste_mapnaam;
        if ($wp_filesystem->move($source, $nieuwe_bron)) {
            return trailingslashit($nieuwe_bron);
        }
    }
    return $source;
}

// ---------------------------------------------------------------------
// Kleine hulpfuncties (Feature #36: optionele debug-logging)
// ---------------------------------------------------------------------
function wpa_debug_log($message) {
    if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
        error_log('[Brink Analytics] ' . $message);
    }
}

function wpa_get_hash_secret() {
    $secret = get_option('wpa_hash_secret');
    if (!$secret) {
        $secret = wp_generate_password(32, false, false);
        add_option('wpa_hash_secret', $secret);
    }
    return $secret;
}

// Feature #25: IP-anonimisering (extra laag bovenop de HMAC-hash)
function wpa_anonymize_ip($ip) {
    if (!get_option('wpa_anonymize_ip', true)) {
        return $ip;
    }
    if (strpos($ip, '.') !== false) { // IPv4: laatste octet wissen
        $parts = explode('.', $ip);
        $parts[3] = '0';
        return implode('.', $parts);
    }
    if (strpos($ip, ':') !== false) { // IPv6: laatste 80 bits wissen
        $parts = explode(':', $ip);
        for ($i = 4; $i < count($parts); $i++) { $parts[$i] = '0'; }
        return implode(':', $parts);
    }
    return $ip;
}

// Feature #8: Kanaal-groepering
function wpa_get_channel($referrer, $utm_source, $utm_medium) {
    if (!empty($utm_medium) && in_array(strtolower($utm_medium), array('cpc', 'ppc', 'paid', 'ads'), true)) {
        return 'Betaald';
    }
    if (!empty($utm_source)) {
        return 'Campagne';
    }
    if (empty($referrer)) {
        return 'Direct';
    }
    $host = wp_parse_url($referrer, PHP_URL_HOST);
    if (!$host) return 'Direct';
    $social_hosts = array('facebook.com', 'instagram.com', 'linkedin.com', 'twitter.com', 'x.com', 'tiktok.com', 'pinterest.com', 'youtube.com');
    $search_hosts = array('google.', 'bing.com', 'duckduckgo.com', 'yahoo.com', 'ecosia.org');
    foreach ($social_hosts as $s) {
        if (strpos($host, $s) !== false) return 'Social';
    }
    foreach ($search_hosts as $s) {
        if (strpos($host, $s) !== false) return 'Organisch';
    }
    return 'Referral';
}

// Zorgt dat bezoeken uit oudere plugin-versies (die het apparaattype soms
// net iets anders spelden, bv. 'mobile' i.p.v. 'Mobiel') tóch in dezelfde
// grafiekbalk vallen als nieuwe bezoeken van hetzelfde type.
function wpa_normalize_device_label($raw) {
    $raw = strtolower(trim((string) $raw));
    if (strpos($raw, 'mobile') !== false || strpos($raw, 'mobiel') !== false || strpos($raw, 'telefoon') !== false || strpos($raw, 'phone') !== false) {
        return 'Mobiel';
    }
    if (strpos($raw, 'tablet') !== false || strpos($raw, 'ipad') !== false) {
        return 'Tablet';
    }
    if (strpos($raw, 'desktop') !== false || $raw === '') {
        return 'Desktop';
    }
    return 'Overig';
}

function wpa_get_trend_html($current, $prev) {
    if ($prev == 0) return '<span style="font-size:12px;color:#888;">N/A</span>';
    $diff = $current - $prev;
    $perc = round(($diff / $prev) * 100);
    $color = $diff >= 0 ? '#4caf50' : '#f44336';
    $arrow = $diff >= 0 ? '▲' : '▼';
    $sign = $diff > 0 ? '+' : '';
    return "<span style='font-size:13px; color:$color; font-weight:500;'>$arrow ".abs($perc)."% ($sign$diff)</span>";
}

// ---------------------------------------------------------------------
// Database
// ---------------------------------------------------------------------
function wpa_create_tables() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    $table_stats = $wpdb->prefix . WPA_TABLE_STATS;
    $sql_stats = "CREATE TABLE $table_stats (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        visit_time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
        visitor_hash varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        page_url varchar(255) NOT NULL,
        referrer varchar(255) DEFAULT '' NOT NULL,
        device varchar(20) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT 'desktop' NOT NULL,
        os varchar(50) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT '' NOT NULL,
        browser varchar(50) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT '' NOT NULL,
        utm_campaign varchar(100) DEFAULT '' NOT NULL,
        utm_source varchar(100) DEFAULT '' NOT NULL,
        utm_medium varchar(100) DEFAULT '' NOT NULL,
        event_type varchar(20) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT 'pageview' NOT NULL,
        event_name varchar(255) DEFAULT '' NOT NULL,
        event_value varchar(255) DEFAULT '' NOT NULL,
        country varchar(50) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT '' NOT NULL,
        time_on_page int(11) DEFAULT 0 NOT NULL,
        scroll_depth int(11) DEFAULT 0 NOT NULL,
        is_entrance tinyint(1) DEFAULT 0 NOT NULL,
        goal_id bigint(20) DEFAULT NULL,
        funnel_step_id bigint(20) DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY visit_time (visit_time),
        KEY event_type_time (event_type, visit_time),
        KEY page_url_event (page_url(191), event_type),
        KEY visitor_event_time (visitor_hash, event_type, visit_time),
        KEY entrance_time (event_type, is_entrance, visit_time),
        KEY goal_id (goal_id),
        KEY funnel_step_id (funnel_step_id)
    ) $charset_collate;";

    $table_daily = $wpdb->prefix . WPA_TABLE_DAILY;
    $sql_daily = "CREATE TABLE $table_daily (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        summary_date date NOT NULL,
        page_url varchar(255) NOT NULL,
        total_views int(11) DEFAULT 0 NOT NULL,
        unique_visitors int(11) DEFAULT 0 NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY date_url (summary_date, page_url(191))
    ) $charset_collate;";

    // Feature #11: meerdere conversiedoelen i.p.v. één losse optie
    $table_goals = $wpdb->prefix . WPA_TABLE_GOALS;
    $sql_goals = "CREATE TABLE $table_goals (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        name varchar(100) NOT NULL,
        url_pattern varchar(255) NOT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";

    // Feature #12: conversietrechter (stappen)
    $table_funnels = $wpdb->prefix . WPA_TABLE_FUNNELS;
    $sql_funnels = "CREATE TABLE $table_funnels (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        step_order int(11) NOT NULL DEFAULT 0,
        name varchar(100) NOT NULL,
        url_pattern varchar(255) NOT NULL,
        PRIMARY KEY  (id)
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql_stats);
    dbDelta($sql_daily);
    dbDelta($sql_goals);
    dbDelta($sql_funnels);
    wpa_dag_tabellen_maken();
}

register_activation_hook(__FILE__, 'wpa_activate_plugin');
function wpa_activate_plugin() {
    global $wpdb;
    $ruw = $wpdb->prefix . WPA_TABLE_STATS;
    $nieuwe_installatie = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ruw)) !== $ruw;
    wpa_create_tables();
    wpa_get_hash_secret();
    update_option('wpa_db_version', WPA_DB_VERSION);
    // v5.7.0: nieuwe sites bewaren ruwe hits 45 dagen; bestaande sites houden hun eigen instelling
    if ($nieuwe_installatie) {
        add_option('wpa_retention_days_raw', 45, '', 'no');
        update_option('wpa_slanker_klaar', 1, false);
    }

    if (!wp_next_scheduled('wpa_daily_cleanup_event')) {
        wp_schedule_event(wpa_nachtelijk_tijdstip('03:30'), 'daily', 'wpa_daily_cleanup_event');
    }
    if (!wp_next_scheduled('wpa_weekly_email_event')) {
        wp_schedule_event(time(), 'daily', 'wpa_weekly_email_event');
    }
    // Feature #29: dagelijkse controle op afwijkend verkeer
    if (!wp_next_scheduled('wpa_anomaly_check_event')) {
        wp_schedule_event(time(), 'daily', 'wpa_anomaly_check_event');
    }

    // Feature #12: standaard Administrator-capability voor dashboardtoegang
    $admin_role = get_role('administrator');
    if ($admin_role && !$admin_role->has_cap('view_brink_analytics')) {
        $admin_role->add_cap('view_brink_analytics');
    }
}

register_deactivation_hook(__FILE__, 'wpa_deactivate_plugin');
function wpa_deactivate_plugin() {
    wp_clear_scheduled_hook('wpa_weekly_email_event');
    wp_clear_scheduled_hook('wpa_daily_cleanup_event');
    wp_clear_scheduled_hook('wpa_anomaly_check_event');
    wp_clear_scheduled_hook('wpa_dag_inhaal_event');
    wp_clear_scheduled_hook('wpa_slanker_event');
}

register_uninstall_hook(__FILE__, 'wpa_uninstall_plugin');
function wpa_uninstall_plugin() {
    foreach (wp_roles()->roles as $role_slug => $role_info) {
        $role_obj = get_role($role_slug);
        if ($role_obj && $role_obj->has_cap('view_brink_analytics')) {
            $role_obj->remove_cap('view_brink_analytics');
        }
    }
}

add_action('plugins_loaded', 'wpa_maybe_upgrade_db');
function wpa_maybe_upgrade_db() {
    $vorige_db = (string) get_option('wpa_db_version');
    if ($vorige_db !== WPA_DB_VERSION) {
        wpa_create_tables();

        // v5.6.0: dagtotalen invoeren en alle nog aanwezige ruwe data terugrekenen
        if (version_compare($vorige_db, '5.6.0', '<')) {
            wpa_dag_migratie();
        }
        // v5.7.0: opschoning 's nachts laten lopen en de ruwe tabel eenmalig slanker maken
        if (version_compare($vorige_db, '5.7.0', '<')) {
            wp_clear_scheduled_hook('wpa_daily_cleanup_event');
            if (!get_option('wpa_slanker_klaar') && !wp_next_scheduled('wpa_slanker_event')) {
                wp_schedule_single_event(wpa_nachtelijk_tijdstip('04:00'), 'wpa_slanker_event');
            }
        }
        // Zonder geplande opschoning wordt er ook niets samengevat
        if (!wp_next_scheduled('wpa_daily_cleanup_event')) {
            wp_schedule_event(wpa_nachtelijk_tijdstip('03:30'), 'daily', 'wpa_daily_cleanup_event');
        }
        wpa_retag_goal_funnel_matches();
        wpa_force_admin_options_no_autoload();

        // De rapportage-cron liep tot v5.3.x altijd wekelijks, ongeacht de
        // gekozen frequentie-instelling — hierdoor kon "dagelijks" nooit vaker
        // dan wekelijks daadwerkelijk versturen. Op bestaande sites plannen we
        // 'm hier opnieuw in als dagelijkse tik.
        $next = wp_next_scheduled('wpa_weekly_email_event');
        if ($next && wp_get_schedule('wpa_weekly_email_event') !== 'daily') {
            wp_unschedule_event($next, 'wpa_weekly_email_event');
            wp_schedule_event(time(), 'daily', 'wpa_weekly_email_event');
        }

        update_option('wpa_db_version', WPA_DB_VERSION);
    }
    wpa_get_hash_secret();
}

// Eenmalige (her)koppeling van bestaande rijen aan doelen/trechterstappen via
// de oude LIKE-methode — dit is de enige plek waar die kostbare scan nog
// gebeurt, en dat gebeurt bewust alleen bij een upgrade of wanneer een
// beheerder de doelen/trechter aanpast, niet bij elke dashboardweergave.
function wpa_retag_goal_funnel_matches() {
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;

    $wpdb->query("UPDATE $table SET goal_id = NULL");
    foreach (wpa_get_goals() as $goal) {
        if (empty($goal->url_pattern)) continue;
        $wpdb->query($wpdb->prepare(
            "UPDATE $table SET goal_id = %d WHERE event_type='pageview' AND page_url LIKE %s AND goal_id IS NULL",
            $goal->id, '%' . $wpdb->esc_like($goal->url_pattern) . '%'
        ));
    }

    $wpdb->query("UPDATE $table SET funnel_step_id = NULL");
    foreach (wpa_get_funnel_steps() as $step) {
        if (empty($step->url_pattern)) continue;
        $wpdb->query($wpdb->prepare(
            "UPDATE $table SET funnel_step_id = %d WHERE event_type='pageview' AND page_url LIKE %s AND funnel_step_id IS NULL",
            $step->id, '%' . $wpdb->esc_like($step->url_pattern) . '%'
        ));
    }

    delete_transient('wpa_kanalen_cache');
}

// Forceert autoload=no op opties die uitsluitend in wp-admin gebruikt worden,
// zodat ze niet op elke front-end paginaweergave worden meegeladen. Werkt
// betrouwbaar op elke ondersteunde WP-versie (5.8+) door delete+add te
// gebruiken i.p.v. te vertrouwen op update_option()'s autoload-parameter,
// die pas sinds WP 6.4 consistent bij bestaande opties werkt.
function wpa_update_option_no_autoload($key, $value) {
    if (get_option($key) === false) {
        add_option($key, $value, '', 'no');
    } else {
        delete_option($key);
        add_option($key, $value, '', 'no');
    }
}

function wpa_force_admin_options_no_autoload() {
    $admin_only_keys = array(
        'wpa_report_email', 'wpa_email_frequency', 'wpa_retention_days_raw', 'wpa_retention_days_summary',
        'wpa_campaign_costs', 'wpa_dashboard_roles',
        'wpa_gsc_client_id', 'wpa_gsc_client_secret', 'wpa_gsc_site_url',
        'wpa_gsc_access_token', 'wpa_gsc_refresh_token', 'wpa_gsc_token_expires',
    );
    foreach ($admin_only_keys as $key) {
        $current = get_option($key, null);
        if ($current !== null) {
            wpa_update_option_no_autoload($key, $current);
        }
    }
}

// ---------------------------------------------------------------------
// REST API: bezoeker-tracking
// ---------------------------------------------------------------------
add_action('rest_api_init', function () {
    register_rest_route('brink-analytics/v1', '/track', array(
        'methods' => 'POST',
        'callback' => 'wpa_rest_track_visit',
        'permission_callback' => '__return_true',
    ));
    // Feature #34: publiek leesbaar (maar capability-beveiligd) statistieken-endpoint
    register_rest_route('brink-analytics/v1', '/stats', array(
        'methods' => 'GET',
        'callback' => 'wpa_rest_get_stats',
        'permission_callback' => function () {
            return current_user_can('view_brink_analytics');
        },
    ));
});

function wpa_rest_get_stats($request) {
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $days = min(absint($request->get_param('days') ?: 7), 3650);

    // v5.6.0: verder terug dan de ruwe data reikt? Dan uit de dagtotalen.
    $van = wpa_dag_plus(wpa_dag_vandaag(), -$days);
    if (!wpa_dag_ruw_dekt($van)) {
        wpa_dag_vandaag_verversen();
        $t = wpa_dag_totalen($van, wpa_dag_vandaag());
        return new WP_REST_Response(array(
            'period_days' => $days,
            'total_views' => (int) $t->weergaven,
            'unique_visitors' => (int) $t->bezoekers,
            'source' => 'daily_totals',
        ), 200);
    }

    $views = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY) AND event_type='pageview'", $days));
    $visitors = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY) AND event_type='pageview'", $days));

    return new WP_REST_Response(array(
        'period_days' => $days,
        'total_views' => $views,
        'unique_visitors' => $visitors,
    ), 200);
}

function wpa_get_goals($force_refresh = false) {
    static $cache = null;
    if ($cache !== null && !$force_refresh) return $cache;
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_GOALS;
    $cache = $wpdb->get_results("SELECT * FROM $table ORDER BY id ASC");
    return $cache;
}

function wpa_get_funnel_steps($force_refresh = false) {
    static $cache = null;
    if ($cache !== null && !$force_refresh) return $cache;
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_FUNNELS;
    $cache = $wpdb->get_results("SELECT * FROM $table ORDER BY step_order ASC");
    return $cache;
}

// Bepaalt welk doel/trechterstap een URL matcht — wordt bij het wegschrijven
// van een pageview aangeroepen zodat we het resultaat opslaan (goal_id /
// funnel_step_id) i.p.v. bij elke dashboardweergave een LIKE '%...%' scan te
// doen, die geen index kan gebruiken en slecht schaalt naarmate data groeit.
function wpa_match_goal($url) {
    foreach (wpa_get_goals() as $goal) {
        if (!empty($goal->url_pattern) && strpos($url, $goal->url_pattern) !== false) {
            return $goal;
        }
    }
    return null;
}

function wpa_match_funnel_step($url) {
    foreach (wpa_get_funnel_steps() as $step) {
        if (!empty($step->url_pattern) && strpos($url, $step->url_pattern) !== false) {
            return $step;
        }
    }
    return null;
}

// Feature #35: webhook afvuren bij een behaalde conversie (hergebruikt de match
// die toch al bepaald is bij het opslaan van de pageview, i.p.v. zelf opnieuw te zoeken)
function wpa_maybe_fire_webhook($url, $visitor_hash, $matched_goal) {
    if (!$matched_goal) return;
    $webhook_url = get_option('wpa_webhook_url', '');
    if (empty($webhook_url)) return;

    wp_remote_post($webhook_url, array(
        'timeout' => 3,
        'blocking' => false,
        'headers' => array('Content-Type' => 'application/json'),
        'body' => wp_json_encode(array(
            'event' => 'conversion',
            'goal' => $matched_goal->name,
            'page_url' => $url,
            'visitor_hash' => $visitor_hash,
            'site' => home_url(),
        )),
    ));
}

function wpa_rest_track_visit($request) {
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $params = $request->get_json_params();
    if (!is_array($params)) {
        $params = array();
    }

    $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field($_SERVER['HTTP_USER_AGENT']) : '';

    if ($user_agent === '' || preg_match('/(bot|crawl|spider|slurp|yahoo|mediapartners|headless|curl|wget|python-requests)/i', $user_agent)) {
        $blocks = get_option('wpa_bot_blocks', 0);
        update_option('wpa_bot_blocks', $blocks + 1);
        return new WP_REST_Response(array('success' => false, 'reason' => 'bot'), 200);
    }

    $event_type = isset($params['event_type']) ? sanitize_text_field($params['event_type']) : 'pageview';
    $allowed_event_types = array('pageview', 'ping', 'engagement', 'click', 'download', 'outbound', 'form_submit', 'click_map', 'form_field_exit', 'video_progress', 'web_vitals', 'ab_variant');
    if (!in_array($event_type, $allowed_event_types, true)) {
        return new WP_REST_Response(array('success' => false, 'reason' => 'invalid_event'), 400);
    }

    $url = isset($params['page_url']) ? esc_url_raw($params['page_url']) : '';
    $referrer = isset($params['referrer']) ? esc_url_raw($params['referrer']) : '';
    // Geheime links (bv. advertentie verwijderen met een token) niet opslaan.
    $gevoelig = apply_filters('wpa_sensitive_query_args', array('token', 'delete_ad', 'delete_experience', 'nonce', '_wpnonce', 'key', 'password', 'pwd'));
    if ($url !== '') {
        $url = remove_query_arg($gevoelig, $url);
    }
    if ($referrer !== '' && strpos($referrer, (string) wp_parse_url(home_url(), PHP_URL_HOST)) !== false) {
        $referrer = remove_query_arg($gevoelig, $referrer);
    }
    $event_name = isset($params['event_name']) ? sanitize_text_field($params['event_name']) : '';
    $event_value = isset($params['event_value']) ? sanitize_text_field($params['event_value']) : '';
    $time_on_page = isset($params['time_on_page']) ? min(absint($params['time_on_page']), 86400) : 0;
    $scroll_depth = isset($params['scroll_depth']) ? min(absint($params['scroll_depth']), 100) : 0;

    // Feature #39: developers kunnen een pagina server-side laten uitsluiten
    if ($url !== '' && apply_filters('wpa_exclude_page', false, $url)) {
        return new WP_REST_Response(array('success' => false, 'reason' => 'excluded_page'), 200);
    }

    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : '127.0.0.1';

    $exclude_ips = get_option('wpa_exclude_ips', array());
    if (!empty($exclude_ips) && in_array($ip, $exclude_ips, true)) {
        return new WP_REST_Response(array('success' => false, 'reason' => 'excluded_ip'), 200);
    }

    $ip = wpa_anonymize_ip($ip);
    $country = isset($_SERVER['HTTP_CF_IPCOUNTRY']) ? substr(preg_replace('/[^A-Za-z0-9 _-]/', '', $_SERVER['HTTP_CF_IPCOUNTRY']), 0, 50) : '';
    if ($country === '') $country = 'Unknown'; // v5.7.0: kolom is ASCII

    $secret = wpa_get_hash_secret();
    $rotating_period = date('W-Y');
    $hash = hash_hmac('sha256', $ip . $user_agent . $rotating_period, $secret);

    $rl_key = 'wpa_rl_' . $hash;
    $rl_count = (int) get_transient($rl_key);
    if ($rl_count > 30) {
        return new WP_REST_Response(array('success' => false, 'reason' => 'rate_limited'), 429);
    }
    set_transient($rl_key, $rl_count + 1, MINUTE_IN_SECONDS);

    if ($event_type === 'ping') {
        // Alleen een hit van vandaag verschuiven: hits van gisteren zijn al samengevat in de dagtotalen
        $wpdb->query($wpdb->prepare("UPDATE $table SET visit_time = %s WHERE visitor_hash = %s AND visit_time >= %s ORDER BY id DESC LIMIT 1", current_time('mysql'), $hash, current_time('Y-m-d') . ' 00:00:00'));
        return new WP_REST_Response(array('success' => true), 200);
    }

    $user_agent_lower = strtolower($user_agent);
    $device = (strpos($user_agent_lower, 'mobile') !== false) ? 'Mobiel' : ((strpos($user_agent_lower, 'tablet') !== false || strpos($user_agent_lower, 'ipad') !== false) ? 'Tablet' : 'Desktop');
    $os = 'Overig';
    if (strpos($user_agent_lower, 'windows') !== false) $os = 'Windows';
    elseif (strpos($user_agent_lower, 'mac os') !== false) $os = 'macOS';
    elseif (strpos($user_agent_lower, 'android') !== false) $os = 'Android';
    elseif (strpos($user_agent_lower, 'iphone') !== false || strpos($user_agent_lower, 'ipad') !== false) $os = 'iOS';
    elseif (strpos($user_agent_lower, 'linux') !== false) $os = 'Linux';
    $browser = 'Overig';
    if (strpos($user_agent_lower, 'edg') !== false) $browser = 'Edge';
    elseif (strpos($user_agent_lower, 'chrome') !== false) $browser = 'Chrome';
    elseif (strpos($user_agent_lower, 'firefox') !== false) $browser = 'Firefox';
    elseif (strpos($user_agent_lower, 'safari') !== false) $browser = 'Safari';

    $utm_source = isset($params['utm_source']) ? sanitize_text_field($params['utm_source']) : '';
    $utm_medium = isset($params['utm_medium']) ? sanitize_text_field($params['utm_medium']) : '';
    $utm_campaign = isset($params['utm_campaign']) ? sanitize_text_field($params['utm_campaign']) : '';

    $is_entrance = 0;
    $matched_goal = null;
    $matched_step = null;
    if ($event_type === 'pageview') {
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE visitor_hash = %s AND visit_time >= %s LIMIT 1", $hash, date('Y-m-d H:i:s', current_time('timestamp') - 1800)));
        $is_entrance = $existing ? 0 : 1;
        $matched_goal = wpa_match_goal($url);
        $matched_step = wpa_match_funnel_step($url);
    }

    $wpdb->insert($table, array(
        'visit_time' => current_time('mysql'),
        'visitor_hash' => $hash,
        'page_url' => $url,
        'referrer' => $referrer,
        'device' => $device,
        'os' => $os,
        'browser' => $browser,
        'utm_campaign' => $utm_campaign,
        'utm_source' => $utm_source,
        'utm_medium' => $utm_medium,
        'event_type' => $event_type,
        'event_name' => $event_name,
        'event_value' => $event_value,
        'country' => $country,
        'time_on_page' => $time_on_page,
        'scroll_depth' => $scroll_depth,
        'is_entrance' => $is_entrance,
        'goal_id' => $matched_goal ? $matched_goal->id : null,
        'funnel_step_id' => $matched_step ? $matched_step->id : null,
    ));

    if ($event_type === 'pageview') {
        wpa_maybe_fire_webhook($url, $hash, $matched_goal);
    }

    return new WP_REST_Response(array('success' => true), 200);
}

// Feature #4 en #5: 404's en site-zoekopdrachten server-side registreren
add_action('template_redirect', 'wpa_track_404_and_search');
function wpa_track_404_and_search() {
    if (is_admin() || current_user_can('manage_options')) return;
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;

    if (is_404()) {
        $wpdb->insert($table, array(
            'visit_time' => current_time('mysql'),
            'visitor_hash' => 'server',
            'page_url' => esc_url_raw(home_url(add_query_arg(array(), $_SERVER['REQUEST_URI'] ?? ''))),
            'referrer' => isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '',
            'event_type' => '404',
            'event_name' => '404',
        ));
    } elseif (is_search()) {
        $query = sanitize_text_field(get_search_query());
        if ($query !== '') {
            $wpdb->insert($table, array(
                'visit_time' => current_time('mysql'),
                'visitor_hash' => 'server',
                'page_url' => esc_url_raw(home_url('/?s=' . rawurlencode($query))),
                'event_type' => 'site_search',
                'event_name' => $query,
            ));
        }
    }
}

// Feature #13: WooCommerce-omzet koppelen aan een conversie (alleen als WooCommerce actief is)
add_action('woocommerce_thankyou', 'wpa_track_woocommerce_order');
function wpa_track_woocommerce_order($order_id) {
    if (!$order_id || !function_exists('wc_get_order')) return;
    if (get_post_meta($order_id, '_wpa_tracked', true)) return; // voorkom dubbeltelling bij herladen

    $order = wc_get_order($order_id);
    if (!$order) return;

    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $wpdb->insert($table, array(
        'visit_time' => current_time('mysql'),
        'visitor_hash' => 'server',
        'page_url' => esc_url_raw(home_url('/checkout/order-received/')),
        'event_type' => 'purchase',
        'event_name' => 'order_' . $order_id,
        'event_value' => (string) $order->get_total(),
    ));
    update_post_meta($order_id, '_wpa_tracked', 1);
}

// ---------------------------------------------------------------------
// Front-end tracking script
// ---------------------------------------------------------------------
add_action('wp_footer', 'wpa_insert_tracking_script');
function wpa_insert_tracking_script() {
    if (current_user_can('manage_options') || is_admin()) return;

    if (is_user_logged_in()) {
        $exclude_roles = get_option('wpa_exclude_roles', array());
        if (!empty($exclude_roles)) {
            $current_user = wp_get_current_user();
            if (array_intersect($exclude_roles, (array) $current_user->roles)) {
                return;
            }
        }
    }

    $exclude_ips = get_option('wpa_exclude_ips', array());
    if (!empty($exclude_ips) && isset($_SERVER['REMOTE_ADDR'])) {
        if (in_array(sanitize_text_field($_SERVER['REMOTE_ADDR']), $exclude_ips, true)) {
            return;
        }
    }

    global $wp;
    $current_url = home_url(add_query_arg(array(), $wp->request));
    if (apply_filters('wpa_exclude_page', false, $current_url)) {
        return;
    }

    if (!apply_filters('wpa_should_track', true)) {
        return;
    }

    $api_url = esc_url_raw(rest_url('brink-analytics/v1/track'));

    // Feature-toggles (standaard uit, om de plugin licht te houden)
    $enable_heatmap = (bool) get_option('wpa_enable_heatmap', false);
    $enable_form_tracking = (bool) get_option('wpa_enable_form_tracking', false);
    $enable_video_tracking = (bool) get_option('wpa_enable_video_tracking', false);
    $enable_web_vitals = (bool) get_option('wpa_enable_web_vitals', false);
    ?>
    <script>
    (function() {
        if (navigator.doNotTrack === '1' || window.doNotTrack === '1') return;

        let maxScroll = 0;
        const apiEndpoint = <?php echo wp_json_encode($api_url); ?>;
        const params = new URLSearchParams(window.location.search);

        function send(payload, useBeacon) {
            const body = JSON.stringify(Object.assign({ page_url: window.location.href }, payload));
            if (useBeacon && navigator.sendBeacon) {
                navigator.sendBeacon(apiEndpoint, new Blob([body], { type: 'application/json' }));
            } else {
                fetch(apiEndpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body, keepalive: true });
            }
        }

        send({
            event_type: 'pageview',
            referrer: document.referrer,
            utm_source: params.get('utm_source') || '',
            utm_medium: params.get('utm_medium') || '',
            utm_campaign: params.get('utm_campaign') || ''
        });

        window.addEventListener('scroll', function() {
            const scrolled = Math.round((window.scrollY / (document.body.scrollHeight - window.innerHeight)) * 100);
            if (scrolled > maxScroll) maxScroll = Math.min(scrolled, 100);
        }, { passive: true });

        // Feature #16: outbound- en downloadlinks
        document.addEventListener('click', function(e) {
            const link = e.target.closest('a');
            if (!link || !link.href) return;
            if (link.hostname && link.hostname !== window.location.hostname) {
                send({ event_type: 'outbound', event_name: link.href }, true);
            } else if (/\.(pdf|zip|docx?|xlsx?|pptx?)$/i.test(link.pathname)) {
                send({ event_type: 'download', event_name: link.pathname }, true);
            }
            // Feature #15: A/B-variant tracking via data-wpa-variant attribuut
            const variantEl = e.target.closest('[data-wpa-variant]');
            if (variantEl) {
                send({ event_type: 'ab_variant', event_name: variantEl.getAttribute('data-wpa-variant') }, true);
            }
        });

        <?php if ($enable_heatmap): ?>
        // Feature #1: click-heatmap (grid-gebaseerd, geen exacte pixel-opslag = privacyvriendelijker)
        document.addEventListener('click', function(e) {
            const gx = Math.min(4, Math.floor((e.clientX / window.innerWidth) * 5));
            const gy = Math.min(4, Math.floor((e.clientY / window.innerHeight) * 5));
            send({ event_type: 'click_map', event_value: gx + ',' + gy }, true);
        });
        <?php endif; ?>

        <?php if ($enable_form_tracking): ?>
        // Feature #6: formulierveld-analyse (alleen veldnaam, nooit de waarde)
        let lastField = '';
        document.addEventListener('focusout', function(e) {
            if (e.target.closest('form') && e.target.name) {
                lastField = e.target.name;
            }
        });
        document.addEventListener('visibilitychange', function() {
            if (document.visibilityState === 'hidden' && lastField) {
                send({ event_type: 'form_field_exit', event_name: lastField }, true);
                lastField = '';
            }
        });
        document.addEventListener('submit', function() { lastField = ''; });
        <?php endif; ?>

        <?php if ($enable_video_tracking): ?>
        // Feature #10: video-engagement (YouTube/Vimeo embeds via postMessage)
        const videoMarks = {};
        window.addEventListener('message', function(e) {
            try {
                const data = JSON.parse(e.data);
                if (data.event === 'infoDelivery' && data.info && typeof data.info.percent === 'number') {
                    const pct = Math.floor(data.info.percent * 100 / 25) * 25;
                    const key = (data.id || 'video') + '-' + pct;
                    if (pct > 0 && !videoMarks[key]) {
                        videoMarks[key] = true;
                        send({ event_type: 'video_progress', event_name: data.id || 'video', event_value: String(pct) }, true);
                    }
                }
            } catch (err) {}
        });
        <?php endif; ?>

        <?php if ($enable_web_vitals): ?>
        // Feature #37: Core Web Vitals (native PerformanceObserver, geen externe library)
        try {
            let lcp = 0, cls = 0;
            new PerformanceObserver(function(list) {
                const entries = list.getEntries();
                lcp = entries[entries.length - 1].renderTime || entries[entries.length - 1].loadTime || 0;
            }).observe({ type: 'largest-contentful-paint', buffered: true });
            new PerformanceObserver(function(list) {
                for (const entry of list.getEntries()) {
                    if (!entry.hadRecentInput) cls += entry.value;
                }
            }).observe({ type: 'layout-shift', buffered: true });
            window.addEventListener('visibilitychange', function() {
                if (document.visibilityState === 'hidden' && lcp > 0) {
                    send({ event_type: 'web_vitals', event_value: JSON.stringify({ lcp: Math.round(lcp), cls: Math.round(cls * 1000) / 1000 }) }, true);
                }
            });
        } catch (err) {}
        <?php endif; ?>

        setInterval(function() {
            if (document.visibilityState === 'visible') {
                send({ event_type: 'ping' }, true);
            }
        }, 120000);

        window.addEventListener('visibilitychange', function() {
            if (document.visibilityState === 'hidden') {
                send({ event_type: 'engagement', time_on_page: Math.round(performance.now() / 1000), scroll_depth: maxScroll }, true);
            }
        });
    })();
    </script>
    <?php
}

// ---------------------------------------------------------------------
// Admin menu & assets
// ---------------------------------------------------------------------
add_action('admin_menu', 'wpa_add_admin_menu');
function wpa_add_admin_menu() {
    $hook = add_menu_page('Brink Analytics', 'Brink Analytics', 'view_brink_analytics', 'brink-analytics', 'wpa_render_dashboard', 'dashicons-chart-area', 2);
    add_action('load-' . $hook, function () {
        add_action('admin_enqueue_scripts', 'wpa_enqueue_dashboard_assets');
    });
}

function wpa_enqueue_dashboard_assets() {
    wp_enqueue_script(
        'wpa-chartjs',
        'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js',
        array(),
        '4.4.4',
        true
    );
}

// Feature #23: klein widgetje op het standaard WordPress-dashboard
add_action('wp_dashboard_setup', 'wpa_add_dashboard_widget');
function wpa_add_dashboard_widget() {
    if (!current_user_can('view_brink_analytics')) return;
    wp_add_dashboard_widget('wpa_dashboard_widget', 'Brink Analytics — vandaag', 'wpa_render_dashboard_widget');
}

function wpa_render_dashboard_widget() {
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $live_time_limit = date('Y-m-d H:i:s', current_time('timestamp') - 300);
    $live = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE visit_time >= %s AND event_type='pageview'", $live_time_limit));
    $today_views = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE DATE(visit_time) = CURDATE() AND event_type='pageview'");
    $today_visitors = (int) $wpdb->get_var("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE DATE(visit_time) = CURDATE() AND event_type='pageview'");
    echo '<p><strong>' . esc_html($live) . '</strong> live bezoekers nu &middot; <strong>' . esc_html($today_views) . '</strong> weergaven vandaag &middot; <strong>' . esc_html($today_visitors) . '</strong> unieke bezoekers vandaag</p>';
    echo '<p><a href="' . esc_url(admin_url('admin.php?page=brink-analytics')) . '">Bekijk volledig dashboard &rarr;</a></p>';
}

// Feature #38: netwerk-breed overzicht bij WordPress Multisite
add_action('network_admin_menu', 'wpa_add_network_admin_menu');
function wpa_add_network_admin_menu() {
    add_menu_page('Brink Analytics (netwerk)', 'Brink Analytics', 'manage_network', 'brink-analytics-network', 'wpa_render_network_dashboard', 'dashicons-chart-area', 2);
}

function wpa_render_network_dashboard() {
    if (!current_user_can('manage_network')) {
        wp_die(esc_html__('Geen toestemming.', 'brink-analytics'));
    }
    echo '<div class="wrap"><h1>Brink Analytics — netwerkoverzicht</h1><table class="widefat"><thead><tr><th>Site</th><th>Weergaven (7 dagen)</th><th>Unieke bezoekers (7 dagen)</th></tr></thead><tbody>';
    $sites = get_sites(array('number' => 200));
    foreach ($sites as $site) {
        switch_to_blog($site->blog_id);
        global $wpdb;
        $table = $wpdb->prefix . WPA_TABLE_STATS;
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") === $table) {
            $views = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE visit_time >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND event_type='pageview'");
            $visitors = (int) $wpdb->get_var("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE visit_time >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND event_type='pageview'");
        } else {
            $views = 0; $visitors = 0;
        }
        echo '<tr><td>' . esc_html(get_bloginfo('name')) . '</td><td>' . esc_html($views) . '</td><td>' . esc_html($visitors) . '</td></tr>';
        restore_current_blog();
    }
    echo '</tbody></table></div>';
}

// ---------------------------------------------------------------------
// Cronjobs: rapportage, opschoning, afwijkingsdetectie
// ---------------------------------------------------------------------
add_action('wpa_weekly_email_event', 'wpa_send_weekly_email');
// Herbruikbare bouncepercentage-berekening (Feature #1 / #5), zodat dezelfde
// logica niet los in het dashboard, de e-mail én het per-pagina-rapport staat.
function wpa_calc_bounce_rate($wpdb, $table, $where_clause) {
    $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table e WHERE e.event_type='pageview' AND e.is_entrance=1 AND $where_clause");
    if ($total === 0) return null;
    $bounced = (int) $wpdb->get_var("
        SELECT COUNT(*) FROM $table e
        WHERE e.event_type='pageview' AND e.is_entrance=1 AND $where_clause
        AND NOT EXISTS (
            SELECT 1 FROM $table p
            WHERE p.visitor_hash = e.visitor_hash AND p.event_type='pageview' AND p.id != e.id
            AND p.visit_time > e.visit_time AND p.visit_time <= DATE_ADD(e.visit_time, INTERVAL 30 MINUTE)
        )
    ");
    return round(($bounced / $total) * 100);
}

// Feature #20: korte uitlegtooltip naast een metric-titel
function wpa_tooltip($text) {
    return ' <span title="' . esc_attr($text) . '" style="cursor:help;color:#888;font-size:11px;border:1px solid #ccc;border-radius:50%;padding:0 5px;display:inline-block;">?</span>';
}

function wpa_send_weekly_email() {
    // Feature #28: e-mailfrequentie instelbaar. De cron zelf draait nu dagelijks
    // (zie wpa_activate_plugin) en deze functie bepaalt aan de hand van de
    // instelling of er daadwerkelijk verstuurd wordt — zo werkt "dagelijks"
    // ook echt dagelijks, i.p.v. hooguit wekelijks doordat de onderliggende
    // cron maar één keer per week tikte.
    $frequency = get_option('wpa_email_frequency', 'monthly');
    if ($frequency === 'never') return;
    if ($frequency === 'weekly' && get_transient('wpa_last_email_sent_weekly')) return;
    if ($frequency === 'monthly' && (int) date('j') !== 1) return;

    global $wpdb;
    $email = get_option('wpa_report_email', '');
    if (empty($email)) return;

    // De periode waarover gerapporteerd wordt sluit aan op de gekozen frequentie
    if ($frequency === 'daily') {
        $period_days = 1; $period_label = 'afgelopen dag';
    } elseif ($frequency === 'monthly') {
        $period_days = 30; $period_label = 'afgelopen maand';
    } else {
        $period_days = 7; $period_label = 'afgelopen 7 dagen';
    }

    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $views = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY) AND event_type='pageview'", $period_days));
    $visitors = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY) AND event_type='pageview'", $period_days));
    $top_pages = $wpdb->get_results($wpdb->prepare("SELECT page_url, COUNT(*) as c FROM $table WHERE visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY) AND event_type='pageview' GROUP BY page_url ORDER BY c DESC LIMIT 5", $period_days));

    $site_name = get_bloginfo('name');
    $site_url = home_url('/');

    $body  = "Hoi,\n\nHier is je samenvatting van Brink Multimedia Analytics voor $site_name ($site_url):\n\n";
    $body .= "- Weergaven $period_label: " . number_format_i18n($views) . "\n";
    $body .= "- Unieke bezoekers $period_label: " . number_format_i18n($visitors) . "\n";

    if (!empty($top_pages)) {
        $body .= "\nTop 5 best presterende pagina's:\n";
        $rank = 1;
        foreach ($top_pages as $tp) {
            $body .= "$rank. $tp->page_url — " . number_format_i18n((int) $tp->c) . " weergaven\n";
            $rank++;
        }
    }

    // Feature #2: automatisch gegenereerde highlights (vergelijkt met de voorgaande,
    // even lange periode)
    $highlights = array();
    $prev_period_where = $wpdb->prepare("visit_time BETWEEN DATE_SUB(NOW(), INTERVAL %d DAY) AND DATE_SUB(NOW(), INTERVAL %d DAY)", $period_days * 2, $period_days);
    $cur_period_where = $wpdb->prepare("visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY)", $period_days);

    $bounce_this_period = wpa_calc_bounce_rate($wpdb, $table, $cur_period_where);
    $bounce_prev_period = wpa_calc_bounce_rate($wpdb, $table, $prev_period_where);
    if ($bounce_this_period !== null && $bounce_prev_period !== null) {
        $bounce_diff = $bounce_this_period - $bounce_prev_period;
        if (abs($bounce_diff) >= 10) {
            $richting = $bounce_diff < 0 ? 'daalde' : 'steeg';
            $highlights[] = "Bouncepercentage $richting met " . abs($bounce_diff) . " procentpunt (nu $bounce_this_period%).";
        }
    }

    $tw_rows = $wpdb->get_results($wpdb->prepare("SELECT page_url, COUNT(*) as c FROM $table WHERE event_type='pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY) GROUP BY page_url", $period_days));
    $pw_rows = $wpdb->get_results($wpdb->prepare("SELECT page_url, COUNT(*) as c FROM $table WHERE event_type='pageview' AND visit_time BETWEEN DATE_SUB(NOW(), INTERVAL %d DAY) AND DATE_SUB(NOW(), INTERVAL %d DAY) GROUP BY page_url", $period_days * 2, $period_days));
    $pw_map = array();
    foreach ($pw_rows as $pw) { $pw_map[$pw->page_url] = (int) $pw->c; }
    $best_growth = null; $best_growth_page = '';
    foreach ($tw_rows as $tw) {
        $cur = (int) $tw->c;
        if ($cur < 5) continue;
        $prev = $pw_map[$tw->page_url] ?? 0;
        if ($prev > 0) {
            $growth = round((($cur - $prev) / $prev) * 100);
            if ($growth >= 30 && ($best_growth === null || $growth > $best_growth)) {
                $best_growth = $growth; $best_growth_page = $tw->page_url;
            }
        }
    }
    if ($best_growth !== null) {
        $highlights[] = "Trending: \"$best_growth_page\" groeide met +{$best_growth}% t.o.v. de periode ervoor.";
    }

    if (!empty($highlights)) {
        $body .= "\nOpvallend:\n";
        foreach ($highlights as $h) {
            $body .= "- $h\n";
        }
    }

    $body .= "\nBekijk het volledige dashboard: " . admin_url('admin.php?page=brink-analytics') . "\n";
    $body .= "\n--\nBrink Multimedia Analytics v" . WPA_PLUGIN_VERSION;

    wp_mail($email, "Brink Analytics rapport — $site_name", $body);
    if ($frequency === 'weekly') {
        set_transient('wpa_last_email_sent_weekly', 1, 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS);
    }
}

add_action('wpa_daily_cleanup_event', 'wpa_run_daily_cleanup');
function wpa_run_daily_cleanup() {
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $table_daily = $wpdb->prefix . WPA_TABLE_DAILY;

    // Feature #27: aparte bewaartermijn voor ruwe data vs. geaggregeerde data
    $retention_days = (int) get_option('wpa_retention_days_raw', 90);
    if ($retention_days < 30) $retention_days = 30;

    // v5.6.0: eerst afgeronde dagen samenvatten in de dagtotalen (vervangt de oude daily_summary)
    if (wpa_dag_inhalen()) {
        wpa_dag_inhalen_plannen(); // achterstand: verder in porties
    }

    // Ruwe hits alleen wissen voor dagen die al samengevat zijn
    $grens = wpa_dag_plus(wpa_dag_vandaag(), -$retention_days);
    $klaar = get_option('wpa_dag_klaar_tot', '');
    $samengevat_tot = $klaar ? wpa_dag_plus($klaar, 1) : '';
    if ($samengevat_tot === '') {
        $grens = ''; // nog niets samengevat: niets wissen
    } elseif ($samengevat_tot < $grens) {
        $grens = $samengevat_tot;
    }
    if ($grens !== '') {
        // In stukken, zodat de tabel niet lang op slot gaat
        do {
            $gewist = $wpdb->query($wpdb->prepare(
                "DELETE FROM $table WHERE visit_time < %s LIMIT 5000",
                $grens . ' 00:00:00'
            ));
        } while ($gewist === 5000);
    }

    // v5.7.0: wekelijks de tabel herbouwen zodat gewiste rijen ook schijfruimte vrijgeven
    if (get_option('wpa_slanker_klaar')) {
        wpa_optimaliseer_wekelijks();
    }

    // Dagtotalen mogen desgewenst begrensd worden (0 = onbeperkt)
    $summary_retention = (int) get_option('wpa_retention_days_summary', 0);
    if ($summary_retention > 0) {
        $wpdb->query($wpdb->prepare(
            "DELETE FROM $table_daily WHERE summary_date < DATE_SUB(CURDATE(), INTERVAL %d DAY)",
            $summary_retention
        ));
        foreach (array(WPA_TABLE_DAG_SITE, WPA_TABLE_DAG_DIM) as $dt) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}$dt WHERE dag < DATE_SUB(CURDATE(), INTERVAL %d DAY)",
                $summary_retention
            ));
        }
    }

    delete_transient('wpa_kanalen_cache');
}

// Feature #29: afwijkingsmeldingen bij een plotselinge piek of dip
add_action('wpa_anomaly_check_event', 'wpa_run_anomaly_check');
function wpa_run_anomaly_check() {
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $email = get_option('wpa_report_email', get_option('admin_email'));
    if (empty($email)) return;

    $yesterday = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE DATE(visit_time) = DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND event_type='pageview'");
    $avg_7d = (float) $wpdb->get_var("SELECT AVG(daily) FROM (SELECT COUNT(*) as daily FROM $table WHERE visit_time >= DATE_SUB(CURDATE(), INTERVAL 8 DAY) AND visit_time < DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND event_type='pageview' GROUP BY DATE(visit_time)) t");

    if ($avg_7d < 10) return; // te weinig data om betrouwbaar iets over te zeggen

    $deviation = (($yesterday - $avg_7d) / $avg_7d) * 100;
    if (abs($deviation) < 50) return;

    $site_name = get_bloginfo('name');
    $site_url = home_url('/');
    $richting = $deviation > 0 ? 'piek (toename)' : 'daling (afname)';
    $deviation_sign = $deviation > 0 ? '+' : ''; // round() behoudt het minteken bij een daling zelf al

    $top_pages = $wpdb->get_results("SELECT page_url, COUNT(*) as c FROM $table WHERE DATE(visit_time) = DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND event_type='pageview' GROUP BY page_url ORDER BY c DESC LIMIT 10");

    $body  = "Statistieken van $site_name ($site_url)\n\n";
    $body .= "Brink Analytics signaleert een ongebruikelijke $richting in het verkeer.\n\n";
    $body .= "Gisteren: " . number_format_i18n($yesterday) . " weergaven\n";
    $body .= "Gemiddeld (7 dagen ervoor): " . number_format_i18n(round($avg_7d)) . " weergaven\n";
    $body .= "Afwijking: {$deviation_sign}" . round($deviation) . "% ten opzichte van het gemiddelde — dit is dus een $richting.\n";

    if (!empty($top_pages)) {
        $body .= "\nTop 10 meest bezochte pagina's gisteren:\n";
        $rank = 1;
        foreach ($top_pages as $tp) {
            $body .= "$rank. $tp->page_url — " . number_format_i18n((int) $tp->c) . " weergaven\n";
            $rank++;
        }
    }

    $body .= "\nBekijk het dashboard: " . admin_url('admin.php?page=brink-analytics') . "\n";
    $body .= "\n--\nBrink Multimedia Analytics v" . WPA_PLUGIN_VERSION;

    wp_mail($email, "Brink Analytics ($site_name): ongebruikelijke $richting in verkeer", $body);
}

// ---------------------------------------------------------------------
// Feature #33: WP-CLI commando's
// ---------------------------------------------------------------------
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('brink-analytics cleanup', function () {
        wpa_run_daily_cleanup();
        WP_CLI::success('Opschoning uitgevoerd.');
    });

    WP_CLI::add_command('brink-analytics export', function ($args, $assoc_args) {
        global $wpdb;
        $table = $wpdb->prefix . WPA_TABLE_STATS;
        $rows = $wpdb->get_results("SELECT * FROM $table ORDER BY visit_time DESC LIMIT 10000", ARRAY_A);
        $path = isset($assoc_args['path']) ? $assoc_args['path'] : 'brink-analytics-export.csv';
        $fp = fopen($path, 'w');
        if (!$fp) {
            WP_CLI::error('Kon bestand niet wegschrijven: ' . $path);
            return;
        }
        if (!empty($rows)) {
            fputcsv($fp, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($fp, $row);
            }
        }
        fclose($fp);
        WP_CLI::success('Geëxporteerd naar ' . $path);
    });
}

// ---------------------------------------------------------------------
// CSV-export
// ---------------------------------------------------------------------
add_action('admin_init', 'wpa_handle_csv_export');
function wpa_handle_csv_export() {
    if (
        isset($_GET['wpa_export']) &&
        current_user_can('manage_options') &&
        isset($_GET['_wpnonce']) &&
        wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'wpa_export_csv')
    ) {
        global $wpdb;
        $table = $wpdb->prefix . WPA_TABLE_STATS;
        $rows = $wpdb->get_results("SELECT * FROM $table ORDER BY visit_time DESC LIMIT 50000", ARRAY_A);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=brink-analytics-export-' . date('Y-m-d') . '.csv');
        $out = fopen('php://output', 'w');
        if (!empty($rows)) {
            fputcsv($out, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
        }
        fclose($out);
        exit;
    }
}

// Feature #31: instellingen exporteren/importeren als JSON
add_action('admin_init', 'wpa_handle_settings_export');
function wpa_handle_settings_export() {
    if (isset($_GET['wpa_export_settings']) && current_user_can('manage_options') &&
        isset($_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'wpa_export_settings')
    ) {
        $settings = array(
            'wpa_report_email' => get_option('wpa_report_email'),
            'wpa_exclude_roles' => get_option('wpa_exclude_roles', array()),
            'wpa_exclude_ips' => get_option('wpa_exclude_ips', array()),
            'wpa_dashboard_roles' => get_option('wpa_dashboard_roles', array()),
            'wpa_anonymize_ip' => get_option('wpa_anonymize_ip', true),
            'wpa_retention_days_raw' => get_option('wpa_retention_days_raw', 90),
            'wpa_retention_days_summary' => get_option('wpa_retention_days_summary', 0),
            'wpa_email_frequency' => get_option('wpa_email_frequency', 'monthly'),
            'wpa_webhook_url' => get_option('wpa_webhook_url', ''),
            'wpa_enable_heatmap' => get_option('wpa_enable_heatmap', false),
            'wpa_enable_form_tracking' => get_option('wpa_enable_form_tracking', false),
            'wpa_enable_video_tracking' => get_option('wpa_enable_video_tracking', false),
            'wpa_enable_web_vitals' => get_option('wpa_enable_web_vitals', false),
            'wpa_campaign_costs' => get_option('wpa_campaign_costs', array()),
        );
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename=brink-analytics-settings-' . date('Y-m-d') . '.json');
        echo wp_json_encode($settings, JSON_PRETTY_PRINT);
        exit;
    }
}

// ---------------------------------------------------------------------
// Dashboard
// ---------------------------------------------------------------------
function wpa_render_dashboard() {
    if (!current_user_can('view_brink_analytics')) {
        wp_die(esc_html__('Je hebt geen toestemming om deze pagina te bekijken.', 'brink-analytics'));
    }
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $can_manage = current_user_can('manage_options');

    // --- Instellingen opslaan ---
    if ($can_manage && isset($_POST['wpa_save_settings'])) {
        if (!isset($_POST['wpa_settings_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpa_settings_nonce'])), 'wpa_save_settings_action')) {
            wp_die(esc_html__('Beveiligingscontrole mislukt. Ververs de pagina en probeer het opnieuw.', 'brink-analytics'));
        }
        // De tabbladen "Instellingen" en "Privacy & toegang" posten elk alleen
        // hun eigen velden. Zonder deze scheiding wiste opslaan in het ene
        // tabblad de keuzes van het andere (afwezige vinkjes = uit). Een
        // formulier zonder sectie (oude, gecachte pagina) slaat beide op.
        $section = isset($_POST['wpa_settings_section']) ? sanitize_key(wp_unslash($_POST['wpa_settings_section'])) : '';
        $save_general = $section !== 'privacy';
        $save_privacy = $section !== 'algemeen';

        if ($save_general) {
        wpa_update_option_no_autoload('wpa_report_email', sanitize_email(wp_unslash($_POST['wpa_report_email'] ?? '')));
        update_option('wpa_webhook_url', esc_url_raw(wp_unslash($_POST['wpa_webhook_url'] ?? '')));
        wpa_update_option_no_autoload('wpa_email_frequency', in_array($_POST['wpa_email_frequency'] ?? '', array('daily','weekly','monthly','never'), true) ? sanitize_key($_POST['wpa_email_frequency']) : 'monthly');
        wpa_update_option_no_autoload('wpa_retention_days_raw', max(30, absint($_POST['wpa_retention_days_raw'] ?? 90)));
        wpa_update_option_no_autoload('wpa_retention_days_summary', max(0, absint($_POST['wpa_retention_days_summary'] ?? 0)));
        update_option('wpa_enable_heatmap', isset($_POST['wpa_enable_heatmap']));
        update_option('wpa_enable_form_tracking', isset($_POST['wpa_enable_form_tracking']));
        update_option('wpa_enable_video_tracking', isset($_POST['wpa_enable_video_tracking']));
        update_option('wpa_enable_web_vitals', isset($_POST['wpa_enable_web_vitals']));

        // Feature #16: ROI-kosten per UTM-campagne
        $costs = array();
        if (!empty($_POST['wpa_campaign_name']) && is_array($_POST['wpa_campaign_name'])) {
            foreach ($_POST['wpa_campaign_name'] as $i => $cname) {
                $cname = sanitize_text_field(wp_unslash($cname));
                $cost = isset($_POST['wpa_campaign_cost'][$i]) ? floatval($_POST['wpa_campaign_cost'][$i]) : 0;
                if ($cname !== '') $costs[$cname] = $cost;
            }
        }
        wpa_update_option_no_autoload('wpa_campaign_costs', $costs);
        }

        if ($save_privacy) {
        update_option('wpa_anonymize_ip', isset($_POST['wpa_anonymize_ip']));

        $valid_roles = array_keys(wp_roles()->roles);
        $posted_exclude_roles = isset($_POST['wpa_exclude_roles']) && is_array($_POST['wpa_exclude_roles']) ? array_map('sanitize_key', wp_unslash($_POST['wpa_exclude_roles'])) : array();
        update_option('wpa_exclude_roles', array_values(array_intersect($posted_exclude_roles, $valid_roles)));

        $raw_ips = isset($_POST['wpa_exclude_ips']) ? sanitize_textarea_field(wp_unslash($_POST['wpa_exclude_ips'])) : '';
        $ip_lines = array_filter(array_map('trim', explode("\n", $raw_ips)));
        $clean_ips = array_values(array_filter($ip_lines, function ($ip) { return filter_var($ip, FILTER_VALIDATE_IP) !== false; }));
        update_option('wpa_exclude_ips', $clean_ips);

        $posted_dashboard_roles = isset($_POST['wpa_dashboard_roles']) && is_array($_POST['wpa_dashboard_roles']) ? array_map('sanitize_key', wp_unslash($_POST['wpa_dashboard_roles'])) : array();
        $posted_dashboard_roles = array_values(array_intersect($posted_dashboard_roles, $valid_roles));
        foreach (wp_roles()->roles as $role_slug => $role_info) {
            if ($role_slug === 'administrator') continue;
            $role_obj = get_role($role_slug);
            if (!$role_obj) continue;
            if (in_array($role_slug, $posted_dashboard_roles, true)) { $role_obj->add_cap('view_brink_analytics'); }
            else { $role_obj->remove_cap('view_brink_analytics'); }
        }
        wpa_update_option_no_autoload('wpa_dashboard_roles', $posted_dashboard_roles);
        }

        echo '<div class="updated"><p>Instellingen opgeslagen.</p></div>';
    }

    // --- Doelen (Feature #11) opslaan ---
    if ($can_manage && isset($_POST['wpa_save_goals']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpa_goals_nonce'] ?? '')), 'wpa_save_goals_action')) {
        $goals_table = $wpdb->prefix . WPA_TABLE_GOALS;
        $wpdb->query("TRUNCATE TABLE $goals_table");
        if (!empty($_POST['goal_name']) && is_array($_POST['goal_name'])) {
            foreach ($_POST['goal_name'] as $i => $name) {
                $name = sanitize_text_field(wp_unslash($name));
                $pattern = isset($_POST['goal_url'][$i]) ? sanitize_text_field(wp_unslash($_POST['goal_url'][$i])) : '';
                if ($name !== '' && $pattern !== '') {
                    $wpdb->insert($goals_table, array('name' => $name, 'url_pattern' => $pattern));
                }
            }
        }
        echo '<div class="updated"><p>Doelen opgeslagen.</p></div>';
        wpa_get_goals(true);
        wpa_retag_goal_funnel_matches();
    }

    // --- Trechter (Feature #12) opslaan ---
    if ($can_manage && isset($_POST['wpa_save_funnel']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpa_funnel_nonce'] ?? '')), 'wpa_save_funnel_action')) {
        $funnel_table = $wpdb->prefix . WPA_TABLE_FUNNELS;
        $wpdb->query("TRUNCATE TABLE $funnel_table");
        if (!empty($_POST['funnel_name']) && is_array($_POST['funnel_name'])) {
            foreach ($_POST['funnel_name'] as $i => $name) {
                $name = sanitize_text_field(wp_unslash($name));
                $pattern = isset($_POST['funnel_url'][$i]) ? sanitize_text_field(wp_unslash($_POST['funnel_url'][$i])) : '';
                if ($name !== '' && $pattern !== '') {
                    $wpdb->insert($funnel_table, array('step_order' => $i, 'name' => $name, 'url_pattern' => $pattern));
                }
            }
        }
        echo '<div class="updated"><p>Trechter opgeslagen.</p></div>';
        wpa_get_funnel_steps(true);
        wpa_retag_goal_funnel_matches();
    }

    // --- Instellingen importeren (Feature #31) ---
    if ($can_manage && isset($_POST['wpa_import_settings']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpa_import_nonce'] ?? '')), 'wpa_import_settings_action')) {
        if (!empty($_FILES['wpa_import_file']['tmp_name']) && is_uploaded_file($_FILES['wpa_import_file']['tmp_name'])) {
            $json = file_get_contents($_FILES['wpa_import_file']['tmp_name']);
            $data = json_decode($json, true);
            if (is_array($data)) {
                $allowed_keys = array('wpa_report_email','wpa_exclude_roles','wpa_exclude_ips','wpa_dashboard_roles','wpa_anonymize_ip','wpa_retention_days_raw','wpa_retention_days_summary','wpa_email_frequency','wpa_webhook_url','wpa_enable_heatmap','wpa_enable_form_tracking','wpa_enable_video_tracking','wpa_enable_web_vitals','wpa_campaign_costs');
                foreach ($allowed_keys as $key) {
                    if (array_key_exists($key, $data)) {
                        update_option($key, $data[$key]);
                    }
                }
                echo '<div class="updated"><p>Instellingen geïmporteerd.</p></div>';
            } else {
                echo '<div class="error"><p>Kon het bestand niet lezen. Controleer of het een geldig export-bestand is.</p></div>';
            }
        }
    }

    $active_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'overzicht';
    $tabs = array(
        'overzicht' => 'Overzicht',
        'trechter' => 'Trechter & doelen',
        'kanalen' => 'Kanalen & gedrag',
        'privacy' => 'Privacy & toegang',
        'instellingen' => 'Instellingen',
        'zoekwoorden' => 'Zoekwoorden (GSC)',
        'systeem' => 'Systeem',
    );
    ?>
    <div class="wrap">
        <h1>Brink Multimedia Analytics</h1>
        <h2 class="nav-tab-wrapper">
            <?php foreach ($tabs as $slug => $label): ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=brink-analytics&tab=' . $slug)); ?>" class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>"><?php echo esc_html($label); ?></a>
            <?php endforeach; ?>
        </h2>
        <div style="margin-top:20px;">
        <?php
        switch ($active_tab) {
            case 'trechter': wpa_render_tab_trechter($wpdb, $table, $can_manage); break;
            case 'kanalen': wpa_render_tab_kanalen($wpdb, $table); break;
            case 'privacy': wpa_render_tab_privacy($can_manage); break;
            case 'instellingen': wpa_render_tab_instellingen($can_manage); break;
            case 'zoekwoorden': wpa_render_tab_zoekwoorden($can_manage); break;
            case 'systeem': wpa_render_tab_systeem($wpdb, $table); break;
            default: wpa_render_tab_overzicht($wpdb, $table); break;
        }
        ?>
        </div>
    </div>
    <?php
}

function wpa_render_tab_overzicht($wpdb, $table) {
    $range = isset($_GET['range']) ? sanitize_text_field($_GET['range']) : '7';
    $c_start = isset($_GET['c_start']) ? sanitize_text_field($_GET['c_start']) : '';
    $c_end = isset($_GET['c_end']) ? sanitize_text_field($_GET['c_end']) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $c_start)) $c_start = '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $c_end)) $c_end = '';
    if ($range === 'custom' && (!$c_start || !$c_end)) $range = '7';

    // v5.6.0: periodegrenzen als datums, om te bepalen of de ruwe data de periode nog dekt
    $vandaag = wpa_dag_vandaag();
    $p_van = null; $p_tot = null; $pp_van = null; $pp_tot = null;
    if ($range === 'custom') {
        $p_van = $c_start; $p_tot = $c_end;
        $span = (strtotime($p_tot) - strtotime($p_van)) / DAY_IN_SECONDS + 1;
        $pp_van = wpa_dag_plus($p_van, -$span); $pp_tot = wpa_dag_plus($p_van, -1);
    } elseif ($range === 'all') {
        $p_van = wpa_dag_eerste_dag(); $p_tot = $vandaag;
    } elseif ($range === 'today') {
        $p_van = $p_tot = $vandaag; $pp_van = $pp_tot = wpa_dag_plus($vandaag, -1);
    } elseif ($range === 'yesterday') {
        $p_van = $p_tot = wpa_dag_plus($vandaag, -1); $pp_van = $pp_tot = wpa_dag_plus($vandaag, -2);
    } else {
        $n = (int) $range > 0 ? (int) $range : 7;
        $p_van = wpa_dag_plus($vandaag, -$n); $p_tot = $vandaag;
        $pp_van = wpa_dag_plus($vandaag, -2 * $n); $pp_tot = wpa_dag_plus($vandaag, -$n - 1);
    }
    $uit_dagtotalen = $range === 'all' || !wpa_dag_ruw_dekt($p_van) || ($pp_van && !wpa_dag_ruw_dekt($pp_van));

    if ($range === 'custom' && $c_start && $c_end) {
        $where = $wpdb->prepare('visit_time BETWEEN %s AND %s', $c_start . ' 00:00:00', $c_end . ' 23:59:59');
        $days_span = (strtotime($c_end) - strtotime($c_start)) / DAY_IN_SECONDS + 1;
        $prev_start = date('Y-m-d', strtotime($c_start) - $days_span * DAY_IN_SECONDS);
        $prev_end = date('Y-m-d', strtotime($c_start) - DAY_IN_SECONDS);
        $prev_where = $wpdb->prepare('visit_time BETWEEN %s AND %s', $prev_start . ' 00:00:00', $prev_end . ' 23:59:59');
    } elseif ($range === 'all') {
        $where = '1=1';
        $prev_where = '1=0';
    } elseif ($range === 'today') {
        $today = current_time('Y-m-d');
        $yesterday = date('Y-m-d', strtotime($today) - DAY_IN_SECONDS);
        $where = $wpdb->prepare('visit_time BETWEEN %s AND %s', $today . ' 00:00:00', $today . ' 23:59:59');
        $prev_where = $wpdb->prepare('visit_time BETWEEN %s AND %s', $yesterday . ' 00:00:00', $yesterday . ' 23:59:59');
    } elseif ($range === 'yesterday') {
        $yesterday = date('Y-m-d', strtotime(current_time('Y-m-d')) - DAY_IN_SECONDS);
        $day_before = date('Y-m-d', strtotime($yesterday) - DAY_IN_SECONDS);
        $where = $wpdb->prepare('visit_time BETWEEN %s AND %s', $yesterday . ' 00:00:00', $yesterday . ' 23:59:59');
        $prev_where = $wpdb->prepare('visit_time BETWEEN %s AND %s', $day_before . ' 00:00:00', $day_before . ' 23:59:59');
    } else {
        $days = (int) $range;
        if ($days <= 0) $days = 7;
        $where = $wpdb->prepare('visit_time >= DATE_SUB(NOW(), INTERVAL %d DAY)', $days);
        $prev_where = $wpdb->prepare('visit_time BETWEEN DATE_SUB(NOW(), INTERVAL %d DAY) AND DATE_SUB(NOW(), INTERVAL %d DAY)', $days * 2, $days);
    }

    $live_time_limit = date('Y-m-d H:i:s', current_time('timestamp') - 300);
    $live_visitors = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE visit_time >= %s AND event_type='pageview'", $live_time_limit));

    // Feature #6: waar de live bezoekers vandaan komen (gebaseerd op de country-data
    // die al verzameld wordt, bv. via de Cloudflare-header)
    $live_countries = $wpdb->get_results($wpdb->prepare(
        "SELECT country, COUNT(DISTINCT visitor_hash) as c FROM $table WHERE visit_time >= %s AND event_type='pageview' GROUP BY country ORDER BY c DESC LIMIT 5",
        $live_time_limit
    ));

    $chart_label = 'Unieke bezoekers';
    $oude_dagen = 0;
    if ($uit_dagtotalen) {
        // Lange periode: uit de dagtotalen (bezoekers = som van de unieke bezoekers per dag)
        extract(wpa_dag_overzicht($p_van, $p_tot, $range === 'all' ? null : $pp_van, $pp_tot), EXTR_OVERWRITE);
    } else {
    $total_views = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where AND event_type='pageview'");
    $unique_visitors = (int) $wpdb->get_var("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE $where AND event_type='pageview'");
    $prev_views = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $prev_where AND event_type='pageview'");
    $prev_unique_visitors = (int) $wpdb->get_var("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE $prev_where AND event_type='pageview'");

    // Feature #1: bouncepercentage — een "entree"-pageview (is_entrance=1) telt als
    // bounce wanneer er geen volgende pageview van dezelfde bezoeker binnen 30
    // minuten is. Er wordt bewust geen apart session_id-veld toegevoegd (blijft
    // lichtgewicht); dit wordt afgeleid uit de bestaande is_entrance-vlag.
    $bounce_rate = wpa_calc_bounce_rate($wpdb, $table, $where);
    $prev_bounce_rate = wpa_calc_bounce_rate($wpdb, $table, $prev_where);

    // Feature #1: gemiddelde tijd op site, benaderd per bezoeker per dag (geen
    // exacte sessieduur, want dat vereist sessie-koppeling die de plugin bewust
    // niet bijhoudt — zie toelichting bij de kaart zelf)
    $avg_session_seconds = (float) $wpdb->get_var("
        SELECT AVG(daily_total) FROM (
            SELECT visitor_hash, DATE(visit_time) as d, SUM(time_on_page) as daily_total
            FROM $table WHERE $where AND event_type='engagement' GROUP BY visitor_hash, DATE(visit_time)
        ) t
    ");

    $chart_rows = $wpdb->get_results("SELECT DATE(visit_time) as d, COUNT(DISTINCT visitor_hash) as c FROM $table WHERE $where AND event_type='pageview' GROUP BY DATE(visit_time) ORDER BY d ASC");
    $chart_labels = array(); $chart_data = array();
    foreach ($chart_rows as $row) { $chart_labels[] = date('d-m', strtotime($row->d)); $chart_data[] = (int) $row->c; }

    $hour_rows = $wpdb->get_results("SELECT HOUR(visit_time) as h, COUNT(*) as c FROM $table WHERE $where AND event_type='pageview' GROUP BY HOUR(visit_time) ORDER BY h ASC");
    $hour_labels = array(); $hour_data = array();
    foreach ($hour_rows as $row) { $hour_labels[] = $row->h . ':00'; $hour_data[] = (int) $row->c; }

    $top_pages = $wpdb->get_results("SELECT page_url, COUNT(*) as c FROM $table WHERE $where AND event_type='pageview' GROUP BY page_url ORDER BY c DESC LIMIT 10");
    $top_referrers = $wpdb->get_results("SELECT referrer, COUNT(*) as c FROM $table WHERE $where AND event_type='pageview' AND referrer != '' GROUP BY referrer ORDER BY c DESC LIMIT 10");
    $devices = $wpdb->get_results("SELECT device, COUNT(*) as c FROM $table WHERE $where AND event_type='pageview' GROUP BY device ORDER BY c DESC");

    // Feature #11: totalen per (mogelijk meerdere) conversiedoel
    $goals = wpa_get_goals();
    $goal_totals = array();
    $prev_goal_totals = array();
    foreach ($goals as $goal) {
        $goal_totals[$goal->name] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE $where AND goal_id = %d", $goal->id));
        $prev_goal_totals[$goal->name] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE $prev_where AND goal_id = %d", $goal->id));
    }
    } // einde ruwe-data-tak
    ?>
    <div style="display:flex;gap:10px;align-items:center;margin-bottom:20px;flex-wrap:wrap;">
        <form method="GET" style="display:flex;gap:8px;align-items:center;">
            <input type="hidden" name="page" value="brink-analytics">
            <select name="range" onchange="this.form.submit()">
                <option value="today" <?php selected($range, 'today'); ?>>Vandaag</option>
                <option value="yesterday" <?php selected($range, 'yesterday'); ?>>Gisteren</option>
                <option value="7" <?php selected($range, '7'); ?>>Laatste 7 dagen</option>
                <option value="30" <?php selected($range, '30'); ?>>Laatste 30 dagen</option>
                <option value="90" <?php selected($range, '90'); ?>>Laatste 90 dagen</option>
                <option value="180" <?php selected($range, '180'); ?>>Laatste 6 maanden</option>
                <option value="365" <?php selected($range, '365'); ?>>Laatste 12 maanden</option>
                <option value="730" <?php selected($range, '730'); ?>>Laatste 2 jaar</option>
                <option value="all" <?php selected($range, 'all'); ?>>Alles</option>
                <option value="custom" <?php selected($range, 'custom'); ?>>Aangepast</option>
            </select>
            <input type="date" name="c_start" value="<?php echo isset($c_start) ? esc_attr($c_start) : ''; ?>"> t/m
            <input type="date" name="c_end" value="<?php echo isset($c_end) ? esc_attr($c_end) : ''; ?>">
            <button class="button">Filter</button>
        </form>
        <?php if ($uit_dagtotalen): ?>
            <span style="font-size:12px;color:#666;">Bron: dagtotalen. Unieke bezoekers = som van de unieke bezoekers per dag.<?php echo $oude_dagen ? ' ' . esc_html($oude_dagen) . ' oudere dagen bevatten alleen weergaven.' : ''; ?></span>
        <?php endif; ?>
    </div>

    <div class="wpa-grid-4" style="margin-bottom:20px;">
        <div class="wpa-panel">
            <h3>Live bezoekers<?php echo wpa_tooltip('Aantal unieke bezoekers dat in de afgelopen 5 minuten een pagina bekeek.'); ?></h3>
            <p style="font-size:28px;margin:0;"><?php echo esc_html($live_visitors); ?></p>
            <?php if (!empty($live_countries)): ?>
                <p style="font-size:12px;color:#888;margin:6px 0 0;">
                    <?php echo esc_html(implode(' · ', array_map(function ($lc) { return $lc->country . ': ' . $lc->c; }, $live_countries))); ?>
                </p>
            <?php endif; ?>
        </div>
        <div class="wpa-panel"><h3>Weergaven<?php echo wpa_tooltip('Totaal aantal paginaweergaven in de gekozen periode.'); ?></h3><p style="font-size:28px;margin:0;"><?php echo esc_html(number_format_i18n($total_views)); ?></p><?php if ($range !== 'all' && $range !== 'custom') echo wpa_get_trend_html($total_views, $prev_views); ?></div>
        <div class="wpa-panel"><h3>Unieke bezoekers<?php echo wpa_tooltip('Aantal verschillende bezoekers (op basis van de anonieme hash) in de gekozen periode.'); ?></h3><p style="font-size:28px;margin:0;"><?php echo esc_html(number_format_i18n($unique_visitors)); ?></p><?php if ($range !== 'all' && $range !== 'custom') echo wpa_get_trend_html($unique_visitors, $prev_unique_visitors); ?></div>
        <div class="wpa-panel"><h3>Doelen behaald<?php echo wpa_tooltip('Aantal unieke bezoekers dat een van de ingestelde conversiedoelen bereikte.'); ?></h3><p style="font-size:28px;margin:0;"><?php echo esc_html(array_sum($goal_totals)); ?></p><?php if ($range !== 'all' && $range !== 'custom') echo wpa_get_trend_html(array_sum($goal_totals), array_sum($prev_goal_totals)); ?></div>
    </div>

    <div class="wpa-grid-4" style="margin-bottom:20px;">
        <div class="wpa-panel">
            <h3>Bouncepercentage<?php echo wpa_tooltip('Percentage bezoeken waarbij iemand maar 1 pagina bekeek en binnen 30 minuten niet verder klikte. Lager is beter.'); ?></h3>
            <p style="font-size:28px;margin:0;"><?php echo $bounce_rate !== null ? esc_html($bounce_rate) . '%' : 'N/A'; ?></p>
            <?php if ($range !== 'all' && $range !== 'custom' && $bounce_rate !== null && $prev_bounce_rate !== null):
                $bounce_diff = $bounce_rate - $prev_bounce_rate;
                $bounce_color = $bounce_diff <= 0 ? '#4caf50' : '#f44336'; // dalen is positief
                $bounce_arrow = $bounce_diff <= 0 ? '▼' : '▲';
                $bounce_sign = $bounce_diff > 0 ? '+' : '';
            ?>
                <span style="font-size:13px;color:<?php echo esc_attr($bounce_color); ?>;font-weight:500;"><?php echo esc_html($bounce_arrow); ?> <?php echo esc_html($bounce_sign . $bounce_diff); ?> procentpunt</span>
            <?php endif; ?>
            <p style="font-size:11px;color:#888;margin:6px 0 0;">% bezoeken met maar 1 pagina</p>
        </div>
        <div class="wpa-panel">
            <h3>Gem. tijd op site<?php echo wpa_tooltip('Benaderde tijd die een bezoeker gemiddeld per dag op de site doorbrengt, opgeteld uit tijd per bekeken pagina.'); ?></h3>
            <p style="font-size:28px;margin:0;"><?php echo esc_html(gmdate('i:s', (int) round($avg_session_seconds))); ?></p>
            <p style="font-size:11px;color:#888;margin:6px 0 0;">Benaderd per bezoeker per dag (geen exacte sessiekoppeling)</p>
        </div>
    </div>

    <?php if (!empty($goal_totals)): ?>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <h3>Doelen per naam</h3>
        <table class="widefat"><thead><tr><th>Doel</th><th>Behaald</th></tr></thead><tbody>
        <?php foreach ($goal_totals as $name => $count): ?>
            <tr><td><?php echo esc_html($name); ?></td><td><?php echo esc_html($count); ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
    <?php endif; ?>

    <div class="wpa-panel" style="margin-bottom:20px;">
        <h3>Realtime activiteit<?php echo wpa_tooltip('Toont de laatste bezoeken van de afgelopen 15 minuten en ververst elke 15 seconden vanzelf.'); ?></h3>
        <ul id="wpa-live-feed" style="list-style:none;margin:0;padding:0;max-height:260px;overflow-y:auto;font-size:13px;">
            <li style="color:#888;padding:6px 0;">Laden...</li>
        </ul>
    </div>
    <script>
    (function() {
        const feedEl = document.getElementById('wpa-live-feed');

        function clearFeed() {
            while (feedEl.firstChild) feedEl.removeChild(feedEl.firstChild);
        }

        function renderEmptyMessage(text) {
            clearFeed();
            const li = document.createElement('li');
            li.style.color = '#888';
            li.style.padding = '6px 0';
            li.textContent = text;
            feedEl.appendChild(li);
        }

        // Bouwt de lijst met veilige DOM-methodes (textContent) i.p.v. innerHTML
        // string-concatenatie: page_url en country komen uiteindelijk van
        // (mogelijk kwaadwillende) bezoekers via het publieke track-endpoint,
        // dus die tekst mag nooit als HTML geïnterpreteerd worden.
        function renderFeed(items) {
            clearFeed();
            items.forEach(function(item) {
                const li = document.createElement('li');
                li.style.padding = '6px 0';
                li.style.borderBottom = '1px solid #f0f0f1';

                const strong = document.createElement('strong');
                strong.textContent = item.time;
                li.appendChild(strong);

                li.appendChild(document.createTextNode(' — ' + item.device + ', ' + item.country + ' — '));

                const urlSpan = document.createElement('span');
                urlSpan.textContent = item.page_url;
                li.appendChild(urlSpan);

                feedEl.appendChild(li);
            });
        }

        function loadFeed() {
            const data = new URLSearchParams();
            data.append('action', 'wpa_live_feed');
            data.append('nonce', <?php echo wp_json_encode(wp_create_nonce('wpa_live_feed_nonce')); ?>);
            fetch(ajaxurl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: data.toString() })
                .then(function(r) { return r.json(); })
                .then(function(res) {
                    if (!res.success) return;
                    if (!res.data.length) {
                        renderEmptyMessage('Geen activiteit in de laatste 15 minuten.');
                        return;
                    }
                    renderFeed(res.data);
                })
                .catch(function() {});
        }
        loadFeed();
        // Stop met verversen zodra het tabblad niet zichtbaar is (bv. op de
        // achtergrond openstaand), zodat dit geen onnodige queries blijft doen.
        let intervalId = setInterval(loadFeed, 15000);
        document.addEventListener('visibilitychange', function() {
            if (document.visibilityState === 'hidden') {
                clearInterval(intervalId);
            } else {
                loadFeed();
                intervalId = setInterval(loadFeed, 15000);
            }
        });
    })();
    </script>

    <div class="wpa-panel" style="margin-bottom:20px;">
        <div style="position:relative;height:280px;"><canvas id="wpaChart"></canvas></div>
    </div>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <div style="position:relative;height:220px;"><canvas id="wpaHourChart"></canvas></div>
    </div>

    <div class="wpa-grid-2">
        <div class="wpa-panel">
            <h3>Top pagina's</h3>
            <table class="widefat"><tbody>
            <?php foreach ($top_pages as $p): ?>
                <tr><td><?php echo esc_html($p->page_url); ?></td><td><?php echo esc_html($p->c); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <div class="wpa-panel">
            <h3>Top verwijzers</h3>
            <table class="widefat"><tbody>
            <?php foreach ($top_referrers as $r): ?>
                <tr><td><?php echo esc_html($r->referrer); ?></td><td><?php echo esc_html($r->c); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
    </div>

    <div class="wpa-panel" style="margin-top:16px;">
        <h3>Apparaten</h3>
        <div style="position:relative;height:260px;max-width:400px;margin:0 auto;">
            <canvas id="wpaDeviceChart"></canvas>
        </div>
    </div>

    <?php
    $device_labels = array(); $device_totals = array();
    foreach ($devices as $d) {
        $label = wpa_normalize_device_label($d->device);
        $device_totals[$label] = ($device_totals[$label] ?? 0) + (int) $d->c;
    }
    arsort($device_totals);
    $device_labels = array_keys($device_totals);
    $device_data = array_values($device_totals);

    $inline_js = "
        const ctx = document.getElementById('wpaChart').getContext('2d');
        new Chart(ctx, { type: 'line', data: { labels: " . wp_json_encode($chart_labels) . ", datasets: [{ label: " . wp_json_encode($chart_label) . ", data: " . wp_json_encode($chart_data) . ", borderColor: '#cca900', backgroundColor: 'rgba(204,169,0,0.1)', borderWidth: 3, fill: true, tension: 0.4 }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } } });
        const ctxHour = document.getElementById('wpaHourChart').getContext('2d');
        new Chart(ctxHour, { type: 'bar', data: { labels: " . wp_json_encode($hour_labels) . ", datasets: [{ label: 'Gemiddeld per uur', data: " . wp_json_encode($hour_data) . ", backgroundColor: 'rgba(54,162,235,0.5)', borderRadius: 4 }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } } });
        const ctxDevice = document.getElementById('wpaDeviceChart').getContext('2d');
        new Chart(ctxDevice, { type: 'doughnut', data: { labels: " . wp_json_encode($device_labels) . ", datasets: [{ data: " . wp_json_encode($device_data) . ", backgroundColor: ['#378ADD','#1D9E75','#EF9F27','#D85A30'] }] }, options: { responsive: true, maintainAspectRatio: false } });
    ";
    wp_add_inline_script('wpa-chartjs', $inline_js, 'after');
}

function wpa_render_tab_trechter($wpdb, $table, $can_manage) {
    $goals = wpa_get_goals();
    $steps = wpa_get_funnel_steps();
    ?>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <h2>Conversiedoelen</h2>
        <p style="color:#666;">Meerdere doelen naast elkaar, elk met een eigen naam en URL-patroon (bijv. <code>/bedankt</code>).</p>
        <form method="POST">
            <?php wp_nonce_field('wpa_save_goals_action', 'wpa_goals_nonce'); ?>
            <table class="widefat" id="wpa-goals-table"><thead><tr><th>Naam</th><th>URL-patroon</th></tr></thead><tbody>
            <?php $rows = !empty($goals) ? $goals : array((object)['name'=>'','url_pattern'=>'']); ?>
            <?php foreach ($rows as $g): ?>
                <tr>
                    <td><input type="text" name="goal_name[]" value="<?php echo esc_attr($g->name); ?>" style="width:100%;"></td>
                    <td><input type="text" name="goal_url[]" value="<?php echo esc_attr($g->url_pattern); ?>" style="width:100%;"></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php if ($can_manage): ?>
            <p><button type="button" class="button" onclick="wpaAddGoalRow()">+ Doel toevoegen</button> <button type="submit" name="wpa_save_goals" class="button button-primary">Doelen opslaan</button></p>
            <?php endif; ?>
        </form>
    </div>

    <div class="wpa-panel">
        <h2>Conversietrechter</h2>
        <p style="color:#666;">Stappen in volgorde. We tellen hoeveel unieke bezoekers elke stap hebben bezocht (geen strikte volgordecontrole — een indicatie van afhaakpercentages).</p>
        <?php if (!empty($steps)):
            $prev_count = null;
            foreach ($steps as $step):
                $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE funnel_step_id = %d AND event_type='pageview'", $step->id));
                $pct = ($prev_count && $prev_count > 0) ? round(($count / $prev_count) * 100) : 100;
                $width = $prev_count ? max(5, $pct) : 100;
        ?>
            <div style="margin-bottom:6px;">
                <div style="background:var(--surface-1, #f0f0f1);border-radius:4px;overflow:hidden;">
                    <div style="width:<?php echo esc_attr($width); ?>%;background:#378ADD;color:#fff;padding:8px 12px;font-size:13px;"><?php echo esc_html($step->name); ?> — <?php echo esc_html($count); ?> (<?php echo esc_html($pct); ?>%)</div>
                </div>
            </div>
        <?php $prev_count = $count; endforeach; else: ?>
            <p>Nog geen trechter ingesteld.</p>
        <?php endif; ?>

        <form method="POST" style="margin-top:16px;">
            <?php wp_nonce_field('wpa_save_funnel_action', 'wpa_funnel_nonce'); ?>
            <table class="widefat" id="wpa-funnel-table"><thead><tr><th>Stapnaam</th><th>URL-patroon</th></tr></thead><tbody>
            <?php $frows = !empty($steps) ? $steps : array((object)['name'=>'','url_pattern'=>'']); ?>
            <?php foreach ($frows as $s): ?>
                <tr>
                    <td><input type="text" name="funnel_name[]" value="<?php echo esc_attr($s->name); ?>" style="width:100%;"></td>
                    <td><input type="text" name="funnel_url[]" value="<?php echo esc_attr($s->url_pattern); ?>" style="width:100%;"></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php if ($can_manage): ?>
            <p><button type="button" class="button" onclick="wpaAddFunnelRow()">+ Stap toevoegen</button> <button type="submit" name="wpa_save_funnel" class="button button-primary">Trechter opslaan</button></p>
            <?php endif; ?>
        </form>
    </div>
    <script>
    function wpaAddGoalRow() {
        const tbody = document.querySelector('#wpa-goals-table tbody');
        const tr = document.createElement('tr');
        tr.innerHTML = '<td><input type="text" name="goal_name[]" style="width:100%;"></td><td><input type="text" name="goal_url[]" style="width:100%;"></td>';
        tbody.appendChild(tr);
    }
    function wpaAddFunnelRow() {
        const tbody = document.querySelector('#wpa-funnel-table tbody');
        const tr = document.createElement('tr');
        tr.innerHTML = '<td><input type="text" name="funnel_name[]" style="width:100%;"></td><td><input type="text" name="funnel_url[]" style="width:100%;"></td>';
        tbody.appendChild(tr);
    }
    </script>
    <?php
}

// Alle berekeningen voor deze tab worden 30 minuten gecachet (transient),
// want dit tabblad deed voorheen 15+ ongecachte queries per paginalaad —
// onnodig zwaar voor data die toch niet live hoeft te zijn (in tegenstelling
// tot de Live-teller en de Realtime activiteitenfeed elders in het dashboard).
function wpa_compute_kanalen_data($wpdb, $table) {
    $rows = $wpdb->get_results("SELECT referrer, utm_source, utm_medium FROM $table WHERE event_type='pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $channels = array();
    foreach ($rows as $r) {
        $ch = wpa_get_channel($r->referrer, $r->utm_source, $r->utm_medium);
        $channels[$ch] = ($channels[$ch] ?? 0) + 1;
    }
    arsort($channels);

    // Feature #2: trending content — pagina's met de grootste week-op-week groei
    $this_week_rows = $wpdb->get_results("SELECT page_url, COUNT(*) as c FROM $table WHERE event_type='pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY page_url");
    $prev_week_rows = $wpdb->get_results("SELECT page_url, COUNT(*) as c FROM $table WHERE event_type='pageview' AND visit_time BETWEEN DATE_SUB(NOW(), INTERVAL 14 DAY) AND DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY page_url");
    $prev_week_map = array();
    foreach ($prev_week_rows as $pw) { $prev_week_map[$pw->page_url] = (int) $pw->c; }
    $trending = array();
    foreach ($this_week_rows as $tw) {
        $cur = (int) $tw->c;
        if ($cur < 3) continue; // te weinig volume om iets zinnigs over te zeggen
        $prev = $prev_week_map[$tw->page_url] ?? 0;
        $growth = $prev > 0 ? round((($cur - $prev) / $prev) * 100) : null; // null = nieuw deze week
        $trending[] = array('page_url' => $tw->page_url, 'cur' => $cur, 'prev' => $prev, 'growth' => $growth);
    }
    usort($trending, function ($a, $b) {
        if ($a['growth'] === null && $b['growth'] === null) return $b['cur'] <=> $a['cur'];
        if ($a['growth'] === null) return -1;
        if ($b['growth'] === null) return 1;
        return $b['growth'] <=> $a['growth'];
    });
    $trending = array_slice($trending, 0, 10);

    // Nieuw vs. terugkerend (Feature #7)
    $new_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM (SELECT visitor_hash FROM $table WHERE event_type='pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY visitor_hash HAVING MIN(visit_time) >= DATE_SUB(NOW(), INTERVAL 30 DAY)) t");
    $total_unique = (int) $wpdb->get_var("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE event_type='pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $returning_count = max(0, $total_unique - $new_count);

    // Exit-pagina's (Feature #9)
    $exit_pages = $wpdb->get_results("SELECT t1.page_url, COUNT(*) as c FROM $table t1 INNER JOIN (SELECT visitor_hash, MAX(visit_time) as last_visit FROM $table WHERE event_type='pageview' GROUP BY visitor_hash) t2 ON t1.visitor_hash = t2.visitor_hash AND t1.visit_time = t2.last_visit WHERE t1.event_type='pageview' GROUP BY t1.page_url ORDER BY c DESC LIMIT 10");

    // Feature #5: bouncepercentage per pagina (top 15 op basis van aantal sessies)
    $bounce_per_page = $wpdb->get_results("
        SELECT page_url, COUNT(*) as sessions, SUM(is_bounce) as bounces FROM (
            SELECT e.id, e.page_url,
                (NOT EXISTS (
                    SELECT 1 FROM $table f WHERE f.visitor_hash = e.visitor_hash AND f.event_type='pageview' AND f.id != e.id
                    AND f.visit_time > e.visit_time AND f.visit_time <= DATE_ADD(e.visit_time, INTERVAL 30 MINUTE)
                )) as is_bounce
            FROM $table e WHERE e.event_type='pageview' AND e.is_entrance=1 AND e.visit_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        ) t GROUP BY page_url ORDER BY sessions DESC LIMIT 15
    ");

    // Feature #11: lichte SEO-checklist voor de meest bezochte pagina's (titel-lengte,
    // meta description van bekende SEO-plugins, uitgelichte afbeelding)
    $top_pages_for_seo = $wpdb->get_results("SELECT page_url, COUNT(*) as c FROM $table WHERE event_type='pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY page_url ORDER BY c DESC LIMIT 5");
    $seo_checklist = array();
    foreach ($top_pages_for_seo as $sp) {
        $post_id = url_to_postid($sp->page_url);
        if (!$post_id) continue;
        $title = get_the_title($post_id);
        $meta_desc = get_post_meta($post_id, '_yoast_wpseo_metadesc', true)
            ?: get_post_meta($post_id, 'rank_math_description', true)
            ?: get_post_meta($post_id, '_aioseo_description', true);
        $seo_checklist[] = array(
            'page_url' => $sp->page_url,
            'title_ok' => (bool) $title && mb_strlen($title) <= 60,
            'title_len' => $title ? mb_strlen($title) : 0,
            'meta_desc_ok' => !empty($meta_desc),
            'thumbnail_ok' => has_post_thumbnail($post_id),
        );
    }

    // 404's en site-zoekopdrachten (Feature #4, #5)
    $not_found = $wpdb->get_results("SELECT page_url, COUNT(*) as c FROM $table WHERE event_type='404' GROUP BY page_url ORDER BY c DESC LIMIT 10");
    $searches = $wpdb->get_results("SELECT event_name, COUNT(*) as c FROM $table WHERE event_type='site_search' GROUP BY event_name ORDER BY c DESC LIMIT 10");

    // Formuliervelden, video, web vitals, A/B (Feature #6, #10, #37, #15)
    $form_exits = $wpdb->get_results("SELECT event_name, COUNT(*) as c FROM $table WHERE event_type='form_field_exit' GROUP BY event_name ORDER BY c DESC LIMIT 10");
    $video_progress = $wpdb->get_results("SELECT event_name, event_value, COUNT(*) as c FROM $table WHERE event_type='video_progress' GROUP BY event_name, event_value ORDER BY event_name, event_value+0");
    $ab_variants = $wpdb->get_results("SELECT event_name, COUNT(*) as c FROM $table WHERE event_type='ab_variant' GROUP BY event_name ORDER BY c DESC");
    $vitals_raw = $wpdb->get_results("SELECT event_value FROM $table WHERE event_type='web_vitals' ORDER BY id DESC LIMIT 200");

    // Click-heatmap (Feature #1) — grid-telling voor de meest bezochte pagina
    $top_page_for_heatmap = $wpdb->get_var("SELECT page_url FROM $table WHERE event_type='pageview' GROUP BY page_url ORDER BY COUNT(*) DESC LIMIT 1");
    $heatmap_rows = $top_page_for_heatmap ? $wpdb->get_results($wpdb->prepare("SELECT event_value, COUNT(*) as c FROM $table WHERE event_type='click_map' AND page_url = %s GROUP BY event_value", $top_page_for_heatmap)) : array();
    $heatmap_grid = array_fill(0, 25, 0);
    foreach ($heatmap_rows as $hr) {
        $coords = explode(',', $hr->event_value);
        if (count($coords) === 2) {
            $idx = ((int) $coords[1]) * 5 + (int) $coords[0];
            if ($idx >= 0 && $idx < 25) $heatmap_grid[$idx] = (int) $hr->c;
        }
    }
    $max_heat = max(1, max($heatmap_grid));

    // Cohort-retentie (Feature #17) — vereenvoudigd: per week eerste bezoek, % terug in +1 week
    $cohort_rows = $wpdb->get_results("
        SELECT YEARWEEK(first_seen) as cohort_week, COUNT(*) as cohort_size FROM (
            SELECT visitor_hash, MIN(visit_time) as first_seen FROM $table WHERE event_type='pageview' GROUP BY visitor_hash
        ) t WHERE first_seen >= DATE_SUB(NOW(), INTERVAL 8 WEEK) GROUP BY cohort_week ORDER BY cohort_week ASC");

    // ROI per campagne (Feature #16)
    $campaign_costs = get_option('wpa_campaign_costs', array());
    $campaign_conversions = array();
    if (!empty($campaign_costs)) {
        $goals = wpa_get_goals();
        $first_goal_id = !empty($goals) ? $goals[0]->id : 0;
        foreach ($campaign_costs as $cname => $cost) {
            $conv = $first_goal_id ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT visitor_hash) FROM $table WHERE utm_campaign = %s AND goal_id = %d", $cname, $first_goal_id)) : 0;
            $campaign_conversions[$cname] = array('cost' => $cost, 'conversions' => $conv, 'cpc' => $conv > 0 ? round($cost / $conv, 2) : null);
        }
    }

    return compact(
        'channels', 'trending', 'new_count', 'returning_count', 'exit_pages',
        'bounce_per_page', 'seo_checklist', 'not_found', 'searches', 'form_exits',
        'video_progress', 'ab_variants', 'vitals_raw', 'top_page_for_heatmap',
        'heatmap_grid', 'max_heat', 'cohort_rows', 'campaign_conversions'
    );
}

function wpa_render_tab_kanalen($wpdb, $table) {
    $cache_key = 'wpa_kanalen_cache';
    $data = get_transient($cache_key);
    if (false === $data) {
        $data = wpa_compute_kanalen_data($wpdb, $table);
        set_transient($cache_key, $data, 30 * MINUTE_IN_SECONDS);
    }
    extract($data);
    ?>
    <div class="wpa-panel" style="margin-bottom:16px;">
        <h3>Trending content (grootste groei deze week vs. vorige week)<?php echo wpa_tooltip('Pagina\'s met minimaal 3 weergaven deze week, gesorteerd op procentuele groei t.o.v. vorige week. Nieuwe pagina\'s staan bovenaan.'); ?></h3>
        <?php if (empty($trending)): ?>
            <p style="color:#666;">Nog niet genoeg data (minimaal 3 weergaven deze week per pagina nodig).</p>
        <?php else: ?>
            <table class="widefat"><thead><tr><th>Pagina</th><th>Vorige week</th><th>Deze week</th><th>Groei</th></tr></thead><tbody>
            <?php foreach ($trending as $t): ?>
                <tr>
                    <td><?php echo esc_html($t['page_url']); ?></td>
                    <td><?php echo esc_html($t['prev']); ?></td>
                    <td><?php echo esc_html($t['cur']); ?></td>
                    <td><?php if ($t['growth'] === null): ?>
                        <span style="color:#378ADD;font-weight:500;">Nieuw</span>
                    <?php else: ?>
                        <span style="color:<?php echo $t['growth'] >= 0 ? '#4caf50' : '#f44336'; ?>;font-weight:500;"><?php echo $t['growth'] >= 0 ? '+' : ''; ?><?php echo esc_html($t['growth']); ?>%</span>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
    </div>

    <div class="wpa-grid-2" style="margin-bottom:16px;">
        <div class="wpa-panel">
            <h3>Kanaal-groepering (30 dagen)<?php echo wpa_tooltip('Verwijzers automatisch ingedeeld in Organisch (zoekmachines), Social, Betaald (utm_medium=cpc/ppc), Campagne (overige utm_source) of Direct (geen verwijzer).'); ?></h3>
            <table class="widefat"><tbody>
            <?php foreach ($channels as $name => $count): ?>
                <tr><td><?php echo esc_html($name); ?></td><td><?php echo esc_html($count); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <div class="wpa-panel">
            <h3>Nieuw vs. terugkerend (30 dagen)<?php echo wpa_tooltip('Nieuw = bezoeker met eerste registratie binnen de afgelopen 30 dagen. Terugkerend = bezoeker die al langer bekend is.'); ?></h3>
            <p>Nieuw: <strong><?php echo esc_html($new_count); ?></strong> &middot; Terugkerend: <strong><?php echo esc_html($returning_count); ?></strong></p>
        </div>
    </div>

    <div class="wpa-panel" style="margin-bottom:16px;">
        <h3>Exit-pagina's</h3>
        <table class="widefat"><tbody>
        <?php foreach ($exit_pages as $e): ?>
            <tr><td><?php echo esc_html($e->page_url); ?></td><td><?php echo esc_html($e->c); ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>

    <div class="wpa-panel" style="margin-bottom:16px;">
        <h3>Bouncepercentage per pagina (30 dagen)<?php echo wpa_tooltip('Percentage bezoekers dat via deze pagina binnenkwam en binnen 30 minuten geen andere pagina bekeek.'); ?></h3>
        <?php if (empty($bounce_per_page)): ?>
            <p style="color:#666;">Nog geen data.</p>
        <?php else: ?>
            <table class="widefat"><thead><tr><th>Pagina</th><th>Sessies</th><th>Bouncepercentage</th></tr></thead><tbody>
            <?php foreach ($bounce_per_page as $bp):
                $rate = $bp->sessions > 0 ? round(($bp->bounces / $bp->sessions) * 100) : 0;
            ?>
                <tr><td><?php echo esc_html($bp->page_url); ?></td><td><?php echo esc_html($bp->sessions); ?></td><td><?php echo esc_html($rate); ?>%</td></tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
    </div>

    <div class="wpa-panel" style="margin-bottom:16px;">
        <h3>SEO-checklist — top 5 pagina's (30 dagen)<?php echo wpa_tooltip('Snelle check op titel-lengte, meta description (Yoast/RankMath/AIOSEO) en uitgelichte afbeelding. Geen vervanging voor een volwaardige SEO-plugin.'); ?></h3>
        <?php if (empty($seo_checklist)): ?>
            <p style="color:#666;">Kon geen pagina's koppelen aan WordPress-content (mogelijk externe of niet-WP-URL's).</p>
        <?php else: ?>
            <table class="widefat"><thead><tr><th>Pagina</th><th>Titel (≤60 tekens)</th><th>Meta description</th><th>Uitgelichte afbeelding</th></tr></thead><tbody>
            <?php foreach ($seo_checklist as $sc): ?>
                <tr>
                    <td><?php echo esc_html($sc['page_url']); ?></td>
                    <td><?php echo $sc['title_ok'] ? '✔' : '✘ (' . esc_html($sc['title_len']) . ' tekens)'; ?></td>
                    <td><?php echo $sc['meta_desc_ok'] ? '✔' : '✘'; ?></td>
                    <td><?php echo $sc['thumbnail_ok'] ? '✔' : '✘'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
    </div>

    <div class="wpa-grid-2" style="margin-bottom:16px;">
        <div class="wpa-panel">
            <h3>404-fouten</h3>
            <table class="widefat"><tbody>
            <?php foreach ($not_found as $n): ?>
                <tr><td><?php echo esc_html($n->page_url); ?></td><td><?php echo esc_html($n->c); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <div class="wpa-panel">
            <h3>Site-zoekopdrachten</h3>
            <table class="widefat"><tbody>
            <?php foreach ($searches as $s): ?>
                <tr><td><?php echo esc_html($s->event_name); ?></td><td><?php echo esc_html($s->c); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
    </div>

    <div class="wpa-panel" style="margin-bottom:16px;">
        <h3>Klik-heatmap (grid) — meest bezochte pagina<?php echo $top_page_for_heatmap ? ': ' . esc_html($top_page_for_heatmap) : ''; ?></h3>
        <?php if (!$top_page_for_heatmap || array_sum($heatmap_grid) === 0): ?>
            <p style="color:#666;">Nog geen data. Zet "Click-heatmap" aan bij Instellingen om dit te gaan meten.</p>
        <?php else: ?>
            <div style="display:grid;grid-template-columns:repeat(5, 1fr);gap:2px;max-width:400px;">
            <?php foreach ($heatmap_grid as $count):
                $intensity = $count / $max_heat;
                $bg = 'rgba(226,75,74,' . round($intensity, 2) . ')';
            ?>
                <div style="background:<?php echo esc_attr($bg); ?>;height:40px;border:0.5px solid #ddd;"></div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="wpa-grid-2" style="margin-bottom:16px;">
        <div class="wpa-panel">
            <h3>Formulierveld-uitval</h3>
            <?php if (empty($form_exits)): ?><p style="color:#666;">Nog geen data. Zet dit aan bij Instellingen.</p><?php endif; ?>
            <table class="widefat"><tbody>
            <?php foreach ($form_exits as $f): ?>
                <tr><td><?php echo esc_html($f->event_name); ?></td><td><?php echo esc_html($f->c); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <div class="wpa-panel">
            <h3>Video-engagement</h3>
            <?php if (empty($video_progress)): ?><p style="color:#666;">Nog geen data. Zet dit aan bij Instellingen.</p><?php endif; ?>
            <table class="widefat"><tbody>
            <?php foreach ($video_progress as $v): ?>
                <tr><td><?php echo esc_html($v->event_name); ?> — <?php echo esc_html($v->event_value); ?>%</td><td><?php echo esc_html($v->c); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
    </div>

    <div class="wpa-grid-2" style="margin-bottom:16px;">
        <div class="wpa-panel">
            <h3>A/B-varianten</h3>
            <?php if (empty($ab_variants)): ?><p style="color:#666;">Geen data. Voeg <code>data-wpa-variant="..."</code> toe aan elementen om te testen.</p><?php endif; ?>
            <table class="widefat"><tbody>
            <?php foreach ($ab_variants as $a): ?>
                <tr><td><?php echo esc_html($a->event_name); ?></td><td><?php echo esc_html($a->c); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <div class="wpa-panel">
            <h3>Core Web Vitals (gemiddelde, laatste 200 metingen)</h3>
            <?php
            $lcp_sum = 0; $cls_sum = 0; $n = 0;
            foreach ($vitals_raw as $vr) {
                $data = json_decode($vr->event_value, true);
                if (is_array($data) && isset($data['lcp'])) { $lcp_sum += $data['lcp']; $cls_sum += $data['cls'] ?? 0; $n++; }
            }
            if ($n > 0): ?>
                <p>Gem. LCP: <strong><?php echo esc_html(round($lcp_sum / $n)); ?> ms</strong> &middot; Gem. CLS: <strong><?php echo esc_html(round($cls_sum / $n, 3)); ?></strong></p>
            <?php else: ?>
                <p style="color:#666;">Nog geen data. Zet dit aan bij Instellingen.</p>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($campaign_conversions)): ?>
    <div class="wpa-panel" style="margin-bottom:16px;">
        <h3>Campagne-ROI</h3>
        <table class="widefat"><thead><tr><th>Campagne</th><th>Kosten</th><th>Conversies</th><th>Kosten per conversie</th></tr></thead><tbody>
        <?php foreach ($campaign_conversions as $cname => $info): ?>
            <tr><td><?php echo esc_html($cname); ?></td><td>€<?php echo esc_html(number_format_i18n($info['cost'], 2)); ?></td><td><?php echo esc_html($info['conversions']); ?></td><td><?php echo $info['cpc'] !== null ? '€' . esc_html(number_format_i18n($info['cpc'], 2)) : 'N/A'; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
    <?php endif; ?>

    <div class="wpa-panel">
        <h3>Cohort-retentie (nieuwe bezoekers per week, laatste 8 weken)<?php echo wpa_tooltip('Aantal bezoekers dat voor het eerst is gezien in die week. Een vereenvoudigde weergave, zie toelichting hieronder.'); ?></h3>
        <table class="widefat"><thead><tr><th>Week</th><th>Nieuwe bezoekers</th></tr></thead><tbody>
        <?php foreach ($cohort_rows as $c): ?>
            <tr><td><?php echo esc_html($c->cohort_week); ?></td><td><?php echo esc_html($c->cohort_size); ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <p style="color:#666;font-size:12px;">Vereenvoudigde weergave: exacte terugkeerpercentages per vervolgweek vereisen aanvullende koppeling en zijn bewust simpel gehouden om de plugin licht te houden.</p>
    </div>
    <?php
}

function wpa_render_tab_privacy($can_manage) {
    $exclude_roles = get_option('wpa_exclude_roles', array());
    $exclude_ips = get_option('wpa_exclude_ips', array());
    $dashboard_roles = get_option('wpa_dashboard_roles', array());
    $anonymize_ip = get_option('wpa_anonymize_ip', true);
    $editable_roles = wp_roles()->roles;
    $bot_blocks = get_option('wpa_bot_blocks', 0);
    ?>
    <div class="wpa-panel">
        <h2>Privacy &amp; toegang</h2>
        <form method="POST">
            <?php wp_nonce_field('wpa_save_settings_action', 'wpa_settings_nonce'); ?>
            <input type="hidden" name="wpa_settings_section" value="privacy">

            <h3>Cookievrij by design</h3>
            <p style="color:#666;">Deze plugin plaatst geen cookies en gebruikt geen localStorage — bezoekers worden herkend via een eenmalige, wekelijks roterende hash (IP + user-agent + geheime sleutel), niet via een cookie.</p>

            <h3>Rollen uitsluiten van tracking</h3>
            <?php foreach ($editable_roles as $role_slug => $role_info): ?>
                <label style="margin-right:15px; display:inline-block; margin-top:5px;">
                    <input type="checkbox" name="wpa_exclude_roles[]" value="<?php echo esc_attr($role_slug); ?>" <?php checked(in_array($role_slug, $exclude_roles, true)); ?> <?php disabled(!$can_manage); ?>>
                    <?php echo esc_html(translate_user_role($role_info['name'])); ?>
                </label>
            <?php endforeach; ?>
            <p style="font-size:12px;color:#888;">Beheerders worden altijd al automatisch uitgesloten.</p>

            <h3>IP-adressen uitsluiten (één per regel)</h3>
            <textarea name="wpa_exclude_ips" rows="3" style="width:100%;" <?php disabled(!$can_manage); ?>><?php echo esc_textarea(implode("\n", $exclude_ips)); ?></textarea>

            <h3 style="margin-top:20px;">IP-anonimisering</h3>
            <label><input type="checkbox" name="wpa_anonymize_ip" <?php checked($anonymize_ip); ?> <?php disabled(!$can_manage); ?>> Laatste IP-octet wissen vóórdat het gehasht wordt (extra privacylaag boven de HMAC-hash)</label>

            <h3 style="margin-top:20px;">Wie mag het dashboard bekijken?</h3>
            <?php foreach ($editable_roles as $role_slug => $role_info): if ($role_slug === 'administrator') continue; ?>
                <label style="margin-right:15px; display:inline-block; margin-top:5px;">
                    <input type="checkbox" name="wpa_dashboard_roles[]" value="<?php echo esc_attr($role_slug); ?>" <?php checked(in_array($role_slug, $dashboard_roles, true)); ?> <?php disabled(!$can_manage); ?>>
                    <?php echo esc_html(translate_user_role($role_info['name'])); ?>
                </label>
            <?php endforeach; ?>
            <p style="font-size:12px;color:#888;">Administrator heeft altijd toegang. Instellingen wijzigen blijft voorbehouden aan Administrator.</p>

            <?php if ($can_manage): ?>
            <p style="margin-top:20px;"><button type="submit" name="wpa_save_settings" class="button button-primary">Opslaan</button></p>
            <?php endif; ?>
        </form>

        <hr>
        <h3>Geblokkeerde bot-verzoeken</h3>
        <p><?php echo esc_html(number_format_i18n($bot_blocks)); ?> verzoeken herkend en geweerd als bot-verkeer (niet meegeteld in statistieken).</p>
    </div>
    <?php
}

function wpa_render_tab_instellingen($can_manage) {
    $report_email = get_option('wpa_report_email', get_option('admin_email'));
    $webhook_url = get_option('wpa_webhook_url', '');
    $email_frequency = get_option('wpa_email_frequency', 'monthly');
    $retention_raw = get_option('wpa_retention_days_raw', 90);
    $retention_summary = get_option('wpa_retention_days_summary', 0);
    $enable_heatmap = get_option('wpa_enable_heatmap', false);
    $enable_form_tracking = get_option('wpa_enable_form_tracking', false);
    $enable_video_tracking = get_option('wpa_enable_video_tracking', false);
    $enable_web_vitals = get_option('wpa_enable_web_vitals', false);
    $campaign_costs = get_option('wpa_campaign_costs', array());
    ?>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <h2>Marketeer- &amp; systeeminstellingen</h2>
        <form method="POST">
            <?php wp_nonce_field('wpa_save_settings_action', 'wpa_settings_nonce'); ?>
            <input type="hidden" name="wpa_settings_section" value="algemeen">

            <p><label><strong>Rapportage-e-mailadres:</strong></label><br>
            <input type="email" name="wpa_report_email" value="<?php echo esc_attr($report_email); ?>" style="width:100%;" <?php disabled(!$can_manage); ?>></p>

            <p><label><strong>E-mailfrequentie:</strong></label><br>
            <select name="wpa_email_frequency" <?php disabled(!$can_manage); ?>>
                <option value="daily" <?php selected($email_frequency, 'daily'); ?>>Dagelijks</option>
                <option value="weekly" <?php selected($email_frequency, 'weekly'); ?>>Wekelijks</option>
                <option value="monthly" <?php selected($email_frequency, 'monthly'); ?>>Maandelijks</option>
                <option value="never" <?php selected($email_frequency, 'never'); ?>>Nooit</option>
            </select></p>

            <p><label><strong>Webhook-URL bij conversie</strong> (bv. Slack/Zapier/Make):</label><br>
            <input type="url" name="wpa_webhook_url" value="<?php echo esc_attr($webhook_url); ?>" placeholder="https://hooks.zapier.com/..." style="width:100%;" <?php disabled(!$can_manage); ?>></p>

            <p><label><strong>Bewaartermijn ruwe data (dagen, min. 30):</strong></label><br>
            <input type="number" name="wpa_retention_days_raw" value="<?php echo esc_attr($retention_raw); ?>" min="30" <?php disabled(!$can_manage); ?>>
            <br><span style="font-size:12px;color:#666;">Elke afgeronde dag wordt eerst samengevat in dagtotalen (weergaven, bezoekers, pagina's, bronnen, apparaten, landen, events, doelen). Die blijven bewaard, dus een kortere termijn kost geen geschiedenis.</span></p>

            <p><label><strong>Bewaartermijn samenvattingen (dagen, 0 = onbeperkt):</strong></label><br>
            <input type="number" name="wpa_retention_days_summary" value="<?php echo esc_attr($retention_summary); ?>" min="0" <?php disabled(!$can_manage); ?>></p>

            <h3 style="margin-top:20px;">Optionele functies (standaard uit — houdt de plugin licht)</h3>
            <label style="display:block;margin-top:6px;"><input type="checkbox" name="wpa_enable_heatmap" <?php checked($enable_heatmap); ?> <?php disabled(!$can_manage); ?>> Click-heatmap</label>
            <label style="display:block;margin-top:6px;"><input type="checkbox" name="wpa_enable_form_tracking" <?php checked($enable_form_tracking); ?> <?php disabled(!$can_manage); ?>> Formulierveld-analyse</label>
            <label style="display:block;margin-top:6px;"><input type="checkbox" name="wpa_enable_video_tracking" <?php checked($enable_video_tracking); ?> <?php disabled(!$can_manage); ?>> Video-engagement (YouTube/Vimeo)</label>
            <label style="display:block;margin-top:6px;"><input type="checkbox" name="wpa_enable_web_vitals" <?php checked($enable_web_vitals); ?> <?php disabled(!$can_manage); ?>> Core Web Vitals</label>

            <h3 style="margin-top:20px;">Campagne-ROI: kosten per UTM-campagne</h3>
            <table class="widefat" id="wpa-cost-table"><thead><tr><th>Campagnenaam (utm_campaign)</th><th>Kosten (€)</th></tr></thead><tbody>
            <?php $cost_rows = !empty($campaign_costs) ? $campaign_costs : array('' => ''); ?>
            <?php foreach ($cost_rows as $cname => $cost): ?>
                <tr>
                    <td><input type="text" name="wpa_campaign_name[]" value="<?php echo esc_attr($cname); ?>" style="width:100%;" <?php disabled(!$can_manage); ?>></td>
                    <td><input type="number" step="0.01" name="wpa_campaign_cost[]" value="<?php echo esc_attr($cost); ?>" style="width:100%;" <?php disabled(!$can_manage); ?>></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php if ($can_manage): ?><p><button type="button" class="button" onclick="wpaAddCostRow()">+ Campagne toevoegen</button></p><?php endif; ?>

            <?php if ($can_manage): ?>
            <p style="margin-top:20px;"><button type="submit" name="wpa_save_settings" class="button button-primary">Instellingen opslaan</button></p>
            <?php endif; ?>
        </form>
        <script>
        function wpaAddCostRow() {
            const tbody = document.querySelector('#wpa-cost-table tbody');
            const tr = document.createElement('tr');
            tr.innerHTML = '<td><input type="text" name="wpa_campaign_name[]" style="width:100%;"></td><td><input type="number" step="0.01" name="wpa_campaign_cost[]" style="width:100%;"></td>';
            tbody.appendChild(tr);
        }
        </script>

        <?php if ($can_manage): ?>
        <hr style="margin:20px 0;">
        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=brink-analytics&wpa_export=1'), 'wpa_export_csv')); ?>" class="button">📥 Exporteer ruwe data (CSV)</a>
        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=brink-analytics&wpa_export_settings=1'), 'wpa_export_settings')); ?>" class="button">📥 Exporteer instellingen (JSON)</a>
        <?php endif; ?>
    </div>

    <?php if ($can_manage): ?>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <h2>Instellingen importeren</h2>
        <form method="POST" enctype="multipart/form-data">
            <?php wp_nonce_field('wpa_import_settings_action', 'wpa_import_nonce'); ?>
            <input type="file" name="wpa_import_file" accept="application/json">
            <button type="submit" name="wpa_import_settings" class="button">Importeren</button>
        </form>
    </div>
    <?php endif; ?>

    <div class="wpa-panel">
        <h2>UTM-linkbuilder</h2>
        <p><label>Basis-URL:</label><br><input type="text" id="wpa-utm-base" style="width:100%;" placeholder="https://voorbeeld.nl/pagina"></p>
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(150px, 1fr));gap:8px;">
            <p><label>Source:</label><br><input type="text" id="wpa-utm-source" placeholder="newsletter"></p>
            <p><label>Medium:</label><br><input type="text" id="wpa-utm-medium" placeholder="email"></p>
            <p><label>Campaign:</label><br><input type="text" id="wpa-utm-campaign" placeholder="zomerpromo"></p>
        </div>
        <p><input type="text" id="wpa-utm-result" readonly style="width:100%;" placeholder="Resultaat verschijnt hier..."></p>
        <button type="button" class="button" onclick="wpaBuildUtm()">Genereer link</button>
        <button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById('wpa-utm-result').value)">Kopiëren</button>
    </div>
    <script>
    function wpaBuildUtm() {
        const base = document.getElementById('wpa-utm-base').value;
        if (!base) return;
        const params = new URLSearchParams();
        const source = document.getElementById('wpa-utm-source').value;
        const medium = document.getElementById('wpa-utm-medium').value;
        const campaign = document.getElementById('wpa-utm-campaign').value;
        if (source) params.set('utm_source', source);
        if (medium) params.set('utm_medium', medium);
        if (campaign) params.set('utm_campaign', campaign);
        const sep = base.indexOf('?') > -1 ? '&' : '?';
        document.getElementById('wpa-utm-result').value = base + (params.toString() ? sep + params.toString() : '');
    }
    </script>
    <?php
}

function wpa_render_tab_systeem($wpdb, $table) {
    // Feature #32: gezondheidscheck
    $last_cron = wp_next_scheduled('wpa_daily_cleanup_event');
    $size_row = $wpdb->get_row($wpdb->prepare(
        "SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) as size_mb, TABLE_ROWS as row_count
         FROM information_schema.TABLES WHERE table_schema = %s AND table_name = %s",
        DB_NAME, $table
    ));
    $rest_url = rest_url('brink-analytics/v1/track');
    $rest_check = get_transient('wpa_rest_health_check');
    if (false === $rest_check) {
        $resp = wp_remote_post($rest_url, array('timeout' => 5, 'body' => wp_json_encode(array('event_type' => 'ping'))));
        $rest_check = (!is_wp_error($resp) && wp_remote_retrieve_response_code($resp) < 500) ? 'ok' : 'fout';
        set_transient('wpa_rest_health_check', $rest_check, HOUR_IN_SECONDS);
    }

    // Feature #40: wijzigingslog uit de laatst opgehaalde GitHub release
    $release = get_transient('wpa_github_release_cache');
    ?>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <h2>Gezondheidscheck</h2>
        <div class="wpa-grid-4">
            <div><p style="font-size:12px;color:#888;margin:0;">Volgende opschoning</p><p style="font-weight:600;"><?php echo $last_cron ? esc_html(date_i18n('d-m-Y H:i', $last_cron)) : 'Niet gepland'; ?></p></div>
            <div><p style="font-size:12px;color:#888;margin:0;">Tabelgrootte</p><p style="font-weight:600;"><?php echo esc_html($size_row->size_mb ?? '?'); ?> MB (<?php echo esc_html(number_format_i18n($size_row->row_count ?? 0)); ?> rijen, indicatief)</p></div>
            <div><p style="font-size:12px;color:#888;margin:0;">REST-endpoint</p><p style="font-weight:600;color:<?php echo $rest_check === 'ok' ? '#4caf50' : '#f44336'; ?>;"><?php echo $rest_check === 'ok' ? '✔ Bereikbaar' : '✘ Probleem'; ?></p></div>
            <div><p style="font-size:12px;color:#888;margin:0;">Plugin-versie</p><p style="font-weight:600;"><?php echo esc_html(WPA_PLUGIN_VERSION); ?></p></div>
        </div>
    </div>

    <?php wpa_dag_render_controle(); ?>

    <div class="wpa-panel" style="margin-bottom:20px;">
        <h2>Voor developers</h2>
        <p><strong>REST-endpoint (leestoegang):</strong> <code>GET <?php echo esc_html(rest_url('brink-analytics/v1/stats?days=7')); ?></code> — vereist een ingelogde gebruiker met dashboardtoegang (of Application Password).</p>
        <p><strong>WP-CLI:</strong> <code>wp brink-analytics cleanup</code> en <code>wp brink-analytics export --path=export.csv</code></p>
        <p><strong>Filter-hooks:</strong></p>
        <ul style="list-style:disc;margin-left:20px;">
            <li><code>apply_filters('wpa_should_track', true)</code> — koppel aan een cookie-consent/CMP-plugin.</li>
            <li><code>apply_filters('wpa_exclude_page', false, $url)</code> — sluit specifieke pagina's programmatisch uit.</li>
        </ul>
        <?php if (is_multisite() && current_user_can('manage_network')): ?>
        <p><a href="<?php echo esc_url(network_admin_url('admin.php?page=brink-analytics-network')); ?>">Bekijk het netwerkoverzicht &rarr;</a></p>
        <?php endif; ?>
    </div>

    <div class="wpa-panel">
        <h2>Wijzigingslog (laatste GitHub release)</h2>
        <?php if (!empty($release['body'])): ?>
            <p style="font-size:12px;color:#888;">Versie <?php echo esc_html(ltrim($release['tag_name'], 'v')); ?><?php echo !empty($release['published_at']) ? ' — ' . esc_html(date_i18n('d-m-Y', strtotime($release['published_at']))) : ''; ?></p>
            <div style="white-space:pre-wrap;font-size:13px;"><?php echo esc_html($release['body']); ?></div>
        <?php else: ?>
            <p style="color:#666;">Nog geen release-informatie opgehaald (wordt elke 12 uur ververst).</p>
        <?php endif; ?>
    </div>
    <?php
}

add_action('admin_head', 'wpa_admin_inline_style');
function wpa_admin_inline_style() {
    $screen = get_current_screen();
    if (!$screen || strpos($screen->id, 'brink-analytics') === false) return;
    ?>
    <style>
        .wpa-panel { background:#fff; border:1px solid #ccd0d4; border-radius:4px; padding:16px 20px; }
        .wpa-panel h2, .wpa-panel h3 { margin-top:0; }
        .toplevel_page_brink-analytics .wrap,
        .toplevel_page_brink-analytics-network .wrap { max-width:1300px; }
        .wpa-grid-4 { display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:16px; }
        .wpa-grid-2 { display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:16px; }
    </style>
    <?php
}

// ---------------------------------------------------------------------
// Feature #9: Google Search Console-koppeling
// ---------------------------------------------------------------------
function wpa_gsc_redirect_uri() {
    return admin_url('admin.php?page=brink-analytics&tab=zoekwoorden');
}

add_action('admin_init', 'wpa_handle_gsc_oauth_callback');
function wpa_handle_gsc_oauth_callback() {
    if (!isset($_GET['page']) || $_GET['page'] !== 'brink-analytics' || !isset($_GET['tab']) || $_GET['tab'] !== 'zoekwoorden') return;
    if (!current_user_can('manage_options')) return;

    // Loskoppelen
    if (isset($_GET['wpa_gsc_disconnect']) && isset($_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'wpa_gsc_disconnect')) {
        delete_option('wpa_gsc_access_token');
        delete_option('wpa_gsc_refresh_token');
        delete_option('wpa_gsc_token_expires');
        wp_safe_redirect(wpa_gsc_redirect_uri());
        exit;
    }

    // OAuth-callback van Google
    if (!isset($_GET['code']) || !isset($_GET['state'])) return;
    if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['state'])), 'wpa_gsc_oauth')) return;

    $client_id = get_option('wpa_gsc_client_id', '');
    $client_secret = get_option('wpa_gsc_client_secret', '');
    if (empty($client_id) || empty($client_secret)) return;

    $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
        'timeout' => 10,
        'body' => array(
            'code' => sanitize_text_field(wp_unslash($_GET['code'])),
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'redirect_uri' => wpa_gsc_redirect_uri(),
            'grant_type' => 'authorization_code',
        ),
    ));

    if (is_wp_error($response)) {
        wpa_debug_log('GSC token exchange mislukt: ' . $response->get_error_message());
        return;
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!empty($data['access_token'])) {
        wpa_update_option_no_autoload('wpa_gsc_access_token', $data['access_token']);
        if (!empty($data['refresh_token'])) {
            wpa_update_option_no_autoload('wpa_gsc_refresh_token', $data['refresh_token']);
        }
        wpa_update_option_no_autoload('wpa_gsc_token_expires', time() + (int) ($data['expires_in'] ?? 3600));
        wp_safe_redirect(wpa_gsc_redirect_uri());
        exit;
    } else {
        wpa_debug_log('GSC token exchange gaf geen access_token terug: ' . wp_remote_retrieve_body($response));
    }
}

function wpa_gsc_get_valid_access_token() {
    $client_id = get_option('wpa_gsc_client_id', '');
    $client_secret = get_option('wpa_gsc_client_secret', '');
    $access_token = get_option('wpa_gsc_access_token', '');
    $refresh_token = get_option('wpa_gsc_refresh_token', '');
    $expires = (int) get_option('wpa_gsc_token_expires', 0);

    if (empty($access_token) || empty($refresh_token)) return false;

    if (time() < ($expires - 60)) {
        return $access_token;
    }

    // Ververs het token
    $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
        'timeout' => 10,
        'body' => array(
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'refresh_token' => $refresh_token,
            'grant_type' => 'refresh_token',
        ),
    ));

    if (is_wp_error($response)) {
        wpa_debug_log('GSC token-refresh mislukt: ' . $response->get_error_message());
        return false;
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (empty($data['access_token'])) {
        wpa_debug_log('GSC token-refresh gaf geen access_token terug: ' . wp_remote_retrieve_body($response));
        return false;
    }

    // Gewone update_option() volstaat hier (geen delete+add nodig): het option-record
    // bestaat al met autoload=no (gezet bij de eerste koppeling), en een gewone
    // update_option() op een bestaande optie verandert de autoload-vlag niet.
    update_option('wpa_gsc_access_token', $data['access_token']);
    update_option('wpa_gsc_token_expires', time() + (int) ($data['expires_in'] ?? 3600));
    return $data['access_token'];
}

/**
 * Standaard Search Console-property: de domein-property (sc-domain:voorbeeld.nl). Die telt
 * alle varianten (http/https, met en zonder www) en is daarom de beste keuze.
 */
function wpa_gsc_default_site_url() {
    $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
    return 'sc-domain:' . preg_replace('/^www\./i', '', strtolower($host));
}

/**
 * Site-URL opschonen. Ondersteunt zowel URL-voorvoegsel-property's (https://…/)
 * als domein-property's (sc-domain:voorbeeld.nl); esc_url_raw() gooide die laatste weg.
 */
function wpa_gsc_sanitize_site_url($raw) {
    $raw = trim((string) $raw);
    if (preg_match('/^sc-domain:([a-z0-9.-]+)$/i', $raw, $m)) {
        return 'sc-domain:' . strtolower($m[1]);
    }
    if (!preg_match('#^https?://#i', $raw)) {
        return '';
    }
    $url = esc_url_raw($raw);
    return $url !== '' ? trailingslashit($url) : '';
}

function wpa_gsc_site_url() {
    $saved = get_option('wpa_gsc_site_url', '');
    return $saved !== '' ? $saved : wpa_gsc_default_site_url();
}

/**
 * Lijst met Search Console-property's waar het gekoppelde Google-account toegang toe heeft.
 */
function wpa_gsc_list_sites($force = false) {
    $cached = get_transient('wpa_gsc_sites');
    if (!$force && false !== $cached) return $cached;
    $token = wpa_gsc_get_valid_access_token();
    if (!$token) return false;
    $response = wp_remote_get('https://www.googleapis.com/webmasters/v3/sites', array(
        'timeout' => 10,
        'headers' => array('Authorization' => 'Bearer ' . $token),
    ));
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        wpa_gsc_set_error(is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_body($response));
        return false;
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    $sites = array();
    foreach (($data['siteEntry'] ?? array()) as $s) {
        if (($s['permissionLevel'] ?? '') === 'siteUnverifiedUser') continue;
        $sites[] = $s['siteUrl'];
    }
    sort($sites);
    set_transient('wpa_gsc_sites', $sites, HOUR_IN_SECONDS);
    return $sites;
}

/**
 * Laatste foutmelding van Google bewaren, zodat het dashboard kan laten zien wát er misging.
 */
function wpa_gsc_set_error($body) {
    $msg = $body;
    $json = json_decode((string) $body, true);
    if (is_array($json) && !empty($json['error']['message'])) {
        $msg = $json['error']['message'];
    }
    set_transient('wpa_gsc_last_error', mb_substr(wp_strip_all_tags((string) $msg), 0, 300), DAY_IN_SECONDS);
}

function wpa_gsc_fetch_search_analytics($dimension, $days = 28, $limit = 50) {
    $site_url = wpa_gsc_site_url();
    $cache_key = 'wpa_gsc_' . md5($site_url . '|' . $dimension . '|' . $days . '|' . $limit);
    $cached = get_transient($cache_key);
    if (false !== $cached) return $cached;

    $token = wpa_gsc_get_valid_access_token();
    if (!$token || empty($site_url)) return false;

    $endpoint = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($site_url) . '/searchAnalytics/query';
    $response = wp_remote_post($endpoint, array(
        'timeout' => 15,
        'headers' => array(
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
        ),
        'body' => wp_json_encode(array(
            'startDate' => date('Y-m-d', strtotime("-{$days} days")),
            'endDate' => date('Y-m-d', strtotime('-2 days')), // GSC-data heeft doorgaans 1-2 dagen vertraging
            'dimensions' => array($dimension),
            'rowLimit' => (int) $limit,
        )),
    ));

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        $fout = is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_body($response);
        wpa_debug_log('GSC data ophalen mislukt (' . $dimension . '): ' . $fout);
        wpa_gsc_set_error($fout);
        return false;
    }
    delete_transient('wpa_gsc_last_error');

    $data = json_decode(wp_remote_retrieve_body($response), true);
    $rows = $data['rows'] ?? array();
    set_transient($cache_key, $rows, 6 * HOUR_IN_SECONDS);
    return $rows;
}

function wpa_render_tab_zoekwoorden($can_manage) {
    if ($can_manage && isset($_POST['wpa_save_gsc']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpa_gsc_nonce'] ?? '')), 'wpa_save_gsc_action')) {
        if (isset($_POST['wpa_gsc_client_id'])) {
            wpa_update_option_no_autoload('wpa_gsc_client_id', sanitize_text_field(wp_unslash($_POST['wpa_gsc_client_id'])));
        }
        // Leeg geheim-veld = bestaand geheim houden (het wordt nooit meer getoond).
        $secret = sanitize_text_field(wp_unslash($_POST['wpa_gsc_client_secret'] ?? ''));
        if ($secret !== '') {
            wpa_update_option_no_autoload('wpa_gsc_client_secret', $secret);
        }
        $site = wpa_gsc_sanitize_site_url(wp_unslash($_POST['wpa_gsc_site_url'] ?? ''));
        wpa_update_option_no_autoload('wpa_gsc_site_url', $site !== '' ? $site : wpa_gsc_default_site_url());
        delete_transient('wpa_gsc_last_error');
        echo '<div class="updated"><p>Search Console-instellingen opgeslagen.</p></div>';
    }

    $client_id = get_option('wpa_gsc_client_id', '');
    $client_secret = get_option('wpa_gsc_client_secret', '');
    $site_url = wpa_gsc_site_url();
    $is_connected = (bool) get_option('wpa_gsc_refresh_token', '');
    $redirect_uri = wpa_gsc_redirect_uri();
    $sites = $is_connected ? wpa_gsc_list_sites(isset($_GET['wpa_gsc_refresh'])) : false;
    ?>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <h2>Google Search Console koppelen</h2>
        <p style="color:#666;">Toont waarop mensen in Google zochten en welke pagina's ze daarna bezochten, naast je eigen bezoekersdata. Eenmalig instellen:</p>
        <ol style="margin-left:20px;list-style:decimal;">
            <li>Maak een project in de <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud Console</a> en zet de <strong>"Google Search Console API"</strong> aan.</li>
            <li>Stel het <strong>OAuth-toestemmingsscherm</strong> in (type "Extern") en zet de publicatiestatus op <strong>"In productie"</strong>; anders vervalt de koppeling na 7 dagen.</li>
            <li>Maak <strong>OAuth-clientgegevens</strong> aan (type "Webapplicatie") met als geautoriseerde omleidings-URI:<br><code><?php echo esc_html($redirect_uri); ?></code></li>
            <li>Plak de Client ID en het Client Secret hieronder en klik op Opslaan, daarna op "Verbinden".</li>
        </ol>

        <?php if ($can_manage): ?>
        <form method="POST">
            <?php wp_nonce_field('wpa_save_gsc_action', 'wpa_gsc_nonce'); ?>
            <p><label><strong>Client ID:</strong></label><br><input type="text" name="wpa_gsc_client_id" value="<?php echo esc_attr($client_id); ?>" style="width:100%;"></p>
            <p><label><strong>Client Secret:</strong></label><br><input type="password" name="wpa_gsc_client_secret" value="" style="width:100%;" autocomplete="new-password" placeholder="<?php echo $client_secret ? esc_attr__('•••••••• (ingesteld, leeg laten om te behouden)') : ''; ?>"></p>
            <p><label><strong>Search Console-property:</strong></label><br>
            <?php if (is_array($sites) && $sites): ?>
                <select name="wpa_gsc_site_url" style="width:100%;">
                    <?php foreach ($sites as $s): ?>
                        <option value="<?php echo esc_attr($s); ?>" <?php selected($s, $site_url); ?>><?php echo esc_html(strpos($s, 'sc-domain:') === 0 ? $s . '  (domein – aanbevolen)' : $s); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (!in_array($site_url, $sites, true)): ?>
                    <span style="color:#f44336;">De opgeslagen property (<?php echo esc_html($site_url); ?>) staat niet in de lijst van dit Google-account. Kies er een en sla op.</span>
                <?php endif; ?>
            <?php else: ?>
                <input type="text" name="wpa_gsc_site_url" value="<?php echo esc_attr($site_url); ?>" style="width:100%;" placeholder="<?php echo esc_attr(wpa_gsc_default_site_url()); ?>">
                <span style="color:#666;font-size:12px;">Domein-property: <code>sc-domain:<?php echo esc_html(substr(wpa_gsc_default_site_url(), 10)); ?></code> · URL-voorvoegsel: <code><?php echo esc_html(home_url('/')); ?></code></span>
            <?php endif; ?></p>
            <button type="submit" name="wpa_save_gsc" class="button button-primary">Opslaan</button>
        </form>
        <?php endif; ?>

        <?php if ($client_id && $client_secret): ?>
            <hr style="margin:20px 0;">
            <?php if ($is_connected): ?>
                <p><span style="color:#4caf50;font-weight:600;">✔ Verbonden</span> met Search Console · property <code><?php echo esc_html($site_url); ?></code></p>
                <?php if ($can_manage): ?>
                <a href="<?php echo esc_url(add_query_arg('wpa_gsc_refresh', 1, $redirect_uri)); ?>" class="button">Lijst met property's vernieuwen</a>
                <a href="<?php echo esc_url(wp_nonce_url(add_query_arg('wpa_gsc_disconnect', 1, $redirect_uri), 'wpa_gsc_disconnect')); ?>" class="button">Loskoppelen</a>
                <?php endif; ?>
            <?php elseif ($can_manage): ?>
                <?php
                $auth_url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(array(
                    'client_id' => $client_id,
                    'redirect_uri' => $redirect_uri,
                    'response_type' => 'code',
                    'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
                    'access_type' => 'offline',
                    'prompt' => 'consent',
                    'state' => wp_create_nonce('wpa_gsc_oauth'),
                ));
                ?>
                <a href="<?php echo esc_url($auth_url); ?>" class="button button-primary">Verbinden met Google Search Console</a>
            <?php endif; ?>
        <?php endif; ?>
        <?php $fout = get_transient('wpa_gsc_last_error'); if ($fout): ?>
            <p style="color:#f44336;margin-top:12px;"><strong>Melding van Google:</strong> <?php echo esc_html($fout); ?></p>
        <?php endif; ?>
    </div>

    <?php if ($is_connected):
        $queries = wpa_gsc_fetch_search_analytics('query', 28, 250);
        $pages = wpa_gsc_fetch_search_analytics('page', 28, 50);
        $tabel = function ($rows, $label, $max = 20) {
            if ($rows === false) { echo '<p style="color:#f44336;">Kon geen data ophalen. Zie de melding hierboven.</p>'; return; }
            if (empty($rows)) { echo '<p style="color:#666;">Nog geen data beschikbaar (een nieuwe property heeft 1–2 dagen nodig).</p>'; return; }
            echo '<table class="widefat striped"><thead><tr><th>' . esc_html($label) . '</th><th>Klikken</th><th>Vertoningen</th><th>CTR' . wpa_tooltip('Percentage van de vertoningen in Google dat resulteerde in een klik.') . '</th><th>Positie' . wpa_tooltip('Gemiddelde positie in de zoekresultaten (1 = bovenaan).') . '</th></tr></thead><tbody>';
            foreach (array_slice($rows, 0, $max) as $r) {
                $sleutel = $r['keys'][0] ?? '';
                if (strpos($sleutel, 'http') === 0) { $sleutel = (string) wp_parse_url($sleutel, PHP_URL_PATH); }
                echo '<tr><td>' . esc_html($sleutel) . '</td><td>' . esc_html(number_format_i18n($r['clicks'] ?? 0)) . '</td><td>' . esc_html(number_format_i18n($r['impressions'] ?? 0)) . '</td><td>' . esc_html(round(($r['ctr'] ?? 0) * 100, 1)) . '%</td><td>' . esc_html(round($r['position'] ?? 0, 1)) . '</td></tr>';
            }
            echo '</tbody></table>';
        };
        // Kansen: vaak getoond, maar (nog) niet bovenaan of weinig aangeklikt.
        $kansen = is_array($queries) ? array_values(array_filter($queries, function ($q) {
            $pos = (float) ($q['position'] ?? 0);
            return ($q['impressions'] ?? 0) >= 20 && ($pos >= 4 || (($q['ctr'] ?? 0) < 0.15 && $pos >= 1.5));
        })) : $queries;
        if (is_array($kansen)) {
            usort($kansen, function ($a, $b) { return ($b['impressions'] ?? 0) <=> ($a['impressions'] ?? 0); });
        }
    ?>
    <div class="wpa-grid-2">
        <div class="wpa-panel">
            <h3>Top zoekwoorden (28 dagen)</h3>
            <?php $tabel($queries, 'Zoekwoord'); ?>
        </div>
        <div class="wpa-panel">
            <h3>Kansen<?php echo wpa_tooltip('Zoekwoorden die vaak getoond worden maar niet bovenaan staan (positie 4+) of weinig aangeklikt worden. Een betere titel, omschrijving of tekst levert hier het snelst extra bezoekers op.'); ?></h3>
            <?php $tabel($kansen, 'Zoekwoord'); ?>
        </div>
    </div>
    <div class="wpa-panel" style="margin-top:20px;">
        <h3>Pagina's: Google versus jouw eigen bezoekers (28 dagen)<?php echo wpa_tooltip('Klikken uit Google (Search Console) naast wat je eigen statistieken voor dezelfde pagina meten. Eigen statistieken tellen alle bezoekers, ook zonder cookietoestemming.'); ?></h3>
        <?php
        if ($pages === false || empty($pages)) {
            $tabel($pages, 'Pagina');
        } else {
            global $wpdb;
            $table = $wpdb->prefix . WPA_TABLE_STATS;
            $eigen = array();
            $rij = $wpdb->get_results("
                SELECT page_url,
                       COUNT(*) AS weergaven,
                       SUM(CASE WHEN is_entrance = 1 AND referrer LIKE '%google.%' THEN 1 ELSE 0 END) AS via_google
                FROM $table
                WHERE event_type = 'pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL 28 DAY)
                GROUP BY page_url
                ORDER BY weergaven DESC
                LIMIT 3000
            ");
            foreach ((array) $rij as $r) {
                $pad = untrailingslashit((string) wp_parse_url($r->page_url, PHP_URL_PATH)) ?: '/';
                if (!isset($eigen[$pad])) { $eigen[$pad] = array(0, 0); }
                $eigen[$pad][0] += (int) $r->weergaven;
                $eigen[$pad][1] += (int) $r->via_google;
            }
            echo '<table class="widefat striped"><thead><tr><th>Pagina</th><th>Klikken in Google</th><th>Vertoningen</th><th>Positie</th><th>Binnengekomen via Google (eigen)</th><th>Weergaven totaal (eigen)</th></tr></thead><tbody>';
            foreach (array_slice($pages, 0, 25) as $p) {
                $pad = untrailingslashit((string) wp_parse_url($p['keys'][0] ?? '', PHP_URL_PATH)) ?: '/';
                $e = $eigen[$pad] ?? array(0, 0);
                echo '<tr><td>' . esc_html($pad) . '</td><td>' . esc_html(number_format_i18n($p['clicks'] ?? 0)) . '</td><td>' . esc_html(number_format_i18n($p['impressions'] ?? 0)) . '</td><td>' . esc_html(round($p['position'] ?? 0, 1)) . '</td><td>' . esc_html(number_format_i18n($e[1])) . '</td><td>' . esc_html(number_format_i18n($e[0])) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        ?>
    </div>
    <p style="font-size:12px;color:#888;margin-top:10px;">Search Console-gegevens worden 6 uur bewaard en hebben, zoals gebruikelijk, 1–2 dagen vertraging.</p>
    <?php endif; ?>
    <?php
}

// ---------------------------------------------------------------------
// Feature #15: realtime activiteitenfeed
// ---------------------------------------------------------------------
add_action('wp_ajax_wpa_live_feed', 'wpa_ajax_live_feed');
function wpa_ajax_live_feed() {
    check_ajax_referer('wpa_live_feed_nonce', 'nonce');
    if (!current_user_can('view_brink_analytics')) {
        wp_send_json_error(array('message' => 'Geen toestemming.'), 403);
    }
    global $wpdb;
    $table = $wpdb->prefix . WPA_TABLE_STATS;
    $rows = $wpdb->get_results("
        SELECT visit_time, country, device, page_url FROM $table
        WHERE event_type='pageview' AND visit_time >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
        ORDER BY visit_time DESC LIMIT 20
    ");
    $feed = array();
    foreach ($rows as $r) {
        $feed[] = array(
            'time' => date_i18n('H:i:s', strtotime($r->visit_time)),
            'country' => $r->country ?: 'Onbekend',
            'device' => $r->device,
            'page_url' => $r->page_url,
        );
    }
    wp_send_json_success($feed);
}
