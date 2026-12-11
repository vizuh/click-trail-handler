<?php
/**
 * ClickTrail > Conversions screen and its CSV export.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free operational view of recent conversions and their attribution. It reads
 * Conversions_Query only; nothing new is collected for it.
 */
class Conversions_Page {

	public const PAGE_SLUG     = 'clicutcl-conversions';
	public const EXPORT_ACTION = 'clicutcl_export_conversions';
	public const CAPABILITY    = 'manage_options';
	public const FILTER_NONCE  = 'clicutcl_conversions_filter';
	public const WIZARD_FLAG   = 'clicutcl_wizard_done_';

	/**
	 * Register hooks. Idempotent.
	 *
	 * @return void
	 */
	public static function init(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;

		// After the core menu (priority 10) so the parent exists.
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 20 );
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( __CLASS__, 'handle_export' ) );
	}

	/**
	 * Add the submenu directly under Settings.
	 *
	 * @return void
	 */
	public static function register_page(): void {
		add_submenu_page(
			'clicutcl-settings',
			__( 'Conversions', 'click-trail-handler' ),
			__( 'Conversions', 'click-trail-handler' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render' ),
			1
		);
	}

	/**
	 * Admin URL of this screen.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Whether this request carried a filter nonce that no longer verifies.
	 *
	 * @var bool
	 */
	private static bool $filters_expired = false;

	/**
	 * Filters from the current request. Read only when the filter form's nonce is
	 * valid (pagination links keep it); otherwise the screen shows everything.
	 *
	 * @return array
	 */
	private static function request_filters(): array {
		if ( ! isset( $_GET['_ctnonce'] ) ) {
			return Conversions_Query::normalize_filters( array() );
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_ctnonce'] ) ), self::FILTER_NONCE ) ) {
			self::$filters_expired = true;
			return Conversions_Query::normalize_filters( array() );
		}
		$raw = array();
		foreach ( array( 'from', 'to', 'integration', 'event', 'status', 'source', 'search' ) as $key ) {
			$raw[ $key ] = isset( $_GET[ 'ct_' . $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ 'ct_' . $key ] ) ) : '';
		}
		return Conversions_Query::normalize_filters( $raw );
	}

	/**
	 * Flag the next Conversions screen view for this user as the wizard's landing.
	 *
	 * @return void
	 */
	public static function flag_wizard_done(): void {
		set_transient( self::WIZARD_FLAG . get_current_user_id(), 1, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Whether any filter is set.
	 *
	 * @param array $filters Normalized filters.
	 * @return bool
	 */
	private static function has_filters( array $filters ): bool {
		return array() !== array_filter( $filters, static fn( $v ) => '' !== $v );
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view conversions.', 'click-trail-handler' ), 403 );
		}

		$filters = self::request_filters();
		?>
		<div class="wrap clicktrail-logs-wrap clicutcl-conversions">
			<h1><?php esc_html_e( 'Conversions', 'click-trail-handler' ); ?></h1>
			<p class="description"><?php esc_html_e( 'See the acquisition sources associated with conversions captured by ClickTrail.', 'click-trail-handler' ); ?></p>
			<?php
			if ( false !== get_transient( self::WIZARD_FLAG . get_current_user_id() ) ) {
				delete_transient( self::WIZARD_FLAG . get_current_user_id() );
				echo '<div class="notice notice-success clicutcl-notice inline"><p>' . esc_html__( 'Setup saved. Capture is on. Configuration is not the same as a verified result: send one test conversion to confirm attribution works on this site.', 'click-trail-handler' ) . '</p></div>';
			}

			if ( self::$filters_expired ) {
				echo '<div class="notice notice-warning clicutcl-notice inline"><p>' . esc_html__( 'This filtered link has expired, so all conversions are shown. Apply the filters again before exporting.', 'click-trail-handler' ) . '</p></div>';
			}

			if ( ! Conversions_Query::storage_ready() ) {
				self::render_state(
					__( 'Conversion storage is not ready yet', 'click-trail-handler' ),
					__( 'ClickTrail could not confirm its conversion table is up to date. This usually resolves on the next admin page load after an update. If it persists, the database user may lack permission to alter tables.', 'click-trail-handler' ),
					admin_url( 'admin.php?page=clicutcl-diagnostics' ),
					__( 'Open Diagnostics', 'click-trail-handler' )
				);
				echo '</div>';
				return;
			}

			$table = new Conversions_List_Table( $filters );
			$table->prepare_items();
			$total = (int) $table->get_pagination_arg( 'total_items' );

			if ( 0 === $total && ! self::has_filters( $filters ) ) {
				self::render_first_run_state();
				echo '</div>';
				return;
			}

			self::render_filters( $filters );
			?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
				<?php
				if ( self::has_filters( $filters ) ) {
					wp_nonce_field( self::FILTER_NONCE, '_ctnonce', false );
				}
				foreach ( $filters as $key => $value ) {
					if ( '' !== $value ) {
						printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( 'ct_' . $key ), esc_attr( $value ) );
					}
				}
				$table->display();
				?>
			</form>
			<p class="description">
				<?php esc_html_e( 'Times are shown in the site timezone. Last touch is the most recent campaign touch; when only one touch was recorded, both columns show it. A dash means the value was not recorded, which is normal for direct and many organic visits.', 'click-trail-handler' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Not listed: conversions where your consent settings required marketing consent and the visitor had not granted it, conversions older than the touch-event retention period, events sent from visitors\' browsers (which ClickTrail cannot verify), and CRM stage updates sent to the lifecycle endpoint (they update a lead that is already listed).', 'click-trail-handler' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Filter bar and export button.
	 *
	 * @param array $filters Normalized filters.
	 * @return void
	 */
	private static function render_filters( array $filters ): void {
		$integrations = Conversions_Query::integrations();
		$events       = Conversions_Query::event_labels();
		$statuses     = Conversions_Query::status_labels();
		?>
		<form method="get" class="clicutcl-conv-filters" role="search" aria-label="<?php esc_attr_e( 'Filter conversions', 'click-trail-handler' ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
			<?php wp_nonce_field( self::FILTER_NONCE, '_ctnonce', false ); ?>
			<p class="search-box" style="float:none;display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:12px 0;">
				<label>
					<span class="screen-reader-text"><?php esc_html_e( 'From date', 'click-trail-handler' ); ?></span>
					<?php esc_html_e( 'From', 'click-trail-handler' ); ?>
					<input type="date" name="ct_from" value="<?php echo esc_attr( $filters['from'] ); ?>">
				</label>
				<label>
					<?php esc_html_e( 'To', 'click-trail-handler' ); ?>
					<input type="date" name="ct_to" value="<?php echo esc_attr( $filters['to'] ); ?>">
				</label>
				<label>
					<span class="screen-reader-text"><?php esc_html_e( 'Integration', 'click-trail-handler' ); ?></span>
					<select name="ct_integration">
						<option value=""><?php esc_html_e( 'All integrations', 'click-trail-handler' ); ?></option>
						<?php foreach ( $integrations as $key ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['integration'], $key ); ?>><?php echo esc_html( Conversions_Query::integration_label( $key ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span class="screen-reader-text"><?php esc_html_e( 'Conversion type', 'click-trail-handler' ); ?></span>
					<select name="ct_event">
						<option value=""><?php esc_html_e( 'All conversion types', 'click-trail-handler' ); ?></option>
						<?php foreach ( $events as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['event'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span class="screen-reader-text"><?php esc_html_e( 'Attribution status', 'click-trail-handler' ); ?></span>
					<select name="ct_status">
						<option value=""><?php esc_html_e( 'Any attribution', 'click-trail-handler' ); ?></option>
						<?php foreach ( $statuses as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['status'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span class="screen-reader-text"><?php esc_html_e( 'Search campaign, source, medium or landing page', 'click-trail-handler' ); ?></span>
					<input type="search" name="ct_search" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Campaign, source, medium or page', 'click-trail-handler' ); ?>">
				</label>
				<?php submit_button( __( 'Filter', 'click-trail-handler' ), 'secondary', '', false ); ?>
				<?php if ( self::has_filters( $filters ) ) : ?>
					<a class="button-link" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Reset filters', 'click-trail-handler' ); ?></a>
				<?php endif; ?>
			</p>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="clicutcl-conv-export">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::EXPORT_ACTION ); ?>">
			<?php
			wp_nonce_field( self::EXPORT_ACTION );
			foreach ( $filters as $key => $value ) {
				printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( 'ct_' . $key ), esc_attr( $value ) );
			}
			submit_button( __( 'Export CSV', 'click-trail-handler' ), 'secondary', 'clicutcl_export', false );
			?>
			<span class="description">
				<?php
				/* translators: %s: maximum number of rows. */
				echo esc_html( sprintf( __( 'Exports every conversion matching these filters (up to %s rows). Click IDs, visitor IDs and form contents are not included.', 'click-trail-handler' ), number_format_i18n( Conversions_Query::MAX_EXPORT_ROWS ) ) );
				?>
			</span>
		</form>
		<?php
	}

	/**
	 * Guided empty state for a site with no conversions yet.
	 *
	 * @return void
	 */
	private static function render_first_run_state(): void {
		$capture_on = true;
		if ( class_exists( '\\CLICUTCL\\Settings\\Attribution_Settings' ) ) {
			$settings   = new \CLICUTCL\Settings\Attribution_Settings();
			$capture_on = $settings->is_attribution_enabled();
		}
		if ( ! $capture_on ) {
			self::render_state(
				__( 'Capture is turned off', 'click-trail-handler' ),
				__( 'ClickTrail is not recording campaign data, so conversions cannot be attributed. Turn on Capture to start.', 'click-trail-handler' ),
				admin_url( 'admin.php?page=clicutcl-settings&tab=capture' ),
				__( 'Open Capture settings', 'click-trail-handler' )
			);
			return;
		}

		$forms = class_exists( '\\CLICUTCL\\Admin\\Setup_Detector' ) ? Setup_Detector::active_form_labels() : array();
		$store = class_exists( '\\CLICUTCL\\Admin\\Setup_Detector' ) && ( Setup_Detector::detect_woocommerce() || Setup_Detector::detect_edd() );
		$other = class_exists( '\\CLICUTCL\\Admin\\Setup_Detector' ) && Setup_Detector::detect_ultimate_member();
		if ( ! $other && class_exists( '\\CLICUTCL\\Tracking\\Settings' ) ) {
			$other = \CLICUTCL\Tracking\Settings::feature_enabled( 'external_webhooks' );
		}
		if ( array() === $forms && ! $store && ! $other ) {
			self::render_state(
				__( 'No supported form or store plugin detected', 'click-trail-handler' ),
				__( 'Conversions appear here when a supported form plugin, WooCommerce, Easy Digital Downloads, Ultimate Member or a signed Calendly, HubSpot or Typeform webhook records a conversion. Set one up, then send a test.', 'click-trail-handler' ),
				admin_url( 'admin.php?page=clicutcl-settings&tab=forms' ),
				__( 'See supported integrations', 'click-trail-handler' )
			);
			return;
		}

		$detected = implode( ', ', array_merge( $forms, $store ? array( Setup_Detector::detect_woocommerce() ? 'WooCommerce' : 'Easy Digital Downloads' ) : array() ) );
		$test_url = add_query_arg(
			array(
				'utm_source'   => 'clicktrail-test',
				'utm_medium'   => 'test',
				'utm_campaign' => 'setup-check',
			),
			home_url( '/' )
		);
		?>
		<div class="clicktrail-card" style="max-width:760px;margin-top:16px;">
			<div class="clicktrail-card__body" style="padding:16px 20px;">
				<h2><?php esc_html_e( 'Waiting for your first conversion', 'click-trail-handler' ); ?></h2>
				<p>
					<?php
					if ( '' === $detected ) {
						esc_html_e( 'Run one test to see attribution here:', 'click-trail-handler' );
					} else {
						/* translators: %s: comma-separated list of detected plugins. */
						echo esc_html( sprintf( __( 'Detected: %s. Run one test to see attribution here:', 'click-trail-handler' ), $detected ) );
					}
					?>
				</p>
				<ol>
					<li>
						<?php esc_html_e( 'Open a private browser window (your own logged-in admin visits are not tracked) and visit:', 'click-trail-handler' ); ?>
						<br><code><?php echo esc_html( $test_url ); ?></code>
					</li>
					<li><?php esc_html_e( 'Accept marketing cookies if your site shows a consent banner.', 'click-trail-handler' ); ?></li>
					<li><?php esc_html_e( 'Go to another page, then send a form or place a test order.', 'click-trail-handler' ); ?></li>
					<li><?php esc_html_e( 'Reload this screen. The conversion should show source "clicktrail-test" and campaign "setup-check".', 'click-trail-handler' ); ?></li>
				</ol>
				<p class="description">
					<?php esc_html_e( 'Not seeing it? Form plugins that need ClickTrail fields (Gravity Forms, WPForms, Formidable, Forminator) can add them in one click under Settings > Forms. Diagnostics checks for missing fields and cache conflicts.', 'click-trail-handler' ); ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=clicutcl-settings&tab=forms' ) ); ?>"><?php esc_html_e( 'Check form setup', 'click-trail-handler' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=clicutcl-diagnostics' ) ); ?>"><?php esc_html_e( 'Run diagnostics', 'click-trail-handler' ); ?></a>
				</p>
				<p class="description">
					<?php esc_html_e( 'Conversions recorded before this screen existed are listed when ClickTrail stored them in its touch-event table (since version 1.9.0) and they are within the retention period. Older conversions keep their attribution in the form entry or order itself.', 'click-trail-handler' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Generic empty state with one next action.
	 *
	 * @param string $title  Heading.
	 * @param string $body   Explanation.
	 * @param string $url    Action URL.
	 * @param string $action Action label.
	 * @return void
	 */
	private static function render_state( string $title, string $body, string $url, string $action ): void {
		?>
		<div class="clicktrail-card" style="max-width:760px;margin-top:16px;">
			<div class="clicktrail-card__body" style="padding:16px 20px;">
				<h2><?php echo esc_html( $title ); ?></h2>
				<p><?php echo esc_html( $body ); ?></p>
				<p><a class="button button-primary" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $action ); ?></a></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Stream the filtered CSV. POST with a nonce and the same capability as the screen.
	 *
	 * @return void
	 */
	public static function handle_export(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to export conversions.', 'click-trail-handler' ), 403 );
		}
		check_admin_referer( self::EXPORT_ACTION );

		if ( ! Conversions_Query::storage_ready() ) {
			wp_die( esc_html__( 'Conversion storage is not ready. Open Diagnostics for details.', 'click-trail-handler' ), 503 );
		}

		$raw = array();
		foreach ( array( 'from', 'to', 'integration', 'event', 'status', 'source', 'search' ) as $key ) {
			$raw[ $key ] = isset( $_POST[ 'ct_' . $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'ct_' . $key ] ) ) : '';
		}
		$filters = Conversions_Query::normalize_filters( $raw );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="clicktrail-conversions-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = new \SplFileObject( 'php://output', 'w' );
		// UTF-8 byte order mark so spreadsheet apps read non-ASCII campaign names correctly.
		$out->fwrite( "\xEF\xBB\xBF" );
		self::write_csv( $out, $filters );
		exit;
	}

	/**
	 * Write the header and every matching row to a stream.
	 *
	 * @param \SplFileObject $out     Writable stream.
	 * @param array          $filters Normalized filters.
	 * @return int Rows written.
	 */
	public static function write_csv( \SplFileObject $out, array $filters ): int {
		$out->fputcsv( Conversions_Query::csv_header(), ',', '"', '' );
		return Conversions_Query::each(
			$filters,
			static function ( array $row ) use ( $out ) {
				$out->fputcsv( Conversions_Query::csv_row( $row ), ',', '"', '' );
				return true;
			}
		);
	}
}
