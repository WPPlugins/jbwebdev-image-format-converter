/**
 * JBWEBDEV Image Format Converter — Admin JavaScript
 *
 * Handles bulk conversion AJAX batching, progress bar updates,
 * stop/abort logic, status log appending, and tab switching.
 *
 * Config is injected via wp_add_inline_script as `webpavopConfig`.
 *
 * @package JB_Webdev_Image_Format_Converter
 */

/* global webpavopConfig, jQuery */

( function ( $ ) {
	'use strict';

	// Normalise the AJAX URL to the current page's protocol.
	// Prevents mixed-content errors on HTTPS local-dev environments where
	// WP_SITEURL is configured as http:// but the admin is served over HTTPS.
	webpavopConfig.ajaxUrl = webpavopConfig.ajaxUrl.replace( /^https?:/, location.protocol );

	// -----------------------------------------------------------------------
	// State
	// -----------------------------------------------------------------------

	/** @type {{ running: boolean, runId: number, cursor: number, converted: number, skipped: number, failed: number, pending: number, runPending0: number }} */
	const state = {
		running:   false,
		runId:     0,
		cursor:    0,
		converted: 0,
		skipped:   0,
		failed:    0,
		pending:   0,
		// Pending count when this run started; drives the bulk progress bar.
		runPending0: 0,
	};

	// -----------------------------------------------------------------------
	// DOM refs (cached after DOMContentLoaded)
	// -----------------------------------------------------------------------

	let $startBtn, $stopBtn, $resetBtn, $bulkProgress, $bulkBar, $bulkPct,
		$bulkStatusText, $bulkLogWrap, $bulkLog, $bulkSummary,
		$statTotal, $statConverted, $statPending, $statAvifConverted, $statSavings,
		$progressBar, $progressFill, $progressPct, $bulkPending, $bulkHint,
		$resumeNotice, $resumeNoticeText;

	// -----------------------------------------------------------------------
	// Initialisation
	// -----------------------------------------------------------------------

	$( function () {
		cacheElements();
		bindEvents();
		initTabs();
		initCopyButtons();
		resumeIfRunning();
	} );

	/**
	 * Caches frequently-used DOM element references.
	 */
	function cacheElements() {
		$startBtn       = $( '#webpavop-start-bulk' );
		$stopBtn        = $( '#webpavop-stop-bulk' );
		$resetBtn       = $( '#webpavop-reset-bulk' );
		$bulkProgress   = $( '#webpavop-bulk-progress' );
		$bulkBar        = $( '#webpavop-bulk-bar' );
		$bulkPct        = $( '#webpavop-bulk-pct' );
		$bulkStatusText = $( '#webpavop-bulk-status-text' );
		$bulkLogWrap    = $( '#webpavop-bulk-log-wrap' );
		$bulkLog        = $( '#webpavop-bulk-log' );
		$bulkSummary    = $( '#webpavop-bulk-summary' );
		$statTotal         = $( '#webpavop-stat-total' );
		$statConverted     = $( '#webpavop-stat-converted' );
		$statPending       = $( '#webpavop-stat-pending' );
		$statAvifConverted = $( '#webpavop-stat-avif-converted' );
		$statSavings       = $( '#webpavop-stat-savings' );
		$progressBar    = $( '#webpavop-progress-bar' );
		$progressFill   = $( '#webpavop-progress-fill' );
		$progressPct    = $( '#webpavop-progress-pct' );
		$bulkPending    = $( '#webpavop-bulk-pending' );
		$bulkHint       = $( '#webpavop-bulk-hint' );
		$resumeNotice   = $( '#webpavop-resume-notice' );
		$resumeNoticeText = $( '#webpavop-resume-notice-text' );

		// Seed from the server-rendered count so a Start click that beats the
		// first status request still gets a real run baseline.
		state.pending = Number( $statPending.data( 'pending' ) ) || 0;
	}

	/**
	 * Binds UI event handlers.
	 */
	function bindEvents() {
		$startBtn.on( 'click', handleStartClick );
		$stopBtn.on( 'click', handleStopClick );
		$resetBtn.on( 'click', handleResetClick );
	}

	// -----------------------------------------------------------------------
	// Start / Stop handlers
	// -----------------------------------------------------------------------

	/**
	 * Handles the "Start Bulk Conversion" button click.
	 */
	function handleStartClick() {
		if ( state.running ) return;

		resetState();
		state.runId++;
		state.runPending0 = state.pending;
		showBulkUI();
		appendLog( webpavopConfig.i18n.starting, 'info' );
		state.running = true;

		processBatch( state.runId );
	}

	/**
	 * Handles the "Stop" button click — signals an abort to the server.
	 */
	function handleStopClick( event ) {
		if ( event && event.preventDefault ) {
			event.preventDefault();
		}

		if ( ! state.running && ! $stopBtn.is( ':visible' ) ) {
			return;
		}

		// Stop local scheduling immediately and invalidate any in-flight batch callback.
		state.running = false;
		state.runId++;
		appendLog( webpavopConfig.i18n.stopping, 'warning' );
		$stopBtn.prop( 'disabled', true );

		$.ajax( {
			url:    webpavopConfig.ajaxUrl,
			method: 'POST',
			data:   {
				action: 'webpavop_bulk_stop',
				nonce:  webpavopConfig.nonce,
			},
		} )
			.done( function () {
				appendLog( webpavopConfig.i18n.stopped, 'warning' );
				showSummary( false );
			} )
			.fail( function () {
				appendLog( webpavopConfig.i18n.error, 'error' );
				stopBulk();
			} );
	}

	/**
	 * Force-clears a stuck running lock / cursor / stop flag.
	 */
	function handleResetClick() {
		state.running = false;
		state.runId++;
		$resetBtn.prop( 'disabled', true );
		appendLog( webpavopConfig.i18n.resetting || webpavopConfig.i18n.reset, 'warning' );
		$.ajax( {
			url:    webpavopConfig.ajaxUrl,
			method: 'POST',
			data:   {
				action: 'webpavop_bulk_reset',
				nonce:  webpavopConfig.nonce,
			},
		} )
			.done( function ( response ) {
				if ( ! response.success ) {
					appendLog( response.data?.message || webpavopConfig.i18n.error, 'error' );
					return;
				}
				resetState();
				stopBulk();
				if ( response.data && response.data.stats ) {
					updateStats( response.data.stats );
				}
				appendLog( webpavopConfig.i18n.reset, 'success' );
			} )
			.fail( function () {
				appendLog( webpavopConfig.i18n.error, 'error' );
			} )
			.always( function () {
				$resetBtn.prop( 'disabled', false );
			} );
	}


	// -----------------------------------------------------------------------
	// Batch processing loop
	// -----------------------------------------------------------------------

	/**
	 * Sends an AJAX request to process one batch, then schedules the next.
	 *
	 * @param {number} runId Monotonic token for the active run; stale responses are ignored.
	 */
	function processBatch( runId ) {
		if ( ! state.running || runId !== state.runId ) return;

		$.ajax( {
			url:    webpavopConfig.ajaxUrl,
			method: 'POST',
			data:   {
				action: 'webpavop_bulk_convert',
				nonce:  webpavopConfig.nonce,
			},
		} )
			.done( function ( response ) {
				handleBatchResponse( response, runId );
			} )
			.fail( function ( jqXHR, textStatus ) {
				if ( ! state.running || runId !== state.runId ) return;
				appendLog( webpavopConfig.i18n.error + ' (' + textStatus + ')', 'error' );
				stopBulk();
			} );
	}

	/**
	 * Processes the server's response for a completed batch.
	 *
	 * @param {object} response The parsed JSON response object.
	 * @param {number} runId    Token for the run that issued this request.
	 */
	function handleBatchResponse( response, runId ) {
		if ( ! state.running || runId !== state.runId ) {
			// A Stop or Reset invalidated this in-flight batch; still refresh stats if present.
			if ( response && response.success && response.data && response.data.stats ) {
				updateStats( response.data.stats );
			}
			return;
		}

		if ( ! response.success ) {
			appendLog( response.data?.message || webpavopConfig.i18n.error, 'error' );
			stopBulk();
			return;
		}

		const data = response.data;

		// Handle terminal states.
		if ( 'complete' === data.status ) {
			updateStats( data.stats );
			// Failed items stay pending, so the pending-based bar may stop short.
			updateBulkProgress( 100, webpavopConfig.i18n.complete );
			appendLog( webpavopConfig.i18n.complete, 'success' );
			showSummary( true );
			return;
		}

		if ( 'stopped' === data.status ) {
			if ( data.stats ) {
				updateStats( data.stats );
			}
			appendLog( webpavopConfig.i18n.stopped, 'warning' );
			showSummary( false );
			return;
		}

		// Accumulate per-item results.
		if ( Array.isArray( data.results ) ) {
			data.results.forEach( function ( item ) {
				// Branch on status, not success: the server reports a skipped
				// full-size image (already exists / not smaller / animated GIF)
				// as success, so checking success first would hide every skip.
				if ( 'converted' === item.status ) {
					state.converted++;
				} else if ( 'skipped' === item.status ) {
					state.skipped++;
				} else {
					state.failed++;
					appendLog( '[ID ' + item.id + '] ' + ( item.message || webpavopConfig.i18n.failed ), 'error' );
				}
			} );
		}

		// Persist the latest server cursor for visibility/debugging.
		state.cursor = Number( data.cursor || state.cursor || 0 );

		// Update progress UI.
		updateStats( data.stats );
		updateBulkProgress( computeRunProgressPct(), webpavopConfig.i18n.processing );

		// Recurse for the next batch.
		setTimeout( function () {
			processBatch( runId );
		}, 200 );
	}

	// -----------------------------------------------------------------------
	// UI helpers
	// -----------------------------------------------------------------------

	/**
	 * Resets per-run state counters.
	 */
	function resetState() {
		state.running   = false;
		state.cursor    = 0;
		state.converted = 0;
		state.skipped   = 0;
		state.failed    = 0;
	}

	/**
	 * Resumes an in-progress bulk conversion after page reload.
	 */
	function resumeIfRunning() {
		$.ajax( {
			url:    webpavopConfig.ajaxUrl,
			method: 'POST',
			data:   {
				action: 'webpavop_bulk_status',
				nonce:  webpavopConfig.nonce,
			},
		} ).done( function ( response ) {
			if ( ! response.success || ! response.data ) return;

			updateStats( response.data.stats );

			if ( ! response.data.running ) return;

			// Guard against a Start click arriving before this async response.
			if ( state.running ) return;

			state.running = true;
			state.runId++;
			state.cursor = Number( response.data.cursor || 0 );
			state.runPending0 = state.pending;

			showBulkUI();
			showResumeNotice();
			appendLog( webpavopConfig.i18n.processing, 'info' );
			processBatch( state.runId );
		} );
	}

	/**
	 * Shows an informational notice when an in-progress job is resumed.
	 */
	function showResumeNotice() {
		if ( ! $resumeNotice.length || ! $resumeNoticeText.length ) return;

		const now = new Date().toLocaleTimeString();
		const template = webpavopConfig.i18n.resumedAt || webpavopConfig.i18n.processing;
		const message = template.includes( '%s' ) ? template.replace( '%s', now ) : template + ' ' + now;

		$resumeNoticeText.text( message );
		$resumeNotice.show();
	}

	/**
	 * Shows the bulk conversion progress UI elements.
	 */
	function showBulkUI() {
		$startBtn.hide();
		$stopBtn.show().prop( 'disabled', false );
		$bulkProgress.show();
		$bulkLogWrap.show();
		$bulkSummary.hide().empty();
		$bulkLog.empty();
	}

	/**
	 * Resets to the initial state after stopping or completing.
	 */
	function stopBulk() {
		state.running = false;
		$startBtn.toggle( state.pending > 0 );
		$stopBtn.hide();
	}

	/**
	 * Updates the bulk progress bar and status text.
	 *
	 * @param {number} pct    Progress percentage (0–100).
	 * @param {string} status Status text to display.
	 */
	function updateBulkProgress( pct, status ) {
		$bulkBar.css( 'width', pct + '%' );
		$bulkPct.text( pct + '%' );
		$bulkStatusText.text( status );
	}

	/**
	 * Updates the overall stats display (total/converted/pending/savings) in both cards.
	 *
	 * @param {{ total: number, converted: number, pending: number, size_saved: number }} stats
	 */
	function updateStats( stats ) {
		if ( ! stats ) return;

		state.pending = Number( stats.pending ) || 0;

		const fmt = function ( n ) {
			return Number( n ).toLocaleString();
		};

		const formatBytes = function ( bytes, decimals = 1 ) {
			if ( ! bytes ) return '0 B';
			const k = 1024;
			const dm = decimals < 0 ? 0 : decimals;
			const sizes = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
			const i = Math.min( Math.floor( Math.log( bytes ) / Math.log( k ) ), sizes.length - 1 );
			return parseFloat( ( bytes / Math.pow( k, i ) ).toFixed( dm ) ) + ' ' + sizes[ i ];
		};

		$statTotal.text( fmt( stats.total ) );
		$statConverted.text( fmt( stats.converted ) );
		$statPending.text( fmt( stats.pending ) );
		if ( typeof stats.avif_converted !== 'undefined' && $statAvifConverted.length ) {
			$statAvifConverted.text( fmt( stats.avif_converted ) );
		}
		// Amber only while work is actually due (DESIGN.md: status colours mean status).
		$statPending.closest( '.webpavop-stat' ).toggleClass( 'is-due', state.pending > 0 );
		$bulkPending.text( fmt( stats.pending ) );
		$bulkHint.prop( 'hidden', state.pending <= 0 );

		if ( typeof stats.size_saved !== 'undefined' ) {
			$statSavings.text( formatBytes( stats.size_saved ) );
		}

		const pct = computeProgressPct( stats );
		$progressFill.css( 'width', pct + '%' );
		$progressBar.attr( 'aria-valuenow', pct );
		$progressPct.text( pct + '%' );
	}

	/**
	 * Computes the progress percentage from a stats object.
	 *
	 * @param {{ total: number, converted: number }} stats
	 * @returns {number} Percentage (0–100), rounded.
	 */
	function computeProgressPct( stats ) {
		if ( ! stats || ! stats.total ) return 0;
		// Pending-based (an AVIF backfill counts as work left) and floored so it
		// only reads 100% once pending is 0. Mirrors $webpavop_progress_pct in the view.
		const done = Math.max( 0, stats.total - ( Number( stats.pending ) || 0 ) );
		return Math.floor( ( done / stats.total ) * 100 );
	}

	/**
	 * Progress of the current bulk run: share of the work pending at run start
	 * that is now done. converted/total can't be used here — AVIF-backfill items
	 * already count as converted, so it would read 100% from the first batch.
	 *
	 * @returns {number} Percentage (0–100), rounded.
	 */
	function computeRunProgressPct() {
		const start = state.runPending0 || 0;
		if ( start <= 0 ) return 100;
		const done = Math.max( 0, start - state.pending );
		// Floored like computeProgressPct(): never 100% while a batch is still due.
		return Math.min( 100, Math.floor( ( done / start ) * 100 ) );
	}

	/**
	 * Appends a log entry to the conversion log area.
	 *
	 * @param {string} message  The log message.
	 * @param {string} [type]   Log type: 'info'|'success'|'warning'|'error'.
	 */
	function appendLog( message, type ) {
		// The log only renders when there is pending work; a resumed run on a
		// page rendered with nothing pending has nowhere to write.
		if ( ! $bulkLog.length ) return;
		type = type || 'info';
		const time = new Date().toLocaleTimeString();
		const $entry = $( '<div>', {
			class: 'webpavop-log__entry webpavop-log__entry--' + type,
		} ).html(
			'<span class="webpavop-log__time">' + escapeHtml( time ) + '</span> ' +
			'<span class="webpavop-log__msg">'  + escapeHtml( message ) + '</span>'
		);

		$bulkLog.append( $entry );
		$bulkLog.scrollTop( $bulkLog[0].scrollHeight );
	}

	/**
	 * Shows the completion summary card.
	 *
	 * @param {boolean} completed True if processing completed, false if stopped.
	 */
	function showSummary( completed ) {
		stopBulk();

		const heading = completed ? webpavopConfig.i18n.complete : webpavopConfig.i18n.stopped;
		const html = '<h3>' + escapeHtml( heading ) + '</h3>' +
			'<ul class="webpavop-summary__list">' +
			'<li class="success"><strong>' + escapeHtml( webpavopConfig.i18n.converted ) + ':</strong> ' + state.converted + '</li>' +
			'<li class="skipped"><strong>' + escapeHtml( webpavopConfig.i18n.skipped ) + ':</strong> ' + state.skipped + '</li>' +
			'<li class="failed"><strong>' + escapeHtml( webpavopConfig.i18n.failed ) + ':</strong> ' + state.failed + '</li>' +
			'</ul>';

		$bulkSummary.html( html ).show();
	}

	// -----------------------------------------------------------------------
	// Tab switching
	// -----------------------------------------------------------------------

	/**
	 * Initialises the server-config tab switcher.
	 */
	function initTabs() {
		const $tabs   = $( '.webpavop-tab' );
		const $panels = $( '.webpavop-tab-panel' );

		function selectTab( $btn ) {
			const panelId = $btn.attr( 'aria-controls' );

			$tabs.removeClass( 'webpavop-tab--active' ).attr( { 'aria-selected': 'false', tabindex: '-1' } );
			$panels.attr( 'hidden', true );

			$btn.addClass( 'webpavop-tab--active' ).attr( 'aria-selected', 'true' ).removeAttr( 'tabindex' );
			$( '#' + panelId ).removeAttr( 'hidden' );
		}

		$tabs.on( 'click', function () {
			selectTab( $( this ) );
		} );

		// Arrow / Home / End keys move between tabs (WAI-ARIA tabs pattern);
		// inactive tabs are tabindex="-1", so Tab alone skips them.
		$tabs.on( 'keydown', function ( event ) {
			const index = $tabs.index( this );
			const last  = $tabs.length - 1;
			const next  = index === last ? 0 : index + 1;
			const prev  = index === 0 ? last : index - 1;
			// In RTL admin locales the tab order runs right-to-left.
			const rtl   = 'rtl' === document.documentElement.dir;
			const keys  = {
				ArrowRight: rtl ? prev : next,
				ArrowLeft:  rtl ? next : prev,
				Home:       0,
				End:        last,
			};

			if ( ! Object.prototype.hasOwnProperty.call( keys, event.key ) ) return;

			event.preventDefault();
			const $next = $tabs.eq( keys[ event.key ] );
			selectTab( $next );
			$next.trigger( 'focus' );
		} );
	}

	// -----------------------------------------------------------------------
	// Copy-to-clipboard
	// -----------------------------------------------------------------------

	/**
	 * Initialises copy-to-clipboard buttons for code snippets.
	 */
	function initCopyButtons() {
		$( '.webpavop-btn-copy' ).on( 'click', function () {
			const $btn    = $( this );
			const targetId = $btn.data( 'target' );
			const text    = $( '#' + targetId ).text();

			const legacyCopy = function () {
				const $ta = $( '<textarea>' ).val( text ).appendTo( 'body' ).select();
				document.execCommand( 'copy' );
				$ta.remove();
				flashCopySuccess( $btn );
			};

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text )
					.then( function () {
						flashCopySuccess( $btn );
					} )
					.catch( legacyCopy );
			} else {
				legacyCopy();
			}
		} );
	}

	/**
	 * Briefly changes the copy button label to indicate success.
	 *
	 * @param {jQuery} $btn The copy button element.
	 */
	function flashCopySuccess( $btn ) {
		// Keep the first label: a second click inside 2s would otherwise save
		// "Copied!" as the original and leave the button stuck on it.
		if ( ! $btn.data( 'webpavopLabel' ) ) {
			$btn.data( 'webpavopLabel', $btn.html() );
		}
		clearTimeout( $btn.data( 'webpavopTimer' ) );

		$btn.html( '<span class="dashicons dashicons-yes" aria-hidden="true"></span> ' + escapeHtml( webpavopConfig.i18n.copied ) );
		// Clear, then set on the next tick: writing the same text again would
		// not change the region, and a second copy would go unannounced.
		const $live = $( '#webpavop-live' ).text( '' );
		setTimeout( function () {
			$live.text( webpavopConfig.i18n.copied );
		}, 50 );

		$btn.data( 'webpavopTimer', setTimeout( function () {
			$btn.html( $btn.data( 'webpavopLabel' ) );
			$( '#webpavop-live' ).text( '' );
		}, 2000 ) );
	}

	// -----------------------------------------------------------------------
	// Utility
	// -----------------------------------------------------------------------

	/**
	 * Escapes a string for safe HTML insertion.
	 *
	 * @param {string} str
	 * @returns {string}
	 */
	function escapeHtml( str ) {
		return String( str )
			.replace( /&/g,  '&amp;'  )
			.replace( /</g,  '&lt;'   )
			.replace( />/g,  '&gt;'   )
			.replace( /"/g,  '&quot;' )
			.replace( /'/g,  '&#039;' );
	}

}( jQuery ) );
