<?php
/** Limpieza diaria de eventos pasados y redirect del 404; ejecutar: php tests/events-cleanup.php */
require __DIR__ . '/events-bootstrap.php';

use SLC\Events_CPT as C;
use SLC\Events_Cleanup as X;

// Stubs que solo usa este test.
function home_url($path = '') { return 'https://sitio.com' . ($path === '' ? '' : '/' . ltrim($path, '/')); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function apply_filters($tag, $value) { return $GLOBALS['slc_filters'][$tag] ?? $value; }
function wp_trash_post($id) { $GLOBALS['slc_trashed'][] = $id; return true; }
function get_posts($a = []) {
    $GLOBALS['slc_query'] = $a;
    $now = $GLOBALS['slc_now'];
    $ids = [];
    // Simula la meta_query: trae candidatos con inicio pasado o fin pasado.
    foreach ($GLOBALS['slc_events'] as $id => $m) {
        if (($m['starts'] ?? 0) < $now || ($m['ends'] ?? 0) > 0 && $m['ends'] < $now) { $ids[] = $id; }
    }
    return $ids;
}

// 1) Próximo 01:00 en la zona del sitio.
$tz = new DateTimeZone('America/Argentina/Buenos_Aires'); // UTC-3, sin DST
$at = function (string $s) use ($tz) { return (new DateTimeImmutable($s, $tz))->getTimestamp(); };
check('00:30 → hoy 01:00', X::next_run_timestamp($at('2026-12-02 00:30'), $tz) === $at('2026-12-02 01:00'));
check('01:00 justo → mañana 01:00', X::next_run_timestamp($at('2026-12-02 01:00'), $tz) === $at('2026-12-03 01:00'));
check('15:00 → mañana 01:00', X::next_run_timestamp($at('2026-12-02 15:00'), $tz) === $at('2026-12-03 01:00'));
$ny = new DateTimeZone('America/New_York');
$nyAt = (new DateTimeImmutable('2026-03-07 15:00', $ny)); // día antes del cambio a DST
check('DST: sigue siendo 01:00 local', X::next_run_timestamp($nyAt->getTimestamp(), $ny) === (new DateTimeImmutable('2026-03-08 01:00', $ny))->getTimestamp());

// 2) Regla de fin.
check('fin pasado → vencido', X::is_past(100, 200, 300));
check('fin futuro → no vence', !X::is_past(100, 400, 300));
check('sin fin (0) usa inicio pasado', X::is_past(100, 0, 300));
check('sin fin (0) usa inicio futuro', !X::is_past(500, 0, 300));
check('fin vacío usa inicio', X::is_past(100, '', 300));
check('fin justo ahora no vence', !X::is_past(100, 300, 300));

// 3) run(): manda a la papelera solo los vencidos.
$GLOBALS['slc_now'] = 1000;
$GLOBALS['slc_trashed'] = [];
$GLOBALS['slc_events'] = [
    1 => ['starts' => 500, 'ends' => 800],   // pasado
    2 => ['starts' => 500, 'ends' => 0],     // pasado sin fin
    3 => ['starts' => 500, 'ends' => 2000],  // empezó pero no terminó
    4 => ['starts' => 5000, 'ends' => 0],    // futuro
];
// Redefine el lookup de meta que usa run() sobre los candidatos.
$GLOBALS['slc_meta'] = [];
foreach ($GLOBALS['slc_events'] as $id => $m) {
    $GLOBALS['slc_meta'][$id]['slc_event_starts_at'] = $m['starts'];
    $GLOBALS['slc_meta'][$id]['slc_event_ends_at'] = $m['ends'];
}
$GLOBALS['slc_options'][C::ENABLED_OPTION] = 1;
X::run(1000);
check('papelera: 1 y 2', $GLOBALS['slc_trashed'] === [1, 2]);
check('query pide solo ids', ($GLOBALS['slc_query']['fields'] ?? '') === 'ids' && ($GLOBALS['slc_query']['post_type'] ?? '') === C::POST_TYPE);
check('query excluye papelera', !in_array('trash', (array) ($GLOBALS['slc_query']['post_status'] ?? []), true) && !empty($GLOBALS['slc_query']['meta_query']));
check('run() vuelve a agendar', isset($GLOBALS['slc_cron'][X::CRON_HOOK]));

// 4) Sin módulo no se agenda; con módulo, sí y es idempotente.
$GLOBALS['slc_cron'] = [];
unset($GLOBALS['slc_options'][C::ENABLED_OPTION]);
C::register_hooks();
check('sin módulo: no agenda', $GLOBALS['slc_cron'] === []);
$GLOBALS['slc_options'][C::ENABLED_OPTION] = 1;
C::register_hooks();
check('con módulo: agenda', isset($GLOBALS['slc_cron'][X::CRON_HOOK]));
$first = $GLOBALS['slc_cron'][X::CRON_HOOK];
$GLOBALS['slc_cron'][X::CRON_HOOK] = $first + 5;
X::schedule();
check('idempotente', $GLOBALS['slc_cron'][X::CRON_HOOK] === $first + 5);
X::unschedule();
check('unschedule limpia', !isset($GLOBALS['slc_cron'][X::CRON_HOOK]));
unset($GLOBALS['slc_options'][C::ENABLED_OPTION]);
C::enable();
check('enable() agenda', isset($GLOBALS['slc_cron'][X::CRON_HOOK]));

// 5) Destino del redirect.
check('setting válido', X::resolve_redirect_url('https://sitio.com/talleres/') === 'https://sitio.com/talleres/');
check('vacío → home', X::resolve_redirect_url('') === 'https://sitio.com/');
check('host ajeno → home', X::resolve_redirect_url('https://evil.com/x') === 'https://sitio.com/');
check('host parecido → home', X::resolve_redirect_url('https://sitio.com.evil.com/x') === 'https://sitio.com/');
check('path relativo → mismo sitio', X::resolve_redirect_url('/talleres/') === 'https://sitio.com/talleres/');
check('protocol-relative ajeno → home', X::resolve_redirect_url('//evil.com/x') === 'https://sitio.com/');
check('sanitize guarda same-site', X::sanitize_listing_url('https://sitio.com/talleres/') === 'https://sitio.com/talleres/');
check('sanitize descarta ajeno', X::sanitize_listing_url('https://evil.com/') === '');
$GLOBALS['slc_filters']['slc_events_redirect_url'] = 'https://sitio.com/otra/';
check('filtro aplicado', X::redirect_url() === 'https://sitio.com/otra/');
unset($GLOBALS['slc_filters']);

// 6) Detección de path bajo /eventos/.
check('/eventos/x/ es evento', X::is_events_path('/eventos/taller-viejo/', '/'));
check('/eventos sin barra', X::is_events_path('/eventos', '/'));
check('/eventos-otro no', !X::is_events_path('/eventos-otro/x/', '/'));
check('/blog/eventos/ no', !X::is_events_path('/blog/eventos/', '/'));
check('subdirectorio', X::is_events_path('/wp/eventos/x/', '/wp/') && !X::is_events_path('/eventos/x/', '/wp/'));
finish();
