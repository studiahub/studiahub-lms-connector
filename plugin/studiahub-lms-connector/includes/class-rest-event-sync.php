<?php
namespace SLC;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * POST   /wp-json/studiahub/v1/event-sync            → upsert de un evento del LMS.
 * DELETE /wp-json/studiahub/v1/event-sync/{lms_id}   → manda el evento a la papelera.
 * El LMS es la fuente de verdad: el push es unidireccional.
 */
final class REST_Event_Sync {
    private const VALID_STATUSES   = ['publish', 'draft'];
    private const VALID_MODALITIES = ['presencial', 'online'];
    private const SIDELOADED_META  = '_slc_event_sideloaded';
    private const CTA_HOSTS        = ['wa.me', 'api.whatsapp.com'];

    /** Campo del contrato (camelCase) → meta slc_event_<snake>. Los timestamps se tratan aparte. */
    private const FIELD_MAP = [
        'eyebrow'           => 'eyebrow',
        'modality'          => 'modality',
        'modalityLabel'     => 'modality_label',
        'dateLabel'         => 'date_label',
        'timeLabel'         => 'time_label',
        'location'          => 'location',
        'priceAmount'       => 'price_amount',
        'priceCurrency'     => 'price_currency',
        'priceDisplay'      => 'price_display',
        'facilitator'       => 'facilitator',
        'about'             => 'about',
        'afterText'         => 'after_text',
        'disclaimer'        => 'disclaimer',
        'enrollmentProcess' => 'enrollment_process',
        'ctaLabel'          => 'cta_label',
        'timezone'          => 'timezone',
    ];

    public static function register_hooks(): void {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_routes(): void {
        register_rest_route('studiahub/v1', '/event-sync', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_upsert'],
            'permission_callback' => [Auth::class, 'verify_request'],
        ]);
        register_rest_route('studiahub/v1', '/event-sync/(?P<lms_id>[A-Za-z0-9_-]+)', [
            'methods'             => 'DELETE',
            'callback'            => [self::class, 'handle_delete'],
            'permission_callback' => [Auth::class, 'verify_request'],
        ]);
    }

    public static function handle_upsert(\WP_REST_Request $request) {
        $validated = self::validate_payload($request->get_json_params());
        if (is_wp_error($validated)) {
            return $validated;
        }
        $event = $validated['event'];

        // Primer evento del sitio: recién acá existe el CPT (ver Events_CPT::enable).
        Events_CPT::enable();

        $post_id = self::find_post_id($validated['wpPostId'], $event['lmsId']);

        $postarr = [
            'post_type'    => Events_CPT::POST_TYPE,
            'post_title'   => sanitize_text_field($event['title']),
            'post_name'    => sanitize_title($event['slug']),
            'post_status'  => $event['status'],
            'post_content' => wp_kses_post((string) ($event['about'] ?? '')),
        ];
        if ($post_id > 0) {
            $postarr['ID'] = $post_id;
            if (get_post_status($post_id) === 'trash') {
                wp_untrash_post($post_id);
            }
            $saved = wp_update_post(wp_slash($postarr), true);
        } else {
            $saved = wp_insert_post(wp_slash($postarr), true);
        }
        if (is_wp_error($saved) || (int) $saved <= 0) {
            return new \WP_Error('slc_event_save_failed', is_wp_error($saved) ? $saved->get_error_message() : 'No se pudo guardar el evento.', ['status' => 500]);
        }
        $post_id = (int) $saved;

        update_post_meta($post_id, '_lms_event_id', $event['lmsId']);
        foreach (self::build_meta($event) as $key => $value) {
            update_post_meta($post_id, $key, wp_slash($value));
        }

        $image = self::sync_thumbnail($post_id, $event['imageUrl'] ?? null);
        if (is_wp_error($image)) {
            return $image;
        }

        return new \WP_REST_Response([
            'wpPostId'  => $post_id,
            'permalink' => get_permalink($post_id),
        ], 200);
    }

    public static function handle_delete(\WP_REST_Request $request) {
        if (!Events_CPT::is_enabled()) {
            return new \WP_REST_Response(['deleted' => false], 200);
        }
        $lms_id  = (string) $request->get_param('lms_id');
        $post_id = self::find_post_id(null, $lms_id, false);
        if ($post_id <= 0) {
            return new \WP_REST_Response(['deleted' => false], 200);
        }
        $trashed = wp_trash_post($post_id);
        return new \WP_REST_Response(['deleted' => (bool) $trashed], 200);
    }

    /** @param mixed $body */
    public static function validate_payload($body) {
        if (!is_array($body)) {
            return new \WP_Error('slc_bad_body', 'Body debe ser JSON object.', ['status' => 400]);
        }
        $event = $body['event'] ?? null;
        if (!is_array($event)) {
            return new \WP_Error('slc_missing_event', 'Falta el objeto event.', ['status' => 400]);
        }
        $lmsId = $event['lmsId'] ?? null;
        if (!is_string($lmsId) || !preg_match('/^[A-Za-z0-9_-]+$/', $lmsId)) {
            return new \WP_Error('slc_invalid_lms_id', 'event.lmsId requerido (string alfanumérico).', ['status' => 400]);
        }
        if (empty($event['title']) || !is_string($event['title'])) {
            return new \WP_Error('slc_invalid_title', 'event.title requerido (string).', ['status' => 400]);
        }
        if (empty($event['slug']) || !is_string($event['slug'])) {
            return new \WP_Error('slc_invalid_slug', 'event.slug requerido (string).', ['status' => 400]);
        }
        if (!in_array($event['status'] ?? null, self::VALID_STATUSES, true)) {
            return new \WP_Error('slc_invalid_status', 'event.status debe ser publish o draft.', ['status' => 400]);
        }
        if (!in_array($event['modality'] ?? null, self::VALID_MODALITIES, true)) {
            return new \WP_Error('slc_invalid_modality', 'event.modality debe ser presencial u online.', ['status' => 400]);
        }
        if (self::parse_time($event['startsAt'] ?? null) === null) {
            return new \WP_Error('slc_invalid_starts_at', 'event.startsAt requerido (fecha ISO 8601).', ['status' => 400]);
        }
        $endsAt = $event['endsAt'] ?? null;
        if ($endsAt !== null && $endsAt !== '' && self::parse_time($endsAt) === null) {
            return new \WP_Error('slc_invalid_ends_at', 'event.endsAt debe ser fecha ISO 8601 o null.', ['status' => 400]);
        }
        $imageUrl = $event['imageUrl'] ?? null;
        if ($imageUrl !== null && $imageUrl !== '' && (!is_string($imageUrl) || !preg_match('#^https?://#i', $imageUrl))) {
            return new \WP_Error('slc_invalid_image_url', 'event.imageUrl debe ser URL http(s) o null.', ['status' => 400]);
        }
        $wpPostId = $body['wpPostId'] ?? null;
        if ($wpPostId !== null && !self::is_positive_int($wpPostId)) {
            return new \WP_Error('slc_invalid_post_id', 'wpPostId debe ser int positivo o null.', ['status' => 400]);
        }

        return [
            'wpPostId' => $wpPostId !== null ? (int) $wpPostId : null,
            'event'    => $event,
        ];
    }

    /**
     * Arma el mapa meta_key => valor ya sanitizado. Pura (sin acceso a DB).
     *
     * @return array<string,mixed>
     */
    public static function build_meta(array $event): array {
        $meta = [];
        foreach (self::FIELD_MAP as $camel => $snake) {
            $type  = Events_CPT::META_FIELDS[$snake];
            $raw   = $event[$camel] ?? '';
            $value = is_scalar($raw) ? (string) $raw : '';
            $meta[Events_CPT::meta_key($snake)] = $type === 'rich' ? wp_kses_post($value) : sanitize_text_field($value);
        }
        $meta[Events_CPT::meta_key('cta_url')]   = self::sanitize_cta_url($event['ctaUrl'] ?? '');
        $meta[Events_CPT::meta_key('starts_at')] = (int) self::parse_time($event['startsAt'] ?? null);
        $ends = $event['endsAt'] ?? null;
        $meta[Events_CPT::meta_key('ends_at')]   = ($ends === null || $ends === '') ? 0 : (int) self::parse_time($ends);
        return $meta;
    }

    /** Solo https hacia wa.me / api.whatsapp.com; cualquier otra cosa se guarda vacía. */
    public static function sanitize_cta_url($url): string {
        if (!is_string($url) || $url === '') {
            return '';
        }
        $clean = esc_url_raw($url);
        if ($clean === '') {
            return '';
        }
        $parts = parse_url($clean);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return '';
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        return in_array($host, self::CTA_HOSTS, true) ? $clean : '';
    }

    /** ISO 8601 → timestamp unix, o null si no parsea. */
    public static function parse_time($value): ?int {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $ts = strtotime($value);
        return $ts === false ? null : (int) $ts;
    }

    private static function is_positive_int($v): bool {
        if (is_int($v)) {
            return $v > 0;
        }
        return is_string($v) && ctype_digit($v) && (int) $v > 0;
    }

    /** wpPostId válido (y del CPT) o, si no, búsqueda por _lms_event_id. */
    private static function find_post_id(?int $wp_post_id, string $lms_id, bool $include_trash = true): int {
        if ($wp_post_id !== null) {
            $post = get_post($wp_post_id);
            if ($post && $post->post_type === Events_CPT::POST_TYPE) {
                return (int) $post->ID;
            }
        }
        $statuses = ['publish', 'draft', 'pending', 'private', 'future'];
        if ($include_trash) {
            $statuses[] = 'trash';
        }
        $found = get_posts([
            'post_type'      => Events_CPT::POST_TYPE,
            'post_status'    => $statuses,
            'meta_key'       => '_lms_event_id',
            'meta_value'     => $lms_id,
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        return $found ? (int) $found[0] : 0;
    }

    /** Borra el adjunto solo si lo creó el plugin. Devuelve si lo borró. */
    public static function delete_owned_attachment(int $attachment_id): bool {
        if ($attachment_id <= 0 || !get_post_meta($attachment_id, self::SIDELOADED_META, true)) {
            return false;
        }
        wp_delete_attachment($attachment_id, true);
        return true;
    }

    /** @param mixed $url */
    private static function sync_thumbnail(int $post_id, $url) {
        if ($url === null || $url === '') {
            self::delete_owned_attachment((int) get_post_thumbnail_id($post_id));
            delete_post_thumbnail($post_id);
            delete_post_meta($post_id, '_lms_thumbnail_hash');
            return true;
        }
        $url = (string) $url;
        // Misma imagen que la última vez y el adjunto sigue ahí: no la bajamos de nuevo.
        if (get_post_meta($post_id, '_lms_thumbnail_hash', true) === md5($url) && get_post_thumbnail_id($post_id)) {
            return true;
        }
        return self::download_and_set_thumbnail($post_id, $url);
    }

    // Duplicado mínimo de REST_Course_Sync::download_and_set_thumbnail (es private allá).
    private static function download_and_set_thumbnail(int $post_id, string $url) {
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $head = wp_safe_remote_head($url, ['timeout' => 10, 'redirection' => 5]);
        if (!is_wp_error($head)) {
            $head_ct = strtolower((string) wp_remote_retrieve_header($head, 'content-type'));
            if (wp_remote_retrieve_response_code($head) === 200 && $head_ct !== '' && strpos($head_ct, 'image/') !== 0) {
                return new \WP_Error('slc_image_not_image', "La URL de la imagen no es una imagen (Content-Type: {$head_ct}).", ['status' => 400]);
            }
        }

        $response = wp_safe_remote_get($url, ['timeout' => 30]);
        if (is_wp_error($response)) {
            return $response;
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            return new \WP_Error('slc_image_http', "Imagen HTTP {$code}.", ['status' => 502]);
        }
        $body = wp_remote_retrieve_body($response);
        if ($body === '') {
            return new \WP_Error('slc_image_empty', 'Imagen vacía.', ['status' => 502]);
        }
        $content_type = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
        if ($content_type !== '' && strpos($content_type, 'image/') !== 0) {
            return new \WP_Error('slc_image_not_image', "La URL de la imagen no es una imagen (Content-Type: {$content_type}).", ['status' => 400]);
        }
        $map = ['image/jpeg' => 'jpg', 'image/jpg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        $ext = $map[strtolower(trim(explode(';', $content_type)[0]))] ?? 'jpg';

        $filename = 'lms-event-' . substr(md5($url . microtime()), 0, 12) . '.' . $ext;
        $upload   = wp_upload_bits($filename, null, $body);
        if (!empty($upload['error'])) {
            return new \WP_Error('slc_image_upload', (string) $upload['error'], ['status' => 500]);
        }

        self::delete_owned_attachment((int) get_post_thumbnail_id($post_id));

        $attachment_id = wp_insert_attachment([
            'post_mime_type' => $content_type !== '' ? $content_type : 'image/jpeg',
            'post_title'     => pathinfo($filename, PATHINFO_FILENAME),
            'post_content'   => '',
            'post_status'    => 'inherit',
        ], $upload['file'], $post_id);
        if (is_wp_error($attachment_id) || !$attachment_id) {
            return new \WP_Error('slc_image_attach', 'wp_insert_attachment falló.', ['status' => 500]);
        }
        // Marca: solo borramos adjuntos que bajó el plugin, nunca uno elegido a mano en la biblioteca.
        update_post_meta($attachment_id, self::SIDELOADED_META, 1);
        wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $upload['file']));

        set_post_thumbnail($post_id, $attachment_id);
        update_post_meta($post_id, '_lms_thumbnail_hash', md5($url));
        return true;
    }
}
