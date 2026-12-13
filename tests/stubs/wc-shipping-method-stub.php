<?php
// Stub estricto mínimo de WC_Shipping_Method/WC_Shipping_Rate para tests LTMS.
if ( ! class_exists( 'WC_Shipping_Rate' ) ) {
    class WC_Shipping_Rate {
        private string $id;
        private string $label;
        private float $cost;
        private array $meta;
        public function __construct( string $id, string $label, float $cost, array $meta = [] ) {
            $this->id = $id;
            $this->label = $label;
            $this->cost = $cost;
            $this->meta = $meta;
        }
        public function get_id(): string { return $this->id; }
        public function get_label(): string { return $this->label; }
        public function get_cost(): float { return $this->cost; }
        public function get_meta_data(): array { return $this->meta; }
    }
}
if ( ! class_exists( 'WC_Shipping_Method' ) ) {
    class WC_Shipping_Method {
        public $id = '';
        public $instance_id = 0;
        public $method_title = '';
        public $method_description = '';
        public $supports = [];
        public $title = '';
        public $enabled = 'yes';
        public $form_fields = [];
        private array $rates = [];
        public function init_form_fields() {}
        public function init_settings() {}
        public function get_option( string $key, mixed $default = '' ): mixed { return $default; }
        public function get_rate_id(): string { return $this->id; }
        public function add_rate( array $args ): void {
            $this->rates[ $args['id'] ] = new WC_Shipping_Rate(
                (string) $args['id'],
                (string) $args['label'],
                (float) $args['cost'],
                (array) ( $args['meta_data'] ?? [] )
            );
        }
        public function get_rates_for_package( $package ): array { return $this->rates; }
        public function process_admin_options() {}
    }
}
