<?php
/**
 * Método de envío 99Envíos: comparación multi-vendor sin crear preenvíos.
 *
 * 99ENVIOS-B2B-SUBCLIENTS-2026-12-12: carrier_code=all, una API key
 * por vendedor con HMAC compartido y caché por vendor+payload+entorno.
 *
 * @package LTMS
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class LTMS_Shipping_Method_99Envios extends WC_Shipping_Method {
    public function __construct( $instance_id = 0 ) {
        $this->id                 = 'ltms_99envios';
        $this->instance_id        = absint( $instance_id );
        $this->method_title       = __( '99Envíos', 'ltms' );
        $this->method_description = __( 'Cotización multi-vendor con 99Envíos Colombia.', 'ltms' );
        $this->supports           = [ 'shipping-zones', 'instance-settings' ];
        $this->init();
    }

    public function init(): void {
        $this->init_form_fields();
        $this->init_settings();
        $this->title   = $this->get_option( 'title', $this->method_title );
        $this->enabled = $this->get_option( 'enabled', 'yes' );
        add_action( 'woocommerce_update_options_shipping_' . $this->id, [ $this, 'process_admin_options' ] );
    }

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled' => [ 'title' => __( 'Habilitar', 'ltms' ), 'type' => 'checkbox', 'default' => 'yes' ],
            'title'   => [ 'title' => __( 'Título', 'ltms' ), 'type' => 'text', 'default' => __( '99Envíos', 'ltms' ) ],
        ];
    }

    public function calculate_shipping( $package = [] ): void {
        if ( LTMS_Core_Config::get( 'ltms_99envios_enabled', 'no' ) !== 'yes' || LTMS_Core_Config::get_country() !== 'CO' ) {
            return;
        }
        $vendor_id = self::resolve_vendor_id( $package );
        if ( $vendor_id <= 0 ) {
            return; // Un paquete 99Envíos nunca mezcla vendors o bodegas.
        }
        $quote = self::build_quote_payload( $package );
        if ( $quote === [] ) {
            return;
        }
        $connection = \LTMS_Business_99Envios_Connections::get_state( $vendor_id );
        $can_quote = $connection['status'] === 'active'
            || ( $connection['status'] === 'simulated' && $connection['environment'] === 'sandbox' );
        if ( ! $can_quote ) {
            return; // Una cotización cacheada nunca reactiva una conexión desconectada.
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lt_shipping_quotes_cache';
        $cache_key = hash( 'sha256', wp_json_encode( [
            'vendor'      => $vendor_id,
            'environment' => $connection['environment'],
            'quote'       => $quote,
        ] ) );
        $cached = $wpdb->get_row( $wpdb->prepare(
            "SELECT quote_data FROM `{$table}` WHERE cache_key = %s AND provider = '99envios' AND expires_at > NOW()",
            $cache_key
        ) );
        if ( $cached ) {
            $rates = json_decode( $cached->quote_data, true );
        } else {
            try {
                $response = \LTMS_Business_99Envios_Connections::get_client( $vendor_id )->get_rates( $quote );
                $rates = $response['data'] ?? [];
                if ( ! is_array( $rates ) ) {
                    return;
                }
                $wpdb->replace( $table, [
                    'cache_key'  => $cache_key,
                    'provider'   => '99envios',
                    'quote_data' => wp_json_encode( $rates ),
                    'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ),
                    'created_at' => LTMS_Utils::now_utc(),
                ], [ '%s', '%s', '%s', '%s', '%s' ] );
            } catch ( \Throwable $e ) {
                if ( class_exists( 'LTMS_Core_Logger' ) ) {
                    LTMS_Core_Logger::warning( '99ENVIOS_RATE_FAILED', $e->getMessage(), [ 'vendor_id' => $vendor_id ] );
                }
                return;
            }
        }

        foreach ( (array) $rates as $rate ) {
            $cost = (float) ( $rate['total_value'] ?? 0.0 );
            if ( $cost <= 0.0 ) {
                continue;
            }
            $carrier_code = sanitize_key( (string) ( $rate['carrier_code'] ?? '' ) );
            $carrier_name = sanitize_text_field( (string) ( $rate['carrier'] ?? $rate['carrier_name'] ?? $carrier_code ) );
            $days         = (int) ( $rate['estimated_days'] ?? 0 );
            $this->add_rate( [
                'id'        => $this->get_rate_id() . '_' . $carrier_code . '_domicilio',
                'label'     => sprintf(
                    '99Envíos — %s — %s%s',
                    $carrier_name,
                    __( 'Envio a domicilio', 'ltms' ),
                    $days > 0 ? sprintf( ' (%d %s)', $days, __( 'días', 'ltms' ) ) : ''
                ),
                'cost'      => $cost,
                'meta_data' => [
                    'ltms_delivery_mode'      => 'domicilio',
                    'ltms_carrier_code'       => $carrier_code,
                    'ltms_carrier_name'       => $carrier_name,
                    'ltms_99envios_vendor_id' => $vendor_id,
                ],
            ] );
        }
    }

    public static function resolve_vendor_id( array $package ): int {
        $vendors = [];
        foreach ( $package['contents'] ?? [] as $item ) {
            $product_id = (int) ( $item['product_id'] ?? 0 );
            if ( $product_id <= 0 && isset( $item['data'] ) && is_callable( [ $item['data'], 'get_id' ] ) ) {
                $product_id = (int) $item['data']->get_id();
            }
            $vendor_id = (int) get_post_meta( $product_id, '_ltms_vendor_id', true );
            if ( $vendor_id <= 0 ) {
                $vendor_id = (int) get_post_field( 'post_author', $product_id );
            }
            if ( $vendor_id > 0 ) {
                $vendors[ $vendor_id ] = true;
            }
        }
        return count( $vendors ) === 1 ? (int) array_key_first( $vendors ) : 0;
    }

    public static function build_quote_payload( array $package ): array {
        $destination = $package['destination'] ?? [];
        $dane = class_exists( 'LTMS_Business_Aveonline_Cities' )
            ? \LTMS_Business_Aveonline_Cities::get_dane_code( (string) ( $destination['city'] ?? '' ) )
            : '';
        if ( $dane === '' ) {
            return [];
        }
        $items = [];
        $declared_value = 0.0;
        $weight = 0.0;
        foreach ( $package['contents'] ?? [] as $item ) {
            $quantity = max( 1, (int) ( $item['quantity'] ?? 1 ) );
            $line_total = (float) ( $item['line_total'] ?? 0.0 );
            $product = $item['data'] ?? null;
            $items[] = [
                'name'       => (string) ( $item['name'] ?? ( $product && is_callable( [ $product, 'get_name' ] ) ? $product->get_name() : __( 'Producto', 'ltms' ) ) ),
                'quantity'   => $quantity,
                'unit_price' => $quantity > 0 ? round( $line_total / $quantity, 2 ) : 0.0,
            ];
            $declared_value += $line_total;
            $product_weight = $product && is_callable( [ $product, 'get_weight' ] ) && (float) $product->get_weight() > 0
                ? (float) $product->get_weight() : 0.5;
            $weight += $product_weight * $quantity;
        }
        if ( $items === [] ) {
            return [];
        }
        return [
            'carrier_code'           => 'all',
            'destination_city_code'  => $dane,
            'dimensions'             => [
                'weight_kg' => max( 0.1, round( $weight, 3 ) ),
                'length_cm' => 30,
                'width_cm'  => 20,
                'height_cm' => 15,
            ],
            'declared_value'         => round( $declared_value, 2 ),
            'applies_cod'            => false,
            'insurance_type'         => 'NONE',
            'delivery_type'          => 'DOMICILIO',
            'recipient'              => [
                'name'      => trim( (string) ( $destination['first_name'] ?? '' ) . ' ' . (string) ( $destination['last_name'] ?? '' ) ) ?: __( 'Cliente WooCommerce', 'ltms' ),
                'phone'     => (string) ( $destination['phone'] ?? '0000000' ),
                'address'   => trim( (string) ( $destination['address_1'] ?? '' ) . ' ' . (string) ( $destination['address_2'] ?? '' ) ),
                'city_code' => $dane,
                'email'     => (string) ( $destination['email'] ?? '' ),
            ],
            'items'                  => $items,
            'content'                => __( 'Pedido WooCommerce', 'ltms' ),
        ];
    }

    public static function register( array $methods ): array {
        $methods[] = 'LTMS_Shipping_Method_99Envios';
        return $methods;
    }
}
