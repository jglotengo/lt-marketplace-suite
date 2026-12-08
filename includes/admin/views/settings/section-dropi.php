<?php
/**
 * Sección de ajustes: Dropi → KACHÉ
 *
 * Configuración del robot de publicación Dropi (motor de reglas, fuente de
 * datos y capa de marca). Estas claves las lee LTMS_Core_Config::get().
 *
 * @package LTMS
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

$fields = [
    // ── Fuente de datos ─────────────────────────────────────────────────────
    'ltms_dropi_feed_url'            => [ 'label' => 'URL del Feed diario',            'type' => 'url',  'desc' => 'Feed JSON del extractor DropAnalytics (PC local). Se autoconfigura sola al recibir la primera ingesta (POST /wp-json/ltms/v1/dropi/feed). Vacía = usar BFF.' ],
    'ltms_dropi_feed_token'          => [ 'label' => 'Token de ingesta del feed (cifrado)','type' => 'password', 'desc' => 'Token compartido para el endpoint de ingesta. Se envía en el header X-LTMS-Feed-Token desde el PC (DropAnalytics). Se guarda cifrado. Dejar vacío para mantener el actual.' ],
    'ltms_dropi_bff_token'           => [ 'label' => 'JWT BFF Dropi (cifrado)',        'type' => 'password', 'desc' => 'Plan B: token directo de api-v2.dropi.co (~12 h de vida). Se guarda cifrado. Dejar vacío para mantener el actual.' ],
    'ltms_dropi_suppliers'           => [ 'label' => 'Proveedores a cosechar (API)',   'type' => 'text', 'desc' => 'IDs separados por coma. Solo se usa en modo API (sin feed). Ej: 205895,2498' ],
    'ltms_dropi_supplier_whitelist'  => [ 'label' => 'Whitelist proveedores (R6)',     'type' => 'text', 'desc' => 'IDs que pasan la regla R6 siempre, separados por coma. Ej: 205895,2498' ],

    // ── Publicación ─────────────────────────────────────────────────────────
    'ltms_dropi_mode'                => [ 'label' => 'Modo de publicación',            'type' => 'select', 'options' => [ 'portafolio' => 'Portafolio (recomendado: rotación + tiquete alto)', 'reprecio' => 'Reprecio (margen exigido siempre)', 'estricto' => 'Estricto (PVP Dropi tal cual)' ], 'default' => 'portafolio' ],
    'ltms_dropi_allowed_tiers'       => [ 'label' => 'Tiers publicables (R4)',         'type' => 'text', 'default' => 'S,A,B', 'desc' => 'Letras separadas por coma. Default adoptado 2026-11-11: S,A,B — la garantía de margen sigue siendo R5.' ],
    'ltms_dropi_dry_run'             => [ 'label' => 'Modo simulación (dry-run)',      'type' => 'checkbox', 'default' => '1', 'desc' => 'Evalúa y escribe el log de veredictos SIN publicar nada. Recomendado la primera semana.' ],
    'ltms_dropi_max_publish_per_run' => [ 'label' => 'Máx. productos nuevos por corrida','type' => 'number', 'default' => '10', 'desc' => 'Protección anti-diluvio del catálogo.' ],

    // ── Márgenes y precios (R5) ─────────────────────────────────────────────
    'ltms_dropi_flete'               => [ 'label' => 'Flete promedio (COP)',           'type' => 'number', 'default' => '25000' ],
    'ltms_dropi_cpa'                 => [ 'label' => 'CPA promedio (COP)',             'type' => 'number', 'default' => '10000', 'desc' => 'Costo de conseguir cliente. Calibrar con Meta/TikTok cuando haya datos reales.' ],
    'ltms_dropi_min_margin'          => [ 'label' => 'Margen neto mínimo (COP)',       'type' => 'number', 'default' => '20000' ],
    'ltms_dropi_min_margin_fast_s'   => [ 'label' => 'Margen mínimo tier S rápido (COP)','type' => 'number', 'default' => '5000', 'desc' => 'Solo modo portafolio: tier S con ≥ fast_s_min_daily vendidas/día.' ],
    'ltms_dropi_fast_s_min_daily'    => [ 'label' => 'Ventas/día para tier S "rápido"','type' => 'number', 'default' => '80' ],
    'ltms_dropi_markup'              => [ 'label' => 'Markup objetivo (x costo)',      'type' => 'number', 'default' => '2.5' ],
    'ltms_dropi_markup_max'          => [ 'label' => 'Markup máximo viable (x costo)', 'type' => 'number', 'default' => '3.0', 'desc' => 'Si el PVP requerido excede esto, el producto va a revisión manual.' ],
    'ltms_dropi_min_pvp'             => [ 'label' => 'PVP mínimo publicable (COP)',    'type' => 'number', 'default' => '25000' ],

    // ── Calidad (R1/R2/R3) ──────────────────────────────────────────────────
    'ltms_dropi_min_stock'           => [ 'label' => 'Stock mínimo para publicar',     'type' => 'number', 'default' => '51', 'desc' => 'Regla R3: stock > 50. Al caer por debajo, el cron despublica (draft).' ],
    'ltms_dropi_require_image'       => [ 'label' => 'Foto obligatoria (R1)',          'type' => 'checkbox', 'default' => '1' ],
    'ltms_dropi_block_dropi_images'  => [ 'label' => 'Bloquear imágenes con marca Dropi','type' => 'checkbox', 'default' => '1', 'desc' => 'R1: esas fotos no se suben; el producto queda en cola de "buscar imagen limpia".' ],
    'ltms_dropi_require_price'       => [ 'label' => 'Exigir PVP Dropi válido (R2)',   'type' => 'checkbox', 'default' => '1', 'desc' => 'Descarta los PVP basura (1 peso) que Dropi a veces reporta.' ],

    // ── Marca KACHÉ ─────────────────────────────────────────────────────────
    'ltms_dropi_brand_name'          => [ 'label' => 'Nombre de la marca',             'type' => 'text', 'default' => 'KACHÉ', 'desc' => 'Se usa en la ficha publicada ("Soporte y garantía …").' ],
    'ltms_dropi_tagline'             => [ 'label' => 'Eslogan de la marca',            'type' => 'text', 'default' => 'Más marcas, más ahorro' ],
    'ltms_dropi_sku_prefix'          => [ 'label' => 'Prefijo de SKU',                 'type' => 'text', 'default' => 'KCH', 'desc' => 'SKU publicado: {PREFIJO}-{id_dropi} (ej: KCH-88001). Solo letras y números.' ],

    // ── KACHE-AI-2026-12-07: enriquecimiento cloud con OpenRouter ────────────
    'ltms_openrouter_api_key'         => [ 'label' => 'OpenRouter API key (cifrada)',   'type' => 'password', 'desc' => 'Para el modelo gratuito nvidia/nemotron-3.5-super-vl:free. Se guarda cifrada. Sin clave no se hacen llamadas. Dejar vacío para mantener la actual.' ],
    'ltms_kache_ai_enabled'           => [ 'label' => 'Activar worker de IA',           'type' => 'checkbox', 'default' => '0', 'desc' => 'Programa un producto cada 30 minutos en SiteGround (máximo 48 llamadas/día). No depende de PC local.' ],
    'ltms_kache_ai_apply_changes'     => [ 'label' => 'Aplicar cambios a productos',    'type' => 'checkbox', 'default' => '0', 'desc' => 'Apagado = solo vista previa. Activar únicamente después de revisar el piloto de 3 productos.' ],
    'ltms_kache_ai_mode'              => [ 'label' => 'Alcance de la IA',               'type' => 'select', 'options' => [ 'pilot' => 'Piloto: solo IDs indicados', 'backfill' => 'Backfill: todo el catálogo pendiente' ], 'default' => 'pilot' ],
    'ltms_kache_ai_pilot_ids'         => [ 'label' => 'IDs del piloto (máximo 3)',      'type' => 'text', 'default' => '', 'desc' => 'IDs WooCommerce separados por comas. Recomendado: tres productos de categorías distintas.' ],
    'ltms_kache_ai_min_confidence'    => [ 'label' => 'Confianza mínima de IA',         'type' => 'number', 'default' => '0.85', 'desc' => 'Entre 0 y 1. Por debajo queda en revisión y no modifica el producto.' ],
    'ltms_kache_ai_allow_new_categories' => [ 'label' => 'Permitir categorías aprobadas nuevas', 'type' => 'checkbox', 'default' => '1', 'desc' => 'Solo crea ramas de la taxonomía controlada (Hogar, Tecnología, etc.); nunca nombres inventados por IA.' ],
];

if ( ! function_exists( 'ltms_dropi_settings_value' ) ) :
function ltms_dropi_settings_value( string $key, string $default ): string {
    $value = get_option( $key, $default );
    if ( is_array( $value ) ) {
        $value = implode( ',', $value );
    }
    return (string) $value;
}
endif;
?>
<div class="ltms-settings-section">
    <h2 style="margin-top:24px;">📦 Dropi → KACHÉ — Robot de publicación</h2>
    <div class="notice notice-info inline" style="margin:8px 0;"><p>
        Publica automáticamente en la tienda los productos Dropi que pasan las <strong>7 reglas duras</strong>
        (foto, precio, stock &gt; 50, tier S/A/B, margen neto ≥ mínimo, proveedor sano, sin duplicados).
        Motor: <code>LTMS_Business_Dropi_Rules</code> · Sync: <code>LTMS_Business_Dropi_Sync</code> ·
        Descubrimiento 2×/día + sincronización cada 30 min. Especificación completa en <code>docs/dropi/REGLAS-DURAS.md</code>.
    </p></div>
    <table class="form-table" role="presentation"><tbody>
    <?php foreach ( $fields as $key => $field ) :
        $value = ltms_dropi_settings_value( $key, (string) ( $field['default'] ?? '' ) );
    ?>
    <tr>
        <th scope="row"><label for="<?php echo esc_attr($key);?>"><?php echo esc_html($field['label']);?></label></th>
        <td>
        <?php if($field['type']==='checkbox'):?>
            <label><input type="checkbox" name="<?php echo esc_attr($key);?>" value="yes" <?php checked(in_array($value,['yes','1','true'],true));?>> <?php echo esc_html($field['desc']??'');?></label>
        <?php elseif($field['type']==='select'):?>
            <select name="<?php echo esc_attr($key);?>">
                <?php foreach ( $field['options'] as $opt => $label ) : ?>
                    <option value="<?php echo esc_attr($opt); ?>" <?php selected($value, $opt); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <?php if(!empty($field['desc'])):?><p class="description"><?php echo esc_html($field['desc']);?></p><?php endif;?>
        <?php elseif($field['type']==='password'):?>
            <input type="password" name="<?php echo esc_attr($key);?>" value="<?php echo esc_attr($value);?>" class="regular-text" autocomplete="new-password">
            <?php if(!empty($field['desc'])):?><p class="description"><?php echo esc_html($field['desc']);?></p><?php endif;?>
        <?php else:?>
            <input type="<?php echo esc_attr($field['type']);?>" name="<?php echo esc_attr($key);?>"
                   value="<?php echo esc_attr($value);?>" class="regular-text">
            <?php if(!empty($field['desc'])):?><p class="description"><?php echo esc_html($field['desc']);?></p><?php endif;?>
        <?php endif;?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
