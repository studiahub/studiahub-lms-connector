<?php
namespace SLC;

if (!defined('ABSPATH')) {
    exit;
}

final class Plugin {
    private static ?Plugin $instance = null;

    public static function instance(): Plugin {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_classes();
        $this->register_hooks();
    }

    private function load_classes(): void {
        require_once SLC_PLUGIN_DIR . 'includes/class-settings.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-auth.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-health.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-course-sync.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-multicurrency.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-enroll.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-categories.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-products.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-course-combos.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-orders.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-orders-recent.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-pair.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-cache-bust.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-product-status.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-lms-courses.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-landing-status.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-waitlist.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-landing-health.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-landing-fetch.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-product-metabox.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-order-combo-meta.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-authorize-screen.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-webhook-bootstrap.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-webhook-payload.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-purchase-gate.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-render-guard.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-shortcode-coursepage.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-shortcode-coursepitch.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-shortcode-coursecta.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-shortcode-fields.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-events-cpt.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-events-cleanup.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-rest-event-sync.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-shortcode-events.php';
        require_once SLC_PLUGIN_DIR . 'includes/class-updater.php';
    }

    private function register_hooks(): void {
        Settings::register_hooks();
        REST_Health::register_hooks();
        REST_Course_Sync::register_hooks();
        Multicurrency::register_hooks();
        Enroll::register_hooks();
        REST_Categories::register_hooks();
        REST_Products::register_hooks();
        REST_Course_Combos::register_hooks();
        REST_Orders::register_hooks();
        REST_Orders_Recent::register_hooks();
        REST_Pair::register_hooks();
        REST_Cache_Bust::register_hooks();
        REST_Product_Status::register_hooks();
        REST_Landing_Status::register_hooks();
        REST_Waitlist::register_hooks();
        Landing_Health::register_hooks();
        REST_LMS_Courses::register_hooks();
        Product_Metabox::register_hooks();
        Order_Combo_Meta::register_hooks();
        Authorize_Screen::register_hooks();
        WebhookBootstrap::register_hooks();
        Webhook_Payload::register_hooks();
        Purchase_Gate::register_hooks();
        Render_Guard::register_hooks();
        Shortcode_CoursePage::register_hooks();
        Shortcode_CoursePitch::register_hooks();
        Shortcode_CourseCTA::register_hooks();
        Shortcode_Fields::register_hooks();
        Events_CPT::register_hooks();
        REST_Event_Sync::register_hooks();
        Shortcode_Events::register_hooks();
        Updater::register_hooks();

        // Entrega SÍNCRONA de webhooks WC. El default de WC es encolarlos en
        // Action Scheduler y procesarlos via wp-cron, lo que introduce delay
        // variable (depende del tráfico del WP) y falla en sitios sin tráfico
        // constante. Para un LMS que necesita crear el enrollment ni bien se
        // completa el pago, queremos entrega inmediata en el shutdown del
        // mismo request. El impacto en el tiempo del checkout es ~100-500ms
        // del round-trip al LMS.
        //
        // El contrapeso obligado de esto es el timeout: WC core entrega con
        // 'timeout' => MINUTE_IN_SECONDS, así que un LMS lento bloquearía el
        // request del checkout un minuto por topic. Lo bajamos en
        // WebhookBootstrap::filter_http_args() (solo para nuestros webhooks).
        //
        // El otro efecto de entregar en el shutdown del mismo request es que el
        // payload se arma ahí adentro, y WC no puede armarlo bien si ese request
        // es de otro namespace de su REST API (el checkout de bloques, sin ir más
        // lejos). Eso lo repara Webhook_Payload.
        //
        // La única excepción son los avisos de papelera, que van en segundo plano.
        add_filter('woocommerce_webhook_deliver_async', [WebhookBootstrap::class, 'deliver_async'], 10, 2);
    }
}
