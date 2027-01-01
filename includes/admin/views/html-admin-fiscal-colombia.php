<?php
/**
 * Vista: Admin Fiscal Colombia - Configuracion Fiscal
 *
 * @package LTMS
 * @version 2.0.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/* ── Guardar ─────────────────────────────────────────────────────── */
$notice = '';
if ( isset( $_POST['ltms_fiscal_co_save'] ) ) {
    check_admin_referer( 'ltms_fiscal_co' );

    $fields = [
        'ltms_co_decreto_ref'       => 'sanitize_text_field',
        'ltms_co_vigencia_desde'    => 'sanitize_text_field',
        'ltms_co_uvt'               => 'floatval',
        'ltms_co_sagrilaft_uvt'     => 'floatval',
        'ltms_co_iva_general'       => 'floatval',
        'ltms_co_iva_reducido'      => 'floatval',
        'ltms_co_rete_honorarios'   => 'floatval',
        'ltms_co_rete_servicios'    => 'floatval',
        'ltms_co_rete_compras'      => 'floatval',
        'ltms_co_rete_tech'         => 'floatval',
        'ltms_co_rete_umbral_compras' => 'floatval',
        'ltms_co_rete_umbral_servicios' => 'floatval',
        'ltms_co_rete_iva'          => 'floatval',
        'ltms_co_impoconsumo'       => 'floatval',
    ];

    $prev = [];
    foreach ( $fields as $key => $fn ) {
        $prev[ $key ] = get_option( $key );
    }

    foreach ( $fields as $key => $fn ) {
        $val = $fn( $_POST[ $key ] ?? '' ); // phpcs:ignore
        update_option( $key, $val );
    }

    // Historial
    global $wpdb;
    $hist_table = $wpdb->prefix . 'lt_tax_rates_history';
    $hist_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hist_table ) ); // phpcs:ignore
    if ( $hist_exists ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->insert( $hist_table, [
            'country'    => 'CO',
            'decreto'    => sanitize_text_field( $_POST['ltms_co_decreto_ref'] ?? '' ), // phpcs:ignore
            'changed_by' => get_current_user_id(),
            'snapshot'   => wp_json_encode( array_map( fn( $k ) => get_option( $k ), array_flip( $fields ) ) ),
            'created_at' => gmdate( 'Y-m-d H:i:s' ),
        ], [ '%s', '%s', '%d', '%s', '%s' ] );
    }

    $notice = __( 'Configuracion fiscal Colombia guardada correctamente.', 'ltms' );
}

/* ── Leer valores actuales ───────────────────────────────────────── */
$uvt              = (float) get_option( 'ltms_co_uvt',               52752 );
$sagrilaft_uvt    = (float) get_option( 'ltms_co_sagrilaft_uvt',     10000 );
$iva_gen          = (float) get_option( 'ltms_co_iva_general',       0.19  );
$iva_red          = (float) get_option( 'ltms_co_iva_reducido',      0.05  );
$rete_hon         = (float) get_option( 'ltms_co_rete_honorarios',   0.11  );
$rete_svc         = (float) get_option( 'ltms_co_rete_servicios',    0.04  );
$rete_cmp         = (float) get_option( 'ltms_co_rete_compras',      0.025 );
$rete_tech        = (float) get_option( 'ltms_co_rete_tech',         0.035 );
$umbral_cmp       = (float) get_option( 'ltms_co_rete_umbral_compras',   27 );
$umbral_svc       = (float) get_option( 'ltms_co_rete_umbral_servicios', 4  );
$rete_iva         = (float) get_option( 'ltms_co_rete_iva',          0.15  );
$impoconsumo      = (float) get_option( 'ltms_co_impoconsumo',       0.08  );
$decreto_ref      = get_option( 'ltms_co_decreto_ref',    '' );
$vigencia_desde   = get_option( 'ltms_co_vigencia_desde', '' );

$sagrilaft_cop    = number_format( $uvt * $sagrilaft_uvt, 0, ',', '.' );
$umbral_cmp_cop   = number_format( $uvt * $umbral_cmp,   0, ',', '.' );
$umbral_svc_cop   = number_format( $uvt * $umbral_svc,   0, ',', '.' );

$hist_url = admin_url( 'admin.php?page=ltms-fiscal-co&tab=history' );
?>
<div class="wrap ltms-admin-wrap">

    <div class="ltms-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <h1>🇨🇴 <?php esc_html_e( 'Configuracion Fiscal — Colombia', 'ltms' ); ?></h1>
        <a href="<?php echo esc_url( $hist_url ); ?>" class="ltms-btn ltms-btn-outline ltms-btn-sm">
            📋 <?php esc_html_e( 'Ver historial de cambios', 'ltms' ); ?>
        </a>
    </div>

    <p style="color:#6b7280;margin-bottom:20px;">
        <?php esc_html_e( 'Actualiza las tasas tributarias vigentes. Los cambios se registran en el historial con el decreto de referencia.', 'ltms' ); ?>
    </p>

    <?php if ( $notice ) : ?>
    <div class="notice notice-success is-dismissible" style="margin-bottom:20px;">
        <p><?php echo esc_html( $notice ); ?></p>
    </div>
    <?php endif; ?>

    <!-- Stats resumen -->
    <div class="ltms-stats-grid" style="margin-bottom:24px;">
        <div class="ltms-stat-card">
            <span class="ltms-stat-label">UVT <?php echo esc_html( gmdate( 'Y' ) ); ?></span>
            <span class="ltms-stat-value">$<?php echo esc_html( number_format( $uvt, 0, ',', '.' ) ); ?></span>
        </div>
        <div class="ltms-stat-card">
            <span class="ltms-stat-label">IVA General</span>
            <span class="ltms-stat-value"><?php echo esc_html( number_format( $iva_gen * 100, 0 ) ); ?>%</span>
        </div>
        <div class="ltms-stat-card">
            <span class="ltms-stat-label">ReteFuente Servicios</span>
            <span class="ltms-stat-value"><?php echo esc_html( number_format( $rete_svc * 100, 1 ) ); ?>%</span>
        </div>
        <div class="ltms-stat-card">
            <span class="ltms-stat-label">SAGRILAFT umbral</span>
            <span class="ltms-stat-value" style="font-size:1rem;">$<?php echo esc_html( $sagrilaft_cop ); ?></span>
        </div>
        <div class="ltms-stat-card">
            <span class="ltms-stat-label">ReteIVA</span>
            <span class="ltms-stat-value"><?php echo esc_html( number_format( $rete_iva * 100, 0 ) ); ?>%</span>
        </div>
    </div>

    <form method="post">
        <?php wp_nonce_field( 'ltms_fiscal_co' ); ?>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;">

            <!-- Columna izquierda -->
            <div>

                <!-- Decreto -->
                <div class="ltms-form-section" style="margin-bottom:20px;">
                    <h3 style="margin-top:0;">📄 <?php esc_html_e( 'Referencia del decreto', 'ltms' ); ?></h3>
                    <div class="ltms-form-field">
                        <label><?php esc_html_e( 'Decreto / Resolucion', 'ltms' ); ?></label>
                        <input type="text" name="ltms_co_decreto_ref"
                               value="<?php echo esc_attr( $decreto_ref ); ?>"
                               placeholder="<?php esc_attr_e( 'Ej: Decreto 2229/2024', 'ltms' ); ?>"
                               style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                    </div>
                    <div class="ltms-form-field" style="margin-top:12px;">
                        <label><?php esc_html_e( 'Vigencia desde', 'ltms' ); ?></label>
                        <input type="date" name="ltms_co_vigencia_desde"
                               value="<?php echo esc_attr( $vigencia_desde ); ?>"
                               style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                    </div>
                </div>

                <!-- UVT + SAGRILAFT -->
                <div class="ltms-form-section" style="margin-bottom:20px;">
                    <h3 style="margin-top:0;">💰 <?php esc_html_e( 'Unidad de Valor Tributario (UVT)', 'ltms' ); ?></h3>
                    <div class="ltms-form-field">
                        <label><?php esc_html_e( 'Valor UVT (COP)', 'ltms' ); ?></label>
                        <input type="number" name="ltms_co_uvt" step="1" min="0"
                               value="<?php echo esc_attr( $uvt ); ?>"
                               style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                        <span class="description">UVT 2026 = $52.752 (Resolucion DIAN 000187/2025)</span>
                    </div>
                    <div class="ltms-form-field" style="margin-top:12px;">
                        <label><?php esc_html_e( 'Umbral SAGRILAFT (# UVT)', 'ltms' ); ?></label>
                        <input type="number" name="ltms_co_sagrilaft_uvt" step="1" min="0"
                               value="<?php echo esc_attr( $sagrilaft_uvt ); ?>"
                               style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                        <span class="description">
                            <?php printf(
                                esc_html__( 'Retiros >= (UVT x este valor) = alerta SAGRILAFT. Actual: %s UVT = ~$%s COP', 'ltms' ),
                                number_format( $sagrilaft_uvt, 0 ),
                                $sagrilaft_cop
                            ); ?>
                        </span>
                    </div>
                </div>

                <!-- IVA -->
                <div class="ltms-form-section">
                    <h3 style="margin-top:0;">🧾 <?php esc_html_e( 'IVA', 'ltms' ); ?></h3>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'IVA General (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_iva_general" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $iva_gen ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description"><?php echo esc_html( number_format( $iva_gen * 100, 0 ) . '% = ' . $iva_gen ); ?></span>
                        </div>
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'IVA Reducido (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_iva_reducido" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $iva_red ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description"><?php echo esc_html( number_format( $iva_red * 100, 0 ) . '% = ' . $iva_red ); ?></span>
                        </div>
                    </div>
                </div>

            </div>

            <!-- Columna derecha -->
            <div>

                <!-- ReteFuente -->
                <div class="ltms-form-section" style="margin-bottom:20px;">
                    <h3 style="margin-top:0;">✂️ <?php esc_html_e( 'Retencion en la Fuente', 'ltms' ); ?></h3>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'Honorarios (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_rete_honorarios" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $rete_hon ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description"><?php echo esc_html( number_format( $rete_hon * 100, 1 ) . '% = ' . $rete_hon ); ?></span>
                        </div>
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'Servicios (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_rete_servicios" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $rete_svc ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description"><?php echo esc_html( number_format( $rete_svc * 100, 1 ) . '% = ' . $rete_svc ); ?></span>
                        </div>
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'Compras (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_rete_compras" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $rete_cmp ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description"><?php echo esc_html( number_format( $rete_cmp * 100, 1 ) . '% = ' . $rete_cmp ); ?></span>
                        </div>
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'Servicios tecnologicos (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_rete_tech" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $rete_tech ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description">
                                <?php echo esc_html( number_format( $rete_tech * 100, 1 ) . '% = ' . $rete_tech ); ?>
                                — <?php esc_html_e( 'Art. 365 ET (3.5% plataformas digitales)', 'ltms' ); ?>
                            </span>
                        </div>
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'Umbral compras (# UVT)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_rete_umbral_compras" step="0.001" min="0"
                                   value="<?php echo esc_attr( $umbral_cmp ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description">
                                UVT x <?php echo esc_html( $umbral_cmp ); ?> = ~$<?php echo esc_html( $umbral_cmp_cop ); ?> COP.
                                <?php esc_html_e( 'Default: 27 UVT', 'ltms' ); ?>
                            </span>
                        </div>
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'Umbral servicios (# UVT)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_rete_umbral_servicios" step="0.001" min="0"
                                   value="<?php echo esc_attr( $umbral_svc ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description">
                                UVT x <?php echo esc_html( $umbral_svc ); ?> = ~$<?php echo esc_html( $umbral_svc_cop ); ?> COP.
                                <?php esc_html_e( 'Default: 4 UVT', 'ltms' ); ?>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- ReteIVA + Impoconsumo -->
                <div class="ltms-form-section">
                    <h3 style="margin-top:0;">🔄 <?php esc_html_e( 'ReteIVA e Impoconsumo', 'ltms' ); ?></h3>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'ReteIVA (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_rete_iva" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $rete_iva ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description"><?php echo esc_html( number_format( $rete_iva * 100, 0 ) . '% del IVA = ' . $rete_iva ); ?></span>
                        </div>
                        <div class="ltms-form-field">
                            <label><?php esc_html_e( 'Impoconsumo (decimal)', 'ltms' ); ?></label>
                            <input type="number" name="ltms_co_impoconsumo" step="0.001" min="0" max="1"
                                   value="<?php echo esc_attr( $impoconsumo ); ?>"
                                   style="width:100%;padding:8px;border:1px solid #d1d5db;border-radius:6px;">
                            <span class="description"><?php echo esc_html( number_format( $impoconsumo * 100, 0 ) . '% = ' . $impoconsumo ); ?>
                                (<?php esc_html_e( 'restaurantes, bebidas, etc.', 'ltms' ); ?>)
                            </span>
                        </div>
                    </div>
                </div>

            </div>
        </div><!-- grid -->

        <div style="margin-top:24px;padding-top:16px;border-top:1px solid #e5e7eb;display:flex;gap:12px;align-items:center;">
            <button type="submit" name="ltms_fiscal_co_save" class="ltms-btn ltms-btn-primary">
                💾 <?php esc_html_e( 'Guardar configuracion fiscal Colombia', 'ltms' ); ?>
            </button>
            <a href="<?php echo esc_url( $hist_url ); ?>" style="font-size:13px;color:#6b7280;">
                📋 <?php esc_html_e( 'Ver historial de cambios — Colombia', 'ltms' ); ?> →
            </a>
        </div>

    </form>

    <!-- UI-COV-O FIX (UI-COVERAGE-AUDIT-001): credenciales de acceso en línea
         SAT/DIAN (NF-3, Art. 30-B CFF / ET 437-2) y certificados anuales de
         retención — handlers AJAX sin NINGÚN punto de entrada en la UI. -->
    <div class="ltms-form-section" style="margin-top:24px;border-top:1px solid #e5e7eb;padding-top:16px;">
        <h3 style="margin-top:0;">&#x1F511; <?php esc_html_e( 'Acceso en línea autoridades fiscales (SAT / DIAN)', 'ltms' ); ?></h3>
        <p style="font-size:0.85rem;color:#6b7280;">
            <?php esc_html_e( 'Genera credenciales Basic Auth para que la autoridad fiscal consulte los endpoints /wp-json/ltms/v1/fiscal/* (Art. 30-B CFF, ET 437-2). La contraseña se muestra UNA sola vez.', 'ltms' ); ?>
        </p>
        <p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <button type="button" id="ltms-fiscal-cred-dian" class="ltms-btn ltms-btn-primary ltms-btn-sm"
                    data-authority="DIAN" data-nonce="<?php echo esc_attr( wp_create_nonce( 'ltms_admin_nonce' ) ); ?>">
                + <?php esc_html_e( 'Generar credencial DIAN', 'ltms' ); ?>
            </button>
            <button type="button" id="ltms-fiscal-cred-sat" class="ltms-btn ltms-btn-outline ltms-btn-sm"
                    data-authority="SAT" data-nonce="<?php echo esc_attr( wp_create_nonce( 'ltms_admin_nonce' ) ); ?>">
                + <?php esc_html_e( 'Generar credencial SAT', 'ltms' ); ?>
            </button>
        </p>
        <div id="ltms-fiscal-cred-result" role="status" aria-live="polite" style="margin:8px 0;"></div>
        <table class="wp-list-table widefat striped" id="ltms-fiscal-cred-table">
            <thead><tr>
                <th><?php esc_html_e( 'Usuario', 'ltms' ); ?></th>
                <th><?php esc_html_e( 'Autoridad', 'ltms' ); ?></th>
                <th><?php esc_html_e( 'Accesos', 'ltms' ); ?></th>
                <th><?php esc_html_e( 'Último acceso', 'ltms' ); ?></th>
                <th><?php esc_html_e( 'Estado', 'ltms' ); ?></th>
                <th><?php esc_html_e( 'Acciones', 'ltms' ); ?></th>
            </tr></thead>
            <tbody><tr><td colspan="6"><?php esc_html_e( 'Cargando…', 'ltms' ); ?></td></tr></tbody>
        </table>
        <script>
        ( function() {
            var tableBody = document.querySelector( '#ltms-fiscal-cred-table tbody' );
            var resultBox = document.getElementById( 'ltms-fiscal-cred-result' );
            if ( ! tableBody ) { return; }
            function post( action, extra, cb ) {
                var body = new URLSearchParams();
                body.append( 'action', action );
                body.append( 'nonce', '<?php echo esc_js( wp_create_nonce( 'ltms_admin_nonce' ) ); ?>' );
                Object.keys( extra || {} ).forEach( function( k ) { body.append( k, extra[ k ] ); } );
                return fetch( ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function( r ) { return r.json(); } );
            }
            function esc( s ) {
                var d = document.createElement( 'div' ); d.textContent = ( s == null ? '' : String( s ) ); return d.innerHTML;
            }
            function loadList() {
                post( 'ltms_list_fiscal_credentials', {} ).then( function( r ) {
                    var rows = ( r && r.data && r.data.credentials ) || [];
                    if ( ! rows.length ) {
                        tableBody.innerHTML = '<tr><td colspan="6"><?php echo esc_js( __( 'Sin credenciales generadas.', 'ltms' ) ); ?></td></tr>';
                        return;
                    }
                    tableBody.innerHTML = rows.map( function( c ) {
                        return '<tr><td><code>' + esc( c.username ) + '</code></td>' +
                            '<td>' + esc( c.authority ) + '</td>' +
                            '<td>' + esc( c.access_count ) + '</td>' +
                            '<td>' + esc( c.last_access_at || '—' ) + '</td>' +
                            '<td>' + ( c.revoked_at ? '<?php echo esc_js( __( 'Revocada', 'ltms' ) ); ?>' : '<?php echo esc_js( __( 'Activa', 'ltms' ) ); ?>' ) + '</td>' +
                            '<td>' + ( c.revoked_at ? '' :
                                '<button type="button" class="button button-small ltms-fiscal-cred-revoke" data-cred-id="' + esc( c.id ) + '"><?php echo esc_js( __( 'Revocar', 'ltms' ) ); ?></button>' ) +
                            '</td></tr>';
                    } ).join( '' );
                } );
            }
            document.querySelectorAll( '#ltms-fiscal-cred-dian, #ltms-fiscal-cred-sat' ).forEach( function( btn ) {
                btn.addEventListener( 'click', function() {
                    if ( ! window.confirm( '<?php echo esc_js( __( '¿Generar una nueva credencial para la autoridad?', 'ltms' ) ); ?>' ) ) { return; }
                    btn.disabled = true;
                    post( 'ltms_generate_fiscal_credentials', { authority: btn.dataset.authority } ).then( function( r ) {
                        btn.disabled = false;
                        if ( r && r.success && r.data ) {
                            resultBox.innerHTML = '<div class="notice notice-success inline"><p>' +
                                '<?php echo esc_js( __( 'Credencial creada — usuario:', 'ltms' ) ); ?> <code>' + esc( r.data.username ) + '</code> ' +
                                '<?php echo esc_js( __( '— contraseña (copiar ahora, no se vuelve a mostrar):', 'ltms' ) ); ?> <code>' + esc( r.data.password ) + '</code></p></div>';
                            loadList();
                        } else {
                            resultBox.innerHTML = '<div class="notice notice-error inline"><p>' + ( ( r && r.data && r.data.message ) || 'Error' ) + '</p></div>';
                        }
                    } );
                } );
            } );
            tableBody.addEventListener( 'click', function( e ) {
                var btn = e.target.closest( '.ltms-fiscal-cred-revoke' );
                if ( ! btn ) { return; }
                if ( ! window.confirm( '<?php echo esc_js( __( '¿Revocar esta credencial? La autoridad perderá el acceso.', 'ltms' ) ); ?>' ) ) { return; }
                btn.disabled = true;
                post( 'ltms_revoke_fiscal_credentials', { cred_id: btn.dataset.credId } ).then( loadList );
            } );
            loadList();
        } )();
        </script>

        <h3 style="margin-top:24px;">&#x1F4C4; <?php esc_html_e( 'Certificados anuales de retención', 'ltms' ); ?></h3>
        <p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0;">
            <input type="number" id="ltms-wh-cert-year" value="<?php echo esc_attr( (int) current_time( 'Y' ) - 1 ); ?>"
                   min="2024" max="2100" style="width:90px;">
            <button type="button" id="ltms-wh-cert-generate" class="ltms-btn ltms-btn-outline ltms-btn-sm"
                    data-nonce="<?php echo esc_attr( wp_create_nonce( 'ltms_admin_nonce' ) ); ?>">
                <?php esc_html_e( 'Generar certificados del año', 'ltms' ); ?>
            </button>
            <input type="number" id="ltms-wh-cert-vendor" placeholder="<?php esc_attr_e( 'Vendor ID', 'ltms' ); ?>"
                   style="width:110px;">
            <button type="button" id="ltms-wh-cert-download" class="ltms-btn ltms-btn-outline ltms-btn-sm"
                    data-nonce="<?php echo esc_attr( wp_create_nonce( 'ltms_admin_nonce' ) ); ?>">
                <?php esc_html_e( 'Descargar cert de vendor', 'ltms' ); ?>
            </button>
        </p>
        <div id="ltms-wh-cert-result" role="status" aria-live="polite" style="margin-top:8px;font-size:0.85rem;"></div>
        <script>
        ( function() {
            var result = document.getElementById( 'ltms-wh-cert-result' );
            if ( ! result ) { return; }
            function post( action, extra, btn, cb ) {
                var body = new URLSearchParams();
                body.append( 'action', action );
                body.append( 'nonce', btn.dataset.nonce );
                Object.keys( extra || {} ).forEach( function( k ) { body.append( k, extra[ k ] ); } );
                btn.disabled = true;
                result.textContent = '<?php echo esc_js( __( 'Procesando…', 'ltms' ) ); ?>';
                fetch( ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' } )
                    .then( function( r ) { return r.json(); } )
                    .then( function( r ) { btn.disabled = false; cb( r ); } )
                    .catch( function() { btn.disabled = false; result.textContent = 'Error de red'; } );
            }
            var genBtn = document.getElementById( 'ltms-wh-cert-generate' );
            if ( genBtn ) {
                genBtn.addEventListener( 'click', function() {
                    var year = ( document.getElementById( 'ltms-wh-cert-year' ) || {} ).value || '0';
                    post( 'ltms_generate_withholding_cert', { year: year }, genBtn, function( r ) {
                        if ( r && r.success ) {
                            result.textContent = '<?php echo esc_js( __( 'Certificados generados para el año', 'ltms' ) ); ?> ' + year + '.';
                        } else {
                            result.textContent = '<?php echo esc_js( __( 'Error:', 'ltms' ) ); ?> ' + ( ( r && r.data && r.data.message ) || ( r && r.data ) || '' );
                        }
                    } );
                } );
            }
            var dlBtn = document.getElementById( 'ltms-wh-cert-download' );
            if ( dlBtn ) {
                dlBtn.addEventListener( 'click', function() {
                    var year  = ( document.getElementById( 'ltms-wh-cert-year' ) || {} ).value || '0';
                    var vid   = ( document.getElementById( 'ltms-wh-cert-vendor' ) || {} ).value || '0';
                    post( 'ltms_download_withholding_cert', { vendor_id: vid, year: year }, dlBtn, function( r ) {
                        if ( r && r.success && r.data && r.data.certificate ) {
                            var blob = new Blob( [ JSON.stringify( r.data.certificate, null, 2 ) ], { type: 'application/json' } );
                            var a = document.createElement( 'a' );
                            a.href = URL.createObjectURL( blob );
                            a.download = 'cert-retencion-vendor-' + vid + '-' + year + '.json';
                            a.click();
                            result.textContent = '<?php echo esc_js( __( 'Certificado descargado.', 'ltms' ) ); ?>';
                        } else {
                            result.textContent = '<?php echo esc_js( __( 'Error:', 'ltms' ) ); ?> ' + ( ( r && r.data && r.data.message ) || ( r && r.data ) || '' );
                        }
                    } );
                } );
            }
        } )();
        </script>
    </div>

</div>
