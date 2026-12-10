/**
 * E2E-QA-2026-12-10 — smoke público de compra sin crear pedidos ni cuentas.
 * Solo navegación y campos de factura; nunca envía checkout ni pagos.
 */

/* global describe, it, cy, Cypress */

const base = Cypress.expose('WP_BASE_URL') || 'http://localhost:8080';

describe('Public buyer smoke (read-only financial state)', () => {
    it('navigates shop → product → cart → invoice fields without placing an order', () => {
        cy.visit(`${base}/tienda/`);
        // La plantilla nativa no usa woocommerce-LoopProduct-link.
        cy.get('a.add_to_cart_button, button.add_to_cart_button, a.ajax_add_to_cart, button.ajax_add_to_cart', { timeout: 15000 })
            .should('have.length.at.least', 1)
            .first()
            .click({ force: true });

        cy.visit(`${base}/carrito/`);
        cy.get('body').should('contain.text', 'Carrito');

        cy.visit(`${base}/checkout/`);
        cy.get('#ltms_needs_invoice', { timeout: 15000 })
            .scrollIntoView()
            .check();

        cy.get('#ltms_needs_invoice').should('be.checked');
        cy.get('#ltms_buyer_tax_id').scrollIntoView().should('be.visible');
        cy.get('#ltms_buyer_company_name').scrollIntoView().should('be.visible');

        // No submit: no order, payment, user or financial mutation is created.
        cy.location('pathname').should('include', 'checkout');
    });
});
