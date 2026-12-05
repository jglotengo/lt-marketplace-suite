<?php
/**
 * CRON-AUDIT-2026-12-05 — existencia de todos los callbacks del inventario.
 */

declare( strict_types = 1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class CronCallbackInventoryTest extends LTMS_Unit_Test_Case {
    protected function setUp(): void {
        parent::setUp();
        Functions\stubs( [
            'wp_next_scheduled' => false,
            'wp_schedule_event' => true,
        ] );
    }

    /** @dataProvider cron_callbacks */
    public function test_cron_callback_exists( string $class, string $method ): void {
        $this->assertTrue( class_exists( $class ), "Clase cron no cargable: {$class}" );
        $this->assertTrue( method_exists( $class, $method ), "Callback cron inexistente: {$class}::{$method}" );
    }

    public static function cron_callbacks(): array {
        $map = [
            \LTMS_Core_Cron_Manager::class => [
                'cleanup_pending_bookings', 'send_checkin_reminders', 'balance_due_reminders',
                'auto_checkout', 'release_booking_deposits', 'update_tracking', 'sync_siigo',
                'integrity_check', 'clean_logs', 'process_job_queue', 'send_notifications',
                'handle_dispatch_notification', 'handle_sync_siigo_invoice',
            ],
            \LTMS_Payout_Scheduler::class => [ 'process_pending_payouts', 'auto_approve_eligible' ],
            \LTMS_Business_Wallet::class => [ 'recover_pending_wallet_txs' ],
            \LTMS_Donation_Manager::class => [ 'process_payout_batch', 'generate_monthly_certificates', 'recover_processing_donations' ],
            \LTMS_Business_Dropi_Cron::class => [ 'discover', 'sync' ],
            \LTMS_Retention_Cron::class => [ 'run_daily_sweep' ],
            \LTMS_Deprisa_Tracking_Cron::class => [ 'run' ],
            \LTMS_Business_Aveonline_Carriers::class => [ 'sync' ],
            \LTMS_Business_Aveonline_Cities::class => [ 'sync' ],
            \LTMS_Aveonline_Onboarding_Trigger::class => [ 'check_onboarding_reminders' ],
            \LTMS_Business_Aveonline_Agents::class => [ 'retry_create_agent' ],
            \LTMS_Fiscal_Online_Access::class => [ 'run_t1_check' ],
            \LTMS_PosGold_Sync::class => [ 'run_scheduled_sync' ],
            \LTMS_Vtex_Sync::class => [ 'run_scheduled_sync', 'run_auto_sync' ],
            \LTMS_Shipping_Cost_Ledger::class => [ 'run_daily_alerts' ],
            \LTMS_ZapSign_Manager::class => [ 'poll_pending_contracts' ],
            \LTMS_Sales_Booster::class => [ 'detect_abandoned_carts' ],
            \LTMS_Business_Tourism_Compliance::class => [ 'check_rnt_expiry' ],
            \LTMS_FX_Rate_Provider::class => [ 'refresh_rates' ],
            \LTMS_Business_Consumer_Protection::class => [ 'release_eligible_holds', 'reconcile_stuck_aveonline_holds' ],
            \LTMS_Alegra_Sync::class => [ 'retry_failed_invoices' ],
            \LTMS_Business_Redi_Incident::class => [ 'sla_check_cron' ],
            \LTMS_Authorities_Compliance::class => [ 'enforce_pqr_sla', 'generate_raee_annual_report', 'generate_invima_annual_report' ],
            \LTMS_Accounting_Compliance::class => [ 'run_monthly_accounting_close', 'reconcile_ar_ap' ],
            \LTMS_Data_Protection_Compliance::class => [
                'check_sic_registration_renewal', 'review_dpia', 'check_key_rotation_due',
                'check_training_due', 'check_breach_notification_due',
            ],
            \LTMS_Cross_Border_Compliance::class => [ 'generate_fx_declaration', 'annual_cross_border_review' ],
            \LTMS_Logistics_Compliance::class => [ 'check_carrier_documents_expiry' ],
            \LTMS_Foundation_Compliance::class => [ 'check_rte_renewal', 'generate_dian_annual_report', 'generate_transparency_report' ],
            \LTMS_Fiscal_Annual_Close::class => [ 'generate_annual_withholding_certificates' ],
            \LTMS_Fintech_Compliance::class => [
                'generate_sos_reports', 'rescreen_active_vendors',
                'pci_dss_annual_review', 'generate_crs_fatca_report',
            ],
            \LTMS_MLM_Compliance_Guardian::class => [ 'generate_annual_mlm_reports', 'run_anti_pyramid_scan' ],
            \LTMS_Tourism_Compliance_Ext::class => [ 'generate_fontur_report' ],
            \LTMS_Restaurant_Compliance::class => [ 'check_sanitary_expiry' ],
            \LTMS_Compliance_Guardian::class => [ 'run_pld_monitoring_mx' ],
            \LTMS_Deposit::class => [ 'notify_stale_deposits' ],
            \LTMS_Jurisprudence_Compliance::class => [ 'enforce_takedown_sla', 'proactive_pi_scan' ],
            \LTMS_Privacy_Toolkit::class => [ 'run_retention_policy' ],
            \LTMS_Traffic_Booster::class => [ 'regenerate_shopping_feed_cache', 'maybe_send_weekly_newsletter', 'post_to_gbp' ],
        ];

        $cases = [];
        foreach ( $map as $class => $methods ) {
            foreach ( $methods as $method ) {
                $cases["{$class}::{$method}"] = [ $class, $method ];
            }
        }
        return $cases;
    }
}
