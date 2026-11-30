<?php
/** Stubs mínimos de WordPress para los tests de eventos (no es un test por sí mismo). */
namespace {
    define('ABSPATH', __DIR__);
    define('SLC_VERSION', 'test');
    define('SLC_PLUGIN_URL', 'http://x/');

    $GLOBALS['slc_failures'] = 0;
    $GLOBALS['slc_total']    = 0;
    $GLOBALS['slc_meta']     = [];

    function __($t, $d = null) { return $t; }
    function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
    function esc_url($u) { return esc_url_raw($u) === '' ? '' : htmlspecialchars($u, ENT_QUOTES, 'UTF-8'); }
    function esc_url_raw($u) {
        $u = trim((string) $u);
        return preg_match('#^(https?|mailto):#i', $u) ? $u : '';
    }
    function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
    function sanitize_title($s) { return strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $s), '-')); }
    // Stub simplificado de kses: saca <script> y atributos on*; suficiente para el test.
    function wp_kses_post($s) {
        $s = preg_replace('#<script\b[^>]*>.*?</script>#is', '', (string) $s);
        return preg_replace('/\son\w+="[^"]*"/i', '', $s);
    }
    function get_post_meta($id, $k, $single = false) { return $GLOBALS['slc_meta'][$id][$k] ?? ''; }
    function get_the_title($id) { return $GLOBALS['slc_meta'][$id]['__title'] ?? ''; }
    function add_action() {}
    function add_shortcode() {}
    function is_wp_error($x) { return $x instanceof WP_Error; }
    function wp_json_encode($x) { return json_encode($x); }

    class WP_Error {
        public $code; public $message; public $data;
        public function __construct($code = '', $message = '', $data = []) { $this->code = $code; $this->message = $message; $this->data = $data; }
    }
    class WP_Post { public $ID; public $post_type; }
    class WP_REST_Request {}

    function check($name, $cond) {
        $GLOBALS['slc_total']++;
        if (!$cond) { $GLOBALS['slc_failures']++; fwrite(STDERR, "FAIL: {$name}\n"); }
    }
    function finish() {
        echo ($GLOBALS['slc_total'] - $GLOBALS['slc_failures']) . '/' . $GLOBALS['slc_total'] . " assertions passed\n";
        exit($GLOBALS['slc_failures'] ? 1 : 0);
    }

    $inc = __DIR__ . '/../plugin/studiahub-lms-connector/includes/';
    require $inc . 'class-events-cpt.php';
    require $inc . 'class-rest-event-sync.php';
    require $inc . 'class-render-guard.php';
    require $inc . 'class-shortcode-events.php';
}
