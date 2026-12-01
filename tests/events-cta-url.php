<?php
/** Allowlist de hosts del ctaUrl; ejecutar: php tests/events-cta-url.php */
require __DIR__ . '/events-bootstrap.php';
use SLC\REST_Event_Sync as S;

$cases = [
    'https://wa.me/5491112345678?text=Hola%20quiero' => 'https://wa.me/5491112345678?text=Hola%20quiero',
    'https://api.whatsapp.com/send?phone=549111' => 'https://api.whatsapp.com/send?phone=549111',
    'HTTPS://WA.ME/549111' => 'HTTPS://WA.ME/549111',
    'http://wa.me/549111' => '',
    'https://evil.com/wa.me' => '',
    'https://wa.me.evil.com/x' => '',
    'https://evilwa.me/x' => '',
    'https://user@evil.com/wa.me' => '',
    'javascript:alert(1)' => '',
    'mailto:a@b.com' => '',
    '' => '',
    'no es url' => '',
];
foreach ($cases as $in => $expected) {
    check("cta '{$in}'", S::sanitize_cta_url($in) === $expected);
}
check('null → vacío', S::sanitize_cta_url(null) === '');
check('array → vacío', S::sanitize_cta_url(['https://wa.me/1']) === '');
finish();
