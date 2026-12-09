<?php
/**
 * RetentionLogSweptAtMigrationTest — RETENTION-LOG-SWEPT-AT-2026-12-09.
 *
 * @package LTMS\Tests\Unit
 * @group privacy
 */

declare( strict_types=1 );

namespace LTMS\Tests\Unit;

use Brain\Monkey\Functions;

final class RetentionLogWpdbStub {

	public string $prefix = 'bkr_';
	public string $last_error = '';
	public array $queries = [];
	public array $inserts = [];
	public bool $swept_at_exists = false;
	public bool $created_at_exists = true;
	public bool $index_exists = false;
	public ?string $swept_at_default = null;
	public string $swept_at_nullable = 'YES';
	public int $null_swept_count = 1;

	public function prepare( string $query, mixed ...$args ): string {
		foreach ( $args as $arg ) {
			if ( is_array( $arg ) ) {
				$arg = reset( $arg );
			}
			$replacement = is_string( $arg ) ? "'{$arg}'" : (string) $arg;
			$query = (string) preg_replace( '/%s/', $replacement, $query, 1 );
		}
		return $query;
	}

	public function get_charset_collate(): string {
		return '';
	}

	public function get_var( mixed $query = null ): mixed {
		$query = (string) $query;
		if ( str_contains( $query, 'COLUMN_DEFAULT' ) ) {
			return $this->swept_at_default;
		}
		if ( str_contains( $query, 'IS_NULLABLE' ) ) {
			return $this->swept_at_nullable;
		}
		if ( str_contains( $query, 'COUNT(*) FROM `bkr_lt_retention_log`' ) && str_contains( $query, '`swept_at` IS NULL' ) ) {
			return $this->null_swept_count;
		}
		if ( str_contains( $query, 'COLUMN_NAME' ) ) {
			if ( str_contains( $query, 'swept_at' ) ) {
				return $this->swept_at_exists ? 1 : 0;
			}
			if ( str_contains( $query, 'created_at' ) ) {
				return $this->created_at_exists ? 1 : 0;
			}
		}
		if ( str_contains( $query, 'INDEX_NAME' ) ) {
			return $this->index_exists ? 1 : 0;
		}
		return 0;
	}

	public function query( string $query ): int {
		$this->queries[] = $query;
		if ( str_contains( $query, 'ADD COLUMN `swept_at`' ) ) {
			$this->swept_at_exists = true;
		}
		if ( str_contains( $query, 'ADD INDEX `idx_swept_at`' ) ) {
			$this->index_exists = true;
		}
		if ( str_contains( $query, 'SET `swept_at` = `created_at`' ) || str_contains( $query, 'SET `swept_at` = CURRENT_TIMESTAMP' ) ) {
			$this->null_swept_count = 0;
		}
		if ( str_contains( $query, 'MODIFY COLUMN `swept_at`' ) ) {
			$this->swept_at_default = 'CURRENT_TIMESTAMP';
			$this->swept_at_nullable = 'NO';
		}
		return 1;
	}

	public function insert( string $table, array $data, array $format ): int {
		if ( 'bkr_lt_retention_log' === $table ) {
			foreach ( array_keys( $data ) as $column ) {
				if ( ! in_array( $column, [ 'user_id', 'action', 'swept_at', 'metadata' ], true ) ) {
					throw new \RuntimeException( "Columna inexistente {$column} en {$table}" );
				}
			}
			$this->inserts[] = [ 'table' => $table, 'data' => $data, 'format' => $format ];
		}
		return 1;
	}
}

final class RetentionLogSweptAtMigrationTest extends LTMS_Unit_Test_Case {

	private RetentionLogWpdbStub $db;

	protected function setUp(): void {
		parent::setUp();
		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/core/class-ltms-retention-cron.php';
		require_once $root . '/includes/core/migrations/class-ltms-db-migrations.php';
		$this->db = new RetentionLogWpdbStub();
		$GLOBALS['wpdb'] = $this->db;
	}

	private function invoke_migration(): void {
		$method = new \ReflectionMethod( \LTMS_DB_Migrations::class, 'migrate_2_9_21_retention_log_swept_at' );
		$method->setAccessible( true );
		$method->invoke( null );
	}

	public function test_migration_adds_backfills_and_indexes_swept_at_idempotently(): void {
		$this->invoke_migration();
		$alters = array_values( array_filter(
			$this->db->queries,
			static fn( string $query ): bool => str_starts_with( $query, 'ALTER TABLE' )
		) );

		$this->assertCount( 3, $alters );
		$this->assertStringContainsString( 'ADD COLUMN `swept_at`', $alters[0] );
		$this->assertStringContainsString( 'MODIFY COLUMN `swept_at`', $alters[1] );
		$this->assertStringContainsString( 'ADD INDEX `idx_swept_at`', $alters[2] );
		$this->assertStringContainsString(
			'UPDATE `bkr_lt_retention_log` SET `swept_at` = `created_at` WHERE `swept_at` IS NULL',
			implode( '\n', $this->db->queries )
		);
		$this->assertStringNotContainsString( 'DROP COLUMN', implode( '\n', $this->db->queries ) );

		$count_before = count( $this->db->queries );
		$this->invoke_migration();
		$this->assertCount( $count_before + 2, $this->db->queries, 'La segunda pasada solo debe verificar las dos tablas con CREATE IF NOT EXISTS.' );
		$this->assertSame( 3, count( array_filter(
			$this->db->queries,
			static fn( string $query ): bool => str_starts_with( $query, 'ALTER TABLE' )
		) ) );
	}

	public function test_migration_resumes_backfill_and_definition_after_partial_run(): void {
		$this->db->swept_at_exists = true;
		$this->db->null_swept_count = 4;
		$this->invoke_migration();
		$sql = implode( '\n', $this->db->queries );

		$this->assertStringNotContainsString( 'ADD COLUMN `swept_at`', $sql );
		$this->assertStringContainsString( 'SET `swept_at` = `created_at` WHERE `swept_at` IS NULL', $sql );
		$this->assertStringContainsString( 'MODIFY COLUMN `swept_at`', $sql );
		$this->assertSame( 0, $this->db->null_swept_count );
		$this->assertSame( 'CURRENT_TIMESTAMP', $this->db->swept_at_default );
	}

	public function test_migration_is_noop_when_canonical_schema_already_exists(): void {
		$this->db->swept_at_exists = true;
		$this->db->index_exists = true;
		$this->db->swept_at_default = 'CURRENT_TIMESTAMP';
		$this->db->swept_at_nullable = 'NO';
		$this->db->null_swept_count = 0;
		$this->invoke_migration();

		$this->assertSame( [], array_values( array_filter(
			$this->db->queries,
			static fn( string $query ): bool => str_starts_with( $query, 'ALTER TABLE' ) || str_starts_with( $query, 'UPDATE `bkr_lt_retention_log`' )
		) ) );
	}

	public function test_cron_log_insert_uses_canonical_swept_at_column(): void {
		Functions\when( 'current_time' )->justReturn( '2026-12-09 03:00:00' );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) ) );
		$method = new \ReflectionMethod( \LTMS_Retention_Cron::class, 'log_sweep_action' );
		$method->setAccessible( true );
		$method->invoke( null, 65, 'protect' );

		$this->assertCount( 1, $this->db->inserts );
		$insert = $this->db->inserts[0];
		$this->assertSame( 'bkr_lt_retention_log', $insert['table'] );
		$this->assertSame( [
			'user_id'  => 65,
			'action'   => 'protect',
			'swept_at' => '2026-12-09 03:00:00',
		], $insert['data'] );
		$this->assertSame( [ '%d', '%s', '%s' ], $insert['format'] );
		$this->assertArrayNotHasKey( 'created_at', $insert['data'] );
	}
}
