<?php
/** Gate del módulo, slashes y propiedad de adjuntos; ejecutar: php tests/events-sync-gate.php */
require __DIR__ . '/events-bootstrap.php';

use SLC\Events_CPT as C;
use SLC\REST_Event_Sync as S;

// Stubs de posts/adjuntos que solo usa este test.
function get_post($id) { return null; }
function get_posts($a = []) { return []; }
function get_post_status($id) { return 'publish'; }
function get_permalink($id) { return 'http://x/eventos/e/'; }
function wp_insert_post($arr, $err = false) { $GLOBALS['slc_calls']['insert'] = $arr; return 77; }
function wp_update_post($arr, $err = false) { $GLOBALS['slc_calls']['update'] = $arr; return 77; }
function update_post_meta($id, $k, $v) { $GLOBALS['slc_meta'][$id][$k] = $v; $GLOBALS['slc_calls']['meta'][$k] = $v; return true; }
function delete_post_meta($id, $k) { unset($GLOBALS['slc_meta'][$id][$k]); return true; }
function get_post_thumbnail_id($id) { return $GLOBALS['slc_thumb'][$id] ?? 0; }
function delete_post_thumbnail($id) { unset($GLOBALS['slc_thumb'][$id]); return true; }
function wp_delete_attachment($id, $force = false) { $GLOBALS['slc_calls']['deleted'][] = $id; return true; }

$event = [
    'lmsId' => 'ev1', 'title' => 'Taller O\'Neil \\ Sur', 'slug' => 'taller', 'status' => 'publish',
    'modality' => 'online', 'startsAt' => '2030-01-01T10:00:00Z', 'imageUrl' => null,
    'location' => 'Calle C:\\temp', 'about' => '<p>a\\b</p>',
];

// 1) Gate: sin la opción no se registra nada.
C::register_hooks();
check('sin opción: is_enabled false', C::is_enabled() === false);
check('sin opción: CPT no registrado', !post_type_exists(C::POST_TYPE));
$del = S::handle_delete(new WP_REST_Request([], ['lms_id' => 'ev1']));
check('DELETE sin opción → deleted:false', $del->data === ['deleted' => false]);
check('DELETE sin opción no activa el módulo', !C::is_enabled());

// 2) Payload inválido tampoco activa el módulo.
S::handle_upsert(new WP_REST_Request(['event' => ['lmsId' => 'x']]));
check('payload inválido no activa', !C::is_enabled() && !post_type_exists(C::POST_TYPE));

// 3) Primer sync OK: opción, CPT inline y flush agendado.
$GLOBALS['slc_options'][C::REWRITE_OPTION] = 'test';
$res = S::handle_upsert(new WP_REST_Request(['event' => $event]));
check('upsert responde wpPostId', $res instanceof WP_REST_Response && $res->data['wpPostId'] === 77);
check('opción slc_events_enabled seteada', C::is_enabled());
check('CPT registrado inline', post_type_exists(C::POST_TYPE));
check('flush de rewrite agendado', get_option(C::REWRITE_OPTION) === false);

// 4) Slashes: WP hace wp_unslash, así que lo recibido debe venir slasheado.
$ins = $GLOBALS['slc_calls']['insert'];
check('post_title slasheado', $ins['post_title'] === addslashes('Taller O\'Neil \\ Sur'));
check('post_content slasheado', $ins['post_content'] === addslashes('<p>a\\b</p>'));
check('meta slasheada', $GLOBALS['slc_calls']['meta']['slc_event_location'] === addslashes('Calle C:\\temp'));
check('meta int intacta', $GLOBALS['slc_calls']['meta']['slc_event_starts_at'] === 1893492000);

// 5) Con la opción, DELETE ya busca el post (acá no hay ninguno → false igual).
check('DELETE con opción responde', S::handle_delete(new WP_REST_Request([], ['lms_id' => 'ev1']))->data === ['deleted' => false]);

// 6) Propiedad de adjuntos: solo se borran los que bajó el plugin.
$GLOBALS['slc_calls']['deleted'] = [];
$GLOBALS['slc_meta'][500]['_slc_event_sideloaded'] = 1;
check('adjunto propio se borra', S::delete_owned_attachment(500) === true && $GLOBALS['slc_calls']['deleted'] === [500]);
check('adjunto de la biblioteca no se borra', S::delete_owned_attachment(600) === false && $GLOBALS['slc_calls']['deleted'] === [500]);
check('id 0 no borra', S::delete_owned_attachment(0) === false);

// 7) Quitar la imagen: borra la propia, deja la ajena (pero desasocia).
$GLOBALS['slc_thumb'][77] = 500;
S::handle_upsert(new WP_REST_Request(['event' => $event]));
check('imageUrl null borra adjunto propio', in_array(500, $GLOBALS['slc_calls']['deleted'], true));
$GLOBALS['slc_calls']['deleted'] = [];
$GLOBALS['slc_thumb'][77] = 600;
S::handle_upsert(new WP_REST_Request(['event' => $event]));
check('imageUrl null no borra adjunto ajeno', $GLOBALS['slc_calls']['deleted'] === []);
check('imageUrl null desasocia el ajeno', empty($GLOBALS['slc_thumb'][77]));
finish();
