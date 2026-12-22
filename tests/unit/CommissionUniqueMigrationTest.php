<?php
/**
 * CommissionUniqueMigrationTest — COMMISSION-UNIQUE-DEDUP-2026-12-13.
 *
 * Regresiones estructurales de dedup + unique funcional en lt_commissions.
 */

declare(strict_types=1);

namespace LTMS\Tests\Unit;

final class CommissionUniqueMigrationTest extends LTMS_Unit_Test_Case {
    private function migrations_src(): string {
        return (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/core/migrations/class-ltms-db-migrations.php' );
    }

    public function test_version_bumped_and_dispatched(): void {
        $src = $this->migrations_src();
        $this->assertMatchesRegularExpression( "/private const CURRENT_VERSION\s*=\s*'([0-9.]+)';/", $src );
        preg_match( "/private const CURRENT_VERSION\s*=\s*'([0-9.]+)';/", $src, $m );
        preg_match_all( "/version_compare\( \\\$installed_version, '([0-9.]+)', '<' \)/", $src, $gates );
        $latest = '0.0.0';
        foreach ( $gates[1] as $v ) {
            if ( version_compare( $v, $latest, '>' ) ) {
                $latest = $v;
            }
        }
        $this->assertTrue( version_compare( $m[1], $latest, '>=' ),
            "CURRENT_VERSION ({$m[1]}) debe ser >= a la ultima migracion gateada ({$latest})." );
        $this->assertTrue( version_compare( $m[1], '2.9.23', '>=' ),
            'CURRENT_VERSION debe ser >= 2.9.23 (COMMISSION-UNIQUE-DEDUP).' );
        $this->assertStringContainsString( "version_compare( \$installed_version, '2.9.23', '<' )", $src );
        $this->assertStringContainsString( 'self::migrate_2_9_23_commission_unique();', $src );
    }

    public function test_dedup_backs_up_and_keeps_financially_relevant_row(): void {
        $src = $this->migrations_src();
        $this->assertStringContainsString( 'lt_commissions_dedup_backup', $src );
        $this->assertStringContainsString( 'CREATE TABLE IF NOT EXISTS `{$backup_table}` LIKE `{$table}`', $src );
        $this->assertStringContainsString( "ORDER BY CASE WHEN status IN ('paid','reversed') THEN 0 ELSE 1 END", $src );
        $this->assertStringContainsString( 'id DESC', $src );
        $this->assertStringContainsString( 'WHERE d.rn > 1', $src );
        $this->assertStringContainsString( 'COMMISSION_DEDUP_BACKUP_INCOMPLETE', $src );
        $this->assertStringContainsString( 'COMMISSION_DEDUP_FAILED', $src );
    }

    public function test_unique_index_is_functional_and_idempotent(): void {
        $src = $this->migrations_src();
        $this->assertStringContainsString( 'commission_unique_key', $src );
        $this->assertStringContainsString( 'GENERATED ALWAYS AS', $src );
        $this->assertStringContainsString( "CASE WHEN type = 'commission' THEN CONCAT_WS(':', order_id, vendor_id) ELSE NULL END", $src );
        $this->assertStringContainsString( 'udx_lt_commission_unique_key', $src );
        $this->assertStringContainsString( 'CREATE UNIQUE INDEX `{$index_name}`', $src );
        $this->assertStringContainsString( 'COMMISSION_UNIQUE_COLUMN_FAILED', $src );
        $this->assertStringContainsString( 'COMMISSION_UNIQUE_INDEX_FAILED', $src );
    }

    public function test_commission_writer_targets_commission_rows_only(): void {
        $src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-ltms-commission-writer.php' );
        $this->assertStringContainsString( "WHERE order_id = %d AND vendor_id = %d AND type = 'commission'", $src );
        $this->assertStringContainsString( 'ORDER BY id ASC', $src );
    }
}
