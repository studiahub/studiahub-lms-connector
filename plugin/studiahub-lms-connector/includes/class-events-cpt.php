<?php
namespace SLC;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * CPT `studiahub_evento`: espejo en WordPress de los eventos que se
 * administran en el LMS. El contenido lo escribe REST_Event_Sync; acá solo
 * se registra el tipo de contenido y la meta (visible para Elementor).
 */
final class Events_CPT {
    public const POST_TYPE      = 'studiahub_evento';
    public const REWRITE_OPTION = 'slc_rewrite_version';
    public const ENABLED_OPTION = 'slc_events_enabled';
    public const REWRITE_SLUG   = 'eventos';
    /** Va en "ID de la consulta" del Loop Grid. Cambiarlo rompe el orden en los sitios que ya lo usan. */
    public const ELEMENTOR_QUERY_ID = 'studiahub_eventos';

    /** Tipos de meta: 'text' | 'rich' | 'url' | 'int'. Clave real: slc_event_<key>. */
    public const META_FIELDS = [
        'eyebrow'            => 'text',
        'modality'           => 'text',
        'modality_label'     => 'text',
        'date_label'         => 'text',
        'time_label'         => 'text',
        'location'           => 'text',
        'price_amount'       => 'text',
        'price_currency'     => 'text',
        'price_display'      => 'text',
        'facilitator'        => 'text',
        'about'              => 'rich',
        'after_text'         => 'rich',
        'disclaimer'         => 'rich',
        'enrollment_process' => 'rich',
        'cta_label'          => 'text',
        'cta_url'            => 'url',
        'timezone'           => 'text',
        'starts_at'          => 'int',
        'ends_at'            => 'int',
    ];

    /** El módulo de eventos se activa recién cuando llega el primer evento del LMS. */
    public static function is_enabled(): bool {
        return (bool) get_option(self::ENABLED_OPTION);
    }

    /**
     * Sitios que nunca recibieron un evento no registran nada: ni CPT, ni
     * rewrite rule, ni menú, ni aviso.
     */
    public static function register_hooks(): void {
        if (!self::is_enabled()) {
            return;
        }
        add_action('init', [self::class, 'register_post_type']);
        add_action('init', [self::class, 'register_meta']);
        add_action('init', [self::class, 'maybe_flush_rewrite'], 99);
        add_action('admin_notices', [self::class, 'render_admin_notice']);
        add_action('elementor/query/' . self::ELEMENTOR_QUERY_ID, [self::class, 'order_elementor_query']);
        Events_Cleanup::register_hooks();
    }

    /**
     * El Loop Grid de Elementor no permite ordenar por meta: su "Fecha" es la
     * de creación del post. Con este Query ID se ordena por el inicio del evento,
     * el próximo primero. El desempate por ID evita que dos eventos a la misma
     * hora se repitan o se salteen entre páginas.
     *
     * @param \WP_Query $query
     */
    public static function order_elementor_query($query): void {
        $query->set('meta_key', self::meta_key('starts_at'));
        $query->set('orderby', ['meta_value_num' => 'ASC', 'ID' => 'ASC']);
    }

    /**
     * Primer sync: marca el módulo como activo, registra el CPT en esta misma
     * request (el init ya pasó) y agenda el flush de rewrite rules para la
     * próxima, así el permalink funciona.
     */
    public static function enable(): void {
        if (!self::is_enabled()) {
            update_option(self::ENABLED_OPTION, 1);
            delete_option(self::REWRITE_OPTION);
        }
        if (!post_type_exists(self::POST_TYPE)) {
            self::register_post_type();
            self::register_meta();
        }
        Events_Cleanup::schedule();
    }

    public static function meta_key(string $field): string {
        return 'slc_event_' . $field;
    }

    public static function register_post_type(): void {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name'          => __('Eventos', 'studiahub-lms-connector'),
                'singular_name' => __('Evento', 'studiahub-lms-connector'),
                'menu_name'     => __('Eventos', 'studiahub-lms-connector'),
                'all_items'     => __('Todos los eventos', 'studiahub-lms-connector'),
                'edit_item'     => __('Editar evento', 'studiahub-lms-connector'),
                'view_item'     => __('Ver evento', 'studiahub-lms-connector'),
                'search_items'  => __('Buscar eventos', 'studiahub-lms-connector'),
                'not_found'     => __('No hay eventos.', 'studiahub-lms-connector'),
            ],
            'public'       => true,
            'show_in_rest' => true,
            'has_archive'  => false,
            'rewrite'      => ['slug' => self::REWRITE_SLUG],
            'menu_icon'    => 'dashicons-calendar-alt',
            'supports'     => ['title', 'editor', 'thumbnail', 'custom-fields'],
        ]);
    }

    public static function register_meta(): void {
        foreach (self::META_FIELDS as $field => $type) {
            register_post_meta(self::POST_TYPE, self::meta_key($field), [
                'type'              => $type === 'int' ? 'integer' : 'string',
                'single'            => true,
                'show_in_rest'      => true,
                'sanitize_callback' => self::sanitizer_for($type),
                // Solo el LMS escribe estos datos; editarlos a mano se pisa en el próximo sync.
                'auth_callback'     => static function () {
                    return current_user_can('edit_posts');
                },
            ]);
        }
    }

    /** @return callable */
    public static function sanitizer_for(string $type) {
        switch ($type) {
            case 'rich':
                return 'wp_kses_post';
            case 'url':
                return 'esc_url_raw';
            case 'int':
                return 'absint';
            default:
                return 'sanitize_text_field';
        }
    }

    /**
     * Las actualizaciones del plugin no disparan el hook de activación, así
     * que flusheamos una sola vez cuando cambia la versión.
     */
    public static function maybe_flush_rewrite(): void {
        if (get_option(self::REWRITE_OPTION) !== SLC_VERSION) {
            flush_rewrite_rules();
            update_option(self::REWRITE_OPTION, SLC_VERSION);
        }
    }

    public static function render_admin_notice(): void {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== self::POST_TYPE || $screen->base !== 'post') {
            return;
        }
        echo '<div class="notice notice-info"><p>'
            . esc_html__('Este evento se administra desde el LMS. Los cambios que hagas acá se sobrescriben en la próxima sincronización.', 'studiahub-lms-connector')
            . '</p></div>';
    }
}
