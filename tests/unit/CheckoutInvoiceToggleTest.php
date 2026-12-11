<?php
/**
 * E2E-QA-2026-12-10 — regresión del toggle de campos de factura.
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CheckoutInvoiceToggleTest extends TestCase {

    public function test_static_checkout_toggle_adds_visible_class_and_explicit_display(): void {
        $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/ltms-checkout-fixes.js' );
        $this->assertStringContainsString( "field.classList.toggle('is-visible', show);", $source );
        $this->assertStringContainsString( "field.style.setProperty('display', show ? 'block' : 'none', 'important');", $source );
        $this->assertStringContainsString( 'field.hidden = !show;', $source );
        $this->assertStringNotContainsString( "field.style.display = show ? '' : 'none';", $source );
        $this->assertMatchesRegularExpression( "/data-ltms-invoice-init'\\) === '1'\\) \\{\\s*updateVisibility\\(\\);\\s*return;/s", $source, 'El guard debe resincronizar campos tras re-render, no solo retornar.' );
    }

    public function test_php_fallback_toggle_uses_the_same_visible_behavior(): void {
        $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/frontend/class-ltms-frontend-checkout-optional-invoice-fields.php' );
        $this->assertStringContainsString( "field.classList.toggle('is-visible', show);", $source );
        $this->assertStringContainsString( "field.style.setProperty('display', show ? 'block' : 'none', 'important');", $source );
        $this->assertStringContainsString( 'field.hidden = !show;', $source );
        $this->assertStringNotContainsString( "field.style.display = show ? '' : 'none';", $source );
        $this->assertMatchesRegularExpression( "/data-ltms-invoice-init'\\) === '1'\\) \\{\\s*updateVisibility\\(\\);\\s*return;/s", $source );
    }
}
