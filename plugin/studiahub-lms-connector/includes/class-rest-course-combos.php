<?php
namespace SLC;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * GET /wp-json/studiahub/v1/course-combos?courseId=<id>
 * Lista los productos combo que incluyen un curso, para que el LMS pueda
 * asignar cada uno a un grupo.
 */
final class REST_Course_Combos {
    public static function register_hooks(): void {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_routes(): void {
        register_rest_route(
            'studiahub/v1',
            '/course-combos',
            [
                'methods'             => 'GET',
                'callback'            => [self::class, 'handle'],
                'permission_callback' => [Auth::class, 'verify_request'],
            ]
        );
    }

    public static function handle(\WP_REST_Request $request) {
        // Se valida acá (y no en 'args') para responder con nuestro código de error.
        $course_id = $request->get_param('courseId');
        if (!is_string($course_id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $course_id)) {
            return new \WP_Error('slc_invalid_course_id', 'courseId inválido.', ['status' => 400]);
        }

        $product_ids = get_posts([
            'post_type'      => 'product',
            'post_status'    => ['publish', 'draft', 'private', 'pending', 'future'],
            'posts_per_page' => -1,
            'fields'         => 'ids',
            // Todos los idiomas (Polylang); WPML ya queda afuera por suppress_filters.
            'lang'           => '',
            // El LIKE es solo un prefiltro: abajo se verifica contra la lista real.
            'meta_query'     => [
                ['key' => Product_Metabox::META_IS_COMBO, 'value' => 'yes'],
                ['key' => Product_Metabox::META_COURSE_IDS, 'value' => $course_id, 'compare' => 'LIKE'],
            ],
        ]);

        $combos = [];
        foreach ($product_ids as $product_id) {
            $product_id = (int) $product_id;
            if (get_post_meta($product_id, Product_Metabox::META_IS_COMBO, true) !== 'yes'
                || !in_array($course_id, Product_Metabox::get_selected_course_ids($product_id), true)) {
                continue;
            }
            $post = get_post($product_id);
            if (!$post) {
                continue;
            }
            // post_title crudo: get_the_title() antepone "Privado: " y agrega entidades.
            $combos[] = [
                'wcProductId' => $product_id,
                'title'       => html_entity_decode(wp_strip_all_tags($post->post_title), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'status'      => $post->post_status,
            ];
        }

        usort($combos, static fn(array $a, array $b) => strnatcasecmp(remove_accents($a['title']), remove_accents($b['title'])));

        return new \WP_REST_Response(['combos' => $combos], 200);
    }
}
