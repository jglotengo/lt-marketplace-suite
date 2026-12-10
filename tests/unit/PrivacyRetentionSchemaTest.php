<?php
/**
 * PrivacyRetentionSchemaTest — PRIVACY-SCHEMA-2026-12-09.
 *
 * Ejecuta cron, borrado individual y exportador con un wpdb que rechaza
 * escrituras sobre columnas inexistentes en el esquema real de SiteGround.
 *
 * @package LTMS\Tests\Unit
 * @group privacy
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class PrivacySchemaWpdbStub {

	public string $prefix = 'bkr_';
	public array $queries = [];
	public array $updates = [];

	private array $schema = [
		'bkr_lt_wallet_transactions' => [ 'description', 'reference', 'retention_anonymized_at', 'created_at' ],
		'bkr_lt_commissions'         => [ 'notes', 'retention_anonymized_at', 'created_at' ],
		'bkr_lt_payout_requests'     => [ 'notes', 'bank_account', 'reference', 'retention_anonymized_at', 'created_at' ],
		'bkr_lt_audit_logs'          => [ 'message', 'ip_address', 'retention_anonymized_at', 'created_at' ],
		'bkr_lt_security_events'     => [ 'ip_address', 'retention_anonymized_at', 'created_at' ],
	];

	public function prepare( string $query, mixed ...$args ): string {
		return $query;
	}

	public function get_var( mixed $query = null ): int {
		return 1;
	}

	public function get_results( mixed $query = null ): array {
		$this->queries[] = (string) $query;
		return [ [
			'id'           => 9,
			'amount'       => '100000',
			'currency'     => 'COP',
			'method'       => 'bank_transfer',
			'status'       => 'completed',
			'bank_account' => '123456789',
			'reference'    => 'PAY-001',
			'created_at'   => '2026-01-01 00:00:00',
			'processed_at' => '2026-01-02 00:00:00',
		] ];
	}

	public function query( string $query ): int {
		$this->queries[] = $query;
		if ( preg_match( '/^UPDATE `([^`]+)` SET (.*?) WHERE /s', $query, $match ) ) {
			$table = $match[1];
			$set   = $match[2];
			preg_match_all( '/`([a-zA-Z0-9_]+)`\s*=/', $set, $columns );
			foreach ( $columns[1] as $column ) {
				if ( ! in_array( $column, $this->schema[ $table ] ?? [], true ) ) {
					throw new \RuntimeException( "Columna inexistente {$column} en {$table}" );
				}
			}
			$this->updates[ $table ][] = $query;
			return 1;
		}
		return 0;
	}

	public function delete( string $table, array $where, array $format ): int {
		return 0;
	}

	public function insert( string $table, array $data ): int {
		return 1;
	}
}

final class PrivacyRetentionSchemaTest extends LTMS_Unit_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/business/class-ltms-privacy-toolkit.php';
		$GLOBALS['wpdb'] = new PrivacySchemaWpdbStub();
		Functions\when( 'get_users' )->justReturn( [] );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'update_user_meta' )->justReturn( true );
		Functions\when( 'get_user_by' )->justReturn( (object) [ 'ID' => 7 ] );
		Functions\when( '__' )->alias( static fn( string $text ): string => $text );
	}

	private function db(): PrivacySchemaWpdbStub {
		return $GLOBALS['wpdb'];
	}

	public function test_retention_cron_writes_only_real_schema_columns(): void {
		$report = \LTMS_Privacy_Toolkit::run_retention_policy();
		$updates = $this->db()->updates;

		$this->assertSame( [
			'bkr_lt_wallet_transactions',
			'bkr_lt_commissions',
			'bkr_lt_payout_requests',
			'bkr_lt_audit_logs',
			'bkr_lt_security_events',
		], array_keys( $updates ) );
		$this->assertStringContainsString( "`reference` = CONCAT('ret-', `id`)", $updates['bkr_lt_wallet_transactions'][0] );
		$this->assertStringNotContainsString( 'idempotency_key', $updates['bkr_lt_wallet_transactions'][0] );
		$this->assertStringContainsString( '`notes` = IF', $updates['bkr_lt_commissions'][0] );
		$this->assertStringNotContainsString( '`description`', $updates['bkr_lt_commissions'][0] );
		$this->assertStringContainsString( '`notes` = IF', $updates['bkr_lt_payout_requests'][0] );
		$this->assertStringContainsString( "`reference` = CONCAT('ret-', `id`)", $updates['bkr_lt_payout_requests'][0] );
		$this->assertStringNotContainsString( 'bank_reference', $updates['bkr_lt_payout_requests'][0] );
		$this->assertStringContainsString( '`message` = IF', $updates['bkr_lt_audit_logs'][0] );
		$this->assertStringNotContainsString( '`description`', $updates['bkr_lt_security_events'][0] );
		$this->assertCount( 10, $report['tables'] );
	}

	public function test_retention_reference_is_anonymized_per_row_not_with_duplicate_empty_string(): void {
		\LTMS_Privacy_Toolkit::run_retention_policy();
		$updates = $this->db()->updates;

		foreach ( [ 'bkr_lt_wallet_transactions', 'bkr_lt_payout_requests' ] as $table ) {
			$this->assertStringContainsString( "CONCAT('ret-', `id`)", $updates[ $table ][0], "{$table}: el placeholder debe variar por fila para no violar udx_reference." );
			$this->assertStringNotContainsString( '`reference` = \'\'', $updates[ $table ][0], "{$table}: varias filas no pueden compartir reference=''." );
		}
	}

	public function test_extended_erasure_uses_real_audit_and_pii_columns(): void {
		$result = \LTMS_Privacy_Toolkit::erase_extended_data( 'vendor@example.test' );
		$updates = $this->db()->updates;

		$this->assertTrue( $result['done'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertSame( [
			'bkr_lt_wallet_transactions',
			'bkr_lt_commissions',
			'bkr_lt_payout_requests',
		], array_slice( array_keys( $updates ), 0, 3 ) );
		$this->assertStringContainsString( '`reference` = %s', $updates['bkr_lt_wallet_transactions'][0] );
		$this->assertStringNotContainsString( 'idempotency_key', $updates['bkr_lt_wallet_transactions'][0] );
		$this->assertStringContainsString( '`notes` = %s', $updates['bkr_lt_commissions'][0] );
		$this->assertStringNotContainsString( '`description`', $updates['bkr_lt_commissions'][0] );
		$this->assertStringContainsString( '`bank_account` = %s', $updates['bkr_lt_payout_requests'][0] );
		$this->assertStringContainsString( '`reference` = %s', $updates['bkr_lt_payout_requests'][0] );
		$this->assertStringNotContainsString( 'bank_reference', $updates['bkr_lt_payout_requests'][0] );
	}

	public function test_payout_exporter_selects_and_returns_real_reference_column(): void {
		$result = \LTMS_Privacy_Toolkit::export_payouts( 'vendor@example.test' );
		$query  = $this->db()->queries[0];

		$this->assertStringContainsString( 'bank_account, reference, created_at', $query );
		$this->assertStringNotContainsString( 'bank_reference', $query );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['data'] );
		$this->assertSame( 'PAY-001', $result['data'][0]['data']['Referencia bancaria'] );
		$this->assertSame( '*****6789', $result['data'][0]['data']['Cuenta bancaria'] );
	}
}
