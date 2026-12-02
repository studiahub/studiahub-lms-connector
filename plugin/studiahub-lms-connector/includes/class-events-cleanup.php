<?php
namespace SLC;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Limpieza de eventos pasados: una vez por día, a la 01:00 hora del sitio,
 * manda a la papelera los `studiahub_evento` cuyo fin ya pasó. Una visita a
 * un evento borrado se redirige (301) al listado en vez de dar 404.
 *
 * No toca el LMS: si el evento se vuelve a sincronizar, el upsert lo saca de
 * la papelera.
 */
final class Events_Cleanup {
    public const CRON_HOOK      = 'slc_events_cleanup';
    public const LISTING_OPTION = 'slc_events_listing_url';
    private const RUN_HOUR      = 1;

    public static function register_hooks(): void {
        add_action(self::CRON_HOOK, [self::class, 'run']);
        add_action('template_redirect', [self::class, 'maybe_redirect_404']);
        self::schedule();
    }

    /**
     * Evento único encadenado (cada corrida agenda la siguiente) en vez de
     * `daily`: el intervalo fijo de 24 h se corre una hora con el cambio de
     * horario de verano. Idempotente y gratis: `wp_next_scheduled()` lee la
     * option `cron`.
     */
    public static function schedule(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(self::next_run_timestamp(time(), wp_timezone()), self::CRON_HOOK);
        }
    }

    public static function unschedule(): void {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /** Próxima 01:00 estrictamente posterior a $now, en la zona dada. */
    public static function next_run_timestamp(int $now, \DateTimeZone $tz): int {
        $run = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(self::RUN_HOUR, 0, 0);
        if ($run->getTimestamp() <= $now) {
            $run = $run->modify('+1 day')->setTime(self::RUN_HOUR, 0, 0);
        }
        return $run->getTimestamp();
    }

    /** Un evento sin fin (0 o vacío) termina cuando empieza. */
    public static function is_past($starts_at, $ends_at, int $now): bool {
        $end = (int) $ends_at > 0 ? (int) $ends_at : (int) $starts_at;
        return $end > 0 && $end < $now;
    }

    /** @param mixed $now Solo para tests; WP-Cron o un do_action manual no pasan nada útil. */
    public static function run($now = null): void {
        $now    = is_int($now) && $now > 0 ? $now : time();
        $starts = Events_CPT::meta_key('starts_at');
        $ends   = Events_CPT::meta_key('ends_at');

        // Candidatos: fin pasado, o sin fin (0 / vacío / sin meta) e inicio pasado.
        $ids = get_posts([
            'post_type'      => Events_CPT::POST_TYPE,
            'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => [
                'relation' => 'OR',
                [
                    'relation' => 'AND',
                    ['key' => $ends, 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC'],
                    ['key' => $ends, 'value' => $now, 'compare' => '<', 'type' => 'NUMERIC'],
                ],
                [
                    'relation' => 'AND',
                    ['key' => $starts, 'value' => $now, 'compare' => '<', 'type' => 'NUMERIC'],
                    [
                        'relation' => 'OR',
                        ['key' => $ends, 'compare' => 'NOT EXISTS'],
                        ['key' => $ends, 'value' => ['', '0'], 'compare' => 'IN'],
                    ],
                ],
            ],
        ]);

        foreach ((array) $ids as $id) {
            // Doble chequeo con la regla de negocio: la meta_query solo acota candidatos.
            if (self::is_past(get_post_meta($id, $starts, true), get_post_meta($id, $ends, true), $now)) {
                wp_trash_post($id);
            }
        }

        self::schedule();
    }

    /** ¿La ruta pedida cuelga del slug del CPT? $home_path: path de home_url('/'). */
    public static function is_events_path(string $request_path, string $home_path): bool {
        $home_path = '/' . trim($home_path, '/');
        $home_path = $home_path === '/' ? '' : $home_path;
        $path      = '/' . trim($request_path, '/');
        $prefix    = $home_path . '/' . Events_CPT::REWRITE_SLUG;
        return strpos($path . '/', $prefix . '/') === 0;
    }

    /** Evento borrado: 301 al listado en vez de 404. */
    public static function maybe_redirect_404(): void {
        if (!is_404() || !Events_CPT::is_enabled()) {
            return;
        }
        $uri  = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $home = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if (!self::is_events_path($path, $home)) {
            return;
        }
        $target = self::redirect_url();
        // Si el listado mismo cuelga de /eventos/ y da 404, no hacemos un loop.
        if (rtrim((string) wp_parse_url($target, PHP_URL_PATH), '/') === rtrim($path, '/')) {
            return;
        }
        wp_safe_redirect($target, 301);
        exit;
    }

    public static function redirect_url(): string {
        $url = self::resolve_redirect_url((string) get_option(self::LISTING_OPTION, ''));
        return (string) apply_filters('slc_events_redirect_url', $url);
    }

    /** Setting → URL final: solo mismo sitio; vacío o ajeno cae a la home. */
    public static function resolve_redirect_url(string $setting): string {
        $clean = self::sanitize_listing_url($setting);
        return $clean !== '' ? $clean : home_url('/');
    }

    /** Devuelve una URL del mismo sitio, o '' si está vacía o es de otro host. */
    public static function sanitize_listing_url($value): string {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        // Path relativo ("/talleres/"); "//host" es protocol-relative, o sea ajeno.
        if ($value[0] === '/' && (strlen($value) === 1 || $value[1] !== '/')) {
            $value = home_url($value);
        }
        $url = esc_url_raw($value);
        if ($url === '') {
            return '';
        }
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $home = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        return ($host !== '' && $host === $home) ? $url : '';
    }
}
