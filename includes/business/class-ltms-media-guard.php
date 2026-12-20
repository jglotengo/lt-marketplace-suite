<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Class LTMS_Media_Guard
 * Handles secure file storage in Backblaze B2 for KYC and private documents.
 * Routes /ltms-vault/* requests through access control.
 */
class LTMS_Media_Guard {

    use LTMS_Logger_Aware;

    public static function init(): void {
        add_action( 'init', [ __CLASS__, 'add_rewrite_rules' ] );
        add_action( 'template_redirect', [ __CLASS__, 'intercept_vault_request' ] );
        add_action( 'wp_ajax_ltms_upload_kyc_document', [ __CLASS__, 'handle_kyc_upload_ajax' ] );
        add_action( 'wp_ajax_nopriv_ltms_upload_kyc_document', function() {
            wp_send_json_error( __( 'Debes iniciar sesión para subir documentos.', 'ltms' ), 401 );
        } );
    }

    public static function add_rewrite_rules(): void {
        // Supports paths like ltms-vault/kyc/168/UUID.pdf (entity=kyc, key=168/UUID.pdf)
        add_rewrite_rule(
            '^ltms-vault/([^/]+)/(.+?)/?$',
            'index.php?ltms_vault_entity=$matches[1]&ltms_vault_key=$matches[2]',
            'top'
        );
        add_rewrite_tag( '%ltms_vault_entity%', '([^/]+)' );
        add_rewrite_tag( '%ltms_vault_key%', '(.+)' );
    }

    public static function intercept_vault_request(): void {
        $entity = get_query_var( 'ltms_vault_entity' );
        $key    = get_query_var( 'ltms_vault_key' );

        if ( ! $entity || ! $key ) {
            return;
        }

        // Reconstruct full B2 key: entity/key (e.g. kyc/168/uuid.pdf)
        $b2_key = $entity . '/' . $key;

        // Authenticate the request
        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            wp_die( esc_html__( 'Acceso denegado. Debes iniciar sesión.', 'ltms' ), 403 );
        }

        // Validate access using full B2 key
        if ( ! self::validate_access( $user_id, $entity, $b2_key ) ) {
            LTMS_Core_Logger::warning( 'VAULT_ACCESS_DENIED', sprintf( 'User #%d denied access to vault: %s/%s', $user_id, $entity, $key ) );
            wp_die( esc_html__( 'No tienes permiso para acceder a este archivo.', 'ltms' ), 403 );
        }

        // Generate signed URL and redirect
        try {
            $b2     = LTMS_Api_Factory::get( 'backblaze' );
            $bucket = LTMS_Core_Config::get( 'ltms_backblaze_private_bucket', '' )
                ?: LTMS_Core_Config::get( 'ltms_backblaze_bucket_name', 'lotengo-kyc-docs' );
            $signed_url_ttl = (int) LTMS_Core_Config::get( 'ltms_vault_signed_url_ttl_seconds', 300 );
            $url    = $b2->get_signed_url( $bucket, sanitize_text_field( $b2_key ), $signed_url_ttl );

            // L-2: Registro de acceso a documentos sensibles (trazabilidad Habeas Data)
            LTMS_Core_Logger::info( 'VAULT_ACCESS_GRANTED', sprintf(
                'User #%d accessed vault document: %s/%s — IP: %s — UA: %s',
                $user_id,
                $entity,
                $key,
                sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' ), // phpcs:ignore
                sanitize_text_field( substr( $_SERVER['HTTP_USER_AGENT'] ?? '', 0, 100 ) ) // phpcs:ignore
            ) );

            // SEC-13 FIX (v2.9.25): usar wp_safe_redirect para prevenir open redirect.
            wp_safe_redirect( esc_url_raw( $url ) );
            exit;
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error( 'VAULT_SIGNED_URL_FAILED', $e->getMessage() );
            wp_die( esc_html__( 'Error al acceder al archivo. Por favor intenta de nuevo.', 'ltms' ), 500 );
        }
    }

    public static function handle_kyc_upload_ajax(): void {
        check_ajax_referer( 'ltms_dashboard_nonce', 'nonce' );

        // M-119: el JS envía 'kyc_doc' — ajustar para aceptar ambos nombres
        $file_key = 'kyc_doc';
        if ( ! isset( $_FILES[ $file_key ] ) ) {
            $file_key = 'ltms_kyc_file'; // retrocompatibilidad
        }
        if ( ! isset( $_FILES[ $file_key ] ) ) {
            wp_send_json_error( __( 'No se recibió ningún archivo.', 'ltms' ) );
        }

        $upload_data = $_FILES[ $file_key ]; // phpcs:ignore
        $result      = self::handle_kyc_upload( $upload_data );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }

        wp_send_json_success( $result );
    }

    /**
     * Handles a KYC file upload: validates, stores in B2, records in lt_media_files.
     *
     * @param array $upload_data $_FILES array entry.
     * @return array|WP_Error
     */
    public static function handle_kyc_upload( array $upload_data ) {
        $vendor_id = get_current_user_id();
        if ( ! $vendor_id ) {
            return new \WP_Error( 'not_logged_in', __( 'Debes iniciar sesión.', 'ltms' ) );
        }

        $allowed_types_cfg = LTMS_Core_Config::get( 'ltms_kyc_allowed_mime_types', 'image/jpeg,image/png,application/pdf' );
        $allowed_types     = array_map( 'trim', explode( ',', (string) $allowed_types_cfg ) );
        $max_size_mb       = (float) LTMS_Core_Config::get( 'ltms_kyc_max_file_size_mb', 10 );
        $max_size          = (int) ( $max_size_mb * 1024 * 1024 );

        $file = $upload_data;

        if ( ! isset( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
            return new \WP_Error( 'invalid_upload', __( 'Archivo inválido.', 'ltms' ) );
        }

        // SEC-H1: Use finfo (available PHP 5.3+) rather than deprecated mime_content_type().
        // finfo reads actual file magic bytes; we also cross-check the browser-supplied
        // extension via wp_check_filetype() to catch polyglot files (e.g. PHP+PDF magic).
        $finfo = new \finfo( FILEINFO_MIME_TYPE );
        $mime  = $finfo->file( $file['tmp_name'] );

        if ( false === $mime || ! in_array( $mime, $allowed_types, true ) ) {
            return new \WP_Error( 'invalid_type', __( 'Solo se permiten imágenes JPEG, PNG y PDF.', 'ltms' ) );
        }

        // Cross-check declared extension vs detected MIME to catch polyglot uploads.
        $ext_check    = wp_check_filetype( $file['name'] );
        $allowed_exts = [ 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf' ];
        if (
            ! empty( $ext_check['ext'] ) &&
            isset( $allowed_exts[ $ext_check['ext'] ] ) &&
            $allowed_exts[ $ext_check['ext'] ] !== $mime
        ) {
            return new \WP_Error( 'mime_mismatch', __( 'El tipo de archivo no coincide con su extensión.', 'ltms' ) );
        }

        if ( $file['size'] > $max_size ) {
            return new \WP_Error( 'file_too_large', __( 'El archivo no puede superar 10 MB.', 'ltms' ) );
        }

        // Generate unique key
        $ext     = pathinfo( sanitize_file_name( $file['name'] ), PATHINFO_EXTENSION );
        $key     = sprintf( 'kyc/%d/%s.%s', $vendor_id, wp_generate_uuid4(), strtolower( $ext ) );
        $tmp_path = $file['tmp_name'];
        $content  = file_get_contents( $tmp_path ); // phpcs:ignore
        $hash    = hash( 'sha256', $content );
        $bucket  = LTMS_Core_Config::get( 'ltms_backblaze_private_bucket', '' )
            ?: LTMS_Core_Config::get( 'ltms_backblaze_bucket_name', 'lotengo-kyc-docs' );

        // v2.9.282 FIX: fallback local si Backblaze B2 no está configurado o falla.
        // Antes, si B2 fallaba, el vendor no podía subir documentos KYC en absoluto.
        // Ahora: intentar B2 primero, si falla guardar localmente en wp-content/uploads/ltms-kyc/
        $b2_success = false;
        $result     = null;

        try {
            $b2     = LTMS_Api_Factory::get( 'backblaze' );
            $result = $b2->upload_file( $bucket, $key, $content, $mime, [
                'vendor_id'     => (string) $vendor_id,
                'original_name' => sanitize_file_name( $file['name'] ),
                'file_hash'     => $hash,
            ] );
            $b2_success = true;
        } catch ( \Throwable $e ) {
            LTMS_Core_Logger::error( 'KYC_UPLOAD_B2_FAILED', $e->getMessage() );
            // Fallback: guardar localmente
            $upload_dir = wp_upload_dir();
            $local_dir  = $upload_dir['basedir'] . '/ltms-kyc/kyc/' . $vendor_id;
            if ( ! is_dir( $local_dir ) ) {
                wp_mkdir_p( $local_dir );
            }
            $local_file = $local_dir . '/' . basename( $key );
            $saved      = file_put_contents( $local_file, $content );

            if ( false === $saved ) {
                return new \WP_Error( 'upload_failed', __( 'Error al guardar el archivo. Verifica permisos del servidor.', 'ltms' ) );
            }

            // .htaccess para bloquear acceso directo a documentos KYC.
            // MG-002 (AUDIT-MEDIA-B2-E2E-2026-12-19): NOTA — este control solo es
            // efectivo en Apache. En nginx (SiteGround) el .htaccess se ignora; la
            // protección real del fallback local es la UUID v4 del key (no
            // adivinable) + que la ruta solo se expone al propio vendor. Si se
            // requiere bloqueo duro en nginx, añadir location ^~ /wp-content/
            // uploads/ltms-kyc/ { deny all; } en la config del servidor.
            $htaccess = $upload_dir['basedir'] . '/ltms-kyc/.htaccess';
            if ( ! file_exists( $htaccess ) ) {
                file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
            }

            LTMS_Core_Logger::info( 'KYC_UPLOAD_LOCAL_FALLBACK', sprintf( 'Vendor #%d saved KYC locally: %s', $vendor_id, $local_file ) );
            $result    = [ 'fileId' => 'local:' . $key ];
            $b2_success = false;
        }

        // FIX-3: limpiar archivo temporal del servidor una vez subido a B2
        if ( isset( $tmp_path ) && file_exists( $tmp_path ) ) {
            @unlink( $tmp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
        }

        // Record in lt_media_files
        // MG-001 (AUDIT-MEDIA-B2-E2E-2026-12-19): el resultado del INSERT se
        // verifica. Sin registro en lt_media_files, validate_access() no
        // encuentra la fila y el VENDOR queda bloqueado de su propio documento
        // vía vault (el proxy admin sí funciona porque se liga a
        // lt_vendor_kyc). El archivo en B2 no se pierde (la key se devuelve al
        // caller y queda en lt_vendor_kyc al submit), pero el fallo debe ser
        // visible para reconciliación.
        global $wpdb;
        $table = $wpdb->prefix . 'lt_media_files';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $media_inserted = $wpdb->insert( $table, [
            'file_key'      => $key,
            'bucket'        => $bucket,
            'original_name' => sanitize_file_name( $file['name'] ),
            'mime_type'     => $mime,
            'file_size'     => (int) $file['size'],
            'file_hash'     => $hash,
            'entity_type'   => 'kyc',
            'entity_id'     => $vendor_id,
            'is_private'    => 1,
            'uploader_id'   => $vendor_id,
            'b2_file_id'    => $result['fileId'] ?? '',
            'created_at'    => LTMS_Utils::now_utc(),
        ], [ '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ] );

        if ( false === $media_inserted ) {
            LTMS_Core_Logger::critical(
                'KYC_UPLOAD_MEDIA_RECORD_FAILED',
                sprintf(
                    'Vendor #%d: archivo KYC subido (%s) pero el registro en lt_media_files falló: %s. El vendor NO podrá ver su documento vía vault hasta reconciliación manual (INSERT INTO %slt_media_files con file_key=\'%s\').',
                    $vendor_id,
                    $key,
                    $wpdb->last_error ?: '(unknown DB error)',
                    $wpdb->prefix,
                    $key
                ),
                [ 'vendor_id' => $vendor_id, 'file_key' => $key, 'b2_uploaded' => $b2_success ]
            );
        }

        LTMS_Core_Logger::info( 'KYC_UPLOAD_SUCCESS', sprintf( 'Vendor #%d uploaded KYC: %s', $vendor_id, $key ) );

        // M-119: devolver file_path (alias de vault_url) para compatibilidad con el JS del frontend
        // Key format: kyc/{vendor_id}/{uuid}.ext — build vault URL preserving slashes
        $vault_url = site_url( 'ltms-vault/' . $key );
        return [
            'file_id'   => (int) $wpdb->insert_id,
            'file_key'  => $key,
            'file_path' => $vault_url,   // alias para el JS (usa r.data.file_path)
            'vault_url' => $vault_url,
        ];
    }

    /**
     * Validates whether a user can access a vault file.
     *
     * @param int    $user_id     User ID.
     * @param string $entity_type Entity type (e.g. 'kyc').
     * @param string $entity_key  File key or encoded key.
     * @return bool
     */
    public static function validate_access( int $user_id, string $entity_type, string $entity_key ): bool {
        // Admins with KYC capability can access all
        if ( current_user_can( 'ltms_manage_kyc' ) ) {
            return true;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_media_files';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, entity_type, entity_id, uploader_id FROM `{$table}` WHERE file_key = %s LIMIT 1",
            sanitize_text_field( $entity_key )
        ) );

        if ( ! $row ) {
            return false;
        }

        // Uploader always has access
        if ( (int) $row->uploader_id === $user_id ) {
            return true;
        }

        // For KYC: vendor can only see their own documents
        if ( $row->entity_type === 'kyc' && (int) $row->entity_id === $user_id ) {
            return true;
        }

        return false;
    }
}
