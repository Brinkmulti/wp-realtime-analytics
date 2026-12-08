<?php
/**
 * Dagtotalen (v5.6.0)
 *
 * Twee lagen: ruwe hits (kort bewaard) en dagtotalen (lang bewaard, klein).
 * Elke nacht wordt elke afgeronde dag samengevat; ruwe rijen worden pas gewist
 * als hun dag samengevat is. Bij de upgrade wordt alle nog aanwezige ruwe data
 * in porties teruggerekend en de oude daily_summary-tabel overgenomen.
 */

if (!defined('ABSPATH')) exit;

define('WPA_TABLE_DAG_SITE', 'brink_analytics_dag_site');
define('WPA_TABLE_DAG_DIM', 'brink_analytics_dag_dim');

// Hoeveel dagen per cron-run worden (terug)gerekend.
define('WPA_DAG_PORTIE', 10);

function wpa_dag_tabellen_maken() {
    global $wpdb;
    $c = $wpdb->get_charset_collate();
    $site = $wpdb->prefix . WPA_TABLE_DAG_SITE;
    $dim  = $wpdb->prefix . WPA_TABLE_DAG_DIM;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    // bron: 'ruw' = berekend uit ruwe hits, 'oud' = overgenomen uit de oude samenvatting (alleen weergaven)
    dbDelta("CREATE TABLE $site (
        dag date NOT NULL,
        weergaven int(10) unsigned DEFAULT 0 NOT NULL,
        bezoekers int(10) unsigned DEFAULT NULL,
        entrees int(10) unsigned DEFAULT NULL,
        bounces int(10) unsigned DEFAULT NULL,
        eng_seconden bigint(20) unsigned DEFAULT NULL,
        eng_bezoekers int(10) unsigned DEFAULT NULL,
        bron varchar(4) DEFAULT 'ruw' NOT NULL,
        PRIMARY KEY  (dag)
    ) $c;");
    dbDelta("CREATE TABLE $dim (
        dag date NOT NULL,
        soort varchar(20) NOT NULL,
        waarde varchar(191) NOT NULL,
        weergaven int(10) unsigned DEFAULT 0 NOT NULL,
        bezoekers int(10) unsigned DEFAULT NULL,
        PRIMARY KEY  (dag,soort,waarde),
        KEY soort_dag (soort,dag)
    ) $c;");
}

function wpa_dag_vandaag() {
    return current_time('Y-m-d');
}

function wpa_dag_plus($dag, $n) {
    return gmdate('Y-m-d', strtotime($dag . ' 00:00:00 UTC') + $n * DAY_IN_SECONDS);
}

// Eerste dag waarvan nog ruwe hits bestaan (null als de tabel leeg is).
function wpa_dag_eerste_ruwe_dag() {
    global $wpdb;
    $t = $wpdb->prefix . WPA_TABLE_STATS;
    $min = $wpdb->get_var("SELECT MIN(visit_time) FROM $t");
    return $min ? substr($min, 0, 10) : null;
}

/**
 * Vat één dag samen uit de ruwe hits. Idempotent: de dag wordt eerst gewist.
 * Geeft false terug als er voor die dag geen ruwe data is (dan blijft een
 * eventueel 'oud' record staan).
 */
function wpa_dag_samenvatten($dag) {
    global $wpdb;
    $t    = $wpdb->prefix . WPA_TABLE_STATS;
    $site = $wpdb->prefix . WPA_TABLE_DAG_SITE;
    $dim  = $wpdb->prefix . WPA_TABLE_DAG_DIM;
    $van  = $dag . ' 00:00:00';
    $tot  = wpa_dag_plus($dag, 1) . ' 00:00:00';
    $bereik = $wpdb->prepare('visit_time >= %s AND visit_time < %s', $van, $tot);

    $heeft = $wpdb->get_var("SELECT 1 FROM $t WHERE $bereik LIMIT 1");
    if (!$heeft) return false;

    $wpdb->query($wpdb->prepare("DELETE FROM $site WHERE dag = %s", $dag));
    $wpdb->query($wpdb->prepare("DELETE FROM $dim WHERE dag = %s", $dag));

    $pv = $wpdb->get_row("SELECT COUNT(*) AS w, COUNT(DISTINCT visitor_hash) AS b, SUM(is_entrance) AS e FROM $t WHERE $bereik AND event_type='pageview'");
    $bounces = (int) $wpdb->get_var("
        SELECT COUNT(*) FROM $t e
        WHERE e.event_type='pageview' AND e.is_entrance=1 AND e.visit_time >= '$van' AND e.visit_time < '$tot'
        AND NOT EXISTS (
            SELECT 1 FROM $t p
            WHERE p.visitor_hash = e.visitor_hash AND p.event_type='pageview' AND p.id != e.id
            AND p.visit_time > e.visit_time AND p.visit_time <= DATE_ADD(e.visit_time, INTERVAL 30 MINUTE)
        )");
    $eng = $wpdb->get_row("SELECT SUM(s) AS sec, COUNT(*) AS n FROM (SELECT SUM(time_on_page) AS s FROM $t WHERE $bereik AND event_type='engagement' GROUP BY visitor_hash) x");

    $wpdb->insert($site, array(
        'dag'           => $dag,
        'weergaven'     => (int) $pv->w,
        'bezoekers'     => (int) $pv->b,
        'entrees'       => (int) $pv->e,
        'bounces'       => $bounces,
        'eng_seconden'  => (int) $eng->sec,
        'eng_bezoekers' => (int) $eng->n,
        'bron'          => 'ruw',
    ));

    $dag_sql = esc_sql($dag);
    $upsert  = 'ON DUPLICATE KEY UPDATE weergaven = weergaven + VALUES(weergaven), bezoekers = bezoekers + VALUES(bezoekers)';

    // Dimensies op basis van paginaweergaven
    $kolommen = array(
        'pagina'       => 'page_url',
        'verwijzer'    => 'referrer',
        'apparaat'     => 'device',
        'land'         => 'country',
        'browser'      => 'browser',
        'os'           => 'os',
        'utm_source'   => 'utm_source',
        'utm_medium'   => 'utm_medium',
        'utm_campaign' => 'utm_campaign',
        'uur'          => 'HOUR(visit_time)',
    );
    foreach ($kolommen as $soort => $expr) {
        $w = "LEFT($expr, 191)";
        $leeg = $soort === 'uur' ? '' : "AND $expr <> ''"; // uur 0 is geldig
        $wpdb->query("INSERT INTO $dim (dag, soort, waarde, weergaven, bezoekers)
            SELECT '$dag_sql', '$soort', $w, COUNT(*), COUNT(DISTINCT visitor_hash)
            FROM $t WHERE $bereik AND event_type='pageview' $leeg
            GROUP BY $w $upsert");
    }

    // Doelen en trechterstappen: unieke bezoekers (zoals het dashboard telt)
    $wpdb->query("INSERT INTO $dim (dag, soort, waarde, weergaven, bezoekers)
        SELECT '$dag_sql', 'doel', goal_id, COUNT(*), COUNT(DISTINCT visitor_hash)
        FROM $t WHERE $bereik AND goal_id IS NOT NULL GROUP BY goal_id $upsert");
    $wpdb->query("INSERT INTO $dim (dag, soort, waarde, weergaven, bezoekers)
        SELECT '$dag_sql', 'trechter', funnel_step_id, COUNT(*), COUNT(DISTINCT visitor_hash)
        FROM $t WHERE $bereik AND funnel_step_id IS NOT NULL GROUP BY funnel_step_id $upsert");

    // Overige events (klikken, formulieren, downloads, 404, zoekopdrachten...).
    // click_map/web_vitals/engagement hebben unieke waarden per hit en zijn alleen als ruwe data zinvol.
    $w = "LEFT(CONCAT(event_type, '|', event_name), 191)";
    $wpdb->query("INSERT INTO $dim (dag, soort, waarde, weergaven, bezoekers)
        SELECT '$dag_sql', 'event', $w, COUNT(*), COUNT(DISTINCT visitor_hash)
        FROM $t WHERE $bereik AND event_type NOT IN ('pageview','ping','engagement','click_map','web_vitals')
        GROUP BY $w $upsert");

    return true;
}

// Een eenvoudige lock zodat cron en dashboard niet tegelijk rekenen.
function wpa_dag_lock() {
    if (get_transient('wpa_dag_lock')) return false;
    set_transient('wpa_dag_lock', 1, 5 * MINUTE_IN_SECONDS);
    return true;
}
function wpa_dag_unlock() {
    delete_transient('wpa_dag_lock');
}

/**
 * Rekent de volgende portie afgeronde dagen (t/m gisteren) uit.
 * Geeft true terug als er daarna nog dagen openstaan.
 */
function wpa_dag_inhalen($portie = WPA_DAG_PORTIE) {
    if (!wpa_dag_lock()) return true;
    @set_time_limit(300);

    $gisteren = wpa_dag_plus(wpa_dag_vandaag(), -1);
    $klaar    = get_option('wpa_dag_klaar_tot', '');
    $eerste   = wpa_dag_eerste_ruwe_dag();

    if ($eerste === null) { wpa_dag_unlock(); return false; }
    $volgende = $klaar ? wpa_dag_plus($klaar, 1) : $eerste;
    if ($volgende < $eerste) $volgende = $eerste;

    $n = 0;
    while ($volgende <= $gisteren && $n < $portie) {
        wpa_dag_samenvatten($volgende);
        update_option('wpa_dag_klaar_tot', $volgende, false);
        $volgende = wpa_dag_plus($volgende, 1);
        $n++;
    }
    wpa_dag_unlock();
    return $volgende <= $gisteren;
}

add_action('wpa_dag_inhaal_event', 'wpa_dag_inhaal_run');
function wpa_dag_inhaal_run() {
    if (wpa_dag_inhalen()) {
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'wpa_dag_inhaal_event');
    }
}

function wpa_dag_inhalen_plannen() {
    if (!wp_next_scheduled('wpa_dag_inhaal_event')) {
        wp_schedule_single_event(time() + 30, 'wpa_dag_inhaal_event');
    }
}

// Vandaag is nog niet af: ververs hooguit elke 10 minuten, alleen op verzoek (dashboard/REST).
function wpa_dag_vandaag_verversen() {
    if (get_transient('wpa_dag_vandaag_vers')) return;
    if (!wpa_dag_lock()) return;
    wpa_dag_samenvatten(wpa_dag_vandaag());
    wpa_dag_unlock();
    set_transient('wpa_dag_vandaag_vers', 1, 10 * MINUTE_IN_SECONDS);
}

/**
 * Eenmalig bij de upgrade naar 5.6.0: oude samenvatting overnemen voor dagen
 * zonder ruwe data, en het terugrekenen van de ruwe data inplannen.
 */
function wpa_dag_migratie() {
    global $wpdb;
    wpa_dag_tabellen_maken();
    $oud  = $wpdb->prefix . WPA_TABLE_DAILY;
    $site = $wpdb->prefix . WPA_TABLE_DAG_SITE;
    $dim  = $wpdb->prefix . WPA_TABLE_DAG_DIM;
    $eerste = wpa_dag_eerste_ruwe_dag();
    $grens  = $eerste ? $eerste : wpa_dag_plus(wpa_dag_vandaag(), 1);

    if ($wpdb->get_var("SHOW TABLES LIKE '$oud'") === $oud) {
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $site (dag, weergaven, bron)
             SELECT summary_date, SUM(total_views), 'oud' FROM $oud WHERE summary_date < %s GROUP BY summary_date", $grens));
        $wpdb->query($wpdb->prepare(
            "INSERT INTO $dim (dag, soort, waarde, weergaven, bezoekers)
             SELECT summary_date, 'pagina', LEFT(page_url, 191), total_views, unique_visitors FROM $oud WHERE summary_date < %s
             ON DUPLICATE KEY UPDATE weergaven = weergaven + VALUES(weergaven), bezoekers = bezoekers + VALUES(bezoekers)", $grens));
    }
    delete_option('wpa_dag_klaar_tot'); // alles opnieuw vanaf de eerste ruwe dag
    wpa_dag_inhalen_plannen();
}

// ---------------------------------------------------------------------
// Lezen
// ---------------------------------------------------------------------

/** Liggen alle dagen van $van t/m vandaag nog in de ruwe tabel? */
function wpa_dag_ruw_dekt($van) {
    $eerste = wpa_dag_eerste_ruwe_dag();
    // De eerste ruwe dag kan half gewist zijn: alleen dagen erna gelden als volledig.
    return $eerste !== null && $van > $eerste;
}

/** Totalen voor een periode uit de dagtotalen. */
function wpa_dag_totalen($van, $tot) {
    global $wpdb;
    $site = $wpdb->prefix . WPA_TABLE_DAG_SITE;
    return $wpdb->get_row($wpdb->prepare(
        "SELECT COALESCE(SUM(weergaven),0) AS weergaven, COALESCE(SUM(bezoekers),0) AS bezoekers,
                SUM(entrees) AS entrees, SUM(bounces) AS bounces, SUM(eng_seconden) AS eng_seconden,
                SUM(eng_bezoekers) AS eng_bezoekers, SUM(bron = 'oud') AS oude_dagen
         FROM $site WHERE dag BETWEEN %s AND %s", $van, $tot));
}

function wpa_dag_top($soort, $van, $tot, $limit = 10, $veld = 'weergaven') {
    global $wpdb;
    $dim = $wpdb->prefix . WPA_TABLE_DAG_DIM;
    $veld = $veld === 'bezoekers' ? 'bezoekers' : 'weergaven';
    return $wpdb->get_results($wpdb->prepare(
        "SELECT waarde, SUM($veld) AS c FROM $dim WHERE soort = %s AND dag BETWEEN %s AND %s
         GROUP BY waarde ORDER BY c DESC LIMIT %d", $soort, $van, $tot, $limit));
}

/**
 * Alle variabelen die het overzicht-tabblad nodig heeft, uit de dagtotalen.
 * $pvan/$ptot mogen null zijn (geen vergelijkingsperiode).
 */
function wpa_dag_overzicht($van, $tot, $pvan, $ptot) {
    global $wpdb;
    $site = $wpdb->prefix . WPA_TABLE_DAG_SITE;
    if ($tot >= wpa_dag_vandaag()) wpa_dag_vandaag_verversen();

    $nu   = wpa_dag_totalen($van, $tot);
    $prev = $pvan ? wpa_dag_totalen($pvan, $ptot) : null;
    $bounce = function ($r) {
        return ($r && (int) $r->entrees > 0) ? round(((int) $r->bounces / (int) $r->entrees) * 100) : null;
    };

    $span = (strtotime($tot) - strtotime($van)) / DAY_IN_SECONDS + 1;
    $labels = array(); $data = array();
    if ($span > 92) {
        // Lange periodes: per maand, weergaven (ook beschikbaar voor overgenomen oude dagen)
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE_FORMAT(dag, '%%Y-%%m') AS m, SUM(weergaven) AS c FROM $site WHERE dag BETWEEN %s AND %s GROUP BY m ORDER BY m", $van, $tot));
        foreach ($rows as $r) { $labels[] = date_i18n('M Y', strtotime($r->m . '-01')); $data[] = (int) $r->c; }
        $chart_label = 'Weergaven per maand';
    } else {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT dag, COALESCE(bezoekers, 0) AS c FROM $site WHERE dag BETWEEN %s AND %s ORDER BY dag", $van, $tot));
        foreach ($rows as $r) { $labels[] = date('d-m', strtotime($r->dag)); $data[] = (int) $r->c; }
        $chart_label = 'Unieke bezoekers';
    }

    $uren = wpa_dag_top('uur', $van, $tot, 24);
    usort($uren, function ($a, $b) { return (int) $a->waarde - (int) $b->waarde; });

    $goal_totals = array(); $prev_goal_totals = array();
    foreach (wpa_get_goals() as $goal) {
        $goal_totals[$goal->name] = wpa_dag_som('doel', (string) $goal->id, $van, $tot);
        $prev_goal_totals[$goal->name] = $pvan ? wpa_dag_som('doel', (string) $goal->id, $pvan, $ptot) : 0;
    }

    $map = function ($rows, $sleutel) {
        return array_map(function ($r) use ($sleutel) { return (object) array($sleutel => $r->waarde, 'c' => (int) $r->c); }, $rows);
    };

    return array(
        'total_views'          => (int) $nu->weergaven,
        'unique_visitors'      => (int) $nu->bezoekers,
        'prev_views'           => $prev ? (int) $prev->weergaven : 0,
        'prev_unique_visitors' => $prev ? (int) $prev->bezoekers : 0,
        'bounce_rate'          => $bounce($nu),
        'prev_bounce_rate'     => $bounce($prev),
        'avg_session_seconds'  => ((int) $nu->eng_bezoekers > 0) ? (int) $nu->eng_seconden / (int) $nu->eng_bezoekers : 0,
        'chart_labels'         => $labels,
        'chart_data'           => $data,
        'chart_label'          => $chart_label,
        'hour_labels'          => array_map(function ($r) { return $r->waarde . ':00'; }, $uren),
        'hour_data'            => array_map(function ($r) { return (int) $r->c; }, $uren),
        'top_pages'            => $map(wpa_dag_top('pagina', $van, $tot), 'page_url'),
        'top_referrers'        => $map(wpa_dag_top('verwijzer', $van, $tot), 'referrer'),
        'devices'              => $map(wpa_dag_top('apparaat', $van, $tot, 20), 'device'),
        'goal_totals'          => $goal_totals,
        'prev_goal_totals'     => $prev_goal_totals,
        'oude_dagen'           => (int) $nu->oude_dagen,
    );
}

function wpa_dag_som($soort, $waarde, $van, $tot, $veld = 'bezoekers') {
    global $wpdb;
    $dim = $wpdb->prefix . WPA_TABLE_DAG_DIM;
    $veld = $veld === 'weergaven' ? 'weergaven' : 'bezoekers';
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM($veld),0) FROM $dim WHERE soort = %s AND waarde = %s AND dag BETWEEN %s AND %s", $soort, $waarde, $van, $tot));
}

function wpa_dag_eerste_dag() {
    global $wpdb;
    $site = $wpdb->prefix . WPA_TABLE_DAG_SITE;
    $d = $wpdb->get_var("SELECT MIN(dag) FROM $site");
    return $d ? $d : wpa_dag_vandaag();
}

// ---------------------------------------------------------------------
// Controle (tabblad Systeem)
// ---------------------------------------------------------------------

function wpa_dag_render_controle() {
    global $wpdb;
    $t    = $wpdb->prefix . WPA_TABLE_STATS;
    $site = $wpdb->prefix . WPA_TABLE_DAG_SITE;

    $groottes = $wpdb->get_results($wpdb->prepare(
        "SELECT table_name AS n, ROUND((data_length + index_length) / 1048576, 1) AS mb, table_rows AS r
         FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s ORDER BY (data_length + index_length) DESC",
        DB_NAME, $wpdb->esc_like($wpdb->prefix . 'brink_analytics') . '%'));
    $db_mb = $wpdb->get_var($wpdb->prepare(
        "SELECT ROUND(SUM(data_length + index_length) / 1048576, 1) FROM information_schema.TABLES WHERE table_schema = %s", DB_NAME));
    $grootste = $wpdb->get_results($wpdb->prepare(
        "SELECT table_name AS n, ROUND((data_length + index_length) / 1048576, 1) AS mb FROM information_schema.TABLES
         WHERE table_schema = %s ORDER BY (data_length + index_length) DESC LIMIT 8", DB_NAME));

    $eerste  = wpa_dag_eerste_ruwe_dag();
    $klaar   = get_option('wpa_dag_klaar_tot', '');
    $bezig   = wp_next_scheduled('wpa_dag_inhaal_event');
    $n_dagen = (int) $wpdb->get_var("SELECT COUNT(*) FROM $site");
    $n_oud   = (int) $wpdb->get_var("SELECT COUNT(*) FROM $site WHERE bron = 'oud'");
    $eerste_dag = $wpdb->get_var("SELECT MIN(dag) FROM $site");

    // Vergelijk de laatste 7 afgeronde dagen: ruw tegenover dagtotaal
    $controle = array();
    $gisteren = wpa_dag_plus(wpa_dag_vandaag(), -1);
    for ($i = 0; $i < 7; $i++) {
        $dag = wpa_dag_plus($gisteren, -$i);
        if ($eerste === null || $dag <= $eerste) break;
        $ruw = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS w, COUNT(DISTINCT visitor_hash) AS b FROM $t WHERE visit_time >= %s AND visit_time < %s AND event_type='pageview'",
            $dag . ' 00:00:00', wpa_dag_plus($dag, 1) . ' 00:00:00'));
        $sam = $wpdb->get_row($wpdb->prepare("SELECT weergaven AS w, bezoekers AS b FROM $site WHERE dag = %s", $dag));
        $controle[] = array($dag, $ruw, $sam);
    }
    ?>
    <div class="wpa-panel" style="margin-bottom:20px;">
        <h2>Dagtotalen</h2>
        <p>Ruwe hits worden na de bewaartermijn gewist; daarvoor zijn ze per dag samengevat. Die dagtotalen blijven bewaard en tonen groei of krimp over maanden en jaren.</p>
        <div class="wpa-grid-4">
            <div><p style="font-size:12px;color:#888;margin:0;">Dagtotalen vanaf</p><p style="font-weight:600;"><?php echo $eerste_dag ? esc_html(date_i18n('d-m-Y', strtotime($eerste_dag))) : '–'; ?> (<?php echo esc_html(number_format_i18n($n_dagen)); ?> dagen<?php echo $n_oud ? ', waarvan ' . esc_html($n_oud) . ' alleen weergaven' : ''; ?>)</p></div>
            <div><p style="font-size:12px;color:#888;margin:0;">Ruwe hits vanaf</p><p style="font-weight:600;"><?php echo $eerste ? esc_html(date_i18n('d-m-Y', strtotime($eerste))) : '–'; ?></p></div>
            <div><p style="font-size:12px;color:#888;margin:0;">Samengevat t/m</p><p style="font-weight:600;"><?php echo $klaar ? esc_html(date_i18n('d-m-Y', strtotime($klaar))) : 'nog niet'; ?></p></div>
            <div><p style="font-size:12px;color:#888;margin:0;">Ruwe tabel slanker (v5.7)</p><p style="font-weight:600;"><?php
                if (get_option('wpa_slanker_klaar')) echo '✔ Klaar';
                elseif ($s = wp_next_scheduled('wpa_slanker_event')) echo 'Gepland ' . esc_html(date_i18n('d-m H:i', $s + (int) (get_option('gmt_offset') * HOUR_IN_SECONDS)));
                else echo 'Niet gepland';
                if ($f = get_option('wpa_slanker_fout')) echo '<br><span style="color:#f44336;font-weight:400;">' . esc_html($f) . '</span>';
            ?></p></div>
            <div><p style="font-size:12px;color:#888;margin:0;">Terugrekenen</p><p style="font-weight:600;color:<?php echo $bezig ? '#ef9f27' : '#4caf50'; ?>;"><?php echo $bezig ? 'Bezig (per ' . (int) WPA_DAG_PORTIE . ' dagen per minuut)' : '✔ Klaar'; ?></p></div>
        </div>

        <h3>Controle laatste dagen</h3>
        <table class="widefat striped" style="max-width:700px;"><thead><tr><th>Dag</th><th>Weergaven ruw / dagtotaal</th><th>Bezoekers ruw / dagtotaal</th><th></th></tr></thead><tbody>
        <?php foreach ($controle as $c): list($dag, $ruw, $sam) = $c;
            $ok = $sam && (int) $sam->w === (int) $ruw->w && (int) $sam->b === (int) $ruw->b; ?>
            <tr><td><?php echo esc_html(date_i18n('D d-m', strtotime($dag))); ?></td>
                <td><?php echo esc_html(number_format_i18n($ruw->w) . ' / ' . ($sam ? number_format_i18n($sam->w) : '–')); ?></td>
                <td><?php echo esc_html(number_format_i18n($ruw->b) . ' / ' . ($sam ? number_format_i18n($sam->b) : '–')); ?></td>
                <td style="color:<?php echo $ok ? '#4caf50' : '#f44336'; ?>;"><?php echo $ok ? '✔' : ($sam ? '✘ wijkt af' : 'nog niet samengevat'); ?></td></tr>
        <?php endforeach; if (!$controle): ?>
            <tr><td colspan="4">Nog geen afgeronde dagen om te controleren.</td></tr>
        <?php endif; ?>
        </tbody></table>

        <h3>Databasegrootte</h3>
        <p>Hele database: <strong><?php echo esc_html($db_mb); ?> MB</strong> (indicatief, MySQL werkt dit met vertraging bij).</p>
        <div class="wpa-grid-2">
            <table class="widefat striped"><thead><tr><th>Analytics-tabel</th><th>MB</th><th>Rijen (ca.)</th></tr></thead><tbody>
            <?php foreach ($groottes as $g): ?>
                <tr><td><code><?php echo esc_html($g->n); ?></code></td><td><?php echo esc_html($g->mb); ?></td><td><?php echo esc_html(number_format_i18n($g->r)); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <table class="widefat striped"><thead><tr><th>Grootste tabellen</th><th>MB</th></tr></thead><tbody>
            <?php foreach ($grootste as $g): ?>
                <tr><td><code><?php echo esc_html($g->n); ?></code></td><td><?php echo esc_html($g->mb); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
    </div>
    <?php
}
