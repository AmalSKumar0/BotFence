<?php
/**
 * Privacy-Conscious Logging System for Vighnaghna.
 *
 * @package Vighnaghna
 */

namespace Vighnaghna;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Logger
 */
class Logger {

	/**
	 * Records a form submission verification result to the database.
	 *
	 * Authoritative timestamps are stored in UTC.
	 * Does NOT store sensitive personal data or form field contents.
	 *
	 * @param array<string, mixed> $entry Log entry attributes.
	 * @return int Inserted ID or 0 on failure.
	 */
	public function log( array $entry ): int {
		global $wpdb;

		$table = Database::get_logs_table();

		// Authoritative UTC timestamp.
		$created_at = ! empty( $entry['created_at'] ) && is_string( $entry['created_at'] )
			? $entry['created_at']
			: gmdate( 'Y-m-d H:i:s' );

		// Nullable interaction duration. Never replace unavailable duration with zero.
		$submission_time = null;
		if ( array_key_exists( 'submission_time', $entry ) && null !== $entry['submission_time'] && '' !== $entry['submission_time'] ) {
			$submission_time = (float) $entry['submission_time'];
		} elseif ( array_key_exists( 'interaction_duration', $entry ) && null !== $entry['interaction_duration'] && '' !== $entry['interaction_duration'] ) {
			$submission_time = (float) $entry['interaction_duration'];
		}

		// Nullable signed-token age in seconds.
		$token_age = null;
		if ( array_key_exists( 'token_age', $entry ) && null !== $entry['token_age'] && '' !== $entry['token_age'] ) {
			$token_age = (float) $entry['token_age'];
		}

		$timing_status    = sanitize_key( (string) ( $entry['timing_status'] ?? 'unknown' ) );
		$turnstile_result = sanitize_key( (string) ( $entry['turnstile_result'] ?? 'disabled' ) );
		$mail_status      = sanitize_key( (string) ( $entry['mail_status'] ?? 'sent' ) );

		$data = array(
			'created_at'       => $created_at,
			'form_type'        => sanitize_text_field( (string) ( $entry['form_type'] ?? 'generic' ) ),
			'form_id'          => sanitize_text_field( (string) ( $entry['form_id'] ?? '' ) ),
			'risk_score'       => max( 0, min( 100, (int) ( $entry['risk_score'] ?? 0 ) ) ),
			'action_taken'     => sanitize_key( (string) ( $entry['action_taken'] ?? 'allow' ) ),
			'reasons'          => wp_json_encode( $entry['reasons'] ?? array() ),
			'ip_hash'          => sanitize_text_field( (string) ( $entry['ip_hash'] ?? '' ) ),
			'masked_ip'        => sanitize_text_field( (string) ( $entry['masked_ip'] ?? '' ) ),
			'user_agent'       => substr( sanitize_text_field( (string) ( $entry['user_agent'] ?? '' ) ), 0, 255 ),
			'submission_time'  => $submission_time,
			'token_age'        => $token_age,
			'timing_status'    => ! empty( $timing_status ) ? $timing_status : 'unknown',
			'turnstile_result' => ! empty( $turnstile_result ) ? $turnstile_result : 'disabled',
			'mail_status'      => ! empty( $mail_status ) ? $mail_status : 'sent',
			'is_spam'          => ! empty( $entry['is_spam'] ) ? 1 : 0,
		);

		$format = array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', null !== $submission_time ? '%f' : null, null !== $token_age ? '%f' : null, '%s', '%s', '%s', '%d' );
		// Filter out null formats for nullable fields if supported by db layer.
		$clean_format = array_filter( $format, static function( $f ) { return null !== $f; } );

		$res = $wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		return $res ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Timezone-aware parser: parses a UTC date string into DateTimeImmutable.
	 *
	 * Does NOT assume the local server timezone.
	 *
	 * @param string $datetime_str Datetime string.
	 * @return \DateTimeImmutable
	 */
	public static function parse_utc( string $datetime_str ): \DateTimeImmutable {
		// If string contains explicit timezone indicator, use it.
		if ( str_ends_with( $datetime_str, 'Z' ) || str_contains( $datetime_str, '+' ) || str_contains( $datetime_str, 'UTC' ) ) {
			return new \DateTimeImmutable( $datetime_str );
		}

		return new \DateTimeImmutable( $datetime_str, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Converts an authoritative UTC timestamp to Indian Standard Time (Asia/Kolkata).
	 *
	 * Preserves explicit IST label.
	 *
	 * @param string $utc_datetime Authoritative UTC datetime string.
	 * @param string $format       Date format string.
	 * @return string Formatted IST datetime with timezone label.
	 */
	public static function to_ist( string $utc_datetime, string $format = 'Y-m-d H:i:s' ): string {
		try {
			$dt_utc = self::parse_utc( $utc_datetime );
			$dt_ist = $dt_utc->setTimezone( new \DateTimeZone( 'Asia/Kolkata' ) );
			return $dt_ist->format( $format ) . ' IST';
		} catch ( \Throwable $e ) {
			return $utc_datetime . ' (Unknown TZ)';
		}
	}

	/**
	 * Converts an authoritative UTC timestamp to any target timezone with daylight-saving support.
	 *
	 * @param string $utc_datetime Authoritative UTC datetime string.
	 * @param string $target_tz    Target PHP timezone identifier (e.g., 'America/New_York', 'Europe/London').
	 * @param string $format       Date format string.
	 * @return string Formatted datetime with target timezone identifier.
	 */
	public static function convert_tz( string $utc_datetime, string $target_tz = 'Asia/Kolkata', string $format = 'Y-m-d H:i:s' ): string {
		try {
			$dt_utc    = self::parse_utc( $utc_datetime );
			$tz_obj    = new \DateTimeZone( $target_tz );
			$dt_target = $dt_utc->setTimezone( $tz_obj );
			return $dt_target->format( $format ) . ' ' . $dt_target->format( 'T' );
		} catch ( \Throwable $e ) {
			return $utc_datetime;
		}
	}

	/**
	 * Returns timezone-aware formatted representation for display in admin and exports.
	 *
	 * @param string $utc_datetime Authoritative UTC timestamp.
	 * @return array{utc: string, ist: string, relative: string, epoch: int}
	 */
	public static function format_display( string $utc_datetime ): array {
		try {
			$dt_utc   = self::parse_utc( $utc_datetime );
			$dt_ist   = $dt_utc->setTimezone( new \DateTimeZone( 'Asia/Kolkata' ) );
			$epoch    = $dt_utc->getTimestamp();
			$relative = human_time_diff( $epoch, time() ) . ' ' . __( 'ago', 'vighnaghna' );

			return array(
				'utc'      => $dt_utc->format( 'Y-m-d H:i:s' ) . ' UTC',
				'ist'      => $dt_ist->format( 'Y-m-d H:i:s' ) . ' IST',
				'relative' => $relative,
				'epoch'    => $epoch,
			);
		} catch ( \Throwable $e ) {
			return array(
				'utc'      => $utc_datetime . ' (Legacy/Unknown)',
				'ist'      => 'Unknown',
				'relative' => 'Unknown',
				'epoch'    => 0,
			);
		}
	}

	/**
	 * Updates the reviewed spam status of an audit log entry.
	 *
	 * @param int  $log_id  Log record ID.
	 * @param bool $is_spam 1 for confirmed spam, 0 for legitimate human.
	 * @return bool True on success.
	 */
	public function mark_reviewed_spam( int $log_id, bool $is_spam ): bool {
		global $wpdb;

		if ( $log_id <= 0 ) {
			return false;
		}

		$table   = Database::get_logs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'is_spam' => $is_spam ? 1 : 0,
			),
			array( 'id' => $log_id ),
			array( '%d' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Queries log entries with filtering and pagination.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array{items: array<int, object>, total: int, pages: int}
	 */
	public function get_logs( array $args = array() ): array {
		global $wpdb;

		$table    = Database::get_logs_table();
		$defaults = array(
			'per_page'  => 20,
			'page'      => 1,
			'action'    => '',
			'form_type' => '',
			'is_spam'   => null,
			'search'    => '',
			'orderby'   => 'created_at',
			'order'     => 'DESC',
		);

		$params = wp_parse_args( $args, $defaults );

		$where_clauses = array( '1=1' );
		$where_values  = array();

		if ( ! empty( $params['action'] ) ) {
			$where_clauses[] = 'action_taken = %s';
			$where_values[]  = sanitize_key( $params['action'] );
		}

		if ( ! empty( $params['form_type'] ) ) {
			$where_clauses[] = 'form_type = %s';
			$where_values[]  = sanitize_text_field( $params['form_type'] );
		}

		if ( null !== $params['is_spam'] && '' !== $params['is_spam'] ) {
			$where_clauses[] = 'is_spam = %d';
			$where_values[]  = (int) $params['is_spam'];
		}

		if ( ! empty( $params['search'] ) ) {
			$like            = '%' . $wpdb->esc_like( $params['search'] ) . '%';
			$where_clauses[] = '(form_id LIKE %s OR masked_ip LIKE %s OR reasons LIKE %s)';
			$where_values[]  = $like;
			$where_values[]  = $like;
			$where_values[]  = $like;
		}

		$where_sql = implode( ' AND ', $where_clauses );
		if ( ! empty( $where_values ) ) {
			$where_sql = $wpdb->prepare( $where_sql, $where_values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Count total records.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table} WHERE {$where_sql}" );

		// Pagination & Sorting.
		$per_page = max( 1, (int) $params['per_page'] );
		$page     = max( 1, (int) $params['page'] );
		$offset   = ( $page - 1 ) * $per_page;
		$order    = strtoupper( $params['order'] ) === 'ASC' ? 'ASC' : 'DESC';
		$orderby  = in_array( $params['orderby'], array( 'created_at', 'risk_score', 'form_type' ), true ) ? $params['orderby'] : 'created_at';

		$query = $wpdb->prepare(
			"SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
			$per_page,
			$offset
		);

		$items = $wpdb->get_results( $query );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Calculates aggregated security statistics for the admin dashboard.
	 *
	 * @return array<string, mixed>
	 */
	public function get_stats(): array {
		global $wpdb;

		$table = Database::get_logs_table();

		// Check if table exists to prevent errors during early initialization.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $table_exists !== $table ) {
			// Fallback check for legacy table names.
			$bf_table = $wpdb->prefix . 'botfence_logs';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$bf_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $bf_table ) ) );
			if ( $bf_exists === $bf_table ) {
				$table = $bf_table;
			} else {
				$legacy_table = $wpdb->prefix . 'kl_antispam_logs';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$legacy_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $legacy_table ) ) );
				if ( $legacy_exists === $legacy_table ) {
					$table = $legacy_table;
				} else {
					return array(
						'total_checked'     => 0,
						'total_blocked'     => 0,
						'blocked_today'     => 0,
						'blocked_7_days'    => 0,
						'blocked_30_days'   => 0,
						'total_allowed'     => 0,
						'allowed_today'     => 0,
						'total_challenged'  => 0,
						'block_rate'        => 0.0,
						'threats_mitigated' => 0,
						'top_signals'       => array(),
						'recent_blocked'    => array(),
						'form_breakdown'    => array(),
					);
				}
			}
		}

		$now_utc         = time();
		$start_of_today  = gmdate( 'Y-m-d 00:00:00', $now_utc );
		$seven_days_ago  = gmdate( 'Y-m-d H:i:s', $now_utc - ( 7 * DAY_IN_SECONDS ) );
		$thirty_days_ago = gmdate( 'Y-m-d H:i:s', $now_utc - ( 30 * DAY_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total_checked    = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table}" );
		$total_blocked    = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table} WHERE action_taken = 'block'" );
		$total_allowed    = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table} WHERE action_taken = 'allow'" );
		$total_challenged = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table} WHERE action_taken = 'challenge'" );

		// Time-windowed statistics.
		$blocked_today = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE action_taken = 'block' AND created_at >= %s", $start_of_today )
		);
		$blocked_7_days = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE action_taken = 'block' AND created_at >= %s", $seven_days_ago )
		);
		$blocked_30_days = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE action_taken = 'block' AND created_at >= %s", $thirty_days_ago )
		);
		$allowed_today = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(id) FROM {$table} WHERE action_taken = 'allow' AND created_at >= %s", $start_of_today )
		);

		$block_rate        = $total_checked > 0 ? round( ( $total_blocked / $total_checked ) * 100, 1 ) : 0.0;
		$threats_mitigated = $total_blocked + $total_challenged;

		// Fetch recent blocked submissions.
		$recent_blocked = $wpdb->get_results(
			"SELECT * FROM {$table} WHERE action_taken = 'block' ORDER BY created_at DESC LIMIT 8"
		);

		// Form builder breakdown of blocked spam.
		$form_breakdown = array();
		$form_rows      = $wpdb->get_results(
			"SELECT form_type, COUNT(id) as total FROM {$table} WHERE action_taken = 'block' GROUP BY form_type ORDER BY total DESC LIMIT 10"
		);
		if ( is_array( $form_rows ) ) {
			foreach ( $form_rows as $frow ) {
				$ft = ! empty( $frow->form_type ) ? (string) $frow->form_type : 'unknown';
				$form_breakdown[ $ft ] = (int) $frow->total;
			}
		}

		// Tally top signals from the last 150 spam events.
		$signal_tallies = array();
		$reasons_rows   = $wpdb->get_col(
			"SELECT reasons FROM {$table} WHERE is_spam = 1 ORDER BY created_at DESC LIMIT 150"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( is_array( $reasons_rows ) ) {
			foreach ( $reasons_rows as $row_json ) {
				$signals = json_decode( (string) $row_json, true );
				if ( is_array( $signals ) ) {
					foreach ( $signals as $sig ) {
						$name = is_array( $sig ) ? ( $sig['name'] ?? $sig['code'] ?? 'Unknown' ) : 'Signal';
						$signal_tallies[ $name ] = ( $signal_tallies[ $name ] ?? 0 ) + 1;
					}
				}
			}
		}

		arsort( $signal_tallies );

		return array(
			'total_checked'     => $total_checked,
			'total_blocked'     => $total_blocked,
			'blocked_today'     => $blocked_today,
			'blocked_7_days'    => $blocked_7_days,
			'blocked_30_days'   => $blocked_30_days,
			'total_allowed'     => $total_allowed,
			'allowed_today'     => $allowed_today,
			'total_challenged'  => $total_challenged,
			'block_rate'        => $block_rate,
			'threats_mitigated' => $threats_mitigated,
			'top_signals'       => array_slice( $signal_tallies, 0, 6, true ),
			'recent_blocked'    => is_array( $recent_blocked ) ? $recent_blocked : array(),
			'form_breakdown'    => $form_breakdown,
		);
	}

	/**
	 * Marks a log entry as a false positive (reviewed legitimate).
	 *
	 * @param int $log_id Log record ID.
	 * @return bool True on success.
	 */
	public function mark_false_positive( int $log_id ): bool {
		global $wpdb;

		if ( $log_id <= 0 ) {
			return false;
		}

		$table   = Database::get_logs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$table,
			array(
				'is_spam'      => 0,
				'action_taken' => 'allow',
			),
			array( 'id' => $log_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Empties all records from the logs table.
	 *
	 * @return int Number of rows deleted.
	 */
	public function clear_logs(): int {
		global $wpdb;
		$table        = Database::get_logs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows_deleted = $wpdb->query( "TRUNCATE TABLE {$table}" );
		return is_numeric( $rows_deleted ) ? (int) $rows_deleted : 0;
	}
}

// Backwards compatibility aliases.
if ( ! class_exists( '\BotFence\Logger', false ) ) {
	class_alias( '\Vighnaghna\Logger', '\BotFence\Logger' );
}
if ( ! class_exists( '\KL_Anti_Spam\Logger', false ) ) {
	class_alias( '\Vighnaghna\Logger', '\KL_Anti_Spam\Logger' );
}
