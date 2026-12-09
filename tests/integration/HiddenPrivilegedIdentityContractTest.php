<?php
declare(strict_types=1);

use CoreBlueprint\Core\Log\AuditLog;
use CoreBlueprint\Core\Permissions\PrivilegedAccessGuard;
use CoreBlueprint\Core\Permissions\PrivilegedAccessPolicy;
use CoreBlueprint\Core\Permissions\PrivilegedAccessRegistry;
use CoreBlueprint\Core\Permissions\PrivilegedIdentityInventory;
use CoreBlueprint\Core\Permissions\RolePolicySchema;
use CoreBlueprint\Core\Permissions\Roles;
use CoreBlueprint\Core\Settings;

final class CB_Base_Hidden_Privileged_Identity_Contract_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		RolePolicySchema::repair();
		update_option( 'cb_core_privileged_guard_bootstrapped', time(), false );
		delete_option( 'cb_core_privileged_inventory_state' );
		Settings::set_paths( [ 'permissions.privileged_access_mode' => PrivilegedAccessPolicy::MODE_ENFORCE ], 'test_fixture' );
		self::assertTrue( PrivilegedAccessPolicy::enforces_approval() );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( 'cb_core_privileged_inventory_state' );
		parent::tear_down();
	}

	public function test_independent_inventory_discovers_omitted_privileged_identity(): void {
		global $wpdb;
		$id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		self::assertFalse( PrivilegedAccessRegistry::is_approved( get_userdata( $id ) ) );
		self::assertSame( [], PrivilegedAccessRegistry::review_state( get_userdata( $id ) ) );

		// Test-owned data only: simulate a database-side role change without WP hooks.
		get_user_meta( $id, $wpdb->get_blog_prefix() . 'capabilities', true );
		$result = $wpdb->update(
			$wpdb->usermeta,
			[ 'meta_value' => maybe_serialize( [ 'administrator' => true ] ) ],
			[ 'user_id' => $id, 'meta_key' => $wpdb->get_blog_prefix() . 'capabilities' ]
		);
		self::assertSame( 1, $result );

		$audit_before = $this->audit_count( 'permissions.privileged_inventory_discrepancy' );
		$omit = static function ( $query ) use ( $id, $wpdb ): void {
			$query->query_where .= $wpdb->prepare( ' AND %i.ID <> %d', $wpdb->users, $id );
		};
		add_action( 'pre_user_query', $omit );
		try {
			self::assertNotContains( $id, array_map( 'intval', get_users( [ 'fields' => 'ID' ] ) ) );
			PrivilegedAccessGuard::reconcile_all( 'runtime_reconciliation', 'test_inventory' );

			$user = get_userdata( $id );
			self::assertContains( 'administrator', (array) $user->roles );
			self::assertFalse( PrivilegedAccessRegistry::is_approved( $user ) );
			$review = PrivilegedAccessRegistry::review_state( $user );
			self::assertSame( 'privileged_identity_query_discrepancy', $review['reason'] );
			$complete = false;
			$rows = PrivilegedAccessRegistry::review_snapshot( $complete );
			self::assertTrue( $complete );
			self::assertContains( $id, array_map( static fn( array $row ): int => (int) $row['user']->ID, $rows ) );
			$status = PrivilegedAccessGuard::inventory_status();
			self::assertTrue( $status['complete'] );
			self::assertGreaterThanOrEqual( 1, $status['discrepancies'] );
			self::assertFalse( user_can( $id, 'manage_options' ) );
			self::assertGreaterThan( $audit_before, $this->audit_count( 'permissions.privileged_inventory_discrepancy' ) );
		} finally {
			remove_action( 'pre_user_query', $omit );
		}
	}

	public function test_query_omission_does_not_revoke_an_existing_valid_approval(): void {
		$id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		PrivilegedAccessGuard::trusted_mutation( static function () use ( $id ): void {
			get_userdata( $id )->add_role( Roles::OPERATOR_ROLE );
		} );
		self::assertTrue( PrivilegedAccessRegistry::approve( get_userdata( $id ), 0, 'test_fixture' ) );
		$before = PrivilegedAccessRegistry::valid_approval_record( get_userdata( $id ) );
		// A harmless short-circuit fixture, scoped to queries for this identity.
		$omit = static function ( $result, $query ) use ( $id ) {
			return in_array( $id, array_map( 'intval', (array) $query->get( 'include' ) ), true ) ? [] : $result;
		};
		add_filter( 'users_pre_query', $omit, 10, 2 );
		try {
			PrivilegedAccessGuard::reconcile_all( 'runtime_reconciliation', 'test_inventory' );
			self::assertSame( $before, PrivilegedAccessRegistry::valid_approval_record( get_userdata( $id ) ) );
			self::assertContains( $id, PrivilegedAccessRegistry::approved_operator_ids() );
			self::assertGreaterThanOrEqual( 1, PrivilegedAccessGuard::inventory_status()['discrepancies'] );
		} finally {
			remove_filter( 'users_pre_query', $omit, 10 );
		}
	}

	public function test_failed_inventory_read_is_not_reported_as_complete(): void {
		$fail = static function ( string $sql ): string {
			return str_starts_with( $sql, 'SELECT u.ID FROM ' ) ? '' : $sql;
		};
		add_filter( 'query', $fail );
		try {
			self::assertNull( PrivilegedIdentityInventory::page( 0 ) );
			PrivilegedAccessGuard::reconcile_all( 'runtime_reconciliation', 'test_inventory_failure' );
			self::assertFalse( PrivilegedAccessGuard::inventory_status()['complete'] );
			$complete = true;
			self::assertSame( [], PrivilegedAccessRegistry::review_snapshot( $complete ) );
			self::assertFalse( $complete );
			$complete = true;
			self::assertSame( 0, PrivilegedAccessRegistry::approved_count( $complete ) );
			self::assertFalse( $complete );
		} finally {
			remove_filter( 'query', $fail );
		}
	}

	public function test_scheduled_sweep_resumes_an_incomplete_inventory(): void {
		global $wpdb;
		$before = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$after = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		foreach ( [ $before, $after ] as $id ) {
			self::assertSame( 1, $wpdb->update(
				$wpdb->usermeta,
				[ 'meta_value' => maybe_serialize( [ 'administrator' => true ] ) ],
				[ 'user_id' => $id, 'meta_key' => $wpdb->get_blog_prefix() . 'capabilities' ]
			) );
		}
		update_option( 'cb_core_privileged_inventory_state', [
			'cursor' => $before, 'discrepancies' => 0, 'complete' => false, 'checked_at' => 0,
		], false );
		delete_transient( 'cb_core_privileged_guard_sweep' );
		try {
			PrivilegedAccessGuard::cron_sweep();
			$status = PrivilegedAccessGuard::inventory_status();
			self::assertTrue( $status['complete'] );
			self::assertSame( 0, $status['cursor'] );
			self::assertSame( [], PrivilegedAccessRegistry::review_state( get_userdata( $before ) ) );
			self::assertNotEmpty( PrivilegedAccessRegistry::review_state( get_userdata( $after ) ) );
		} finally {
			delete_transient( 'cb_core_privileged_guard_sweep' );
		}
	}

	public function test_metadata_read_failure_preserves_existing_approval(): void {
		$id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		self::assertTrue( PrivilegedAccessRegistry::approve( get_userdata( $id ), 0, 'test_fixture' ) );
		$before = PrivilegedAccessRegistry::valid_approval_record( get_userdata( $id ) );
		// Read-only failure fixture; no real schema changes.
		$fail = static function ( string $sql ): string {
			return str_starts_with( $sql, 'SELECT user_id, meta_key, meta_value FROM ' ) ? 'SELECT FROM' : $sql;
		};
		add_filter( 'query', $fail );
		try {
			PrivilegedAccessGuard::reconcile_all( 'runtime_reconciliation', 'test_metadata_failure' );
			self::assertFalse( PrivilegedAccessGuard::inventory_status()['complete'] );
		} finally {
			remove_filter( 'query', $fail );
			wp_cache_delete( $id, 'user_meta' );
		}
		self::assertSame( $before, PrivilegedAccessRegistry::valid_approval_record( get_userdata( $id ) ) );
	}

	public function test_inventory_page_uses_strictly_advancing_identity_cursor(): void {
		$first = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$second = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$ids = PrivilegedIdentityInventory::page( $first );
		self::assertIsArray( $ids );
		self::assertNotContains( $first, $ids );
		self::assertContains( $second, $ids );
		self::assertLessThanOrEqual( PrivilegedIdentityInventory::BATCH_SIZE, count( $ids ) );
	}

	private function audit_count( string $event_type ): int {
		$result = AuditLog::query( [
			'event_type' => AuditLog::normalize_event_type( $event_type ),
			'per_page'   => 1,
		] );
		return (int) $result['total'];
	}

}
