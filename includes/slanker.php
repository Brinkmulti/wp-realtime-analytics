<?php
/**
 * Slankere ruwe tabel (v5.7.0)
 *
 * - Dubbele index visitor_hash weg (zit al vooraan in visitor_event_time).
 * - Hash en vaste waarden (apparaat, OS, browser, eventtype, land) als ASCII:
 *   1 byte per teken in plaats van 4, in de rijen én in alle indexen.
 * - Wekelijks OPTIMIZE, zodat gewiste rijen ook echt schijfruimte vrijgeven.
 * De ALTER kopieert de tabel en blokkeert schrijven even; daarom 's nachts via cron.
 */

if (!defined('ABSPATH')) exit;

/** Eerstvolgende tijdstip (site-tijdzone) als timestamp, bv. '03:30'. */
function wpa_nachtelijk_tijdstip($uur) {
    $tz = wp_timezone();
    $t = new DateTime('today ' . $uur, $tz);
    if ($t->getTimestamp() <= time()) $t->modify('+1 day');
    return $t->getTimestamp();
}

add_action('wpa_slanker_event', 'wpa_slanker_maken');
function wpa_slanker_maken() {
    global $wpdb;
    if (get_option('wpa_slanker_klaar')) return;
    if (get_transient('wpa_slanker_lock')) return;
    set_transient('wpa_slanker_lock', 1, HOUR_IN_SECONDS);
    @set_time_limit(0);

    $t = $wpdb->prefix . WPA_TABLE_STATS;
    $kolommen = $wpdb->get_results($wpdb->prepare(
        "SELECT COLUMN_NAME AS n, CHARACTER_SET_NAME AS cs FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s",
        DB_NAME, $t), OBJECT_K);
    $heeft_index = (bool) $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = 'visitor_hash' LIMIT 1",
        DB_NAME, $t));

    $delen = array();
    if ($heeft_index) $delen[] = 'DROP INDEX visitor_hash';
    $ascii = array(
        'visitor_hash' => "varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL",
        'device'       => "varchar(20) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT 'desktop' NOT NULL",
        'os'           => "varchar(50) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT '' NOT NULL",
        'browser'      => "varchar(50) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT '' NOT NULL",
        'event_type'   => "varchar(20) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT 'pageview' NOT NULL",
        'country'      => "varchar(50) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT '' NOT NULL",
    );
    foreach ($ascii as $kol => $def) {
        if (isset($kolommen[$kol]) && $kolommen[$kol]->cs !== 'ascii') {
            // Eventuele niet-ASCII-tekens eerst opruimen, anders weigert MySQL de omzetting
            // (meer bytes dan tekens = niet-ASCII; werkt los van de collatie)
            $leeg = $kol === 'country' ? "'Unknown'" : "''";
            $wpdb->query("UPDATE $t SET $kol = $leeg WHERE LENGTH($kol) <> CHAR_LENGTH($kol)");
            $delen[] = "MODIFY $kol $def";
        }
    }

    $ok = true;
    if ($delen) {
        $ok = $wpdb->query("ALTER TABLE $t " . implode(', ', $delen)) !== false;
    }
    delete_transient('wpa_slanker_lock');
    if ($ok) {
        update_option('wpa_slanker_klaar', 1, false);
        update_option('wpa_laatst_geoptimaliseerd', time(), false); // ALTER heeft de tabel al herbouwd
    } else {
        update_option('wpa_slanker_fout', $wpdb->last_error, false);
        wp_schedule_single_event(wpa_nachtelijk_tijdstip('04:00'), 'wpa_slanker_event'); // morgennacht opnieuw
    }
}

/** Wekelijks de ruwe tabel herbouwen zodat gewiste ruimte vrijkomt. */
function wpa_optimaliseer_wekelijks() {
    global $wpdb;
    $laatst = (int) get_option('wpa_laatst_geoptimaliseerd', 0);
    if (time() - $laatst < 7 * DAY_IN_SECONDS) return;
    $t = $wpdb->prefix . WPA_TABLE_STATS;
    @set_time_limit(0);
    $wpdb->query("OPTIMIZE TABLE $t");
    update_option('wpa_laatst_geoptimaliseerd', time(), false);
}
