<?php
/**
 * Vista: Envíos — Relaciones de Envíos del Vendedor
 *
 * Permite al vendedor crear manifiestos de despacho (Relaciones de Envíos)
 * agrupando guías por transportadora, con autocompletado de destinatarios
 * desde Aveonline.
 *
 * @package LTMS
 * @version 2.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Obtener transportadoras disponibles
$carriers = class_exists( 'LTMS_Business_Aveonline_Carriers' )
    ? LTMS_Business_Aveonline_Carriers::all()
    : [];
?>

<div class="ltms-view-pad">

    <!-- Header -->
    <div class="ltms-view-header" style="margin-bottom:24px;">
        <h2 style="margin:0;font-size:1.35rem;font-weight:700;color:#111827;">
            🚚 <?php esc_html_e( 'Centro de Envíos', 'ltms' ); ?>
        </h2>
        <p style="margin:4px 0 0;font-size:0.85rem;color:#6b7280;">
            <?php esc_html_e( 'Gestiona todos tus envíos: relaciones Aveonline, tracking de carriers, y estados de entrega.', 'ltms' ); ?>
        </p>
    </div>

    <?php
    // 99ENVIOS-B2B-SUBCLIENTS-2026-12-12: sub-cliente por vendedor.
    $envios99_state = class_exists( 'LTMS_Business_99Envios_Connections' )
        ? LTMS_Business_99Envios_Connections::get_state( get_current_user_id() )
        : [ 'status' => 'disconnected', 'member_user_id' => '', 'api_key_id' => '', 'branch_id' => '', 'environment' => 'sandbox' ];
    $envios99_labels = [
        'active'       => __( 'Activo', 'ltms' ),
        'pending'      => __( 'Activación incompleta', 'ltms' ),
        'simulated'    => __( 'Sandbox validado', 'ltms' ),
        'error'        => __( 'Requiere revisión', 'ltms' ),
        'disconnected' => __( 'No activado', 'ltms' ),
    ];
    $envios99_status = $envios99_state['status'];
    $envios99_label  = $envios99_labels[ $envios99_status ] ?? $envios99_labels['disconnected'];
    $envios99_provision_label = __( 'Activar 99Envíos', 'ltms' );
    if ( in_array( $envios99_status, [ 'pending', 'error' ], true ) ) {
        $envios99_provision_label = __( 'Reintentar activación', 'ltms' );
    } elseif ( $envios99_status === 'simulated' ) {
        $envios99_provision_label = __( 'Validar sandbox de nuevo', 'ltms' );
    }
    ?>
    <div class="ltms-card" id="ltms-99envios-connection" style="margin-bottom:24px;">
        <div class="ltms-card-header" style="padding:16px 20px;border-bottom:1px solid #f3f4f6;">
            <h3 style="margin:0;font-size:0.95rem;font-weight:600;color:#374151;"><?php esc_html_e( 'Cuenta 99Envíos', 'ltms' ); ?></h3>
        </div>
        <div class="ltms-card-body" style="padding:20px;">
            <p style="margin:0 0 12px;font-size:0.85rem;color:#4b5563;">
                <strong><?php esc_html_e( 'Estado:', 'ltms' ); ?></strong> <span data-ltms-99envios-status><?php echo esc_html( $envios99_label ); ?></span>
                · <strong><?php esc_html_e( 'Entorno:', 'ltms' ); ?></strong> <?php echo esc_html( $envios99_state['environment'] ); ?>
            </p>
            <p style="margin:0 0 16px;font-size:0.8rem;color:#6b7280;">
                <?php esc_html_e( 'No necesitas crear una cuenta ni ingresar códigos. Lo Tengo creará un sub-cliente y una API key cifrada para tu tienda. El comprador verá envío gratis y el flete real se descontará de tu billetera según la política de precio todo incluido.', 'ltms' ); ?>
            </p>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <?php if ( $envios99_status !== 'active' ) : ?>
                    <button type="button" class="ltms-btn ltms-btn-sm" data-ltms-99envios-action="provision" style="padding:8px 14px;"><?php echo esc_html( $envios99_provision_label ); ?></button>
                <?php else : ?>
                    <button type="button" class="ltms-btn ltms-btn-sm" data-ltms-99envios-action="rotate" style="padding:8px 14px;"><?php esc_html_e( 'Rotar API key', 'ltms' ); ?></button>
                    <button type="button" class="ltms-btn ltms-btn-sm" data-ltms-99envios-action="disconnect" style="padding:8px 14px;"><?php esc_html_e( 'Desactivar', 'ltms' ); ?></button>
                <?php endif; ?>
            </div>
            <div data-ltms-99envios-result role="status" aria-live="polite" style="display:none;margin-top:12px;font-size:0.85rem;"></div>
        </div>
    </div>
    <?php
    wp_enqueue_script( 'ltms-99envios', ltms_asset_url( 'js/ltms-99envios' ), [ 'jquery' ], LTMS_VERSION, true );
    wp_localize_script( 'ltms-99envios', 'LTMS99Envios', [
        'ajaxUrl' => ltms_ajax_url(),
        'nonce'   => wp_create_nonce( 'ltms_99envios_nonce' ),
        'i18n'    => [
            'working'           => __( 'Procesando…', 'ltms' ),
            'genericError'      => __( 'No se pudo completar la operación.', 'ltms' ),
            'confirmDisconnect' => __( '¿Desactivar 99Envíos para tu tienda? El sub-cliente y sus API keys quedarán inactivos y dejará de cotizar.', 'ltms' ),
        ],
    ] );
    ?>

    <!-- AUDIT-SHIPPING-ENGINE #19 FIX: Stats unificadas de envíos por carrier. -->
    <?php
    $vendor_id = get_current_user_id();
    global $wpdb;
    $ship_stats = [
        'aveonline' => 0,
        'deprisa'   => 0,
        'heka'      => 0,
        'uber'      => 0,
        'pickup'    => 0,
        'own'       => 0,
    ];
    // Count orders by shipping method for this vendor.
    $ship_counts = $wpdb->get_results( $wpdb->prepare(
        "SELECT om.meta_value AS method_id, COUNT(DISTINCT om.order_id) AS cnt
         FROM {$wpdb->prefix}wc_orders_meta om
         INNER JOIN {$wpdb->prefix}wc_orders_meta om2 ON om.order_id = om2.order_id AND om2.meta_key = '_ltms_vendor_id' AND om2.meta_value = %s
         WHERE om.meta_key = '_shipping_method_id' OR om.meta_key = '_ltms_shipping_method'
         GROUP BY om.meta_value",
        $vendor_id
    ), ARRAY_A );
    if ( empty( $ship_counts ) ) {
        // Legacy postmeta path.
        $ship_counts = $wpdb->get_results( $wpdb->prepare(
            "SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(pm.meta_value, ':', 1), ':', -1) AS method_id, COUNT(DISTINCT pm.post_id) AS cnt
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->postmeta} pm2 ON pm2.post_id = pm.post_id AND pm2.meta_key = '_ltms_vendor_id' AND pm2.meta_value = %s
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'shop_order'
             WHERE pm.meta_key = '_shipping_method_id' OR pm.meta_key = '_ltms_shipping_method'
             GROUP BY method_id",
            $vendor_id
        ), ARRAY_A );
    }
    if ( $ship_counts ) {
        foreach ( $ship_counts as $row ) {
            $mid = strtolower( $row['method_id'] ?? '' );
            if ( strpos( $mid, 'aveonline' ) !== false ) $ship_stats['aveonline'] = (int) $row['cnt'];
            elseif ( strpos( $mid, 'deprisa' ) !== false ) $ship_stats['deprisa'] = (int) $row['cnt'];
            elseif ( strpos( $mid, 'heka' ) !== false ) $ship_stats['heka'] = (int) $row['cnt'];
            elseif ( strpos( $mid, 'uber' ) !== false ) $ship_stats['uber'] = (int) $row['cnt'];
            elseif ( strpos( $mid, 'pickup' ) !== false ) $ship_stats['pickup'] = (int) $row['cnt'];
            elseif ( strpos( $mid, 'own' ) !== false ) $ship_stats['own'] = (int) $row['cnt'];
        }
    }
    ?>
    <div class="ltms-envios-stats">
        <div class="ltms-card" style="padding:12px;text-align:center;">
            <div class="ltms-envios-stat-value"><?php echo $ship_stats['aveonline']; ?></div>
            <div class="ltms-envios-stat-label">📦 Aveonline</div>
        </div>
        <div class="ltms-card" style="padding:12px;text-align:center;">
            <div class="ltms-envios-stat-value"><?php echo $ship_stats['deprisa']; ?></div>
            <div class="ltms-envios-stat-label">📮 Deprisa</div>
        </div>
        <div class="ltms-card" style="padding:12px;text-align:center;">
            <div class="ltms-envios-stat-value"><?php echo $ship_stats['heka']; ?></div>
            <div class="ltms-envios-stat-label">🚀 Heka</div>
        </div>
        <div class="ltms-card" style="padding:12px;text-align:center;">
            <div class="ltms-envios-stat-value"><?php echo $ship_stats['uber']; ?></div>
            <div class="ltms-envios-stat-label">🚗 Uber</div>
        </div>
        <div class="ltms-card" style="padding:12px;text-align:center;">
            <div class="ltms-envios-stat-value"><?php echo $ship_stats['pickup']; ?></div>
            <div class="ltms-envios-stat-label">🏪 Pickup</div>
        </div>
        <div class="ltms-card" style="padding:12px;text-align:center;">
            <div class="ltms-envios-stat-value"><?php echo $ship_stats['own']; ?></div>
            <div class="ltms-envios-stat-label">🛵 Domiciliario</div>
        </div>
    </div>

    <!-- ── CREAR RELACIÓN ─────────────────────────────────────────────── -->
    <div class="ltms-card" style="margin-bottom:24px;">
        <div class="ltms-card-header" style="padding:16px 20px;border-bottom:1px solid #f3f4f6;display:flex;align-items:center;gap:8px;">
            <span style="font-size:1rem;">📋</span>
            <h3 style="margin:0;font-size:0.95rem;font-weight:600;color:#374151;">
                <?php esc_html_e( 'Crear nueva relación', 'ltms' ); ?>
            </h3>
        </div>
        <div class="ltms-card-body" style="padding:20px;">

            <!-- Autocomplete destinatarios -->
            <div style="margin-bottom:20px;padding:14px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;">
                <div style="font-size:0.78rem;font-weight:600;color:#0284c7;margin-bottom:8px;text-transform:uppercase;letter-spacing:0.4px;">
                    🔍 <?php esc_html_e( 'Buscar destinatario en Aveonline (opcional)', 'ltms' ); ?>
                </div>
                <div style="display:flex;gap:8px;align-items:center;">
                    <input type="text" id="ltms-envios-recipient-search"
                           placeholder="<?php esc_attr_e( 'Nombre, email o documento (mín. 3 caracteres)…', 'ltms' ); ?>"
                           style="flex:1;padding:8px 12px;border:1px solid #bae6fd;border-radius:6px;font-size:0.85rem;outline:none;" />
                    <button type="button" id="ltms-envios-recipient-btn"
                            class="ltms-btn ltms-btn-sm" style="white-space:nowrap;background:#0284c7;color:#fff;border:none;border-radius:6px;padding:8px 14px;cursor:pointer;font-size:0.82rem;">
                        <?php esc_html_e( 'Buscar', 'ltms' ); ?>
                    </button>
                </div>
                <div id="ltms-envios-recipient-results" style="margin-top:8px;display:none;"></div>
            </div>

            <!-- Formulario -->
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px;">
                <div>
                    <label style="display:block;font-size:0.8rem;font-weight:600;color:#374151;margin-bottom:4px;">
                        <?php esc_html_e( 'Transportadora *', 'ltms' ); ?>
                    </label>
                    <select id="ltms-envios-carrier"
                            style="width:100%;padding:8px 12px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;background:#fff;outline:none;">
                        <option value=""><?php esc_html_e( '— Selecciona transportadora —', 'ltms' ); ?></option>
                        <?php foreach ( $carriers as $c ) : ?>
                            <option value="<?php echo esc_attr( $c['id'] ); ?>">
                                <?php echo esc_html( $c['label'] ?? $c['id'] ); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="display:block;font-size:0.8rem;font-weight:600;color:#374151;margin-bottom:4px;">
                        <?php esc_html_e( 'Número(s) de guía *', 'ltms' ); ?>
                    </label>
                    <textarea id="ltms-envios-guias" rows="2"
                              placeholder="<?php esc_attr_e( 'Ej: 044013783462, 034033950937', 'ltms' ); ?>"
                              style="width:100%;padding:8px 12px;border:1px solid #d1d5db;border-radius:6px;font-size:0.85rem;resize:vertical;font-family:monospace;outline:none;box-sizing:border-box;"></textarea>
                    <span style="font-size:0.72rem;color:#9ca3af;"><?php esc_html_e( 'Separa múltiples guías con comas.', 'ltms' ); ?></span>
                </div>
            </div>

            <button type="button" id="ltms-envios-create-btn"
                    class="ltms-btn" style="background:#059669;color:#fff;border:none;border-radius:6px;padding:10px 20px;font-size:0.85rem;font-weight:600;cursor:pointer;">
                ✅ <?php esc_html_e( 'Crear relación de envío', 'ltms' ); ?>
            </button>

            <!-- Resultado de creación -->
            <div id="ltms-envios-create-result" style="display:none;margin-top:16px;"></div>
        </div>
    </div>

    <!-- ── MIS RELACIONES ─────────────────────────────────────────────── -->
    <div class="ltms-card">
        <div class="ltms-card-header" style="padding:16px 20px;border-bottom:1px solid #f3f4f6;display:flex;align-items:center;justify-content:space-between;">
            <div style="display:flex;align-items:center;gap:8px;">
                <span>📦</span>
                <h3 style="margin:0;font-size:0.95rem;font-weight:600;color:#374151;">
                    <?php esc_html_e( 'Mis relaciones', 'ltms' ); ?>
                </h3>
            </div>
            <button type="button" id="ltms-envios-refresh-btn"
                    style="background:none;border:1px solid #d1d5db;border-radius:6px;padding:6px 12px;cursor:pointer;font-size:0.78rem;color:#6b7280;">
                🔄 <?php esc_html_e( 'Actualizar', 'ltms' ); ?>
            </button>
        </div>
        <div class="ltms-card-body" style="padding:0;">
            <div id="ltms-envios-list-wrap" style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;font-size:0.82rem;">
                    <thead>
                        <tr style="background:#f9fafb;border-bottom:1px solid #e5e7eb;">
                            <th style="padding:10px 16px;text-align:left;color:#6b7280;font-weight:600;"><?php esc_html_e( '# Relación', 'ltms' ); ?></th>
                            <th style="padding:10px 16px;text-align:left;color:#6b7280;font-weight:600;"><?php esc_html_e( 'Transportadora', 'ltms' ); ?></th>
                            <th style="padding:10px 16px;text-align:left;color:#6b7280;font-weight:600;"><?php esc_html_e( 'Guías', 'ltms' ); ?></th>
                            <th style="padding:10px 16px;text-align:left;color:#6b7280;font-weight:600;"><?php esc_html_e( 'Fecha', 'ltms' ); ?></th>
                            <th style="padding:10px 16px;text-align:center;color:#6b7280;font-weight:600;"><?php esc_html_e( 'Acciones', 'ltms' ); ?></th>
                        </tr>
                    </thead>
                    <tbody id="ltms-envios-tbody">
                        <tr>
                            <td colspan="5" style="padding:32px;text-align:center;color:#9ca3af;">
                                <?php esc_html_e( 'Cargando…', 'ltms' ); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Modal de confirmación de eliminación -->
    <!-- EV-BUG-4: WCAG 2.1 — added role="dialog", aria-modal, aria-labelledby,
         tabindex="-1" for keyboard focus, and role="document" on the inner
         container. Keyboard handling (Escape to close, focus trap, focus
         restoration) is wired up in the external JS (ltms-envios.js). -->
    <!-- VSHIP-003: Sección "Mis Envíos" — tracking por pedido + devoluciones -->
    <div class="ltms-view-header" style="margin:32px 0 16px;">
        <h3 style="margin:0;font-size:1.1rem;font-weight:700;color:#111827;">
            📦 <?php esc_html_e( 'Mis Envíos', 'ltms' ); ?>
        </h3>
        <p style="margin:4px 0 0;font-size:0.85rem;color:#6b7280;">
            <?php esc_html_e( 'Tracking de tus pedidos por carrier. Solicita devoluciones con el modelo de Mercado Libre.', 'ltms' ); ?>
        </p>
    </div>

    <div id="ltms-vship-container">
        <div id="ltms-vship-loading" style="text-align:center;padding:20px;color:#6b7280;">
            Cargando envíos...
        </div>
        <table class="wp-list-table widefat fixed striped" id="ltms-vship-table" style="display:none;">
            <thead>
                <tr>
                    <th style="width:60px;">Pedido</th>
                    <th style="width:80px;">Fecha</th>
                    <th>Cliente</th>
                    <th style="width:100px;">Carrier</th>
                    <th style="width:130px;">Guía</th>
                    <th style="width:110px;">Estado</th>
                    <th style="width:100px;">Costo envío</th>
                    <th style="width:120px;">Devolución</th>
                </tr>
            </thead>
            <tbody id="ltms-vship-tbody"></tbody>
        </table>
        <div id="ltms-vship-empty" style="display:none;text-align:center;padding:30px;color:#6b7280;">
            No tienes envíos generados todavía.
        </div>
    </div>

    <!-- Modal de devolución (VSHIP-002) -->
    <div id="ltms-vship-return-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.4);z-index:100000;align-items:center;justify-content:center;">
        <div style="background:#fff;padding:24px;border-radius:8px;max-width:450px;width:90%;max-height:80vh;overflow-y:auto;">
            <h4 style="margin:0 0 16px;">↩️ Solicitar devolución</h4>
            <input type="hidden" id="ltms-vship-return-order-id">
            <div style="margin-bottom:12px;">
                <label style="display:block;font-weight:600;margin-bottom:4px;">Motivo:</label>
                <select id="ltms-vship-return-reason" style="width:100%;padding:8px;border:1px solid #ddd;border-radius:4px;">
                    <option value="">— Selecciona —</option>
                </select>
            </div>
            <div style="margin-bottom:12px;">
                <label style="display:block;font-weight:600;margin-bottom:4px;">Detalle (opcional):</label>
                <input type="text" id="ltms-vship-return-motivo" style="width:100%;padding:8px;border:1px solid #ddd;border-radius:4px;" placeholder="Descripción adicional...">
            </div>
            <div id="ltms-vship-return-payer-hint" style="background:#e8f4fd;padding:8px;border-radius:4px;margin-bottom:12px;font-size:13px;color:#1a5276;display:none;"></div>
            <div style="display:flex;gap:8px;justify-content:flex-end;">
                <button type="button" id="ltms-vship-return-cancel" style="padding:8px 16px;border:1px solid #ddd;border-radius:4px;background:#f5f5f5;cursor:pointer;">Cancelar</button>
                <button type="button" id="ltms-vship-return-submit" style="padding:8px 16px;border:none;border-radius:4px;background:#d63638;color:#fff;cursor:pointer;">Procesar devolución</button>
            </div>
            <div id="ltms-vship-return-msg" style="margin-top:12px;padding:8px;border-radius:4px;display:none;"></div>
        </div>
    </div>

    <?php
// FASE2B P0 FIX (CSP): inline <script> moved to external assets/js/ltms-envios.js
wp_enqueue_script( 'ltms-envios', ltms_asset_url( 'js/ltms-envios' ), [ 'jquery' ], LTMS_VERSION, true );
?>
</div><!-- /.ltms-view-pad — AUD-07 FIX: this closing div was missing,
          causing all subsequent view sections (shipping-statement, redi,
          incidents, kitchen, ordenes-compra, bookings, marketing, security,
          donations, posgold, insurance, drivers, analytics) to be parsed
          as NESTED inside #ltms-view-envios in the DOM. Since envios has
          display:none, all those views were invisible even when their own
          display was set to block by loadView(). This is the root cause of
          the '9 vistas en blanco' bug from the session historial. -->
