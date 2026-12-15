<?php
/** Tipografías del LMS (branding.fonts) en la landing; ejecutar: php tests/course-brand-fonts.php */
namespace {
    define('ABSPATH', __DIR__);
    $GLOBALS['enqueued'] = [];
    $GLOBALS['inline']   = [];
    function wp_enqueue_style($handle, $src = '', $deps = [], $ver = false) { $GLOBALS['enqueued'][$handle] = $src; }
    $GLOBALS['registered'] = [];
    function wp_add_inline_style($handle, $css) { $GLOBALS['inline'][] = [$handle, $css]; }
    function wp_register_style($handle, $src = '', $deps = [], $ver = false) { $GLOBALS['registered'][$handle] = true; }
    function wp_style_is($handle, $list = 'enqueued') { return isset($GLOBALS['registered'][$handle]); }
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
    require __DIR__ . '/../plugin/studiahub-lms-connector/includes/class-shortcode-coursepage.php';

    $failures = [];
    $checks = 0;
    function check($condition, $message) {
        global $checks, $failures;
        $checks++;
        if (!$condition) $failures[] = $message;
    }
    function reset_assets() { $GLOBALS['enqueued'] = []; $GLOBALS['inline'] = []; }

    $CP = \SLC\Shortcode_CoursePage::class;

    // Sin branding.fonts: no hay variables nuevas, Elementor sigue mandando.
    $style = $CP::build_brand_style(['fontFamily' => 'Poppins']);
    check(strpos($style, '--shub-font-heading') === false, 'without fonts, no heading var');
    check(strpos($style, '--shub-font-body') === false, 'without fonts, no body var');
    check(strpos($style, '--shub-font: "Poppins"') === false && strpos($style, '--shub-font: Poppins') !== false, 'legacy --shub-font unchanged');

    // Caso Sandra: títulos Libre Baskerville, textos Poppins (Google).
    $sandra = ['fontFamily' => 'Poppins', 'fonts' => [
        'heading' => ['source' => 'google', 'family' => 'Libre Baskerville', 'weights' => [400, 700]],
        'body'    => ['source' => 'google', 'family' => 'Poppins'],
    ]];
    $style = $CP::build_brand_style($sandra);
    check(strpos($style, '--shub-font-heading: "Libre Baskerville"') !== false, 'heading var set from fonts.heading');
    check(strpos($style, '--shub-font-body: "Poppins"') !== false, 'body var set from fonts.body');
    reset_assets();
    $CP::enqueue_branding_fonts($sandra);
    $srcs = implode(' ', $GLOBALS['enqueued']);
    check(strpos($srcs, 'family=Libre+Baskerville:wght@400;700') !== false, 'heading Google font enqueued with its weights: ' . $srcs);
    check(strpos($srcs, 'family=Poppins:wght@400;500;600;700') !== false, 'body Google font enqueued with default weights: ' . $srcs);
    check(!isset($GLOBALS['enqueued']['slc-coursepage-font-poppins']), 'legacy fontFamily not loaded twice when fonts.body exists');
    reset_assets();
    $CP::enqueue_branding_fonts(['fontFamily' => 'Poppins']);
    check(isset($GLOBALS['enqueued']['slc-coursepage-font-poppins']), 'legacy fontFamily still loaded without fonts');

    // Sin fuente de títulos: los títulos usan la de textos (regla del LMS).
    $style = $CP::build_brand_style(['fonts' => ['heading' => null, 'body' => ['source' => 'google', 'family' => 'Lora']]]);
    check(strpos($style, '--shub-font-heading: "Lora"') !== false, 'heading falls back to body font');

    // Archivo propio: @font-face inline sobre el handle de la landing.
    $upload = ['fonts' => ['heading' => ['source' => 'upload', 'family' => 'Gilda Display', 'files' => [
        ['url' => 'https://cdn.studiahub.com/tenants/x/fonts/gilda-400.woff2', 'weight' => 400, 'style' => 'normal'],
        ['url' => "https://evil.test/a.woff2') ; } body{display:none", 'weight' => 700, 'style' => 'normal'],
    ]]]];
    reset_assets();
    $CP::enqueue_branding_fonts($upload);
    $css = implode("\n", array_column($GLOBALS['inline'], 1));
    check(count($GLOBALS['inline']) === 1 && $GLOBALS['inline'][0][0] === 'slc-font-face-gildadisplay' && isset($GLOBALS['enqueued']['slc-font-face-gildadisplay']), 'upload font printed inline on its own enqueued handle');
    check(strpos($css, '@font-face') !== false && strpos($css, "font-family:\"Gilda Display\"") !== false, 'font-face declares the family');
    check(strpos($css, 'gilda-400.woff2') !== false, 'valid file url kept');
    check(strpos($css, 'evil.test') === false, 'url that could break out of url() is dropped');
    check(strpos($CP::build_brand_style($upload), '--shub-font-heading: "Gilda Display"') !== false, 'upload heading var set');

    // Familias inválidas se ignoran: nada que pueda cerrar el style="".
    $bad = ['fonts' => ['heading' => ['source' => 'google', 'family' => 'X"; color:red'], 'body' => ['source' => 'weird', 'family' => 'Lora']]];
    $style = $CP::build_brand_style($bad);
    check(strpos($style, '--shub-font-heading') === false && strpos($style, '--shub-font-body') === false, 'invalid specs ignored');
    reset_assets();
    $CP::enqueue_branding_fonts($bad);
    check($GLOBALS['enqueued'] === [] && $GLOBALS['inline'] === [], 'invalid specs enqueue nothing');

    if ($failures) {
        fwrite(STDERR, "FAIL (" . count($failures) . "/$checks)\n - " . implode("\n - ", $failures) . "\n");
        exit(1);
    }
    echo "OK ($checks checks)\n";
}
