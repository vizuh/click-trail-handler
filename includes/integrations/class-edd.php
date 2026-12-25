<?php
/**
 * Easy Digital Downloads Integration
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations;

use CLICUTCL\Consent\Decision_V1;
use CLICUTCL\Consent\Snapshot_V1;
use CLICUTCL\Core\Attribution_Provider;
use CLICUTCL\Privacy\Edd_Order_Privacy;
use CLICUTCL\Privacy\Woo_Order_Privacy;
use CLICUTCL\Server_Side\Consent;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Tracking\Bot_Request;
use CLICUTCL\Tracking\Claim_Lock;
use CLICUTCL\Tracking\Identity_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Edd
 *
 * Needs the EDD 3.0+ order tables and `edd_*_order_meta()` API; EDD 2.x payments are not supported.
 * Attribution is written when the order is built (the checkout request still carries the buyer's
 * cookies, including for off-site gateways), and one `purchase` is emitted from the confirmation
 * receipt. With `purchase_trigger = paid` the server copy is also sent when the order completes,
 * so a buyer who pays off-site and never returns is still counted.
 */
class Edd {
	/**
	 * Order meta key for the consent snapshot captured at checkout.
	 */
	public const CONSENT_META_KEY = '_clicutcl_consent';

	/**
	 * Order meta key marking the receipt purchase as emitted (same key as WooCommerce orders).
	 * Retention and subject erase keep it; see `Edd_Order_Privacy`.
	 */
	public const SENT_META_KEY = Edd_Order_Privacy::SENT_MARKER_KEY;

	/**
	 * Prefix for the per-order receipt dispatch lock (object cache key or option name).
	 */
	public const PURCHASE_LOCK_PREFIX = 'clicutcl_edd_purchase_lock_';

	/**
	 * Seconds a receipt dispatch lock may be held before it is considered stale.
	 */
	private const PURCHASE_LOCK_TTL = 30;

	/**
	 * Order statuses whose receipt is a completed sale.
	 *
	 * Deliberately narrower than `edd_get_complete_order_statuses()`, which also lists
	 * refunded and revoked orders: a purchase must not fire for those.
	 */
	private const PAID_STATUSES = array( 'complete', 'completed', 'publish' );

	/**
	 * Purchase marker channels, shared with WooCommerce orders (`server`, `browser`; `yes` is both).
	 */
	private const PURCHASE_CHANNEL_SERVER  = 'server';
	private const PURCHASE_CHANNEL_BROWSER = 'browser';

	/**
	 * Order the current request built at checkout, or 0.
	 *
	 * @var int
	 */
	private $built_order_id = 0;

	/**
	 * Initialize hooks.
	 */
	public function init() {
		if ( ! class_exists( 'Easy_Digital_Downloads' ) || ! function_exists( 'edd_update_order_meta' ) ) {
			return;
		}

		add_action( 'edd_built_order', array( $this, 'save_order_attribution' ), 10, 2 );
		add_action( 'edd_order_receipt_before_table', array( $this, 'push_purchase_event' ), 10, 2 );
		// EDD 3.x relays every order status transition to this legacy action (`includes/orders/functions/transitions.php`).
		add_action( 'edd_update_payment_status', array( $this, 'on_status_change' ), 20, 3 );
	}

	/**
	 * Save the buyer's consent snapshot and attribution on a freshly built order.
	 *
	 * @param int   $order_id   Order ID.
	 * @param array $order_data Order data EDD built the order from (unused).
	 */
	public function save_order_attribution( $order_id, $order_data = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Parameter provided by the edd_built_order hook signature.
		$order_id = absint( $order_id );
		if ( ! $order_id || ! $this->is_customer_request_context() ) {
			return;
		}

		$this->built_order_id = $order_id;

		// Persist the buyer's consent snapshot regardless of attribution presence so
		// later requests without a visitor cookie can still honor checkout-time consent.
		$this->update_meta( $order_id, self::CONSENT_META_KEY, wp_json_encode( Consent::snapshot() ) );

		// A denied checkout must not accept stale cookie attribution values.
		if ( ! Attribution_Provider::should_populate() ) {
			return;
		}

		foreach ( Attribution_Provider::get_payload() as $key => $value ) {
			$meta_key = '_clicutcl_' . sanitize_key( (string) $key );

			// The cookie payload is client-controlled and the provider does not allowlist keys:
			// write only attribution keys the privacy lifecycle manages, never plugin state such as
			// the consent snapshot just stored or the sent marker.
			if ( ! is_scalar( $value ) || ! Woo_Order_Privacy::is_attribution_meta_key( $meta_key ) ) {
				continue;
			}

			$this->update_meta( $order_id, $meta_key, sanitize_text_field( (string) $value ) );
		}
	}

	/**
	 * Output a GA4-ready purchase on the receipt and dispatch the server copy, once per order.
	 *
	 * @param object $order Receipt order (`EDD\Orders\Order`).
	 * @param array  $args  `[edd_receipt]` arguments (unused).
	 */
	public function push_purchase_event( $order, $args = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Parameter provided by the edd_order_receipt_before_table hook signature.
		if ( ! is_object( $order ) || empty( $order->id ) || 'sale' !== (string) ( $order->type ?? 'sale' ) ) {
			return;
		}

		// A buyer opens the receipt as a page. A REST request that renders one is the block editor: EDD's receipt
		// block previews a random completed order there, and that order's purchase must not be used up.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		// Receipt output is browser-side: it uses the visitor's current consent, never
		// the order's historical grant, so a withdrawal wins.
		if ( ! Consent::marketing_allowed() ) {
			return;
		}

		// A crawler, link-preview fetcher or read-aloud agent opening the receipt is not the buyer:
		// emit nothing and leave the marker untouched so the buyer's own load still counts.
		$bot_token = Bot_Request::matched_token();
		if ( '' !== $bot_token ) {
			Bot_Request::log_gated( 'edd_receipt', absint( $order->id ), $bot_token );
			return;
		}

		// The receipt is a funnel step for any status, reported apart from the purchase.
		$this->render_thank_you_view( $order );

		if ( ! in_array( (string) $order->status, self::PAID_STATUSES, true ) ) {
			return;
		}

		if ( Attribution_Settings::PURCHASE_TRIGGER_PAID === Attribution_Settings::get_purchase_trigger() ) {
			$this->push_paid_purchase_event( $order );
			return;
		}

		// An order older than the retention window has had its ClickTrail meta (including the
		// consent snapshot) expired, so a receipt opened from an old email or account page must
		// not count it again. An unreadable creation date is treated the same way: a missed
		// purchase is recoverable, a duplicate one is not.
		// The completed date counts first: an order created long ago and paid later is fresh.
		$completed = (string) ( $order->date_completed ?? '' );
		$date      = '' !== trim( $completed ) && 0 !== strpos( $completed, '0000' ) ? $completed : (string) $order->date_created;
		if ( ! $this->is_within_retention( $date ) ) {
			return;
		}

		$order_id = absint( $order->id );

		if ( $this->is_purchase_sent( $order_id ) ) {
			return;
		}

		// The marker is a read-then-write: two concurrent receipt loads both pass it.
		// Claim the order atomically before building or emitting anything.
		$lock = $this->claim_purchase( $order_id );
		if ( '' === $lock ) {
			return;
		}

		try {
			// A request that finished between our first read and our claim has already emitted.
			if ( $this->is_purchase_sent( $order_id ) ) {
				return;
			}

			$attribution = $this->collect_order_attribution( $order_id );
			$payload     = $this->build_purchase_payload( $order, $attribution );
			$defaults    = $payload;

			/**
			 * Filter the final EDD purchase payload before ClickTrail pushes it into
			 * `dataLayer` and the server-side dispatcher.
			 *
			 * @param array  $payload Purchase payload.
			 * @param object $order   EDD order.
			 */
			$payload   = apply_filters( 'clicutcl_edd_purchase_payload', $payload, $order );
			$payload   = is_array( $payload ) ? wp_parse_args( $payload, $defaults ) : $defaults;
			$datalayer = $this->build_purchase_datalayer_payload( $payload, $this->flatten_attribution( $attribution ) );

			$result = $this->send_server_purchase( $order_id, $payload, $this->get_order_consent_authority( $order_id ) );
			?>
			<script>
				window.dataLayer = window.dataLayer || [];
				window.dataLayer.push(<?php echo wp_json_encode( $datalayer ); ?>);
			</script>
			<?php

			if ( $this->should_mark_sent( $result ) ) {
				$this->update_meta( $order_id, self::SENT_META_KEY, 'yes' );
			}
		} finally {
			Claim_Lock::release( self::PURCHASE_LOCK_PREFIX . $order_id, $lock );
		}
	}

	/**
	 * Receipt in `paid` mode for a completed sale: push the browser `purchase` when the browser channel is
	 * open and send the server copy when the status hook has not.
	 *
	 * The caller has applied the consent, bot and paid-status gates.
	 *
	 * @param object $order Receipt order (`EDD\Orders\Order`).
	 * @return void
	 */
	private function push_paid_purchase_event( $order ): void {
		$order_id = absint( $order->id );
		if ( $this->is_purchase_channel_done( $order_id, self::PURCHASE_CHANNEL_BROWSER ) && $this->is_purchase_channel_done( $order_id, self::PURCHASE_CHANNEL_SERVER ) ) {
			return;
		}

		// The completed date counts first, as in the legacy receipt path.
		$completed = (string) ( $order->date_completed ?? '' );
		$date      = '' !== trim( $completed ) && 0 !== strpos( $completed, '0000' ) ? $completed : (string) $order->date_created;
		if ( ! $this->is_within_retention( $date ) ) {
			return;
		}

		$lock = $this->claim_purchase( $order_id );
		if ( '' === $lock ) {
			return;
		}

		try {
			// The receipt is the buyer's own page load, so the identity keeps live semantics (and the user agent);
			// the order consent rule still decides whether the server copy is sent.
			$attribution = $this->collect_order_attribution( $order_id );
			$payload     = $this->build_filtered_purchase_payload( $order, $attribution, null );

			// Claim_Lock::acquire() is not reentrant: the server copy uses the claim this request holds.
			$this->dispatch_purchase_locked( $order, $payload, $this->get_order_consent_authority( $order_id ) );

			if ( ! $this->is_purchase_channel_done( $order_id, self::PURCHASE_CHANNEL_BROWSER ) ) {
				$datalayer = $this->build_purchase_datalayer_payload( $payload, $this->flatten_attribution( $attribution ) );
				?>
			<script>
				window.dataLayer = window.dataLayer || [];
				window.dataLayer.push(<?php echo wp_json_encode( $datalayer ); ?>);
			</script>
				<?php
				$this->mark_purchase_channel( $order_id, self::PURCHASE_CHANNEL_BROWSER );
			}
		} finally {
			Claim_Lock::release( self::PURCHASE_LOCK_PREFIX . $order_id, $lock );
		}
	}

	/**
	 * Server `purchase` when a sale completes outside the receipt, in `paid` mode (`edd_update_payment_status`).
	 *
	 * Renewals (`edd_subscription`), refunds and every status outside PAID_STATUSES are ignored.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $new_status New status.
	 * @param string $old_status Previous status (unused: the marker makes repeated transitions harmless).
	 * @return void
	 */
	public function on_status_change( $order_id, $new_status, $old_status = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Parameter provided by the edd_update_payment_status hook signature.
		if ( Attribution_Settings::PURCHASE_TRIGGER_PAID !== Attribution_Settings::get_purchase_trigger() ) {
			return;
		}

		$order_id = absint( $order_id );
		if ( ! $order_id || ! in_array( (string) $new_status, self::PAID_STATUSES, true ) || ! function_exists( 'edd_get_order' ) ) {
			return;
		}

		$order = edd_get_order( $order_id );
		if ( ! is_object( $order ) || 'sale' !== (string) ( $order->type ?? '' ) || ! in_array( (string) ( $order->status ?? '' ), self::PAID_STATUSES, true ) ) {
			return;
		}

		if ( $this->is_purchase_channel_done( $order_id, self::PURCHASE_CHANNEL_SERVER ) ) {
			return;
		}

		$lock = $this->claim_purchase( $order_id );
		if ( '' === $lock ) {
			// The receipt (or a concurrent transition) holds the claim and dispatches.
			return;
		}

		try {
			$authority = $this->get_order_consent_authority( $order_id );
			$payload   = $this->build_filtered_purchase_payload( $order, $this->collect_order_attribution( $order_id ), $authority );
			$this->dispatch_purchase_locked( $order, $payload, $authority );
		} finally {
			Claim_Lock::release( self::PURCHASE_LOCK_PREFIX . $order_id, $lock );
		}
	}

	/**
	 * Dispatch the server `purchase` while the caller holds the order's purchase lock (never acquires it).
	 *
	 * Re-reads the marker, refuses an order created before the retention window, and marks the server channel
	 * only for a sent, queued or duplicate result: a skipped `disabled`, `consent_denied` or `missing_endpoint`
	 * leaves it open.
	 *
	 * @param object    $order     EDD order.
	 * @param array     $payload   Filtered purchase payload.
	 * @param bool|null $authority Explicit consent decision, or null for live request semantics.
	 * @return void
	 */
	private function dispatch_purchase_locked( $order, array $payload, ?bool $authority ): void {
		$order_id = absint( $order->id );
		if ( $this->is_purchase_channel_done( $order_id, self::PURCHASE_CHANNEL_SERVER ) || ! $this->is_within_retention( (string) $order->date_created ) ) {
			return;
		}

		$result = $this->send_server_purchase( $order_id, $payload, $authority );
		if ( $this->should_mark_server_sent( $result ) ) {
			$this->mark_purchase_channel( $order_id, self::PURCHASE_CHANNEL_SERVER );
		}
	}

	/**
	 * Send the server `purchase` under a consent decision from get_order_consent_authority().
	 *
	 * A denial sends nothing and returns a skipped `consent_denied` result.
	 *
	 * @param int       $order_id  Order ID.
	 * @param array     $payload   Filtered purchase payload.
	 * @param bool|null $authority Explicit consent decision, or null for live request semantics.
	 * @return \CLICUTCL\Server_Side\Adapter_Result
	 */
	private function send_server_purchase( int $order_id, array $payload, ?bool $authority ) {
		$denied = null === $authority ? Consent::is_required() && ! Consent::marketing_allowed() : ! $authority;
		if ( $denied ) {
			return \CLICUTCL\Server_Side\Adapter_Result::skipped( 'consent_denied' );
		}

		if ( null !== $authority ) {
			// Outbound consent comes from the order, never from a payload filter or the requester's cookie.
			$snapshot           = Snapshot_V1::normalize( (string) edd_get_order_meta( $order_id, self::CONSENT_META_KEY, true ) );
			$payload['consent'] = empty( $snapshot ) ? Snapshot_V1::capture( array(), false ) : $snapshot;
		}

		return null === $authority ? Dispatcher::dispatch_commerce_event( $payload ) : Dispatcher::dispatch_commerce_event( $payload, $authority );
	}

	/**
	 * Build the purchase payload and apply `clicutcl_edd_purchase_payload`, as the receipt does.
	 *
	 * @param object    $order       EDD order.
	 * @param array     $attribution Nested order attribution.
	 * @param bool|null $authority   Explicit consent decision for the identity block, or null for live consent.
	 * @return array<string,mixed>
	 */
	private function build_filtered_purchase_payload( $order, array $attribution, ?bool $authority ): array {
		$payload  = $this->build_purchase_payload( $order, $attribution, $authority );
		$defaults = $payload;

		/** This filter is documented in push_purchase_event(). */
		$payload = apply_filters( 'clicutcl_edd_purchase_payload', $payload, $order );

		return is_array( $payload ) ? wp_parse_args( $payload, $defaults ) : $defaults;
	}

	/**
	 * Decide who holds consent authority for a server `purchase`.
	 *
	 * A customer request with a live consent state keeps live semantics (null). A customer request without
	 * one (a gateway callback) and every other request (wp-admin, cron, WP-CLI) are decided by the order's
	 * checkout snapshot. A missing snapshot fails closed when consent is required.
	 *
	 * admin-ajax and REST count as customer requests because EDD checks out through them, but they can also be
	 * a staff member's, so there the order decides before the cookie does. An unexpired denial stored at
	 * checkout is final, and where consent is required only an unexpired stored grant lets the request go on to
	 * its cookie, which can then only withdraw it. In geo mode the requester's location says nothing about the
	 * buyer's, so it counts as required there; a checkout from outside the consent region stored that no
	 * consent was needed, which is such a grant. Without one the answer is no: imports, orders made by EDD's
	 * REST ability and orders whose data was erased have no snapshot, an unanswered checkout stored no decision,
	 * and an expired one no longer proves any. A checkout stores its snapshot while EDD builds the order, before
	 * it can complete. On the front end the cookie decides: the consent bridge also stores a denial when the
	 * banner timed out unanswered, and the buyer may have answered since.
	 *
	 * @param int $order_id Order ID.
	 * @return bool|null
	 */
	private function get_order_consent_authority( int $order_id ): ?bool {
		$snapshot = Snapshot_V1::normalize( (string) edd_get_order_meta( $order_id, self::CONSENT_META_KEY, true ) );

		if ( $this->is_customer_request_context() ) {
			if ( Consent::has_state() ) {
				if ( ! $this->is_ajax_or_rest_request() ) {
					return null;
				}

				$current = ! empty( $snapshot ) && ( null === $snapshot['expires_at'] || $snapshot['expires_at'] > time() );
				if ( $current && ! empty( $snapshot['marketing'] ) ) {
					return null;
				}
				if ( $current && Decision_V1::DECISION_DENIED === $snapshot['decision'] ) {
					return false;
				}

				return Consent::is_required_for_queue() ? false : null;
			}
			if ( ! empty( $snapshot ) ) {
				return ! empty( $snapshot['marketing'] );
			}
			// The front end is the buyer's receipt: their own location counts.
			$required = $this->is_ajax_or_rest_request() ? Consent::is_required_for_queue() : Consent::is_required();
		} else {
			$required = Consent::is_required_for_queue();
		}

		if ( ! $required ) {
			return true;
		}

		return ! empty( $snapshot['marketing'] );
	}

	/**
	 * Whether the purchase marker records a channel as done (`server`, `browser`; `yes` means both).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $channel  `server` or `browser`.
	 * @return bool
	 */
	private function is_purchase_channel_done( int $order_id, string $channel ): bool {
		return WooCommerce::marker_has_channel( (string) edd_get_order_meta( $order_id, self::SENT_META_KEY, true ), $channel );
	}

	/**
	 * Add a channel to the purchase marker (union with what is already recorded).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $channel  `server` or `browser`.
	 * @return void
	 */
	private function mark_purchase_channel( int $order_id, string $channel ): void {
		$this->update_meta( $order_id, self::SENT_META_KEY, WooCommerce::marker_with_channel( (string) edd_get_order_meta( $order_id, self::SENT_META_KEY, true ), $channel ) );
	}

	/**
	 * Whether a server dispatch closes the server channel: sent, queued or a confirmed duplicate.
	 *
	 * @param \CLICUTCL\Server_Side\Adapter_Result $result Dispatch result.
	 * @return bool
	 */
	private function should_mark_server_sent( $result ): bool {
		if ( ! is_object( $result ) ) {
			return false;
		}
		if ( ! empty( $result->skipped ) ) {
			return 'duplicate_event' === (string) $result->message;
		}
		if ( ! empty( $result->success ) ) {
			return true;
		}

		$meta = isset( $result->meta ) && is_array( $result->meta ) ? $result->meta : array();
		return ! empty( $meta['queued'] );
	}

	/**
	 * Print the `ct_thank_you_view` funnel step for the receipt, once per order per tab session.
	 *
	 * @param object $order Receipt order.
	 * @return void
	 */
	private function render_thank_you_view( $order ): void {
		$order_id  = absint( $order->id );
		$status    = sanitize_key( (string) $order->status );
		$datalayer = array(
			'event'             => 'ct_thank_you_view',
			'event_id'          => 'thank_you_view_edd_' . $order_id,
			'datalayer_version' => '2.0.0',
			'thank_you'         => array(
				'context'        => 'order_confirmation',
				'order_status'   => $status,
				'payment_state'  => in_array( $status, self::PAID_STATUSES, true ) ? 'paid' : 'unpaid',
				'transaction_id' => sanitize_text_field( (string) $order->get_number() ),
			),
		);
		$marker    = 'ct_thankyou_view_edd_' . $order_id;
		?>
			<script>
				(function () {
					var key = <?php echo wp_json_encode( $marker ); ?>;
					try {
						if (window.sessionStorage.getItem(key)) { return; }
						window.sessionStorage.setItem(key, '1');
					} catch (e) {}
					window.dataLayer = window.dataLayer || [];
					window.dataLayer.push(<?php echo wp_json_encode( $datalayer ); ?>);
				}());
			</script>
		<?php
	}

	/**
	 * Whether an order is young enough for the receipt to emit its purchase.
	 *
	 * @param string $date_created Order completed (else creation) date, `Y-m-d H:i:s` in UTC (EDD 3.x).
	 * @return bool
	 */
	private function is_within_retention( string $date_created ): bool {
		// strtotime( ' UTC' ) is "now", so an empty date must be rejected before parsing.
		$created = '' === trim( $date_created ) ? false : strtotime( $date_created . ' UTC' );

		return false !== $created && $created >= time() - ( Edd_Order_Privacy::retention_days() * DAY_IN_SECONDS );
	}

	/**
	 * Claim the order's purchase and, once claimed, drop this request's cached order meta.
	 *
	 * The marker checks after the claim must see a marker another request saved since this one first read
	 * the order. `edd_get_order_meta()` reads through `get_metadata()`, which answers from the order's
	 * `edd_order_meta` object-cache entry once this request has read any of its meta.
	 *
	 * @param int $order_id Order ID.
	 * @return string Lock token, or '' when another request holds the claim.
	 */
	private function claim_purchase( int $order_id ): string {
		$lock = Claim_Lock::acquire( self::PURCHASE_LOCK_PREFIX . $order_id, self::PURCHASE_LOCK_TTL );
		if ( '' !== $lock ) {
			wp_cache_delete( $order_id, 'edd_order_meta' );
		}

		return $lock;
	}

	/**
	 * Whether the receipt purchase was already emitted for this order.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	protected function is_purchase_sent( int $order_id ): bool {
		return (bool) edd_get_order_meta( $order_id, self::SENT_META_KEY, true );
	}

	/**
	 * Write one order meta value through `update_metadata()`, which unslashes its input.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $key      Meta key.
	 * @param string $value    Meta value.
	 * @return void
	 */
	private function update_meta( int $order_id, string $key, string $value ): void {
		edd_update_order_meta( $order_id, $key, wp_slash( $value ) );
	}

	/**
	 * Whether the current request plausibly carries the buyer's cookies.
	 *
	 * EDD processes checkout through `admin-ajax.php` (`edd_process_checkout`) and its
	 * gateway REST routes, so admin AJAX and REST count. Cron, WP-CLI and plain admin
	 * screens (manual orders, imports) run with another person's cookies or none.
	 *
	 * @return bool
	 */
	private function is_customer_request_context(): bool {
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		if ( function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether this is an admin-ajax or REST request: EDD checks out through both, and staff use both.
	 *
	 * @return bool
	 */
	private function is_ajax_or_rest_request(): bool {
		return ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/**
	 * Whether this request is the checkout of this order: it built the order, or its EDD session holds the
	 * order's purchase key (PayPal and Stripe can complete an order in a second request).
	 *
	 * @param object $order EDD order.
	 * @return bool
	 */
	private function is_buyers_checkout_request( $order ): bool {
		if ( $this->built_order_id && absint( $order->id ) === $this->built_order_id ) {
			return true;
		}

		$session = function_exists( 'edd_get_purchase_session' ) ? edd_get_purchase_session() : null;
		$key     = (string) ( $order->payment_key ?? '' );

		return '' !== $key && is_array( $session ) && (string) ( $session['purchase_key'] ?? '' ) === $key;
	}

	/**
	 * Whether the dispatch outcome should consume the one-shot marker.
	 *
	 * The browser push has already been printed, so a skipped dispatch (delivery off,
	 * no endpoint) still counts; only an unqueued failure stays retryable on reload.
	 *
	 * @param \CLICUTCL\Server_Side\Adapter_Result $result Dispatch result.
	 * @return bool
	 */
	private function should_mark_sent( $result ): bool {
		if ( ! is_object( $result ) ) {
			return false;
		}
		if ( ! empty( $result->skipped ) || ! empty( $result->success ) ) {
			return true;
		}

		$meta = isset( $result->meta ) && is_array( $result->meta ) ? $result->meta : array();
		return ! empty( $meta['queued'] );
	}

	/**
	 * Gather attribution saved on the order (first/last touch plus top-level keys).
	 *
	 * Never falls back to the viewer's cookie: a receipt link can be opened by someone
	 * other than the buyer.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string,mixed>
	 */
	private function collect_order_attribution( int $order_id ): array {
		$attribution = array(
			'first_touch' => array(),
			'last_touch'  => array(),
		);

		foreach ( (array) edd_get_order_meta( $order_id ) as $key => $values ) {
			$key   = (string) $key;
			$value = is_array( $values ) ? reset( $values ) : $values;
			// Plugin state (consent, sent markers, `_clicutcl_woo_*`) and unknown keys never leave as attribution.
			if ( ! is_scalar( $value ) || ! Woo_Order_Privacy::is_attribution_meta_key( $key ) ) {
				continue;
			}

			$field = substr( $key, 10 );
			if ( 0 === strpos( $field, 'ft_' ) ) {
				$attribution['first_touch'][ substr( $field, 3 ) ] = (string) $value;
			} elseif ( 0 === strpos( $field, 'lt_' ) ) {
				$attribution['last_touch'][ substr( $field, 3 ) ] = (string) $value;
			} else {
				$attribution[ $field ] = (string) $value;
			}
		}

		return $attribution;
	}

	/**
	 * Flatten stored attribution to the `ft_*` / `lt_*` plus click-ID fields used in `dataLayer`.
	 *
	 * @param array $attribution Nested attribution from collect_order_attribution().
	 * @return array<string,string>
	 */
	private function flatten_attribution( array $attribution ): array {
		$flat = array_fill_keys(
			array_filter(
				Attribution_Provider::get_field_mapping(),
				static function ( $key ) {
					return 0 === strpos( $key, 'ft_' ) || 0 === strpos( $key, 'lt_' );
				}
			),
			''
		);

		$aliases = array(
			'utm_source'   => 'source',
			'utm_medium'   => 'medium',
			'utm_campaign' => 'campaign',
			'utm_term'     => 'term',
			'utm_content'  => 'content',
		);

		foreach ( array(
			'ft_' => 'first_touch',
			'lt_' => 'last_touch',
		) as $prefix => $touch ) {
			foreach ( $attribution[ $touch ] as $key => $value ) {
				$flat[ $prefix . ( $aliases[ $key ] ?? $key ) ] = $value;
			}
		}

		$last_touch = $attribution['last_touch'];
		foreach ( array_merge( Attribution_Provider::get_click_id_fields(), Attribution_Provider::get_browser_identifier_fields() ) as $key ) {
			// The last touch wins over a top-level click ID saved from an earlier visit.
			$value = $last_touch[ $key ] ?? ( $attribution[ $key ] ?? '' );
			if ( '' !== (string) $value ) {
				$flat[ $key ] = (string) $value;
			}
		}

		return $flat;
	}

	/**
	 * Build the purchase payload shared by `dataLayer` and server-side dispatch.
	 *
	 * @param object    $order       EDD order.
	 * @param array     $attribution Nested order attribution.
	 * @param bool|null $authority   Explicit consent decision for the identity block, or null for live consent.
	 * @return array<string,mixed>
	 */
	private function build_purchase_payload( $order, array $attribution, ?bool $authority = null ): array {
		$order_id = absint( $order->id );
		$commerce = $this->build_purchase_commerce( $order );

		$payload = array(
			'event_name'     => 'purchase',
			'event_id'       => 'purchase_edd_' . $order_id,
			'order_id'       => $order_id,
			'transaction_id' => $commerce['transaction_id'],
			'value'          => $commerce['value'],
			'currency'       => $commerce['currency'],
			'items'          => $commerce['items'],
			'attribution'    => $attribution,
			'identity'       => $this->resolve_purchase_identity( $order, $authority ),
			'commerce'       => $commerce,
			'meta'           => $this->build_purchase_meta( $order ),
		);

		$consent = Snapshot_V1::normalize( (string) edd_get_order_meta( $order_id, self::CONSENT_META_KEY, true ) );
		if ( ! empty( $consent ) ) {
			$payload['consent'] = $consent;
		}

		return $payload;
	}

	/**
	 * Build the nested commerce payload.
	 *
	 * @param object $order EDD order.
	 * @return array<string,mixed>
	 */
	private function build_purchase_commerce( $order ): array {
		$items         = $this->build_purchase_items( $order );
		$item_quantity = 0;
		foreach ( $items as $item ) {
			$item_quantity += $item['quantity'];
		}

		$discount_codes = array();
		foreach ( (array) $order->get_discounts() as $discount ) {
			$code = sanitize_text_field( (string) ( $discount->description ?? '' ) );
			if ( '' !== $code ) {
				$discount_codes[] = $code;
			}
		}

		$currency = sanitize_text_field( (string) $order->currency );

		return array(
			'transaction_id' => sanitize_text_field( (string) $order->get_number() ),
			'value'          => (float) $order->total,
			'currency'       => $currency,
			'subtotal'       => (float) $order->subtotal,
			'tax_total'      => (float) $order->tax,
			'shipping_total' => 0.0,
			'discount_total' => (float) $order->discount,
			'discount_codes' => $discount_codes,
			'status'         => sanitize_key( (string) $order->status ),
			'order_currency' => $currency,
			'item_quantity'  => $item_quantity,
			'items'          => $items,
		);
	}

	/**
	 * Build purchase line items.
	 *
	 * @param object $order EDD order.
	 * @return array<int,array<string,mixed>>
	 */
	private function build_purchase_items( $order ): array {
		$items = array();

		foreach ( (array) $order->get_items() as $item ) {
			$product_id = absint( $item->product_id );
			$price_id   = isset( $item->price_id ) && is_numeric( $item->price_id ) ? absint( $item->price_id ) : null;
			$sku        = function_exists( 'edd_get_download_sku' ) ? sanitize_text_field( (string) edd_get_download_sku( $product_id ) ) : '';
			$variant    = ( null !== $price_id && function_exists( 'edd_get_price_option_name' ) )
				? sanitize_text_field( (string) edd_get_price_option_name( $product_id, $price_id, absint( $order->id ) ) )
				: '';

			$items[] = array(
				'item_id'    => $product_id,
				'item_name'  => sanitize_text_field( (string) $item->product_name ),
				'price'      => (float) $item->amount,
				'quantity'   => max( 1, absint( $item->quantity ) ),
				'product_id' => $product_id,
				// EDD reports '-' for a download without a SKU.
				'sku'        => '-' === $sku ? '' : $sku,
				'variant'    => $variant,
				'categories' => $this->get_download_categories( $product_id ),
			);
		}

		return $items;
	}

	/**
	 * Resolve download category names.
	 *
	 * @param int $product_id Download ID.
	 * @return array<int,string>
	 */
	private function get_download_categories( int $product_id ): array {
		if ( ! $product_id || ! function_exists( 'get_the_terms' ) ) {
			return array();
		}

		$terms = get_the_terms( $product_id, 'download_category' );
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$names = array();
		foreach ( $terms as $term ) {
			$name = sanitize_text_field( (string) ( $term->name ?? '' ) );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * Build order/customer metadata for the purchase payload.
	 *
	 * @param object $order EDD order.
	 * @return array<string,mixed>
	 */
	private function build_purchase_meta( $order ): array {
		$user_id             = absint( $order->user_id );
		$customer_created_at = '';
		if ( $user_id && function_exists( 'get_userdata' ) ) {
			$user = get_userdata( $user_id );
			if ( $user && ! empty( $user->user_registered ) ) {
				$customer_created_at = gmdate( DATE_ATOM, (int) strtotime( $user->user_registered . ' UTC' ) );
			}
		}

		// EDD 3.x stores order dates in UTC.
		$created    = strtotime( (string) $order->date_created . ' UTC' );
		$created_at = $created ? gmdate( DATE_ATOM, $created ) : '';

		return array(
			'platform'            => 'edd',
			'gateway'             => sanitize_key( (string) $order->gateway ),
			'customer_id'         => absint( $order->customer_id ),
			'customer_created_at' => $customer_created_at,
			'order_created_at'    => $created_at,
		);
	}

	/**
	 * Resolve purchase identity for server-side delivery.
	 *
	 * Outside the buyer's own request the marketing flag comes from the order snapshot, not the requester.
	 *
	 * On an admin-ajax or REST request that is not shown to be the buyer's, the user agent is left out, and so
	 * is the stored IP address of an order without a checkout snapshot: EDD fills an empty one with the address
	 * of whoever inserts the order (`EDD\Database\Queries\Order::add_item()`), such as staff importing it.
	 *
	 * @param object    $order     EDD order.
	 * @param bool|null $authority Explicit consent decision, or null for live consent.
	 * @return array
	 */
	private function resolve_purchase_identity( $order, ?bool $authority = null ): array {
		$address = $order->get_address();
		$input   = array(
			'email'   => sanitize_email( (string) $order->email ),
			'phone'   => sanitize_text_field( (string) edd_get_order_meta( absint( $order->id ), '_edd_phone', true ) ),
			'country' => sanitize_text_field( (string) ( $address->country ?? '' ) ),
		);

		$maybe_staff = $this->is_ajax_or_rest_request() && ! $this->is_buyers_checkout_request( $order );
		$ip          = (string) $order->ip;
		if ( $maybe_staff && empty( Snapshot_V1::normalize( (string) edd_get_order_meta( absint( $order->id ), self::CONSENT_META_KEY, true ) ) ) ) {
			$ip = '';
		}
		if ( '' !== $ip ) {
			$input['ip'] = $ip;
		}

		// Only the buyer's own request carries the buyer's user agent.
		if ( null === $authority && ! $maybe_staff && isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by Identity_Resolver.
			$input['user_agent'] = wp_unslash( $_SERVER['HTTP_USER_AGENT'] );
		}

		$resolver = new Identity_Resolver();

		return $resolver->resolve(
			$input,
			array(
				'marketing_allowed' => null === $authority ? Consent::marketing_allowed() : $authority,
				'include_ip_ua'     => true,
			)
		);
	}

	/**
	 * Convert the filtered purchase payload into the `dataLayer` event shape.
	 *
	 * @param array $payload   Final purchase payload.
	 * @param array $flat_attr Flat attribution fields.
	 * @return array<string,mixed>
	 */
	private function build_purchase_datalayer_payload( array $payload, array $flat_attr ): array {
		$commerce = isset( $payload['commerce'] ) && is_array( $payload['commerce'] ) ? $payload['commerce'] : array();
		$items    = isset( $commerce['items'] ) && is_array( $commerce['items'] ) ? $commerce['items'] : ( isset( $payload['items'] ) && is_array( $payload['items'] ) ? $payload['items'] : array() );

		$ecommerce = array(
			'transaction_id' => isset( $commerce['transaction_id'] ) ? (string) $commerce['transaction_id'] : (string) ( $payload['transaction_id'] ?? '' ),
			'value'          => isset( $commerce['value'] ) ? (float) $commerce['value'] : (float) ( $payload['value'] ?? 0 ),
			'currency'       => isset( $commerce['currency'] ) ? (string) $commerce['currency'] : (string) ( $payload['currency'] ?? '' ),
			'items'          => $items,
		);

		foreach ( array( 'subtotal', 'tax_total', 'shipping_total', 'discount_total', 'item_quantity' ) as $field ) {
			if ( isset( $commerce[ $field ] ) ) {
				$ecommerce[ $field ] = (float) $commerce[ $field ];
			}
		}

		if ( ! empty( $commerce['discount_codes'] ) && is_array( $commerce['discount_codes'] ) ) {
			$ecommerce['discount_codes'] = array_values( array_map( 'sanitize_text_field', $commerce['discount_codes'] ) );
		}
		if ( ! empty( $commerce['status'] ) ) {
			$ecommerce['status'] = sanitize_key( (string) $commerce['status'] );
		}

		$datalayer = array_merge(
			array(
				'event'     => 'purchase',
				'ecommerce' => $ecommerce,
			),
			$flat_attr
		);

		// Ship the server event ID so a browser-side Meta Purchase dedupes against the CAPI copy.
		$event_id = isset( $payload['event_id'] ) ? sanitize_text_field( (string) $payload['event_id'] ) : '';
		if ( '' !== $event_id ) {
			$datalayer['event_id'] = $event_id;
		}

		return $datalayer;
	}
}
