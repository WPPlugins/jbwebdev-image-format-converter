<?php
/**
 * Bulk_Processor class — handles batched AJAX-powered bulk image conversion.
 *
 * Processes media library images in configurable batches to avoid PHP
 * timeouts. Exposes three AJAX endpoints: process a batch, report status,
 * and signal a stop.
 *
 * @package JB_Webdev_Image_Format_Converter
 */

declare(strict_types=1);

namespace JB_Webdev_Image_Format_Converter;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bulk_Processor
 *
 * Manages batched bulk conversion of media library images via AJAX.
 */
class Bulk_Processor {

	/**
	 * Option key holding the bulk-run heartbeat timestamp.
	 *
	 * Named *_TRANSIENT for historical reasons; it is stored as an option.
	 *
	 * @var string
	 */
	const RUNNING_TRANSIENT = 'webpavop_bulk_running';

	/**
	 * Transient key used to flag a stop request.
	 *
	 * @var string
	 */
	const STOP_TRANSIENT = 'webpavop_bulk_stop';

	/**
	 * Storage key used to persist the last processed attachment ID.
	 *
	 * Uses an option so the cursor does not expire mid-run.
	 *
	 * @var string
	 */
	const CURSOR_TRANSIENT = 'webpavop_bulk_cursor';

	/**
	 * Max age (seconds) for a running heartbeat before considering it stale.
	 *
	 * @var int
	 */
	const RUNNING_MAX_AGE = 45 * MINUTE_IN_SECONDS;

	/**
	 * Option held only while a convert request is inside process_batch().
	 *
	 * @var string
	 */
	const INFLIGHT_OPTION = 'webpavop_bulk_inflight';

	/**
	 * The Converter instance used to process individual attachments.
	 *
	 * @var Converter
	 */
	private Converter $converter;

	/**
	 * Constructor.
	 *
	 * @param Converter $converter Injected converter instance.
	 */
	public function __construct( Converter $converter ) {
		$this->converter = $converter;
	}

	/**
	 * Registers all AJAX hooks for bulk conversion.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_webpavop_bulk_convert', [ $this, 'handle_bulk_convert' ] );
		add_action( 'wp_ajax_webpavop_bulk_status', [ $this, 'handle_bulk_status' ] );
		add_action( 'wp_ajax_webpavop_bulk_stop', [ $this, 'handle_bulk_stop' ] );
		add_action( 'wp_ajax_webpavop_bulk_reset', [ $this, 'handle_bulk_reset' ] );
	}

	/**
	 * AJAX handler: processes a single batch of images.
	 *
	 * The stop signal is checked before a new batch starts and between items
	 * inside process_batch(). A stop requested mid-batch is therefore honored
	 * after the current item, and no further batches are started.
	 *
	 * Expects POST params: `nonce`.
	 *
	 * @return void Sends a JSON response and exits.
	 */
	public function handle_bulk_convert(): void {
		$this->authorize_ajax();

		// Heartbeat only — must be sampled before acquire_inflight(), which
		// would make is_lock_held() true and hide a fresh start.
		$was_running = $this->is_running();

		if ( $this->is_stop_requested() ) {
			if ( self::is_inflight_held() ) {
				// Leave STOP for the request that holds inflight.
				wp_send_json_success( [
					'status'  => 'stopped',
					'message' => __( 'Bulk conversion stopped by user.', 'jbwebdev-image-format-converter' ),
					'cursor'  => $this->get_cursor(),
					'stats'   => $this->get_stats_payload(),
				] );
			}
			delete_transient( self::STOP_TRANSIENT );
		}

		// Exclusive while this request is encoding. Sequential polls from the
		// same tab acquire after the previous request releases. A second tab
		// overlapping this request gets 409. Check before wiping the cursor.
		if ( ! $this->acquire_inflight() ) {
			wp_send_json_error(
				[
					'message' => __( 'Another bulk conversion session is already running.', 'jbwebdev-image-format-converter' ),
					'stats'   => $this->get_stats_payload(),
				],
				409
			);
		}

		if ( ! $was_running ) {
			// Fresh start: reset cursor so the full library is scanned from scratch.
			delete_option( self::CURSOR_TRANSIENT );
		}

		$this->set_running( true );

		$batch_size = max( 1, (int) Settings::get( 'batch_size' ) );
		$cursor     = $this->get_cursor();

		$ids = webpavop_get_pending_attachment_ids_after( $cursor, $batch_size );

		if ( empty( $ids ) ) {
			$this->set_running( false );
			delete_option( self::CURSOR_TRANSIENT );
			$this->release_inflight();
			webpavop_invalidate_stats_cache();
			wp_send_json_success( [
				'status'  => 'complete',
				'message' => __( 'Bulk conversion complete.', 'jbwebdev-image-format-converter' ),
				'stats'   => $this->get_stats_payload(),
			] );
		}

		$batch_results = $this->process_batch( $ids );
		$last_id       = $cursor;
		if ( ! empty( $batch_results ) ) {
			$last_id = (int) $batch_results[ array_key_last( $batch_results ) ]['id'];
		}
		if ( $last_id > 0 ) {
			$this->set_cursor( $last_id );
		}

		if ( $this->is_stop_requested() ) {
			$this->clear_stop();
			$this->release_inflight();
			webpavop_invalidate_stats_cache();
			wp_send_json_success( [
				'status'  => 'stopped',
				'message' => __( 'Bulk conversion stopped by user.', 'jbwebdev-image-format-converter' ),
				'cursor'  => $last_id,
				'stats'   => $this->get_stats_payload(),
			] );
		}

		$this->release_inflight();

		// Re-check STOP right after releasing inflight: if handle_bulk_stop() ran
		// between the check above and release_inflight(), it left RUNNING_TRANSIENT
		// set while inflight was held. Clearing it here prevents reload resume.
		// Earlier reads this request cached "no stop" in core's notoptions
		// cache; drop it so this read reaches the database. With an external
		// object cache, wp_cache_delete() would delete the shared entry too, so
		// leave that cache alone.
		if ( ! wp_using_ext_object_cache() ) {
			wp_cache_delete( 'notoptions', 'options' );
		}
		if ( $this->is_stop_requested() ) {
			$this->clear_stop();
			webpavop_invalidate_stats_cache();
			wp_send_json_success( [
				'status'  => 'stopped',
				'message' => __( 'Bulk conversion stopped by user.', 'jbwebdev-image-format-converter' ),
				'cursor'  => $last_id,
				'stats'   => $this->get_stats_payload(),
			] );
		}

		webpavop_invalidate_stats_cache();
		wp_send_json_success( [
			'status'      => 'processing',
			'cursor'      => $this->get_cursor(),
			'batch_size'  => $batch_size,
			'processed'   => count( $batch_results ),
			'results'     => $batch_results,
			'stats'       => $this->get_stats_payload(),
		] );
	}

	/**
	 * AJAX handler: returns the current conversion status / stats.
	 *
	 * @return void Sends a JSON response and exits.
	 */
	public function handle_bulk_status(): void {
		$this->authorize_ajax();

		$stats   = $this->get_stats_payload();
		$running = $this->is_running();
		$cursor  = $this->get_cursor();

		wp_send_json_success( [
			'running' => $running,
			'cursor'  => $cursor,
			'stats'   => $stats,
		] );
	}

	/**
	 * AJAX handler: signals a stop request to the running bulk process.
	 *
	 * @return void Sends a JSON response and exits.
	 */
	public function handle_bulk_stop(): void {
		$this->authorize_ajax();

		set_transient( self::STOP_TRANSIENT, true, 30 * MINUTE_IN_SECONDS );
		// Keep the heartbeat while a convert request is still encoding so cron
		// and a rushed Start cannot race that batch. Idle (between polls) Stop
		// drops the heartbeat so resumeIfRunning cannot revive the job.
		if ( ! self::is_inflight_held() ) {
			$this->set_running( false );
		}

		wp_send_json_success( [
			'message' => __( 'Stop signal sent. Conversion will halt after the current batch.', 'jbwebdev-image-format-converter' ),
		] );
	}

	/**
	 * AJAX handler: force-clears the running lock, cursor, and stop signal.
	 *
	 * Provided as an escape hatch for the case where a bulk run dies mid-batch
	 * (PHP fatal, memory exhaustion) leaving the lock set. Without this, the
	 * user must wait up to RUNNING_MAX_AGE (45 minutes) before a fresh run.
	 *
	 * @return void Sends a JSON response and exits.
	 */
	public function handle_bulk_reset(): void {
		$this->authorize_ajax();

		$this->set_running( false );
		$this->release_inflight();
		delete_option( self::CURSOR_TRANSIENT );
		delete_transient( self::STOP_TRANSIENT );
		webpavop_invalidate_stats_cache();

		wp_send_json_success( [
			'message' => __( 'Bulk conversion state reset.', 'jbwebdev-image-format-converter' ),
			'stats'   => $this->get_stats_payload(),
		] );
	}

	/**
	 * Builds the stats payload returned to the bulk UI, including AVIF counts
	 * when AVIF is enabled so the "AVIF Generated" tile updates live per batch.
	 *
	 * @return array{total: int, converted: int, pending: int, size_saved: int, avif_converted?: int}
	 */
	private function get_stats_payload(): array {
		$stats = webpavop_get_conversion_stats();
		if ( Settings::get( 'avif_enabled' ) ) {
			$avif_stats              = webpavop_get_avif_stats();
			$stats['avif_converted'] = (int) $avif_stats['avif_converted'];
		}
		return $stats;
	}

	/**
	 * Verifies the bulk nonce and the manage_options capability.
	 *
	 * Sends a JSON error and exits when either check fails.
	 *
	 * @return void
	 */
	private function authorize_ajax(): void {
		check_ajax_referer( 'webpavop_bulk_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'jbwebdev-image-format-converter' ) ], 403 );
		}
	}

	/**
	 * Processes an array of attachment IDs, converting each to WebP.
	 *
	 * @param int[] $ids Array of attachment post IDs to process.
	 * @return array<int, array{
	 *   id: int,
	 *   success: bool,
	 *   status: string,
	 *   message: string
	 * }> Per-attachment result summaries.
	 */
	public function process_batch( array $ids ): array {
		if ( ! empty( $ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}

		$results = [];

		foreach ( $ids as $id ) {
			if ( $this->is_stop_requested() ) {
				break;
			}

			// Already-converted attachments are only pending for an AVIF backfill.
			$avif_only      = (bool) get_post_meta( $id, '_webpavop_converted', true );
			$convert_result = $this->converter->convert( $id, null, $avif_only );

			$results[] = [
				'id'      => $id,
				'success' => $convert_result['success'],
				// AVIF-only backfills have no WebP result; report the AVIF outcome.
				'status'  => $convert_result['files']['full']['status'] ?? $convert_result['avif_files']['full']['status'] ?? 'failed',
				'message' => $avif_only
					? ( $convert_result['avif_files']['full']['message'] ?? $convert_result['message'] )
					: $convert_result['message'],
			];
		}

		return $results;
	}

	/**
	 * Returns true if a stop has been requested by the user.
	 *
	 * @return bool
	 */
	private function is_stop_requested(): bool {
		return (bool) get_transient( self::STOP_TRANSIENT );
	}

	/**
	 * Clears stop signal and marks the process as no longer running.
	 *
	 * @return void
	 */
	private function clear_stop(): void {
		delete_transient( self::STOP_TRANSIENT );
		$this->set_running( false );
	}

	/**
	 * True when a bulk run holds a fresh heartbeat (no side effects).
	 */
	public static function is_inflight_held(): bool {
		$existing = get_option( self::INFLIGHT_OPTION, null );
		return is_numeric( $existing ) && ( time() - (int) $existing ) <= self::RUNNING_MAX_AGE;
	}

	public static function is_heartbeat_held(): bool {
		$running = get_option( self::RUNNING_TRANSIENT, null );

		return is_numeric( $running ) && ( time() - (int) $running ) <= self::RUNNING_MAX_AGE;
	}

	public static function is_lock_held(): bool {
		return self::is_inflight_held() || self::is_heartbeat_held();
	}

	private function is_running(): bool {
		if ( self::is_heartbeat_held() ) {
			return true;
		}

		if ( null !== get_option( self::RUNNING_TRANSIENT, null ) ) {
			$this->set_running( false );
		}

		return false;
	}

	private function acquire_inflight(): bool {
		if ( self::is_inflight_held() ) {
			return false;
		}
		if ( null !== get_option( self::INFLIGHT_OPTION, null ) ) {
			delete_option( self::INFLIGHT_OPTION );
		}

		return (bool) add_option( self::INFLIGHT_OPTION, time(), '', false );
	}

	private function release_inflight(): void {
		delete_option( self::INFLIGHT_OPTION );
	}

	/**
	 * Persists running state (a heartbeat timestamp) in an option.
	 *
	 * Uses add_option() on first acquisition (more atomic than update_option() for
	 * preventing duplicate concurrent runs) and update_option() for heartbeat refreshes.
	 *
	 * @param bool $running Whether conversion is running.
	 * @return void
	 */
	private function set_running( bool $running ): void {
		if ( $running ) {
			// add_option() is a no-op if the option already exists, making the initial
			// lock acquisition more atomic. Subsequent heartbeat refreshes fall through
			// to update_option().
			if ( ! add_option( self::RUNNING_TRANSIENT, time(), '', false ) ) {
				update_option( self::RUNNING_TRANSIENT, time(), false );
			}
			return;
		}

		delete_option( self::RUNNING_TRANSIENT );
	}

	/**
	 * Returns the current bulk cursor (last processed attachment ID).
	 *
	 * @return int
	 */
	private function get_cursor(): int {
		return max( 0, (int) get_option( self::CURSOR_TRANSIENT, 0 ) );
	}

	/**
	 * Persists the current bulk cursor.
	 *
	 * @param int $cursor Last processed attachment ID.
	 * @return void
	 */
	private function set_cursor( int $cursor ): void {
		$value = max( 0, $cursor );
		update_option( self::CURSOR_TRANSIENT, $value, false );
	}
}
