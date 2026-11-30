<?php
/** Validación del payload de event-sync; ejecutar: php tests/events-payload-validation.php */
require __DIR__ . '/events-bootstrap.php';
use SLC\REST_Event_Sync as S;

$base = [
    'lmsId' => 'abc123', 'status' => 'publish', 'title' => 'Taller', 'slug' => 'taller-2026-12-12',
    'modality' => 'presencial', 'startsAt' => '2026-12-12T18:30:00.000Z', 'endsAt' => null, 'imageUrl' => null,
];
$ok = static fn(array $over = [], $wp = null) => S::validate_payload(['wpPostId' => $wp, 'event' => array_replace($base, $over)]);

check('payload válido', !is_wp_error($ok()));
check('wpPostId int ok', ($ok([], 12)['wpPostId'] ?? null) === 12);
check('wpPostId string numérico ok', ($ok([], '7')['wpPostId'] ?? null) === 7);
check('wpPostId 0 rechazado', is_wp_error($ok([], 0)));
check('wpPostId basura rechazado', is_wp_error($ok([], 'x')));
check('body no array', is_wp_error(S::validate_payload('x')));
check('sin event', is_wp_error(S::validate_payload(['wpPostId' => null])));
check('lmsId con caracteres inválidos', is_wp_error($ok(['lmsId' => 'a/b'])));
check('lmsId vacío', is_wp_error($ok(['lmsId' => ''])));
check('sin title', is_wp_error($ok(['title' => ''])));
check('sin slug', is_wp_error($ok(['slug' => ''])));
check('status inválido', is_wp_error($ok(['status' => 'trash'])));
check('status draft ok', !is_wp_error($ok(['status' => 'draft'])));
check('modality inválida', is_wp_error($ok(['modality' => 'hibrido'])));
check('modality online ok', !is_wp_error($ok(['modality' => 'online'])));
check('startsAt inválido', is_wp_error($ok(['startsAt' => 'mañana'])));
check('startsAt ausente', is_wp_error($ok(['startsAt' => null])));
check('endsAt inválido', is_wp_error($ok(['endsAt' => 'nope'])));
check('endsAt válido', !is_wp_error($ok(['endsAt' => '2026-12-12T22:30:00.000Z'])));
check('imageUrl ftp rechazada', is_wp_error($ok(['imageUrl' => 'ftp://x/y.jpg'])));
check('imageUrl https ok', !is_wp_error($ok(['imageUrl' => 'https://x/y.jpg'])));

// Meta construida: timestamps y claves slc_event_*
$m = S::build_meta($base + ['dateLabel' => 'sábado 12 de diciembre', 'about' => '<p>hola</p><script>x</script>', 'priceAmount' => 50000]);
check('starts_at unix', $m['slc_event_starts_at'] === 1797100200);
check('ends_at 0 sin fin', $m['slc_event_ends_at'] === 0);
check('date_label guardado', $m['slc_event_date_label'] === 'sábado 12 de diciembre');
check('about sanitizado', $m['slc_event_about'] === '<p>hola</p>');
check('price_amount a string', $m['slc_event_price_amount'] === '50000');
check('campos ausentes quedan vacíos', $m['slc_event_facilitator'] === '');
foreach (SLC\Events_CPT::META_FIELDS as $f => $_) {
    check("meta registrada se escribe: {$f}", array_key_exists('slc_event_' . $f, $m));
}
finish();
