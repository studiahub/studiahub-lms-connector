<?php
/** Prueba aislada de los topics que registra el plugin; ejecutar: php tests/webhook-topics.php */
namespace {
    define('ABSPATH', __DIR__);
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);

    $GLOBALS['options']  = [];
    $GLOBALS['webhooks'] = [];

    function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
    function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; return true; }
    function apply_filters($hook, $value) { return $value; }
    function absint($n) { return abs((int) $n); }
    function get_current_user_id() { return 1; }
    function user_can($id, $cap) { return true; }

    /** Doble de WC_Webhook que persiste en memoria. */
    class WC_Webhook {
        private array $d = ['status' => 'active', 'failure_count' => 0, 'user_id' => 1];
        public int $id;
        public function __construct(int $id = 0) {
            $this->id = $id;
            if ($id) $this->d = $GLOBALS['webhooks'][$id];
        }
        public function __call($name, $args) {
            [$verb, $prop] = explode('_', $name, 2);
            if ($verb === 'get') return $this->d[$prop] ?? null;
            $this->d[$prop] = $args[0];
        }
        public function get_id() { return $this->id; }
        public function save() {
            if (!$this->id) $this->id = count($GLOBALS['webhooks']) + 1;
            $GLOBALS['webhooks'][$this->id] = $this->d;
        }
    }
    class WC_Data_Store {
        public static function load($type) { return new self(); }
        public function search_webhooks($args) { return array_keys($GLOBALS['webhooks']); }
    }
}

namespace SLC {
    class Settings {
        public const OPT_LMS_URL = 'slc_lms_url';
        public const OPT_WEBHOOK_SECRET = 'slc_webhook_secret';
        public const PAGE_SLUG = 'slc';
    }
}

namespace {
    $includes = __DIR__ . '/../plugin/studiahub-lms-connector/includes';
    require $includes . '/class-order-combo-meta.php';
    require $includes . '/class-webhook-payload.php';
    require $includes . '/class-webhook-bootstrap.php';

    $failures = [];
    $checks = 0;
    function check($condition, $message) {
        global $checks, $failures;
        $checks++;
        if (!$condition) $failures[] = $message;
    }
    function topics() {
        $topics = array_column($GLOBALS['webhooks'], 'topic');
        sort($topics);
        return $topics;
    }

    // Un sitio que ya estaba conectado con la versión anterior: tiene los dos
    // topics viejos y nadie vuelve a pasar por la conexión.
    $url = 'https://academia.test/api/webhooks/woocommerce';
    $GLOBALS['options'] = ['slc_lms_url' => 'https://academia.test/', 'slc_webhook_secret' => 'secreto'];
    foreach (['order.created', 'order.updated'] as $i => $topic) {
        $GLOBALS['webhooks'][$i + 1] = [
            'status' => 'active', 'failure_count' => 0, 'user_id' => 1,
            'topic' => $topic, 'delivery_url' => $url, 'secret' => 'secreto',
        ];
    }
    $before = $GLOBALS['webhooks'];

    \SLC\WebhookBootstrap::ensure_webhook();

    check(topics() === ['order.created', 'order.deleted', 'order.restored', 'order.updated'],
        'faltan topics: ' . implode(', ', topics()));
    check(array_slice($GLOBALS['webhooks'], 0, 2, true) === $before, 'tocó los webhooks que ya existían');
    foreach (array_slice($GLOBALS['webhooks'], 2, null, true) as $webhook) {
        check($webhook['delivery_url'] === $url, 'delivery_url incorrecto en ' . $webhook['topic']);
        check($webhook['secret'] === 'secreto', 'el webhook nuevo no firma con el secreto de la conexión');
        check($webhook['status'] === 'active', 'el webhook nuevo no quedó activo');
    }

    // Verificar de nuevo no duplica.
    \SLC\WebhookBootstrap::ensure_webhook();
    check(count($GLOBALS['webhooks']) === 4, 'la segunda verificación duplicó webhooks');
    check(\SLC\WebhookBootstrap::get_status_summary()['state'] === 'active', 'el estado no es active');

    // Una compra se entrega en el acto; la papelera va en segundo plano, para que
    // vaciar 50 pedidos juntos no sean 50 llamadas dentro de wp-admin.
    $async = [];
    foreach ($GLOBALS['webhooks'] as $id => $webhook) {
        $async[$webhook['topic']] = \SLC\WebhookBootstrap::deliver_async(true, new WC_Webhook($id));
    }
    check($async === [
        'order.created' => false, 'order.updated' => false,
        'order.deleted' => true, 'order.restored' => true,
    ], 'entrega: ' . json_encode($async));

    // Los webhooks de otros plugins siguen como estaban: en el acto.
    $other = new WC_Webhook();
    $other->set_topic('order.deleted');
    $other->set_delivery_url('https://otro.test/hook');
    $other->save();
    check(\SLC\WebhookBootstrap::deliver_async(true, $other) === false, 'cambió la entrega de un webhook ajeno');

    // El aviso de papelera es solo `{ id }` y tiene que salir intacto.
    $deleted = array_search('order.deleted', array_column($GLOBALS['webhooks'], 'topic', null), true) + 1;
    check(\SLC\Webhook_Payload::repair(['id' => 700], 'order', 700, $deleted) === ['id' => 700],
        'el body de la papelera no salió intacto');

    if ($failures) {
        fwrite(STDERR, "FALLÓ:\n- " . implode("\n- ", $failures) . "\n");
        exit(1);
    }
    echo "OK ({$checks} checks)\n";
}
