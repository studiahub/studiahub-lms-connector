<?php
namespace SLC;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shortcodes de eventos (CPT studiahub_evento). Leen la meta slc_event_*
 * que escribe REST_Event_Sync; no consultan al LMS.
 *
 *  [studiahub_events]         listado de próximas fechas
 *  [studiahub_event_field]    un campo suelto del evento actual
 *  [studiahub_event_where]    bloque "¿Dónde se realizará?"
 *  [studiahub_event_cta]      precio + botón de inscripción
 */
final class Shortcode_Events {
    private const STYLE_HANDLE = 'studiahub-events';
    private const TAGS         = ['studiahub_events', 'studiahub_event_field', 'studiahub_event_where', 'studiahub_event_cta'];

    private const RICH_FIELDS = ['about', 'after_text', 'disclaimer', 'enrollment_process'];
    private const FIELDS      = [
        'eyebrow', 'title', 'date_label', 'time_label', 'modality_label', 'location', 'price_display',
        'facilitator', 'about', 'after_text', 'disclaimer', 'enrollment_process', 'cta_label', 'cta_url',
    ];

    public static function register_hooks(): void {
        add_shortcode('studiahub_events', [self::class, 'render_list']);
        add_shortcode('studiahub_event_field', [self::class, 'render_field']);
        add_shortcode('studiahub_event_where', [self::class, 'render_where']);
        add_shortcode('studiahub_event_cta', [self::class, 'render_cta']);
        add_action('wp_enqueue_scripts', [self::class, 'register_styles']);
    }

    public static function register_styles(): void {
        wp_register_style(self::STYLE_HANDLE, SLC_PLUGIN_URL . 'assets/css/events.css', [], SLC_VERSION);
        // Anti-FOUC: si la página ya trae algún shortcode lo encolamos en el <head>.
        if (self::current_page_uses_events()) {
            wp_enqueue_style(self::STYLE_HANDLE);
        }
    }

    private static function current_page_uses_events(): bool {
        if (!is_singular()) {
            return false;
        }
        if (is_singular(Events_CPT::POST_TYPE)) {
            return true;
        }
        $post = get_post();
        if (!$post instanceof \WP_Post) {
            return false;
        }
        foreach (self::TAGS as $tag) {
            if (has_shortcode((string) $post->post_content, $tag)) {
                return true;
            }
        }
        $elementor = get_post_meta($post->ID, '_elementor_data', true);
        if (is_string($elementor) && $elementor !== '') {
            foreach (self::TAGS as $tag) {
                if (strpos($elementor, $tag) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    // ---------------------------------------------------------------- listado

    public static function render_list($atts): string {
        $atts = shortcode_atts([
            'limit'  => '',
            'button' => 'SABER MÁS',
            'empty'  => 'Pronto anunciamos nuevas fechas.',
        ], $atts, 'studiahub_events');
        wp_enqueue_style(self::STYLE_HANDLE);

        $posts = get_posts([
            'post_type'      => Events_CPT::POST_TYPE,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'meta_key'       => Events_CPT::meta_key('starts_at'),
            'orderby'        => 'meta_value_num',
            'order'          => 'ASC',
        ]);

        $events = [];
        foreach ($posts as $post) {
            $data = self::load_event((int) $post->ID);
            if (self::is_upcoming($data['starts_at'], $data['ends_at'], time())) {
                $data['permalink'] = get_permalink($post);
                $data['image']     = get_the_post_thumbnail($post, 'large', ['loading' => 'lazy']);
                $events[]          = $data;
            }
        }
        $limit = (int) $atts['limit'];
        if ($limit > 0) {
            $events = array_slice($events, 0, $limit);
        }

        return Render_Guard::protect(self::build_list_html($events, (string) $atts['button'], (string) $atts['empty']));
    }

    /** Un evento sigue vigente hasta que termina (endsAt) o, sin fin, hasta que empieza. */
    public static function is_upcoming(int $starts_at, int $ends_at, int $now): bool {
        $limit = $ends_at > 0 ? $ends_at : $starts_at;
        return $limit >= $now;
    }

    /** @param array<int,array<string,mixed>> $events */
    public static function build_list_html(array $events, string $button, string $empty): string {
        if ($events === []) {
            return '<p class="studiahub-events__empty">' . esc_html($empty) . '</p>';
        }
        $html = '<div class="studiahub-events">';
        foreach ($events as $e) {
            $html .= '<article class="studiahub-event-card">';
            if (!empty($e['image'])) {
                $html .= '<a class="studiahub-event-card__media" href="' . esc_url($e['permalink']) . '" tabindex="-1" aria-hidden="true">' . wp_kses_post($e['image']) . '</a>';
            }
            $html .= '<div class="studiahub-event-card__body">';
            if ($e['modality_label'] !== '') {
                $html .= '<p class="studiahub-event-card__modality">' . esc_html(sprintf(__('Modalidad: %s', 'studiahub-lms-connector'), $e['modality_label'])) . '</p>';
            }
            if ($e['date_label'] !== '') {
                $html .= '<h3 class="studiahub-event-card__date">' . esc_html($e['date_label']) . '</h3>';
            }
            if ($e['time_label'] !== '') {
                $html .= '<p class="studiahub-event-card__time">' . esc_html(sprintf(__('Horario: %s', 'studiahub-lms-connector'), $e['time_label'])) . '</p>';
            }
            if ($e['location'] !== '') {
                $html .= '<p class="studiahub-event-card__location">' . esc_html($e['location']) . '</p>';
            }
            $html .= '<a class="studiahub-event-card__button" href="' . esc_url($e['permalink']) . '">' . esc_html($button) . '</a>';
            $html .= '</div></article>';
        }
        return $html . '</div>';
    }

    // ------------------------------------------------------- evento actual

    /** @return array<string,mixed> meta del evento (todos los campos, strings; timestamps int). */
    public static function load_event(int $post_id): array {
        $data = [];
        foreach (Events_CPT::META_FIELDS as $field => $type) {
            $raw          = get_post_meta($post_id, Events_CPT::meta_key($field), true);
            $data[$field] = $type === 'int' ? (int) $raw : (is_scalar($raw) ? (string) $raw : '');
        }
        $data['title'] = get_the_title($post_id);
        return $data;
    }

    private static function resolve_event_id(string $id_attr): int {
        $post = $id_attr !== '' && ctype_digit($id_attr) ? get_post((int) $id_attr) : get_post();
        return ($post instanceof \WP_Post && $post->post_type === Events_CPT::POST_TYPE) ? (int) $post->ID : 0;
    }

    public static function render_field($atts): string {
        $atts = shortcode_atts(['field' => '', 'id' => ''], $atts, 'studiahub_event_field');
        $field = (string) $atts['field'];
        if (!in_array($field, self::FIELDS, true)) {
            return '';
        }
        $post_id = self::resolve_event_id((string) $atts['id']);
        if ($post_id === 0) {
            return '';
        }
        $out = self::format_field(self::load_event($post_id), $field);
        // Los campos ricos llevan HTML estructurado: los blindamos contra wpautop.
        return in_array($field, self::RICH_FIELDS, true) ? Render_Guard::protect($out) : $out;
    }

    /** Escapa según el tipo de campo. Pura. */
    public static function format_field(array $data, string $field): string {
        $value = (string) ($data[$field] ?? '');
        if (in_array($field, self::RICH_FIELDS, true)) {
            return wp_kses_post($value);
        }
        if ($field === 'cta_url') {
            return esc_url($value);
        }
        return esc_html($value);
    }

    public static function render_where($atts): string {
        $post_id = self::resolve_event_id('');
        if ($post_id === 0) {
            return '';
        }
        wp_enqueue_style(self::STYLE_HANDLE);
        return Render_Guard::protect(self::build_where_html(self::load_event($post_id)));
    }

    public static function build_where_html(array $e): string {
        $lines = [];
        if ($e['modality_label'] !== '') {
            $lines[] = sprintf(__('Modalidad: %s', 'studiahub-lms-connector'), $e['modality_label']);
        }
        if ($e['date_label'] !== '') {
            $lines[] = $e['date_label'];
        }
        if ($e['time_label'] !== '') {
            $lines[] = sprintf(__('Horario: %s', 'studiahub-lms-connector'), $e['time_label']);
        }
        if ($e['location'] !== '') {
            $lines[] = $e['location'];
        }
        if ($e['facilitator'] !== '') {
            $lines[] = sprintf(__('Facilita: %s', 'studiahub-lms-connector'), $e['facilitator']);
        }
        if ($lines === []) {
            return '';
        }
        $html = '<div class="studiahub-event-where">';
        foreach ($lines as $line) {
            $html .= '<p>' . esc_html($line) . '</p>';
        }
        return $html . '</div>';
    }

    public static function render_cta($atts): string {
        $post_id = self::resolve_event_id('');
        if ($post_id === 0) {
            return '';
        }
        $html = self::build_cta_html(self::load_event($post_id));
        if ($html === '') {
            return '';
        }
        wp_enqueue_style(self::STYLE_HANDLE);
        return Render_Guard::protect($html);
    }

    public static function build_cta_html(array $e): string {
        if ($e['cta_url'] === '') {
            return '';
        }
        $label = $e['cta_label'] !== '' ? $e['cta_label'] : __('Inscribirme', 'studiahub-lms-connector');
        $html  = '<div class="studiahub-event-cta">';
        if ($e['price_display'] !== '') {
            $html .= '<p class="studiahub-event-cta__price">' . esc_html($e['price_display']) . '</p>';
        }
        $html .= '<a class="studiahub-event-cta__button" href="' . esc_url($e['cta_url']) . '" target="_blank" rel="noopener">' . esc_html($label) . '</a>';
        return $html . '</div>';
    }
}
