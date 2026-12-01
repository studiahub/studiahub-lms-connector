<?php
/** Escapado de [studiahub_event_field]; ejecutar: php tests/events-field-escaping.php */
require __DIR__ . '/events-bootstrap.php';
use SLC\Shortcode_Events as E;

$d = [
    'eyebrow' => '<script>alert(1)</script>Vicente López',
    'location' => 'Casa "Bless" & Co',
    'about' => '<p onclick="x()">Hola</p><script>alert(1)</script>',
    'cta_url' => 'https://wa.me/549?text=a&b=c',
];
check('campo simple escapa tags', E::format_field($d, 'eyebrow') === '&lt;script&gt;alert(1)&lt;/script&gt;Vicente López');
check('campo simple escapa comillas y &', E::format_field($d, 'location') === 'Casa &quot;Bless&quot; &amp; Co');
$about = E::format_field($d, 'about');
check('campo rico conserva <p>', strpos($about, '<p>Hola</p>') !== false);
check('campo rico saca script', strpos($about, '<script') === false);
check('campo rico saca onclick', strpos($about, 'onclick') === false);
check('cta_url escapada', E::format_field($d, 'cta_url') === 'https://wa.me/549?text=a&amp;b=c');
check('cta_url hostil → vacío', E::format_field(['cta_url' => 'javascript:alert(1)'], 'cta_url') === '');
check('campo inexistente → vacío', E::format_field($d, 'disclaimer') === '');

// Meta/CPT: sanitizadores por tipo
check('sanitizer rich', SLC\Events_CPT::sanitizer_for('rich') === 'wp_kses_post');
check('sanitizer int', SLC\Events_CPT::sanitizer_for('int') === 'absint');
check('sanitizer url', SLC\Events_CPT::sanitizer_for('url') === 'esc_url_raw');
check('sanitizer default', SLC\Events_CPT::sanitizer_for('text') === 'sanitize_text_field');
finish();
