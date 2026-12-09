<?php
declare(strict_types=1);

namespace CoreBlueprint\Core\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only identity discovery independent of WP_User_Query filters.
 * WordPress remains authoritative for role interpretation and review state.
 * This is not a trust boundary against arbitrary PHP or database compromise.
 *
 * @internal
 */
final class PrivilegedIdentityInventory {

	public const BATCH_SIZE = 200;

	/**
	 * Return ascending distinct existing user IDs, or null on query failure.
	 * An optional exact meta key limits registry reads to relevant identities.
	 *
	 * @return int[]|null
	 */
	public static function page( int $after, ?string $meta_key = null ): ?array {
		global $wpdb;

		$sql = null === $meta_key
			? $wpdb->prepare(
				'SELECT u.ID FROM %i AS u WHERE u.ID > %d ORDER BY u.ID ASC LIMIT %d',
				$wpdb->users, $after, self::BATCH_SIZE
			)
			: $wpdb->prepare(
				'SELECT u.ID FROM %i AS u WHERE u.ID > %d AND EXISTS (SELECT 1 FROM %i AS m WHERE m.user_id = u.ID AND m.meta_key = %s) ORDER BY u.ID ASC LIMIT %d',
				$wpdb->users, $after, $wpdb->usermeta, $meta_key, self::BATCH_SIZE
			);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Independent, prepared, bounded identity inventory; a cached WP_User_Query would defeat its purpose.
		$previous = $wpdb->suppress_errors( true );
		try {
			$result = $wpdb->query( $sql );
			if ( false === $result || '' !== $wpdb->last_error ) {
				return null;
			}
			$ids = array_map( 'intval', $wpdb->get_col() );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared

		// Reject inconsistent or non-advancing results rather than silently
		// treating an incomplete inventory as an empty successful page.
		if ( count( $ids ) !== $result || count( $ids ) > self::BATCH_SIZE ) {
			return null;
		}
		$last = $after;
		foreach ( $ids as $id ) {
			if ( $id <= $last ) {
				return null;
			}
			$last = $id;
		}
		return $ids;
	}

	/**
	 * Refresh native user metadata in one bounded batch. Do not reconcile
	 * against empty metadata if hydration fails: it could erase valid trust.
	 *
	 * @param int[] $ids
	 * @return \WP_User[]|null
	 */
	public static function users( array $ids ): ?array {
		if ( [] === $ids ) {
			return [];
		}
		global $wpdb;
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'user_meta' );
		}
		$previous = $wpdb->suppress_errors( true );
		try {
			$metadata = update_meta_cache( 'user', $ids );
			if ( ! is_array( $metadata ) || '' !== $wpdb->last_error ) {
				foreach ( $ids as $id ) {
					wp_cache_delete( $id, 'user_meta' );
				}
				return null;
			}
			cache_users( $ids );
			if ( '' !== $wpdb->last_error ) {
				return null;
			}
			$users = [];
			foreach ( $ids as $id ) {
				$user = get_userdata( $id );
				if ( ! array_key_exists( $id, $metadata ) || ! ( $user instanceof \WP_User ) || ! $user->exists() || '' !== $wpdb->last_error ) {
					return null;
				}
				$users[] = $user;
			}
			return $users;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * A registry projection, not a second user directory.
	 * A partial result is explicitly distinguishable from a complete result.
	 *
	 * @return \Generator<int,\WP_User>
	 */
	public static function users_with_meta( string $meta_key, ?bool &$complete = null ): \Generator {
		$complete = false;
		$after = 0;
		do {
			$ids = self::page( $after, $meta_key );
			if ( null === $ids ) {
				return;
			}
			$users = self::users( $ids );
			if ( null === $users ) {
				return;
			}
			foreach ( $users as $user ) {
				yield $user;
				$after = (int) $user->ID;
			}
		} while ( count( $ids ) === self::BATCH_SIZE );
		$complete = true;
	}

	/** Compare only the privileged candidates of this bounded page. */
	public static function missing_from_user_query( array $ids ): ?array {
		if ( [] === $ids ) {
			return [];
		}
		global $wpdb;
		$visible = get_users( [
			'include' => $ids,
			'fields'  => 'ID',
			'number'  => count( $ids ),
			'orderby' => 'ID',
			'order'   => 'ASC',
			'cache_results' => false,
		] );
		if ( '' !== $wpdb->last_error || ! is_array( $visible ) ) {
			return null;
		}
		$visible_ids = [];
		foreach ( $visible as $value ) {
			if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
				$visible_ids[] = (int) $value;
			} elseif ( $value instanceof \WP_User ) {
				$visible_ids[] = (int) $value->ID;
			} else {
				return null;
			}
		}
		return array_values( array_diff( $ids, $visible_ids ) );
	}
}
