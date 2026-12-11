<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * LTMS_Fiscal_Exporter — Exportador CSV Art. 30-B CFF / E.T. 437-2 CO
 * Clase separada para evitar conflicto con autoloader OPcache.
 */
class LTMS_Fiscal_Exporter {

    public static function generate_csv( array $args ): array {
        global $wpdb;

        // AUDIT-ADMIN-003-001 FIX (Ciclo 2 P1): capability check defensivo
        // en el método público. Antes, generate_csv() delegaba la
        // autorización al caller (el wrapper auditor-panel.php:108 sí
        // hace check_ajax_referer + current_user_can('ltms_export_reports'
        // || manage_options')), pero cualquier caller futuro (addon,
        // otro handler AJAX) que invoque generate_csv() con $args crafted
        // podría generar el CSV sin auth. Defense-in-depth: validar aquí
        // también. Sin Reports, CSV no se escribe en disco.
        // NOTA: TESTS UNIT_ONLY deben stubear `current_user_can` (ver
        // FiscalExporterCsvInjectionTest setUp añade stub), o saltarse
        // este test. En producción WP siempre define la función.
        if ( ! current_user_can( 'ltms_export_reports' ) && ! current_user_can( 'manage_options' ) ) {
            return [ 'error' => __( 'Permisos insuficientes para exportar reporte fiscal.', 'ltms' ) ];
        }

        $date_from = $args['date_from'] ?? '2000-01-01';
        $date_to   = $args['date_to']   ?? date('Y-m-d');
        $country   = $args['country']   ?? '';
        // AUDIT-ADMIN-003-002 FIX (Ciclo 2 P1): `absint` en vez de `intval`
        // para forzar no-negativo + LIMIT como placeholder. Antes, $limit
        // se interpolaba directo en el SQL string ("LIMIT $limit"), y
        // aunque `intval` lo hacía safe (siempre un integer), un refactor
        // que quitara el `intval` abría SQLi. Cambiar a placeholder `%d`
        // + `absint` cierra el riesgo futuro (WordPress Coding Standards
        // WordPress.DB.PreparedSQL.NotPrepared).
        $limit     = absint( $args['limit'] ?? 500 );
        if ( $limit === 0 ) {
            $limit = 500; // Default seguro si absint(0) o negativo.
        }

        // POST-01 FIX (2026-11-27): excluir comisiones reversadas por reembolso —
        // el export fiscal Art. 30-B CFF / E.T. 437-2 no debe contarlas como ingreso.
        // TRIB-E2E-2026-12-09-04 FIX: solo operaciones liquidadas; las filas
        // provisionales del checkout y las reversadas no son ingreso vigente.
        $where  = "WHERE c.status IN ('paid','approved') AND c.created_at BETWEEN %s AND %s";
        $params = [ $date_from . ' 00:00:00', $date_to . ' 23:59:59' ];
        if ( $country ) { $where .= " AND c.country_code = %s"; $params[] = $country; }
        // AUDIT-ADMIN-003-002 FIX (cont.): $limit como placeholder en $params.
        $params[] = $limit;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT c.*,
                        u.user_email   AS vendor_email,
                        u.display_name AS vendor_name,
                        um_rfc.meta_value   AS vendor_rfc,
                        um_curp.meta_value  AS vendor_curp,
                        um_dom.meta_value   AS vendor_domicilio,
                        um_pais.meta_value  AS vendor_pais,
                        um_banco.meta_value AS vendor_banco,
                        um_clabe.meta_value AS vendor_clabe
                 FROM {$wpdb->prefix}lt_commissions c
                 LEFT JOIN {$wpdb->users} u           ON u.ID             = c.vendor_id
                 LEFT JOIN {$wpdb->usermeta} um_rfc   ON um_rfc.user_id   = c.vendor_id AND um_rfc.meta_key   = 'ltms_vendor_rfc'
                 LEFT JOIN {$wpdb->usermeta} um_curp  ON um_curp.user_id  = c.vendor_id AND um_curp.meta_key  = 'ltms_vendor_curp'
                 LEFT JOIN {$wpdb->usermeta} um_dom   ON um_dom.user_id   = c.vendor_id AND um_dom.meta_key   = 'ltms_vendor_domicilio'
                 LEFT JOIN {$wpdb->usermeta} um_pais  ON um_pais.user_id  = c.vendor_id AND um_pais.meta_key  = 'ltms_vendor_pais'
                 LEFT JOIN {$wpdb->usermeta} um_banco ON um_banco.user_id = c.vendor_id AND um_banco.meta_key = 'ltms_vendor_banco'
                 LEFT JOIN {$wpdb->usermeta} um_clabe ON um_clabe.user_id = c.vendor_id AND um_clabe.meta_key = 'ltms_vendor_clabe'
                 $where ORDER BY c.id DESC LIMIT %d",
                ...$params
            ),
            ARRAY_A
        );

        if ( empty( $rows ) ) return [ 'error' => 'Sin datos en el período' ];

        $upload   = wp_upload_dir();
        $date_tag = sanitize_file_name( $date_from . '_' . $date_to );
        $file     = $upload['basedir'] . '/ltms-fiscal-30b-' . $date_tag . '-' . time() . '.csv';
        $fp       = fopen( $file, 'w' );

        fwrite( $fp, "\xEF\xBB\xBF" );

        // AUDIT-PANEL-CSV-001: proteccion CSV formula injection para fputcsv.
        // fputcsv escapa comillas dobles (RFC 4180) pero NO previene formula
        // injection: un valor que empiece con = + - @ \t \r se interpreta como
        // formula al abrir en Excel/Sheets. Los datos fiscales exportados
        // (RFC, CURP, domicilio fiscal, CLABE, banco) provienen de user-meta
        // alcanzable via registro de vendor, asi que un vendor malicioso podria
        // inyectar '=cmd|/c calc!A1' en su RFC/CURP y ejecutar comandos al abrir
        // el reporte fiscal Art. 30-B CFF / E.T. 437-2 CO en Excel.
        $csv_field = static function ( $v ): string {
            $v = (string) ( $v ?? '' );
            if ( '' !== $v && in_array( $v[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
                $v = "'" . $v;
            }
            return $v;
        };

        $plataforma = get_bloginfo('url');
        $generado   = current_time('Y-m-d H:i:s');
        $usuario    = wp_get_current_user()->display_name ?: 'sistema';

        fputcsv( $fp, [ '# LTMS — Reporte Fiscal Art. 30-B CFF / E.T. Art. 437-2 CO' ] );
        fputcsv( $fp, [ '# Plataforma:', $plataforma ] );
        fputcsv( $fp, [ '# Período:', $date_from, $date_to ] );
        fputcsv( $fp, [ '# País filtro:', $country ?: 'Todos (MX + CO)' ] );
        fputcsv( $fp, [ '# Norma MX:', 'Regla 12.2.10 RMF 2025 — Art. 30-B CFF — Ficha 168/CFF' ] );
        fputcsv( $fp, [ '# Norma CO:', 'E.T. Art. 437-2 — SAGRILAFT Res. 314/2021 — SARLAFT Res. 140/2023 SFC' ] );
        fputcsv( $fp, [ '# Formato numérico:', 'Punto decimal, sin separador de miles (CFDI 4.0 Anexo 20 / DIAN Res. 000042)' ] );
        fputcsv( $fp, [ '# Generado:', $generado, 'por', $usuario ] );
        fputcsv( $fp, [] );

        fputcsv( $fp, [ '### FRACCIÓN I — Servicios / Operaciones (Art. 30-B CFF inciso I / E.T. 437-2)' ] );
        fputcsv( $fp, [ 'FRAC','ID_TRANSACCION','ID_ORDEN','PAIS','FECHA_OPERACION',
            'a) TIPO_SERVICIO_U_OPERACION','b) RFC_CLIENTE',
            'c) PRECIO_SIN_IVA','d) IVA_TRASLADADO','e) PRECIO_FINAL_CON_IVA',
            'f) FOLIO_CFDI_UUID','g) METODO_PAGO_ADQUIRIENTE','VENDOR_ID' ] );

        foreach ( $rows as $r ) {
            $gross     = (float) $r['gross_amount'];
            $iva_trasl = (float) $r['iva_amount'];
            // TRIB-E2E-2026-12-09-05 FIX: Order Split persiste gross_amount
            // desde WC_Order_Item::get_total() (base SIN IVA). No restar el IVA
            // otra vez; el total final es base + impuesto, igual que dashboard.
            $sin_iva   = $gross;
            $con_iva   = $gross + $iva_trasl;
            fputcsv( $fp, [ 'I', $csv_field( $r['id'] ), $csv_field( $r['order_id'] ), $csv_field( $r['country_code'] ), $csv_field( $r['created_at'] ),
                $csv_field( $r['service_type'] ?: '' ), $csv_field( $r['rfc_cliente'] ?: '' ),
                number_format($sin_iva,2,'.',''),(number_format($iva_trasl,2,'.','')),
                number_format($con_iva,2,'.',''),($csv_field( $r['cfdi_folio'] ?: '' )),
                $csv_field( $r['payment_method_buyer'] ?: '' ), $csv_field( $r['vendor_id'] ) ] );
        }

        fputcsv( $fp, [] );
        fputcsv( $fp, [ '### FRACCIÓN II — Vendedores / Intermediados (Art. 30-B CFF inciso II / E.T. 437-2)' ] );
        fputcsv( $fp, [ 'FRAC','VENDOR_ID','EMAIL','a) NOMBRE_RAZON_SOCIAL','b) RFC_NIF_FISCAL',
            'c) CURP_PF_MX','d) DOMICILIO_FISCAL_RESIDENCIA','d) PAIS_RESIDENCIA',
            'e) INSTITUCION_FINANCIERA','e) CLABE_CUENTA_BANCARIA',
            'f-i) MONTO_ISR','f-ii) MONTO_IVA','f-iii) MONTO_IEPS',
            'f-iv-a) METODO_PAGO_ADQUIRIENTE','f-iv-b) METODO_PAGO_OFERENTE','f-iv-c) METODO_PAGO_PLATAFORMA',
            'f-v) ISR_RETENIDO','f-vi) IVA_RETENIDO','f-vii) IEPS_RETENIDO',
            'g) HOSPEDAJE_OPS','g) HOSPEDAJE_DIRECCION_INMUEBLE',
            'h) IMPORTACION_OPS','h) ARANCELES_MONTO',
            'TOTAL_OPERACIONES','PRIMERA_OPERACION','ULTIMA_OPERACION' ] );

        $vendors = [];
        foreach ( $rows as $r ) {
            $vid = $r['vendor_id'];
            if ( ! isset( $vendors[$vid] ) ) {
                $vendors[$vid] = [ 'vendor_id'=>$vid, 'email'=>$r['vendor_email']?:'',
                    'nombre'=>$r['vendor_name']?:'', 'rfc'=>$r['vendor_rfc']?:'',
                    'curp'=>$r['vendor_curp']?:'', 'domicilio'=>$r['vendor_domicilio']?:'',
                    'pais'=>$r['vendor_pais']?:$r['country_code'],
                    'banco'=>$r['vendor_banco']?:'', 'clabe'=>$r['vendor_clabe']?:'',
                    'isr'=>0.0,'iva'=>0.0,'ieps'=>0.0,
                    'isr_ret'=>0.0,'iva_ret'=>0.0,'ieps_ret'=>0.0,
                    'pm_a'=>[],'pm_o'=>[],'pm_p'=>[],
                    'hosp_ops'=>0,'hosp_dir'=>'','imp_ops'=>0,'aranceles'=>0.0,
                    'total'=>0,'primera'=>$r['created_at'],'ultima'=>$r['created_at'] ];
            }
            $v = &$vendors[$vid];
            $v['isr']     += (float)$r['isr_amount'];
            $v['iva']     += (float)$r['iva_amount'];
            $v['ieps']    += (float)$r['ieps_amount'];
            $v['isr_ret'] += (float)$r['isr_amount'];
            // TRIB-E2E-2026-12-09-06 FIX: reteiva_amount es la columna
            // canónica del engine; iva_retenido queda como fallback histórico.
            $reteiva   = (float) ( $r['reteiva_amount'] ?? 0.0 );
            $v['iva_ret'] += $reteiva !== 0.0 ? $reteiva : (float) ( $r['iva_retenido'] ?? 0.0 );
            $v['ieps_ret']+= (float)$r['ieps_retenido'];
            if($r['payment_method_buyer'])    $v['pm_a'][]=$r['payment_method_buyer'];
            if($r['payment_method_vendor'])   $v['pm_o'][]=$r['payment_method_vendor'];
            if($r['payment_method_platform']) $v['pm_p'][]=$r['payment_method_platform'];
            if($r['service_type']==='hospedaje'){ $v['hosp_ops']++; $v['hosp_dir']=$r['metadata']??''; }
            if ( ( $r['type'] ?? 'commission' ) !== 'refund_adjustment' ) {
                $v['total']++;
            }
            if($r['created_at']<$v['primera']) $v['primera']=$r['created_at'];
            if($r['created_at']>$v['ultima'])  $v['ultima']=$r['created_at'];
            unset($v);
        }

        foreach ( $vendors as $v ) {
            fputcsv( $fp, [ 'II',$csv_field( $v['vendor_id'] ),$csv_field( $v['email'] ),$csv_field( $v['nombre'] ),$csv_field( $v['rfc'] ),$csv_field( $v['curp'] ),
                $csv_field( $v['domicilio'] ),$csv_field( $v['pais'] ),$csv_field( $v['banco'] ),$csv_field( $v['clabe'] ),
                number_format($v['isr'],2,'.',''),(number_format($v['iva'],2,'.','')),
                number_format($v['ieps'],2,'.',''),($csv_field( implode('|',array_unique($v['pm_a'])) )),
                $csv_field( implode('|',array_unique($v['pm_o'])) ),($csv_field( implode('|',array_unique($v['pm_p'])) )),
                number_format($v['isr_ret'],2,'.',''),(number_format($v['iva_ret'],2,'.','')),
                number_format($v['ieps_ret'],2,'.',''),(($v['hosp_ops'])),
                $csv_field( $v['hosp_dir'] ),$v['imp_ops'],(number_format($v['aranceles'],2,'.','')),
                $v['total'],$csv_field( $v['primera'] ),$csv_field( $v['ultima'] ) ] );
        }

        fputcsv( $fp, [] );
        $umbral     = 470650000;
        $alto_valor = array_filter( $rows, fn($r) => (float)$r['gross_amount'] >= $umbral );
        fputcsv( $fp, [ '### SAGRILAFT / SARLAFT — Retiros alto valor (Res. 314/2021 CO · Umbral 470,650,000 COP)' ] );
        if ( empty($alto_valor) ) {
            fputcsv( $fp, [ '# Sin retiros de alto valor en el período.' ] );
        } else {
            fputcsv( $fp, [ 'ID','VENDOR_ID','MONTO','FECHA' ] );
            foreach ( $alto_valor as $r ) fputcsv( $fp, [$csv_field( $r['id'] ), $csv_field( $r['vendor_id'] ), $csv_field( $r['gross_amount'] ), $csv_field( $r['created_at'] )] );
        }

        fclose( $fp );
        return [ 'file' => $file, 'rows' => count( array_filter( $rows, static fn( array $r ): bool => ( $r['type'] ?? 'commission' ) !== 'refund_adjustment' ) ) ];
    }
}
