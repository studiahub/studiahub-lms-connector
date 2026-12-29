# Eventos

Los eventos (talleres, encuentros presenciales u online) se administran **en el LMS** y se reflejan en WordPress como un custom post type. Este documento explica qué crea el plugin y cómo armarlo en Elementor.

## Cómo llega un evento a WordPress

El LMS empuja cada cambio a `POST /wp-json/studiahub/v1/event-sync` (misma autenticación que `course-sync`). El plugin hace upsert:

1. por `wpPostId`, si existe y es un `studiahub_evento`;
2. si no, por el meta `_lms_event_id` (incluye la papelera: un evento borrado y vuelto a publicar se restaura);
3. si no, lo crea.

`DELETE /wp-json/studiahub/v1/event-sync/{lmsId}` manda el evento a la papelera (`{ "deleted": true|false }`; un id desconocido responde 200 con `false`).

Lo que se edite a mano en WordPress se pisa en el próximo sync. En la pantalla de edición hay un aviso que lo indica.

## CPT `studiahub_evento`

- El CPT aparece **solo después de que sincroniza el primer evento** (el sync prende la opción `slc_events_enabled`, registra el tipo y agenda el flush de rewrite rules). Un sitio que nunca recibió un evento no tiene menú, rewrite rule ni aviso, y `DELETE` responde `{ "deleted": false }`.
- URL: `/eventos/{slug}/` (sin archivo). Las rewrite rules se flushean una vez por versión del plugin y una vez al activarse el módulo.
- La imagen destacada que baja el plugin se marca con `_slc_event_sideloaded`; al reemplazarla o quitarla solo se borran adjuntos con esa marca, nunca una imagen elegida a mano en la biblioteca.
- Título = título del evento. Contenido = "Acerca de este encuentro" (HTML). Imagen destacada = imagen del evento.

## Limpieza diaria y redirect

- **Borrado de eventos pasados.** Todos los días a las 01:00 (hora del sitio, `wp_timezone()`) corre el cron `slc_events_cleanup` y manda a la papelera cada `studiahub_evento` cuyo fin ya pasó (`slc_event_ends_at`, o `slc_event_starts_at` si no tiene fin). Se agenda solo en sitios con eventos activos y se desprograma al desactivar el plugin. No toca el LMS: si el evento se vuelve a sincronizar, vuelve de la papelera. Es WP-Cron, así que depende de que el sitio reciba visitas.
- **Sin 404.** Si alguien entra a `/eventos/{slug}/` de un evento borrado, el plugin responde 301 a la página de eventos. Se configura en **Ajustes → StudiaHub LMS → Eventos → Página de eventos** (opción `slc_events_listing_url`); solo acepta URLs del mismo sitio. Vacía, redirige al inicio. El destino se puede cambiar por código con el filtro `slc_events_redirect_url`.

## Meta (para Elementor → Dynamic Tags → Custom Field)

| Meta key | Contenido |
|---|---|
| `slc_event_eyebrow` | Texto sobre el título (ej. "Vicente López – Taller Grupal") |
| `slc_event_modality` | `presencial` u `online` |
| `slc_event_modality_label` | "Presencial" / "Online" |
| `slc_event_date_label` | "sábado 12 de diciembre" |
| `slc_event_time_label` | "15:30 a 19:30" |
| `slc_event_location` | Ubicación |
| `slc_event_price_amount`, `slc_event_price_currency` | Precio crudo |
| `slc_event_price_display` | Precio formateado ("AR$50.000"); vacío si no hay |
| `slc_event_facilitator` | Quién facilita |
| `slc_event_about`, `slc_event_after_text`, `slc_event_disclaimer`, `slc_event_enrollment_process` | HTML |
| `slc_event_cta_label`, `slc_event_cta_url` | Botón; `cta_url` solo acepta `https` hacia `wa.me` / `api.whatsapp.com` |
| `slc_event_timezone` | Zona horaria del evento |
| `slc_event_starts_at`, `slc_event_ends_at` | Timestamp unix (`ends_at` = 0 si no hay fin) |
| `_lms_event_id` | ID del evento en el LMS (interno) |

## Shortcodes

| Shortcode | Qué hace |
|---|---|
| `[studiahub_events limit="" button="SABER MÁS" empty="Pronto anunciamos nuevas fechas."]` | Grilla de próximas fechas ordenadas por inicio. Un evento desaparece cuando termina (`ends_at`, o `starts_at` si no tiene fin). |
| `[studiahub_event_field field="..." id=""]` | Un campo del evento actual (o de `id`). `field`: `eyebrow`, `title`, `date_label`, `time_label`, `modality_label`, `location`, `price_display`, `facilitator`, `about`, `after_text`, `disclaimer`, `enrollment_process`, `cta_label`, `cta_url`. Los campos ricos pasan por `wp_kses_post`; el resto se escapa. |
| `[studiahub_event_where]` | Bloque "¿Dónde se realizará?": modalidad, fecha, horario, ubicación y "Facilita: …" (solo si hay). |
| `[studiahub_event_cta]` | Precio (si hay) + botón al `cta_url` (nueva pestaña). No renderiza nada si no hay URL. |

El CSS (`assets/css/events.css`) se encola solo en páginas que usan los shortcodes o en el single del evento. Usa `--studiahub-primary` con fallback `#7950F2`.

## Plantilla sugerida en Elementor (Theme Builder → Single → Evento)

1. `[studiahub_event_field field="eyebrow"]` sobre el H1 (o dynamic tag con la meta).
2. Título: dynamic tag "Post Title".
3. "Acerca de este encuentro": `[studiahub_event_field field="about"]`.
4. "¿Qué hacer luego del taller?": `[studiahub_event_field field="after_text"]`.
5. "¿Dónde se realizará?": `[studiahub_event_where]`.
6. Disclaimer: `[studiahub_event_field field="disclaimer"]`.
7. "¿Cómo es el proceso de inscripción?": `[studiahub_event_field field="enrollment_process"]`.
8. Cierre: `[studiahub_event_cta]`.

El listado ("Próximas fechas") es un widget Shortcode con `[studiahub_events]`.

## Listado con Elementor (Loop Grid)

Como el cron borra los eventos pasados, el Loop Grid no necesita filtrar por fecha: alcanza con ordenar. El "Ordenar por: Fecha" de Elementor usa la fecha de creación del post, no la del evento, y el widget no permite ordenar por meta. Para eso está el Query ID (plugin 0.28.0 o superior).

1. Loop Grid → Query → Source: **Eventos** (`studiahub_evento`).
2. Query ID ("ID de la consulta"): `studiahub_eventos`. Ordena por inicio del evento, el próximo primero, e ignora lo elegido en "Ordenar por" y "Ordenamiento".
3. Dentro del item, Dynamic Tags → Custom Field con las metas de la tabla de arriba.

## Tests

`php tests/events-payload-validation.php`, `events-cta-url.php`, `events-upcoming.php`, `events-field-escaping.php`, `events-sync-gate.php`, `events-cleanup.php`, `events-elementor-query.php` (corren en `landing-tests.yml`).
