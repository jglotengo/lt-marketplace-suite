<?php
/**
 * Configuración B2B de 99Envíos para la cuenta única de Lo Tengo.
 *
 * 99ENVIOS-B2B-SUBCLIENTS-2026-12-12.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$environment = (string) LTMS_Core_Config::get( 'ltms_99envios_environment', 'sandbox' );
$has_api_key = (string) LTMS_Core_Config::get( 'ltms_99envios_api_key', '' ) !== '';
$has_secret  = (string) LTMS_Core_Config::get( 'ltms_99envios_hmac_secret', '' ) !== '';
?>
<div class="ltms-settings-section">
    <h2><?php esc_html_e( '99Envíos — cuenta B2B de Lo Tengo', 'ltms' ); ?></h2>
    <p class="description">
        <?php esc_html_e( 'Lo Tengo centraliza el pago logístico y lo descuenta de la billetera de cada vendedor. El backend crea un sub-cliente y una API key por tienda; todas las peticiones comparten el Secret HMAC del comercio.', 'ltms' ); ?>
    </p>
    <table class="form-table" role="presentation"><tbody>
        <tr>
            <th scope="row"><?php esc_html_e( 'Habilitar 99Envíos', 'ltms' ); ?></th>
            <td>
                <input type="checkbox" id="ltms_99envios_enabled" name="ltms_99envios_enabled" value="yes" <?php checked( LTMS_Core_Config::get( 'ltms_99envios_enabled', 'no' ), 'yes' ); ?>>
                <label for="ltms_99envios_enabled"><?php esc_html_e( 'Permitir cotizaciones para vendedores aprovisionados', 'ltms' ); ?></label>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="ltms_99envios_environment"><?php esc_html_e( 'Entorno', 'ltms' ); ?></label></th>
            <td>
                <select id="ltms_99envios_environment" name="ltms_99envios_environment">
                    <option value="sandbox" <?php selected( $environment, 'sandbox' ); ?>><?php esc_html_e( 'Sandbox', 'ltms' ); ?></option>
                    <option value="production" <?php selected( $environment, 'production' ); ?>><?php esc_html_e( 'Producción', 'ltms' ); ?></option>
                </select>
                <p class="description"><?php esc_html_e( 'Sandbox simula respuestas y no persiste sub-clientes, keys, guías ni cargos reales.', 'ltms' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="ltms_99envios_api_key"><?php esc_html_e( 'API Key de comercio', 'ltms' ); ?></label></th>
            <td>
                <input type="password" id="ltms_99envios_api_key" name="ltms_99envios_api_key" value="" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e( 'Dejar vacío para conservar la actual', 'ltms' ); ?>">
                <p class="description"><?php echo $has_api_key ? esc_html__( 'Hay una API Key guardada y cifrada.', 'ltms' ) : esc_html__( 'API Key pendiente de configurar.', 'ltms' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="ltms_99envios_hmac_secret"><?php esc_html_e( 'Secret HMAC compartido', 'ltms' ); ?></label></th>
            <td>
                <input type="password" id="ltms_99envios_hmac_secret" name="ltms_99envios_hmac_secret" value="" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e( 'Dejar vacío para conservar el actual', 'ltms' ); ?>">
                <p class="description"><?php echo $has_secret ? esc_html__( 'Hay un Secret HMAC guardado y cifrado.', 'ltms' ) : esc_html__( 'Secret HMAC pendiente de configurar.', 'ltms' ); ?></p>
            </td>
        </tr>
        <tr>
            <th scope="row"><?php esc_html_e( 'Comprobación', 'ltms' ); ?></th>
            <td>
                <button type="button" class="button button-secondary" data-action="ltms-test-api" data-provider="99envios"><?php esc_html_e( 'Probar conexión B2B', 'ltms' ); ?></button>
                <p class="description"><?php esc_html_e( 'Consulta sucursales del comercio. No crea sub-clientes, envíos ni guías.', 'ltms' ); ?></p>
            </td>
        </tr>
    </tbody></table>
</div>
