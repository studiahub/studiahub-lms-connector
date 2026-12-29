<?php
/** Prueba aislada de course-combos y de "Duplicar"; ejecutar: php tests/course-combos.php */
namespace {
    define('ABSPATH', __DIR__);
    $routes = $filters = $queries = $posts = $meta = [];

    function add_action($hook, $cb, ...$rest) {}
    function add_filter($hook, $cb, ...$rest) { global $filters; $filters[$hook] = $cb; }
    function register_rest_route($ns, $route, $args) { global $routes; $routes[$ns . $route] = $args; }
    function get_posts($args) { global $queries, $posts; $queries[] = $args; return array_keys($posts); }
    function get_post($id) { global $posts; return $posts[$id] ?? null; }
    function get_post_meta($id, $key, $single = false) { global $meta; return $meta[$id][$key] ?? ''; }
    function wp_strip_all_tags($text) { return strip_tags($text); }
    function remove_accents($text) { return strtr($text, ['Á' => 'A', 'á' => 'a']); }

    class WP_Error {
        public function __construct(public $code = '', public $message = '', public $data = []) {}
    }
    class WP_REST_Response {
        public function __construct(public $data = null, public $status = 200) {}
    }
    class WP_REST_Request {
        public function __construct(private array $params) {}
        public function get_param($key) { return $this->params[$key] ?? null; }
    }

    $includes = __DIR__ . '/../plugin/studiahub-lms-connector/includes';
    require $includes . '/class-product-metabox.php';
    if (is_file($includes . '/class-rest-course-combos.php')) require $includes . '/class-rest-course-combos.php';

    $failures = [];
    $checks = 0;
    function check($condition, $message) {
        global $checks, $failures;
        $checks++;
        if (!$condition) $failures[] = $message;
    }

    // --- "Duplicar" en WooCommerce ---
    \SLC\Product_Metabox::register_hooks();
    $filter = $filters['woocommerce_duplicate_product_exclude_meta'] ?? null;
    $excluded = $filter ? $filter(['total_sales']) : [];
    check($excluded === ['total_sales', '_lms_course_id'], 'Duplicate keeps incoming exclusions and adds only _lms_course_id');

    // --- GET course-combos ---
    if (class_exists('SLC\\REST_Course_Combos')) {
        \SLC\REST_Course_Combos::register_routes();
    }
    $route = $routes['studiahub/v1/course-combos'] ?? null;
    check($route !== null && $route['methods'] === 'GET', 'Route is registered as GET');
    check($route !== null && $route['permission_callback'] === ['SLC\\Auth', 'verify_request'], 'Auth callback is wired');

    $call = static fn(array $params) => $route ? ($route['callback'])(new WP_REST_Request($params)) : null;

    foreach ([[], ['courseId' => ''], ['courseId' => ['x']], ['courseId' => 'a b'], ['courseId' => '%'], ['courseId' => str_repeat('a', 65)]] as $bad) {
        $res = $call($bad);
        check($res instanceof WP_Error && $res->code === 'slc_invalid_course_id' && $res->data['status'] === 400, 'Bad courseId is rejected: ' . json_encode($bad));
    }
    check($queries === [], 'Bad courseId never queries products');

    $course = 'c1a2-course';
    $add = static function (int $id, string $title, array $ids, string $flag = 'yes', string $status = 'publish') {
        global $posts, $meta;
        $posts[$id] = (object) ['ID' => $id, 'post_title' => $title, 'post_status' => $status];
        $meta[$id] = ['_lms_is_combo' => $flag, '_lms_course_ids' => json_encode($ids)];
    };
    $add(1, 'Zeta', [$course]);
    $add(2, 'beta', [$course, 'other'], 'yes', 'draft');
    $add(3, 'LIKE only', [$course . '-extra']);
    $add(4, 'Flag off', [$course], '');
    $add(5, 'Álgebra &amp; m&#225;s &#8220;pro&#8221; <b>ya</b>', [$course], 'yes', 'private');

    $res = $call(['courseId' => $course]);
    $combos = $res instanceof WP_REST_Response ? $res->data['combos'] : [];
    check($res instanceof WP_REST_Response && $res->status === 200, 'Valid courseId returns 200');
    $ids = array_column($combos, 'wcProductId');
    check(!in_array(3, $ids, true), 'A LIKE-only meta match is excluded');
    check(!in_array(4, $ids, true), 'A product with the combo flag off is excluded');
    check($ids === [5, 2, 1], 'Sorted by title, ignoring case and accents');
    check(($combos[0] ?? null) === ['wcProductId' => 5, 'title' => 'Álgebra & más “pro” ya', 'status' => 'private'], 'Title is plain text without HTML entities');

    $query = $queries[0] ?? [];
    check(($query['post_type'] ?? null) === 'product', 'Queries products');
    check(($query['post_status'] ?? null) === ['publish', 'draft', 'private', 'pending', 'future'], 'Statuses passed to the query');
    check(($query['posts_per_page'] ?? null) === -1 && ($query['lang'] ?? null) === '', 'Query is unlimited and covers all languages');

    if ($failures) {
        fwrite(STDERR, implode("\n", $failures) . "\n");
        exit(1);
    }
    echo "OK ({$checks} checks)\n";
}
