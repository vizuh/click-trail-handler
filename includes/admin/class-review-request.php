<?php
/**
 * One-time WordPress.org review request after the first attributed conversion.
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows a single dismissible notice on ClickTrail's own admin screens once the
 * site has a trusted conversion with full attribution (Conversions_Query). It
 * makes no external request: the review link is a plain link the administrator
 * may follow. State is one per-site option, so it survives updates and
 * reactivation and is separate for each site of a network.
 */
class Review_Request {

	public const OPTION     = 'clicutcl_review_request';
	public const ACTION     = 'clicutcl_review_request';
	public const CAPABILITY = 'manage_options';
	public const REVIEW_URL = 'https://wordpress.org/support/plugin/click-trail-handler/reviews/#new-post';

	/**
	 * Days the notice stays available after it was first shown, if never acted on.
	 */
	public const DISPLAY_DAYS = 14;

	/**
	 * Seconds between eligibility queries while the site has no attributed conversion.
	 */
	public const RECHECK_SECONDS = 43200;

	/**
	 * Transient that throttles the eligibility query.
	 */
	private const CHECK_TRANSIENT = 'clicutcl_review_request_checked';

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

		// Notice_Suppressor clears admin_notices on ClickTrail screens at
		// in_admin_header priority 1; adding this later keeps ClickTrail's own notice.
		add_action( 'in_admin_header', array( __CLASS__, 'hook_notice' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_action' ) );
	}

	/**
	 * Stored state with defaults.
	 *
	 * @return array{state:string,shown_at:int,eligible_at:int}
	 */
	public static function state(): array {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'state'       => isset( $raw['state'] ) && in_array( $raw['state'], array( 'pending', 'dismissed', 'reviewed', 'expired' ), true ) ? $raw['state'] : 'pending',
			'shown_at'    => isset( $raw['shown_at'] ) ? absint( $raw['shown_at'] ) : 0,
			'eligible_at' => isset( $raw['eligible_at'] ) ? absint( $raw['eligible_at'] ) : 0,
		);
	}

	/**
	 * Pure display decision.
	 *
	 * @param array $state          Output of state().
	 * @param bool  $can_manage     Current user has CAPABILITY.
	 * @param bool  $on_plugin_page Current screen is a ClickTrail screen.
	 * @param bool  $eligible       Site has an attributed conversion.
	 * @param int   $now            Current Unix time.
	 * @return bool
	 */
	public static function should_display( array $state, bool $can_manage, bool $on_plugin_page, bool $eligible, int $now ): bool {
		if ( ! $can_manage || ! $on_plugin_page || ! $eligible ) {
			return false;
		}
		if ( 'pending' !== ( $state['state'] ?? 'pending' ) ) {
			return false;
		}
		$shown_at = absint( $state['shown_at'] ?? 0 );
		return 0 === $shown_at || ( $now - $shown_at ) < self::DISPLAY_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Whether the site is eligible. A positive result is stored permanently; a
	 * negative one is re-queried at most every RECHECK_SECONDS.
	 *
	 * @return bool
	 */
	public static function is_eligible(): bool {
		$state = self::state();
		if ( $state['eligible_at'] > 0 ) {
			return true;
		}
		if ( false !== get_transient( self::CHECK_TRANSIENT ) ) {
			return false;
		}
		if ( Conversions_Query::has_attributed_conversion() ) {
			self::save( array_merge( $state, array( 'eligible_at' => time() ) ) );
			return true;
		}
		set_transient( self::CHECK_TRANSIENT, 1, self::RECHECK_SECONDS );
		return false;
	}

	/**
	 * Register the notice when this request should show it.
	 *
	 * @return void
	 */
	public static function hook_notice(): void {
		// Capability and screen first, so other admin pages never read the (non-autoloaded) option.
		if ( ! current_user_can( self::CAPABILITY ) || ! self::is_plugin_screen() ) {
			return;
		}
		$state = self::state();
		if ( ! self::should_display( $state, true, true, true, time() ) ) {
			return;
		}
		if ( ! self::should_display( $state, true, true, self::is_eligible(), time() ) ) {
			return;
		}
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
	}

	/**
	 * Print the notice and record the first display.
	 *
	 * @return void
	 */
	public static function render(): void {
		$state = self::state();
		if ( 0 === $state['shown_at'] ) {
			$state['shown_at'] = time();
			self::save( $state );
		} elseif ( ( time() - $state['shown_at'] ) >= self::DISPLAY_DAYS * DAY_IN_SECONDS ) {
			$state['state'] = 'expired';
			self::save( $state );
			return;
		}

		$review  = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&do=review' ), self::ACTION );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&do=dismiss' ), self::ACTION );
		?>
		<div class="notice notice-info clicutcl-notice clicutcl-review-request">
			<p><?php esc_html_e( 'ClickTrail has recorded an attributed conversion. If you\'ve had a chance to use the plugin, consider sharing your experience on WordPress.org. Your feedback helps us improve ClickTrail.', 'click-trail-handler' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $review ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'click-trail-handler' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens WordPress.org in a new tab)', 'click-trail-handler' ); ?></span></a>
				<a class="button" href="<?php echo esc_url( $dismiss ); ?>"><?php esc_html_e( 'Dismiss', 'click-trail-handler' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Record the administrator's choice. Both choices end the request for good.
	 *
	 * @return void
	 */
	public static function handle_action(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'click-trail-handler' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$do    = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$state = self::state();

		if ( 'review' === $do ) {
			$state['state'] = 'reviewed';
			self::save( $state );
			// Fixed destination, never taken from the request.
			add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_wordpress_org' ) );
			wp_safe_redirect( self::REVIEW_URL );
			exit;
		}

		$state['state'] = 'dismissed';
		self::save( $state );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=' . Conversions_Page::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Allow the review redirect to wordpress.org only.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_wordpress_org( $hosts ): array {
		$hosts   = is_array( $hosts ) ? $hosts : array();
		$hosts[] = 'wordpress.org';
		return $hosts;
	}

	/**
	 * Persist state (not autoloaded: read only on ClickTrail admin screens).
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Whether the current screen is one of ClickTrail's own admin pages.
	 *
	 * @return bool
	 */
	private static function is_plugin_screen(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen instanceof \WP_Screen && false !== strpos( (string) $screen->id, 'clicutcl' )
			&& false === strpos( (string) $screen->id, Setup_Wizard::PAGE_SLUG );
	}
}
