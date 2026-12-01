<?php
/** Lógica de "próximas fechas"; ejecutar: php tests/events-upcoming.php */
require __DIR__ . '/events-bootstrap.php';
use SLC\Shortcode_Events as E;

$now = 1000000;
check('empieza en el futuro', E::is_upcoming($now + 60, 0, $now));
check('ya empezó, sin fin → fuera', !E::is_upcoming($now - 60, 0, $now));
check('ya empezó pero no terminó → sigue', E::is_upcoming($now - 3600, $now + 3600, $now));
check('terminó → fuera', !E::is_upcoming($now - 7200, $now - 3600, $now));
check('termina justo ahora → sigue', E::is_upcoming($now - 7200, $now, $now));

// Listado: vacío, escape y botón
$empty = E::build_list_html([], 'SABER MÁS', 'Pronto <b>anunciamos</b>');
check('vacío usa el texto escapado', strpos($empty, 'Pronto &lt;b&gt;anunciamos') !== false);

$ev = [
    'modality_label' => 'Presencial', 'date_label' => 'sábado 12 de diciembre', 'time_label' => '15:30 a 19:30',
    'location' => 'Casa <Bless>', 'permalink' => 'https://x.com/eventos/taller/', 'image' => '',
];
$html = E::build_list_html([$ev], 'SABER MÁS', '');
check('modalidad', strpos($html, 'Modalidad: Presencial') !== false);
check('fecha', strpos($html, 'sábado 12 de diciembre') !== false);
check('horario', strpos($html, 'Horario: 15:30 a 19:30') !== false);
check('ubicación escapada', strpos($html, 'Casa &lt;Bless&gt;') !== false && strpos($html, '<Bless>') === false);
check('botón al permalink', strpos($html, 'href="https://x.com/eventos/taller/">SABER MÁS</a>') !== false);
$noTime = E::build_list_html([['time_label' => ''] + $ev], 'X', '');
check('sin horario no muestra la línea', strpos($noTime, 'Horario') === false);

// Bloque "dónde"
$where = E::build_where_html($ev + ['facilitator' => 'Sandra']);
check('where incluye Facilita', strpos($where, 'Facilita: Sandra') !== false);
check('where sin facilitador lo omite', strpos(E::build_where_html($ev + ['facilitator' => '']), 'Facilita') === false);
check('where vacío → nada', E::build_where_html(['modality_label' => '', 'date_label' => '', 'time_label' => '', 'location' => '', 'facilitator' => '']) === '');

// CTA
$cta = ['cta_url' => 'https://wa.me/549', 'cta_label' => 'Inscribirme', 'price_display' => 'AR$50.000'];
$h = E::build_cta_html($cta);
check('cta con precio', strpos($h, 'AR$50.000') !== false);
check('cta target y rel', strpos($h, 'target="_blank" rel="noopener"') !== false);
check('cta sin url → nada', E::build_cta_html(['cta_url' => ''] + $cta) === '');
check('cta sin precio omite el bloque', strpos(E::build_cta_html(['price_display' => ''] + $cta), '__price') === false);
check('cta label por defecto', strpos(E::build_cta_html(['cta_label' => ''] + $cta), '>Inscribirme<') !== false);
finish();
