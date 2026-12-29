<?php
/** Orden del Loop Grid de Elementor por Query ID; ejecutar: php tests/events-elementor-query.php */
require __DIR__ . '/events-bootstrap.php';
use SLC\Events_CPT;

/** Lo mínimo de WP_Query que usa el hook. */
final class Fake_Query {
    public $vars;
    public function __construct(array $vars) { $this->vars = $vars; }
    public function set($k, $v) { $this->vars[$k] = $v; }
}

$hook = 'elementor/query/studiahub_eventos';

Events_CPT::register_hooks();
check('sin eventos activos no registra nada', $GLOBALS['slc_actions'] === []);

update_option(Events_CPT::ENABLED_OPTION, 1);
Events_CPT::register_hooks();
$callback = $GLOBALS['slc_actions'][$hook] ?? null;
check('registra el Query ID studiahub_eventos', is_callable($callback));

// Lo que manda el Loop Grid con "Ordenar por: Fecha, DESC".
$before = ['post_type' => 'studiahub_evento', 'posts_per_page' => 6, 'paged' => 2, 'orderby' => 'date', 'order' => 'DESC'];
$query  = new Fake_Query($before);
if (is_callable($callback)) {
    $callback($query);
}
check('ordena por el inicio del evento', ($query->vars['meta_key'] ?? null) === 'slc_event_starts_at');
check(
    'el próximo primero, con desempate estable para el paginado',
    $query->vars['orderby'] === ['meta_value_num' => 'ASC', 'ID' => 'ASC']
);
check(
    'no toca la fuente ni el paginado del widget',
    $query->vars['post_type'] === 'studiahub_evento' && $query->vars['posts_per_page'] === 6 && $query->vars['paged'] === 2
);
finish();
