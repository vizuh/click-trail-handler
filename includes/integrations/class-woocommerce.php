<?php
/**
 * WooCommerce Integration
 *
 * @package ClickTrail
 */

namespace CLICUTCL\Integrations;

use CLICUTCL\Core\Attribution_Provider;
use CLICUTCL\Consent\Snapshot_V1;
use CLICUTCL\Modules\GTM\GTM_Settings;
use CLICUTCL\Privacy\Woo_Order_Privacy;
use CLICUTCL\Server_Side\Dispatcher;
use CLICUTCL\Server_Side\Consent;
use CLICUTCL\Settings\Attribution_Settings;
use CLICUTCL\Tracking\Bot_Request;
use CLICUTCL\Tracking\Claim_Lock;
use CLICUTCL\Tracking\Event_Translator_V1_To_V2;
use CLICUTCL\Tracking\Identity_Resolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WooCommerce
 */
class WooCommerce {
	/**
	 * Order meta key used for persisted Woo trace snapshots.
	 */
	public const TRACE_META_KEY = '_clicutcl_woo_trace_snapshot';

	/**
	 * Prefix for per-milestone sent markers.
	 */
	public const MILESTONE_META_PREFIX = '_clicutcl_woo_milestone_sent_';

	/**
	 * Order meta key for the consent snapshot captured at checkout.
	 */
	public const CONSENT_META_KEY = '_clicutcl_consent';

	/**
	 * Prefix for the per-order thank-you dispatch lock (object cache key or option name).
	 */
	public const PURCHASE_LOCK_PREFIX = 'clicutcl_purchase_lock_';

	/**
	 * Seconds a thank-you dispatch lock may be held before it is considered stale.
	 */
	private const PURCHASE_LOCK_TTL = 30;

	/**
	 * Order meta key recording which `purchase` channels are done.
	 *
	 * Values: '' (none), `server`, `browser`, `yes` (both; the legacy value). Any other truthy value
	 * written by an older release also reads as both.
	 */
	public const PURCHASE_MARKER_META_KEY = '_clicutcl_tracking_sent';

	/**
	 * Purchase marker channel values.
	 */
	public const PURCHASE_CHANNEL_SERVER  = 'server';
	public const PURCHASE_CHANNEL_BROWSER = 'browser';
	public const PURCHASE_CHANNELS_BOTH   = 'yes';

	/**
	 * `created_via` values WooCommerce sets for a shopper checkout (classic and Store API).
	 */
	private const PURCHASE_CREATED_VIA = array( 'checkout', 'store-api' );

	/**
	 * Order the current Store API request is placing or paying, or 0.
	 *
	 * @var int
	 */
	private $store_api_order_id = 0;

	/**
	 * Initialize hooks.
	 */
	public function init() {
		// Safety check: ensure WooCommerce is active.
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_order_attribution' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'save_store_api_order_attribution' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( $this, 'push_purchase_event' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'track_paid_milestone' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'track_paid_milestone_from_status_change' ), 20, 4 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'track_refunded_milestone' ), 20, 2 );
		add_action( 'woocommerce_order_refunded', array( $this, 'track_order_refund' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'track_cancelled_milestone' ), 20, 2 );

		// Output hidden fields for JS Injection (Cache Resilience).
		add_action( 'woocommerce_after_order_notes', array( $this, 'output_hidden_checkout_fields' ) );
	}

	/**
	 * Output hidden fields in the checkout form so JS can populate them.
	 * This ensures attribution is captured even if server-side cookie reading fails due to caching.
	 *
	 * @param \WC_Checkout $checkout Checkout object.
	 */
	public function output_hidden_checkout_fields( $checkout ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Parameter provided by the woocommerce_after_order_notes hook signature.
		$fields = array_map(
			static function ( $key ) {
				return 'ct_' . $key;
			},
			Attribution_Provider::get_field_mapping()
		);

		echo '<div class="clicutcl-checkout-fields" style="display:none;">';
		foreach ( $fields as $field ) {
			// Output empty inputs; JS Injector will fill them.
			echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="" />';
		}
		echo '</div>';
	}

	/**
	 * Save attribution data to the order.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $data  Request Data.
	 */
	public function save_order_attribution( $order, $data = array() ) {
		// Persist the buyer's consent snapshot regardless of attribution presence.
		// Payment webhooks and cron later have no visitor cookie; this stored
		// snapshot is what allows those contexts to honor checkout-time consent.
		$order->update_meta_data( self::CONSENT_META_KEY, wp_json_encode( Consent::snapshot() ) );

		// Attribution persistence is consent-gated independently of the stored
		// checkout snapshot. A denied checkout must not accept stale cookie or
		// client-posted attribution values.
		if ( ! Attribution_Provider::should_populate() ) {
			return;
		}

		// 1. Try the consent-gated server-side cookie first (most reliable if not stripped).
		$attribution = Attribution_Provider::get_payload();

		// 2. Fallback to nonce-verified POST data (Client-Side Injection)
		if ( empty( $attribution ) ) {
			$attribution = $this->collect_from_post_data( $data );
		}

		if ( ! $attribution ) {
			return;
		}

		foreach ( $attribution as $key => $value ) {
			$meta_key = sanitize_key( $key );

			// The cookie payload is client-controlled and the provider does not allowlist keys:
			// write only attribution keys the privacy lifecycle manages, never plugin state such as
			// the consent snapshot just stored or the sent markers.
			if ( '' === $meta_key || ! Woo_Order_Privacy::is_attribution_meta_key( '_clicutcl_' . $meta_key ) ) {
				continue;
			}

			if ( 'session_count' === $meta_key ) {
				$order->update_meta_data( '_clicutcl_session_count', absint( $value ) );
				continue;
			}

			$order->update_meta_data( '_clicutcl_' . $meta_key, sanitize_text_field( $value ) );
		}

		// visitor_id and session_id are included by the consent-gated provider
		// payload when available; write them explicitly for compatibility with
		// the same cross-platform join key available in GF entry meta.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! empty( $_COOKIE['ct_visitor_id'] ) && is_scalar( $_COOKIE['ct_visitor_id'] ) ) {
			$visitor_id = sanitize_text_field( wp_unslash( $_COOKIE['ct_visitor_id'] ) );
			if ( '' !== $visitor_id ) {
				$order->update_meta_data( '_clicutcl_visitor_id', $visitor_id );
			}
		}

		$session = Attribution_Provider::get_session();
		if ( ! empty( $session['session_id'] ) ) {
			$order->update_meta_data( '_clicutcl_session_id', $session['session_id'] );
		}

		/**
		 * Fires after ClickTrail writes attribution data to a WooCommerce order.
		 * Used internally to trigger the GTM lead magnet after the first tracked order.
		 */
		do_action( 'clicutcl_order_attribution_saved', $order );
	}

	/**
	 * Save attribution on a Checkout Block / Store API order and persist it.
	 *
	 * The Store API saves the order before firing
	 * `woocommerce_store_api_checkout_order_processed`, and redirect gateways
	 * reload the order from the database. Meta left only on this instance would
	 * be lost, so save it before the gateway takes over.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function save_store_api_order_attribution( $order ) {
		$this->save_order_attribution( $order );

		if ( $order->get_id() ) {
			$this->store_api_order_id = (int) $order->get_id();
			$order->save();
		}
	}

	/**
	 * Collect attribution from POST data (Fallback).
	 *
	 * @param array $data Request data.
	 * @return array|null
	 */
	private function collect_from_post_data( $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature kept for the data-fallback contract; values are read from $_POST.
		if ( ! Attribution_Provider::should_populate() ) {
			return null;
		}

		// Nonce check for WooCommerce checkout security.
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'woocommerce-process_checkout' ) ) {
			return null;
		}

		$attr = array();

		foreach ( Attribution_Provider::get_field_mapping() as $key ) {
			$input_name = 'ct_' . $key;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in parent function collect_from_post_data.
			if ( empty( $_POST[ $input_name ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in parent function collect_from_post_data.
			$attr[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $input_name ] ) );
		}

		if ( empty( $attr ) ) {
			return null;
		}

		return Attribution_Provider::sanitize( $attr );
	}

	/**
	 * Output a GA4-ready purchase event on the thank-you page enriched with attribution.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function push_purchase_event( $order_id ) {
		if ( ! $order_id ) {
			return;
		}

		// Thank-you output uses the visitor's current consent, never the order's
		// historical grant. Block before reading attribution or marking it sent.
		if ( ! Consent::marketing_allowed() ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Thank-you output is a browser-side emission. It must use the live
		// request state rather than a checkout snapshot so a withdrawal wins.
		if ( Consent::is_required() && ! Consent::marketing_allowed() ) {
			return;
		}

		// A crawler, link-preview fetcher or read-aloud agent opening the order-received URL is not
		// the buyer: emit nothing and leave the marker untouched so the buyer's own load still counts.
		$bot_token = Bot_Request::matched_token();
		if ( '' !== $bot_token ) {
			Bot_Request::log_gated( 'woocommerce_thankyou', (int) $order_id, $bot_token );
			return;
		}

		// The thank-you page is a funnel step in every mode, reported apart from the purchase.
		$this->render_thank_you_view( $order );

		if ( Attribution_Settings::PURCHASE_TRIGGER_PAID === Attribution_Settings::get_purchase_trigger() ) {
			$this->push_paid_purchase_event( $order );
			return;
		}

		if ( $order->get_meta( '_clicutcl_tracking_sent', true ) ) {
			return;
		}

		// An order older than the retention window has had its ClickTrail meta expired, so a
		// thank-you page opened from an old email or account page must not count it again. An
		// unreadable creation date is treated the same way: a missed purchase is recoverable, a
		// duplicate one is not.
		if ( ! $this->is_within_retention( $order ) ) {
			return;
		}

		// The marker above is a read-then-write: two concurrent thank-you loads
		// (double tab, prefetch, reload mid-request) both pass it. Claim the
		// order atomically before building or emitting anything so only one
		// request pushes the dataLayer purchase and dispatches the server copy.
		$lock = $this->acquire_purchase_lock( (int) $order_id );
		if ( '' === $lock ) {
			return;
		}

		try {
			// A load that finished between the read above and the claim has already emitted.
			$order = $this->reload_order( $order );
			if ( $order->get_meta( '_clicutcl_tracking_sent', true ) ) {
				return;
			}

			$attribution = $this->collect_order_attribution( $order );
			$flat_attr   = $this->flatten_attribution_for_event( $attribution );
			$identity    = $this->resolve_purchase_identity( $order );
			$payload     = $this->build_purchase_payload( $order, $attribution, $identity );
			$defaults    = $payload;

			/**
			 * Filter the final WooCommerce purchase payload before ClickTrail pushes
			 * it into `dataLayer` and the server-side dispatcher.
			 *
			 * @param array     $payload Purchase payload.
			 * @param \WC_Order $order   Order instance.
			 */
			$payload   = apply_filters( 'clicutcl_woocommerce_purchase_payload', $payload, $order );
			$payload   = is_array( $payload ) ? wp_parse_args( $payload, $defaults ) : $defaults;
			$datalayer = $this->build_purchase_datalayer_payload( $payload, $flat_attr );

			$result = $this->dispatch_order_payload( $order, $payload, 'purchase', 'woocommerce_thankyou' );
			?>
			<script>
				window.dataLayer = window.dataLayer || [];
				window.dataLayer.push(<?php echo wp_json_encode( $datalayer ); ?>);
			</script>
			<?php

			if ( $this->should_mark_milestone_sent( $result ) ) {
				$order->update_meta_data( '_clicutcl_tracking_sent', 'yes' );
			}
			$order->save();
		} finally {
			$this->release_purchase_lock( (int) $order_id, $lock );
		}
	}

	/**
	 * Thank-you page in `paid` mode: push the browser `purchase` only for a paid, eligible order, and
	 * send the server copy from here when the paid hooks have not (a silently paid order).
	 *
	 * The caller has already applied the consent and bot gates.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return void
	 */
	private function push_paid_purchase_event( $order ): void {
		if ( ! $this->is_order_paid( $order ) || ! $this->is_purchase_eligible( $order ) ) {
			return;
		}

		$marker = (string) $order->get_meta( self::PURCHASE_MARKER_META_KEY, true );
		if ( self::marker_has_channel( $marker, self::PURCHASE_CHANNEL_BROWSER ) && self::marker_has_channel( $marker, self::PURCHASE_CHANNEL_SERVER ) ) {
			return;
		}

		if ( ! $this->is_within_retention( $order ) ) {
			return;
		}

		$order_id = (int) $order->get_id();
		$lock     = $this->acquire_purchase_lock( $order_id );
		if ( '' === $lock ) {
			return;
		}

		try {
			// The marker may have changed between the read above and the claim (a paid hook in another request).
			$order  = $this->reload_order( $order );
			$marker = (string) $order->get_meta( self::PURCHASE_MARKER_META_KEY, true );
			if ( self::marker_has_channel( $marker, self::PURCHASE_CHANNEL_BROWSER ) && self::marker_has_channel( $marker, self::PURCHASE_CHANNEL_SERVER ) ) {
				return;
			}

			$attribution = $this->collect_order_attribution( $order );
			$flat_attr   = $this->flatten_attribution_for_event( $attribution );
			$payload     = $this->build_filtered_purchase_payload( $order, $attribution );

			// Claim_Lock::acquire() is not reentrant, so the server copy goes through the locked half
			// of the dispatch under the claim this request already holds.
			$this->dispatch_purchase_locked( $order, 'woocommerce_thankyou', $payload );

			if ( ! self::marker_has_channel( (string) $order->get_meta( self::PURCHASE_MARKER_META_KEY, true ), self::PURCHASE_CHANNEL_BROWSER ) ) {
				$datalayer = $this->build_purchase_datalayer_payload( $payload, $flat_attr );
				?>
			<script>
				window.dataLayer = window.dataLayer || [];
				window.dataLayer.push(<?php echo wp_json_encode( $datalayer ); ?>);
			</script>
				<?php
				$order->update_meta_data( self::PURCHASE_MARKER_META_KEY, self::marker_with_channel( (string) $order->get_meta( self::PURCHASE_MARKER_META_KEY, true ), self::PURCHASE_CHANNEL_BROWSER ) );
				$order->save();
			}
		} finally {
			$this->release_purchase_lock( $order_id, $lock );
		}
	}

	/**
	 * Server `purchase` from a paid hook in `paid` mode (`woocommerce_payment_complete` or a status change into a
	 * paid status), so an order paid later or by a buyer who never returns is still counted.
	 *
	 * @param \WC_Order $order       Order instance.
	 * @param string    $source_hook Hook that reported the payment.
	 * @return void
	 */
	private function maybe_dispatch_purchase( $order, string $source_hook ): void {
		if ( Attribution_Settings::PURCHASE_TRIGGER_PAID !== Attribution_Settings::get_purchase_trigger() ) {
			return;
		}

		if ( ! $this->is_order_paid( $order ) || ! $this->is_purchase_eligible( $order ) || ! $this->is_within_server_retention( $order ) ) {
			return;
		}

		if ( self::marker_has_channel( (string) $order->get_meta( self::PURCHASE_MARKER_META_KEY, true ), self::PURCHASE_CHANNEL_SERVER ) ) {
			return;
		}

		$order_id = (int) $order->get_id();
		$lock     = $this->acquire_purchase_lock( $order_id );
		if ( '' === $lock ) {
			// Another request (thank-you page or the other paid hook) holds the claim and dispatches.
			return;
		}

		try {
			$this->dispatch_purchase_locked( $this->reload_order( $order ), $source_hook );
		} finally {
			$this->release_purchase_lock( $order_id, $lock );
		}
	}

	/**
	 * Dispatch the server `purchase` while the caller holds the order's purchase lock.
	 *
	 * Never acquires the lock itself. Re-reads the marker on the given order (loaded after the claim), refuses
	 * an order created before the retention window, and marks the server channel with milestone semantics: a skipped `disabled`, `consent_denied` or
	 * `missing_endpoint` result leaves it open, so the conversion is not lost once the blocker is fixed.
	 *
	 * @param \WC_Order  $order       Order instance loaded after the claim.
	 * @param string     $source_hook Hook recorded on the trace.
	 * @param array|null $payload     Filtered purchase payload, or null to build it here.
	 * @return void
	 */
	private function dispatch_purchase_locked( $order, string $source_hook, ?array $payload = null ): void {
		if ( self::marker_has_channel( (string) $order->get_meta( self::PURCHASE_MARKER_META_KEY, true ), self::PURCHASE_CHANNEL_SERVER ) ) {
			return;
		}

		// The thank-you page keeps its paid-date-first rule for the browser copy; the server copy never
		// leaves for an order whose consent snapshot and attribution the retention purge may have removed.
		if ( ! $this->is_within_server_retention( $order ) ) {
			return;
		}

		if ( null === $payload ) {
			$payload = $this->build_filtered_purchase_payload( $order, $this->collect_order_attribution( $order ) );
		}

		$result = $this->dispatch_order_payload( $order, $payload, 'purchase', $source_hook );
		if ( $this->should_mark_milestone_sent( $result, false ) ) {
			$order->update_meta_data( self::PURCHASE_MARKER_META_KEY, self::marker_with_channel( (string) $order->get_meta( self::PURCHASE_MARKER_META_KEY, true ), self::PURCHASE_CHANNEL_SERVER ) );
			$order->save();
		}
	}

	/**
	 * Build the purchase payload and apply `clicutcl_woocommerce_purchase_payload`, as the thank-you path does.
	 *
	 * @param \WC_Order $order       Order instance.
	 * @param array     $attribution Order attribution payload.
	 * @return array<string, mixed>
	 */
	private function build_filtered_purchase_payload( $order, array $attribution ): array {
		$payload  = $this->build_purchase_payload( $order, $attribution, $this->resolve_purchase_identity( $order ) );
		$defaults = $payload;

		/** This filter is documented in push_purchase_event(). */
		$payload = apply_filters( 'clicutcl_woocommerce_purchase_payload', $payload, $order );

		return is_array( $payload ) ? wp_parse_args( $payload, $defaults ) : $defaults;
	}

	/**
	 * Load the order again and read its meta from the data store, so a marker another request saved since
	 * this one first read the order is seen.
	 *
	 * `wc_get_order()` alone can return what this request read first: with HPOS it answers from the request's
	 * order cache, and on posts storage the new order reads its meta through the request's meta cache.
	 * `read_meta_data( true )` skips that cache. WooCommerce's opt-in HPOS datastore caching
	 * (`woocommerce_hpos_datastore_caching_enabled`) can still answer the read from its own cache.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return \WC_Order
	 */
	private function reload_order( $order ) {
		$fresh = wc_get_order( (int) $order->get_id() );
		$fresh = $fresh ? $fresh : $order;
		$fresh->read_meta_data( true );

		return $fresh;
	}

	/**
	 * Order statuses that count as paid for `purchase`: WooCommerce's own list, filterable.
	 *
	 * @return string[]
	 */
	private function paid_statuses(): array {
		$statuses = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );

		/**
		 * Filter the WooCommerce order statuses at which ClickTrail reports a `purchase` in `paid` mode.
		 *
		 * @param string[] $statuses Status slugs without the `wc-` prefix (default `wc_get_is_paid_statuses()`).
		 */
		$statuses = apply_filters( 'clicutcl_woocommerce_paid_statuses', $statuses );

		return array_values( array_filter( array_map( 'sanitize_key', is_array( $statuses ) ? $statuses : array() ) ) );
	}

	/**
	 * Whether the order is in a paid status right now.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return bool
	 */
	private function is_order_paid( $order ): bool {
		return in_array( sanitize_key( (string) $order->get_status() ), $this->paid_statuses(), true );
	}

	/**
	 * Whether a paid order counts as a shopper `purchase`: created by checkout or the Store API, or a filtered value.
	 *
	 * Renewals (`subscription`), administrator, REST and imported orders still emit `order_paid`.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return bool
	 */
	private function is_purchase_eligible( $order ): bool {
		$created_via = is_callable( array( $order, 'get_created_via' ) ) ? sanitize_key( (string) $order->get_created_via() ) : '';

		/**
		 * Filter the `created_via` values whose orders count as a `purchase` in `paid` mode.
		 *
		 * @param string[]  $values Default `checkout` and `store-api`.
		 * @param \WC_Order $order  Order instance.
		 */
		$allowed = apply_filters( 'clicutcl_woocommerce_purchase_created_via', self::PURCHASE_CREATED_VIA, $order );
		$allowed = array_map( 'sanitize_key', is_array( $allowed ) ? $allowed : array() );

		return '' !== $created_via && in_array( $created_via, $allowed, true );
	}

	/**
	 * Whether the server may still send a `purchase` for this order: created inside the retention window.
	 *
	 * The retention purge removes the consent snapshot and attribution by creation date, so an older order has
	 * nothing left to send under the buyer's consent. An unreadable creation date also refuses.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return bool
	 */
	private function is_within_server_retention( $order ): bool {
		$created = is_callable( array( $order, 'get_date_created' ) ) ? $order->get_date_created() : null;
		$stamp   = ( is_object( $created ) && is_callable( array( $created, 'getTimestamp' ) ) ) ? (int) $created->getTimestamp() : 0;

		return $stamp > 0 && $stamp >= time() - ( Woo_Order_Privacy::retention_days() * DAY_IN_SECONDS );
	}

	/**
	 * Whether a purchase marker value records the given channel as done.
	 *
	 * @param string $marker  Stored marker value.
	 * @param string $channel `server` or `browser`.
	 * @return bool
	 */
	public static function marker_has_channel( string $marker, string $channel ): bool {
		if ( '' === $marker ) {
			return false;
		}

		if ( self::PURCHASE_CHANNEL_SERVER === $marker || self::PURCHASE_CHANNEL_BROWSER === $marker ) {
			return $channel === $marker;
		}

		// `yes`, and any other truthy value from an older release, means both channels are done.
		return true;
	}

	/**
	 * The marker value after adding a channel: the union of what was done and the new channel.
	 *
	 * @param string $marker  Stored marker value.
	 * @param string $channel `server` or `browser`.
	 * @return string
	 */
	public static function marker_with_channel( string $marker, string $channel ): string {
		$other = self::PURCHASE_CHANNEL_SERVER === $channel ? self::PURCHASE_CHANNEL_BROWSER : self::PURCHASE_CHANNEL_SERVER;

		return self::marker_has_channel( $marker, $other ) ? self::PURCHASE_CHANNELS_BOTH : $channel;
	}

	/**
	 * Print the `ct_thank_you_view` funnel step for an order-received page, once per order per tab session.
	 *
	 * Called only after the consent and bot gates; the session marker is written by the page script.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return void
	 */
	private function render_thank_you_view( $order ): void {
		$datalayer = $this->build_thank_you_datalayer( $order );
		$marker    = 'ct_thankyou_view_' . (int) $order->get_id();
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
	 * Build the `ct_thank_you_view` payload: status facts only, no value, items, customer data or URL.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return array<string, mixed>
	 */
	private function build_thank_you_datalayer( $order ): array {
		$status = sanitize_key( (string) $order->get_status() );

		return array(
			'event'             => 'ct_thank_you_view',
			'event_id'          => 'thank_you_view_' . (int) $order->get_id(),
			'datalayer_version' => '2.0.0',
			'thank_you'         => array(
				'context'        => 'order_confirmation',
				'order_status'   => $status,
				'payment_state'  => in_array( $status, $this->paid_statuses(), true ) ? 'paid' : 'unpaid',
				'transaction_id' => (string) $order->get_order_number(),
			),
		);
	}

	/**
	 * Whether an order is young enough for the thank-you page to emit its purchase (paid date, else created date).
	 *
	 * @param \WC_Order $order Order instance.
	 * @return bool
	 */
	private function is_within_retention( $order ): bool {
		// A pending or failed order paid later (pay-for-order, admin-created, deposits) reaches the
		// thank-you page at payment time, so the paid date counts before the creation date.
		$paid    = is_callable( array( $order, 'get_date_paid' ) ) ? $order->get_date_paid() : null;
		$created = is_object( $paid ) ? $paid : ( is_callable( array( $order, 'get_date_created' ) ) ? $order->get_date_created() : null );
		$stamp   = ( is_object( $created ) && is_callable( array( $created, 'getTimestamp' ) ) ) ? (int) $created->getTimestamp() : 0;

		return $stamp > 0 && $stamp >= time() - ( Woo_Order_Privacy::retention_days() * DAY_IN_SECONDS );
	}

	/**
	 * Atomically claim the thank-you dispatch for one order.
	 *
	 * With a persistent object cache, `wp_cache_add()` is an atomic claim that
	 * fails when the key already exists. Without one, the in-memory cache is
	 * per request and cannot see a concurrent PHP worker, so fall back to
	 * `add_option()` uniqueness on the options table (the same pattern core
	 * uses for upgrader locks). An option lock older than PURCHASE_LOCK_TTL is
	 * treated as abandoned by a request that died before releasing it and is
	 * taken over through a row-conditional delete of the exact stale value, so
	 * two late arrivals cannot both take it.
	 *
	 * Every claim stores a value unique to this request and returns it; the
	 * release only removes the lock while that exact value is still stored. A
	 * dispatch that outlives the TTL (cache expiry, or option takeover) can
	 * therefore overlap with a successor by design, bounded by PHP's
	 * max_execution_time, but it can never release the successor's lock.
	 *
	 * Keyed by order ID only, so posts storage and HPOS behave identically.
	 *
	 * @param int $order_id Order ID.
	 * @return string The stored lock value this request owns, or '' when another request holds the lock.
	 */
	private function acquire_purchase_lock( int $order_id ): string {
		return Claim_Lock::acquire( self::PURCHASE_LOCK_PREFIX . $order_id, self::PURCHASE_LOCK_TTL );
	}

	/**
	 * Release the thank-you dispatch lock once the marker has been saved.
	 *
	 * Owner-checked: the lock is removed only while it still holds the value
	 * this request stored, so an expired owner never deletes a successor's lock.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $lock     Value returned by acquire_purchase_lock().
	 * @return void
	 */
	private function release_purchase_lock( int $order_id, string $lock ): void {
		Claim_Lock::release( self::PURCHASE_LOCK_PREFIX . $order_id, $lock );
	}

	/**
	 * Track a paid-order milestone from the payment-complete hook.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function track_paid_milestone( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$this->maybe_dispatch_order_milestone( $order, 'order_paid', 'woocommerce_payment_complete' );
		$this->maybe_dispatch_purchase( $order, 'woocommerce_payment_complete' );
	}

	/**
	 * Track a paid-order milestone from a status change fallback.
	 *
	 * @param int             $order_id Order ID.
	 * @param string          $from_status Previous status.
	 * @param string          $to_status Current status.
	 * @param \WC_Order|mixed $order Order instance.
	 * @return void
	 */
	public function track_paid_milestone_from_status_change( $order_id, $from_status, $to_status, $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$paid_statuses = function_exists( 'wc_get_is_paid_statuses' ) ? array_map( 'sanitize_key', (array) wc_get_is_paid_statuses() ) : array( 'processing', 'completed' );
		$to_status     = sanitize_key( (string) $to_status );
		if ( in_array( $to_status, $paid_statuses, true ) && ! $this->has_milestone_marker( $order, 'order_paid' ) ) {
			$this->maybe_dispatch_order_milestone(
				$order,
				'order_paid',
				'woocommerce_order_status_changed',
				array(
					'previous_status' => sanitize_key( (string) $from_status ),
					'current_status'  => $to_status,
				)
			);
		}

		// The `purchase` follows its own (filterable) paid list and its own marker, after the unchanged milestone.
		if ( in_array( $to_status, $this->paid_statuses(), true ) ) {
			$this->maybe_dispatch_purchase( $order, 'woocommerce_order_status_changed' );
		}
	}

	/**
	 * Track a refunded-order milestone.
	 *
	 * @param int             $order_id Order ID.
	 * @param \WC_Order|mixed $order Order instance.
	 * @return void
	 */
	public function track_refunded_milestone( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$this->maybe_dispatch_order_milestone( $order, 'order_refunded', 'woocommerce_order_status_refunded' );
	}

	/**
	 * Track an individual refund (partial or full) with the refunded amount.
	 *
	 * Unlike the status-based `order_refunded` milestone (which only fires on
	 * full refunds and carries the original order value), this fires once per
	 * refund object with the actual refunded amount, so collectors can apply
	 * value adjustments. The event_id includes the refund ID, making each
	 * refund idempotent on its own.
	 *
	 * @param int $order_id Order ID.
	 * @param int $refund_id Refund ID.
	 * @return void
	 */
	public function track_order_refund( $order_id, $refund_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$refund = wc_get_order( $refund_id );
		if ( ! $refund || ! is_callable( array( $refund, 'get_amount' ) ) ) {
			return;
		}

		$refund_amount  = abs( (float) $refund->get_amount() );
		$total_refunded = (float) $order->get_total_refunded();
		$order_total    = (float) $order->get_total();

		$attribution           = $this->collect_order_attribution( $order );
		$identity              = $this->resolve_purchase_identity( $order );
		$payload               = $this->build_purchase_payload( $order, $attribution, $identity );
		$payload['event_name'] = 'order_refund';
		$payload['event_id']   = 'order_refund_' . absint( $order->get_id() ) . '_' . absint( $refund_id );
		$payload['value']      = $refund_amount;
		$payload['meta']       = array_merge(
			isset( $payload['meta'] ) && is_array( $payload['meta'] ) ? $payload['meta'] : array(),
			array(
				'refund_id'      => absint( $refund_id ),
				'refund_amount'  => $refund_amount,
				'refund_reason'  => sanitize_text_field( (string) $refund->get_reason() ),
				'total_refunded' => $total_refunded,
				'order_total'    => $order_total,
				'is_partial'     => $total_refunded < $order_total,
				'source_hook'    => 'woocommerce_order_refunded',
			)
		);
		if ( isset( $payload['commerce'] ) && is_array( $payload['commerce'] ) ) {
			$payload['commerce']['value']  = $refund_amount;
			$payload['commerce']['status'] = sanitize_key( (string) $order->get_status() );
		}

		$defaults = $payload;
		$payload  = apply_filters( 'clicutcl_woocommerce_order_refund_payload', $payload, $order, $refund );
		$payload  = is_array( $payload ) ? wp_parse_args( $payload, $defaults ) : $defaults;

		$this->dispatch_order_payload( $order, $payload, 'order_refund', 'woocommerce_order_refunded' );
	}

	/**
	 * Track a cancelled-order milestone.
	 *
	 * @param int             $order_id Order ID.
	 * @param \WC_Order|mixed $order Order instance.
	 * @return void
	 */
	public function track_cancelled_milestone( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$this->maybe_dispatch_order_milestone( $order, 'order_cancelled', 'woocommerce_order_status_cancelled' );
	}

	/**
	 * Build the full WooCommerce purchase payload used for both `dataLayer`
	 * and server-side dispatch.
	 *
	 * @param \WC_Order $order       Order instance.
	 * @param array     $attribution Order attribution payload.
	 * @param array     $identity    Consent-aware identity payload.
	 * @return array<string, mixed>
	 */
	private function build_purchase_payload( $order, array $attribution, array $identity ): array {
		$commerce = $this->build_purchase_commerce( $order );

		$payload = array(
			'event_id'       => 'purchase_' . (int) $order->get_id(),
			'order_id'       => (int) $order->get_id(),
			'transaction_id' => (string) $order->get_order_number(),
			'value'          => (float) $order->get_total(),
			'currency'       => sanitize_text_field( (string) $order->get_currency() ),
			'items'          => $commerce['items'],
			'attribution'    => $attribution,
			'identity'       => $identity,
			'commerce'       => $commerce,
			'meta'           => $this->build_purchase_meta( $order ),
		);

		$consent = $this->get_order_consent_snapshot( $order );
		if ( ! empty( $consent ) ) {
			$payload['consent'] = $consent;
		}

		return $payload;
	}

	/**
	 * Read the consent snapshot persisted on the order at checkout.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return array Empty array when no snapshot was stored.
	 */
	private function get_order_consent_snapshot( $order ): array {
		return Snapshot_V1::normalize( (string) $order->get_meta( self::CONSENT_META_KEY, true ) );
	}

	/**
	 * Build the nested commerce payload for WooCommerce purchases.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return array<string, mixed>
	 */
	private function build_purchase_commerce( $order ): array {
		$items         = $this->build_purchase_items( $order );
		$item_quantity = 0;

		foreach ( $items as $item ) {
			$item_quantity += isset( $item['quantity'] ) ? absint( $item['quantity'] ) : 0;
		}

		return array(
			'transaction_id' => (string) $order->get_order_number(),
			'value'          => (float) $order->get_total(),
			'currency'       => sanitize_text_field( (string) $order->get_currency() ),
			'subtotal'       => method_exists( $order, 'get_subtotal' ) ? (float) $order->get_subtotal() : 0.0,
			'tax_total'      => method_exists( $order, 'get_total_tax' ) ? (float) $order->get_total_tax() : 0.0,
			'shipping_total' => method_exists( $order, 'get_shipping_total' ) ? (float) $order->get_shipping_total() : 0.0,
			'discount_total' => method_exists( $order, 'get_discount_total' ) ? (float) $order->get_discount_total() : 0.0,
			'discount_codes' => array_values(
				array_filter(
					array_map(
						'sanitize_text_field',
						(array) $order->get_coupon_codes()
					)
				)
			),
			'status'         => sanitize_key( (string) $order->get_status() ),
			'order_currency' => sanitize_text_field( (string) $order->get_currency() ),
			'item_quantity'  => $item_quantity,
			'items'          => $items,
		);
	}

	/**
	 * Build purchase line items with additive WooCommerce metadata.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_purchase_items( $order ): array {
		$items = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			$product_id   = method_exists( $item, 'get_product_id' ) ? absint( $item->get_product_id() ) : 0;
			$variation_id = method_exists( $item, 'get_variation_id' ) ? absint( $item->get_variation_id() ) : 0;
			$product      = $item->get_product();
			$resolved_id  = $product ? absint( $product->get_id() ) : ( $variation_id ? $variation_id : $product_id );
			$items[]      = array(
				'item_id'    => $resolved_id ? $resolved_id : absint( $item_id ),
				'item_name'  => sanitize_text_field( (string) $item->get_name() ),
				'price'      => (float) $order->get_item_total( $item, false ),
				'quantity'   => (int) $item->get_quantity(),
				'product_id' => $resolved_id,
				'sku'        => $product ? sanitize_text_field( (string) $product->get_sku() ) : '',
				'variant'    => $product ? $this->get_product_variant( $product ) : '',
				'categories' => $product ? $this->get_product_categories( $product ) : array(),
			);
		}

		return $items;
	}

	/**
	 * Build WooCommerce order/customer metadata for purchase payloads.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return array<string, mixed>
	 */
	private function build_purchase_meta( $order ): array {
		$customer_id         = method_exists( $order, 'get_customer_id' ) ? absint( $order->get_customer_id() ) : 0;
		$order_date          = method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
		$created_at          = $order_date ? $order_date->date( DATE_ATOM ) : '';
		$customer_created_at = '';

		if ( $customer_id ) {
			$user = get_userdata( $customer_id );
			if ( $user && ! empty( $user->user_registered ) ) {
				$customer_created_at = mysql2date( DATE_ATOM, $user->user_registered, false );
			}
		}

		return array(
			'platform'            => 'woocommerce',
			'customer_id'         => $customer_id,
			'customer_created_at' => sanitize_text_field( (string) $customer_created_at ),
			'order_created_at'    => sanitize_text_field( (string) $created_at ),
			// The order's own creation path (checkout, store-api, rest-api, admin, ...): the conversion
			// origin of the touch row reads it on server intake. Rides in meta like the keys above.
			'created_via'         => method_exists( $order, 'get_created_via' ) ? sanitize_key( (string) $order->get_created_via() ) : '',
		);
	}

	/**
	 * Dispatch a Woo order payload and persist a trace snapshot.
	 *
	 * @param \WC_Order $order Order instance.
	 * @param array     $payload Order payload.
	 * @param string    $event_name Event name.
	 * @param string    $source_hook Source hook name.
	 * @return \CLICUTCL\Server_Side\Adapter_Result
	 */
	private function dispatch_order_payload( $order, array $payload, string $event_name, string $source_hook ) {
		// A denial (live withdrawal in the buyer's request, or the order's
		// checkout snapshot anywhere else) must also prevent the trace snapshot
		// from being written. Only a failure counter records the skip.
		$consent_authority = $this->get_order_consent_authority( $order );
		$denied            = null === $consent_authority
			? Consent::is_required() && ! Consent::marketing_allowed()
			: ! $consent_authority;
		if ( $denied ) {
			Dispatcher::record_failure( 'consent_denied' );
			return \CLICUTCL\Server_Side\Adapter_Result::skipped( 'consent_denied' );
		}

		if ( null !== $consent_authority ) {
			// Outbound consent comes from the order, never from a payload filter
			// or the requester's cookie (Event::from_purchase falls back to it).
			$snapshot           = $this->get_order_consent_snapshot( $order );
			$payload['consent'] = empty( $snapshot ) ? Snapshot_V1::capture( array(), false ) : $snapshot;
		}

		$payload['event_name'] = sanitize_key( $event_name );
		if ( empty( $payload['event_id'] ) && ! empty( $payload['order_id'] ) ) {
			$payload['event_id'] = sanitize_key( $event_name ) . '_' . absint( $payload['order_id'] );
		}

		$snapshot = $this->build_trace_snapshot( $payload, $event_name, $source_hook );
		$this->store_trace_snapshot( $order, $event_name, $snapshot );
		$order->save();

		$result   = Dispatcher::dispatch_commerce_event( $payload, $consent_authority );
		$dispatch = array(
			'status'      => $result->skipped ? 'skipped' : ( $result->success ? 'sent' : 'error' ),
			'message'     => sanitize_text_field( (string) $result->message ),
			'http_status' => absint( $result->status ),
			'adapter'     => Dispatcher::get_adapter_key(),
		);
		$this->store_trace_snapshot(
			$order,
			$event_name,
			array_merge(
				$snapshot,
				array(
					'dispatch' => $dispatch,
				)
			)
		);
		$order->save();

		return $result;
	}

	/**
	 * Dispatch a post-purchase milestone if it has not been recorded yet.
	 *
	 * @param \WC_Order $order Order instance.
	 * @param string    $event_name Milestone event name.
	 * @param string    $source_hook Source hook.
	 * @param array     $extra_meta Extra metadata.
	 * @return void
	 */
	private function maybe_dispatch_order_milestone( $order, string $event_name, string $source_hook, array $extra_meta = array() ): void {
		if ( $this->has_milestone_marker( $order, $event_name ) ) {
			return;
		}

		$attribution           = $this->collect_order_attribution( $order );
		$identity              = $this->resolve_purchase_identity( $order );
		$payload               = $this->build_purchase_payload( $order, $attribution, $identity );
		$payload['event_name'] = sanitize_key( $event_name );
		$payload['event_id']   = sanitize_key( $event_name ) . '_' . absint( $order->get_id() );
		$payload['meta']       = array_merge(
			isset( $payload['meta'] ) && is_array( $payload['meta'] ) ? $payload['meta'] : array(),
			array(
				'previous_status' => sanitize_key( (string) ( $extra_meta['previous_status'] ?? '' ) ),
				'current_status'  => sanitize_key( (string) ( $extra_meta['current_status'] ?? $order->get_status() ) ),
				'source_hook'     => sanitize_key( $source_hook ),
				'milestone'       => true,
			)
		);
		if ( isset( $payload['commerce'] ) && is_array( $payload['commerce'] ) ) {
			$payload['commerce']['status'] = sanitize_key( (string) $order->get_status() );
		}

		$defaults = $payload;
		$payload  = apply_filters( 'clicutcl_woocommerce_order_milestone_payload', $payload, $order, $event_name, $source_hook );
		$payload  = is_array( $payload ) ? wp_parse_args( $payload, $defaults ) : $defaults;
		$result   = $this->dispatch_order_payload( $order, $payload, $event_name, $source_hook );

		if ( $this->should_mark_milestone_sent( $result, false ) ) {
			$order->update_meta_data( $this->get_milestone_marker_key( $event_name ), current_time( 'mysql' ) );
			$order->save();
		}
	}

	/**
	 * Build a stored Woo trace snapshot.
	 *
	 * @param array  $payload Event payload.
	 * @param string $event_name Event name.
	 * @param string $source_hook Source hook.
	 * @return array<string,mixed>
	 */
	private function build_trace_snapshot( array $payload, string $event_name, string $source_hook ): array {
		return array(
			'event_name'   => sanitize_key( $event_name ),
			'event_id'     => isset( $payload['event_id'] ) ? sanitize_text_field( (string) $payload['event_id'] ) : '',
			'source_hook'  => sanitize_key( $source_hook ),
			'attempted_at' => current_time( 'mysql' ),
			'payload'      => Event_Translator_V1_To_V2::translate(
				array(
					'event_name'  => sanitize_key( $event_name ),
					'event_id'    => isset( $payload['event_id'] ) ? sanitize_text_field( (string) $payload['event_id'] ) : '',
					'source'      => 'server',
					'attribution' => isset( $payload['attribution'] ) && is_array( $payload['attribution'] ) ? $payload['attribution'] : array(),
					'identity'    => isset( $payload['identity'] ) && is_array( $payload['identity'] ) ? $payload['identity'] : array(),
					'commerce'    => isset( $payload['commerce'] ) && is_array( $payload['commerce'] ) ? $payload['commerce'] : array(),
					'meta'        => isset( $payload['meta'] ) && is_array( $payload['meta'] ) ? $payload['meta'] : array(),
				)
			),
			'dispatch'     => array(
				'status'      => 'pending',
				'message'     => '',
				'http_status' => 0,
				'adapter'     => Dispatcher::get_adapter_key(),
			),
		);
	}

	/**
	 * Persist a Woo trace snapshot on the order.
	 *
	 * @param \WC_Order $order Order instance.
	 * @param string    $event_name Event name.
	 * @param array     $snapshot Snapshot payload.
	 * @return void
	 */
	private function store_trace_snapshot( $order, string $event_name, array $snapshot ): void {
		$traces                                = $order->get_meta( self::TRACE_META_KEY, true );
		$traces                                = is_array( $traces ) ? $traces : array();
		$traces[ sanitize_key( $event_name ) ] = $snapshot;
		$order->update_meta_data( self::TRACE_META_KEY, $traces );
	}

	/**
	 * Check whether a milestone marker already exists.
	 *
	 * @param \WC_Order $order Order instance.
	 * @param string    $event_name Event name.
	 * @return bool
	 */
	private function has_milestone_marker( $order, string $event_name ): bool {
		if ( 'purchase' === sanitize_key( $event_name ) ) {
			return (bool) $order->get_meta( '_clicutcl_tracking_sent', true );
		}

		return (bool) $order->get_meta( $this->get_milestone_marker_key( $event_name ), true );
	}

	/**
	 * Return the milestone marker meta key.
	 *
	 * @param string $event_name Event name.
	 * @return string
	 */
	private function get_milestone_marker_key( string $event_name ): string {
		return self::MILESTONE_META_PREFIX . sanitize_key( $event_name );
	}

	/**
	 * Determine whether an attempted dispatch should mark the milestone as sent.
	 *
	 * When `$skips_count_as_sent` is false (server-context milestones), skip
	 * results such as `consent_denied`, `disabled`, or `missing_endpoint` do
	 * NOT mark the milestone: the event was never delivered, and marking it
	 * would permanently suppress the conversion even after the blocker is
	 * resolved. Only a confirmed duplicate counts as already handled.
	 *
	 * @param \CLICUTCL\Server_Side\Adapter_Result $result Dispatch result.
	 * @param bool                                 $skips_count_as_sent Treat any skipped result as sent (thankyou-page behavior).
	 * @return bool
	 */
	private function should_mark_milestone_sent( $result, bool $skips_count_as_sent = true ): bool {
		if ( ! is_object( $result ) ) {
			return false;
		}

		if ( ! empty( $result->skipped ) ) {
			if ( $skips_count_as_sent ) {
				return true;
			}

			return 'duplicate_event' === (string) $result->message;
		}

		if ( ! empty( $result->success ) ) {
			return true;
		}

		$meta = isset( $result->meta ) && is_array( $result->meta ) ? $result->meta : array();
		return ! empty( $meta['queued'] );
	}

	/**
	 * Convert the filtered purchase payload into the `dataLayer` event shape.
	 *
	 * @param array $payload   Final purchase payload.
	 * @param array $flat_attr Flat attribution fields for `dataLayer`.
	 * @return array<string, mixed>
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
		if ( ! empty( $commerce['order_currency'] ) ) {
			$ecommerce['order_currency'] = sanitize_text_field( (string) $commerce['order_currency'] );
		}

		$datalayer = array_merge(
			array(
				'event'     => 'purchase',
				'ecommerce' => $ecommerce,
			),
			$flat_attr
		);

		// Always ship the server event ID so a browser-side Meta Purchase can
		// dedupe against the CAPI copy; the enhanced flag only gates user_data.
		$event_id = isset( $payload['event_id'] ) ? sanitize_text_field( (string) $payload['event_id'] ) : '';
		if ( '' !== $event_id ) {
			$datalayer['event_id'] = $event_id;
		}

		if ( $this->should_use_enhanced_woo_datalayer() ) {
			$user_data = $this->build_purchase_datalayer_user_data( $payload, $flat_attr );
			if ( ! empty( $user_data ) ) {
				$datalayer['user_data'] = $user_data;
			}
		}

		return $datalayer;
	}

	/**
	 * Whether the richer Woo `dataLayer` contract is enabled.
	 *
	 * @return bool
	 */
	private function should_use_enhanced_woo_datalayer(): bool {
		$settings = ( new GTM_Settings() )->get();
		return ! empty( $settings['woo_enhanced_datalayer'] );
	}

	/**
	 * Whether Woo purchase `dataLayer` may include consent-aware `user_data`.
	 *
	 * @return bool
	 */
	private function should_include_woo_datalayer_user_data(): bool {
		if ( ! $this->should_use_enhanced_woo_datalayer() ) {
			return false;
		}

		$settings = ( new GTM_Settings() )->get();
		return ! empty( $settings['woo_include_user_data'] ) && Consent::marketing_allowed();
	}

	/**
	 * Build a consent-aware `user_data` object for enhanced Woo `dataLayer` pushes.
	 *
	 * @param array $payload   Final purchase payload.
	 * @param array $flat_attr Flat attribution fields.
	 * @return array<string,string>
	 */
	private function build_purchase_datalayer_user_data( array $payload, array $flat_attr ): array {
		if ( ! $this->should_include_woo_datalayer_user_data() ) {
			return array();
		}

		$out      = array();
		$identity = isset( $payload['identity'] ) && is_array( $payload['identity'] ) ? $payload['identity'] : array();

		foreach ( array( 'hashed_email', 'hashed_phone' ) as $key ) {
			if ( empty( $identity[ $key ] ) ) {
				continue;
			}

			$value = sanitize_text_field( (string) $identity[ $key ] );
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}

		foreach ( array( 'fbc', 'fbp', 'ttp', 'li_gc', 'ga_client_id', 'ga_session_id', 'ga_session_number', 'gclid', 'fbclid', 'msclkid', 'ttclid', 'wbraid', 'gbraid', 'twclid', 'li_fat_id', 'sccid', 'epik' ) as $key ) {
			if ( empty( $flat_attr[ $key ] ) ) {
				continue;
			}

			$value = sanitize_text_field( (string) $flat_attr[ $key ] );
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * Resolve a variation summary string for WooCommerce items.
	 *
	 * @param \WC_Product $product Product instance.
	 * @return string
	 */
	private function get_product_variant( $product ): string {
		if ( ! function_exists( 'wc_get_formatted_variation' ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variation' ) ) {
			return '';
		}

		return sanitize_text_field( wp_strip_all_tags( (string) wc_get_formatted_variation( $product, true, false, false ) ) );
	}

	/**
	 * Resolve WooCommerce product category names.
	 *
	 * @param \WC_Product $product Product instance.
	 * @return array<int, string>
	 */
	private function get_product_categories( $product ): array {
		if ( ! function_exists( 'wc_get_product_terms' ) || ! method_exists( $product, 'get_id' ) ) {
			return array();
		}

		$term_product_id = absint( $product->get_id() );
		if ( method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() ) {
			$term_product_id = absint( $product->get_parent_id() );
		}

		if ( ! $term_product_id ) {
			return array();
		}

		$terms = wc_get_product_terms(
			$term_product_id,
			'product_cat',
			array(
				'fields' => 'names',
			)
		);

		if ( ! is_array( $terms ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map(
					static function ( $term_name ) {
						return sanitize_text_field( (string) $term_name );
					},
					$terms
				)
			)
		);
	}

	/**
	 * Gather attribution data saved on the order or fall back to the current cookie.
	 *
	 * @param \WC_Order $order Order instance.
	 *
	 * @return array
	 */
	private function collect_order_attribution( $order ) {
		$attribution = array(
			'first_touch' => array(),
			'last_touch'  => array(),
		);

		foreach ( $order->get_meta_data() as $meta ) {
			$key   = $meta->key;
			$value = $meta->value;

			if ( 0 === strpos( $key, '_clicutcl_ft_' ) ) {
				$attribution['first_touch'][ substr( $key, 13 ) ] = $value;
				continue;
			}

			if ( 0 === strpos( $key, '_clicutcl_lt_' ) ) {
				$attribution['last_touch'][ substr( $key, 13 ) ] = $value;
				continue;
			}

			// Plugin state (consent, sent markers, `_clicutcl_woo_*`) and unknown keys never leave as attribution.
			if ( Woo_Order_Privacy::is_attribution_meta_key( (string) $key ) ) {
				$attribution[ substr( $key, 10 ) ] = $value;
			}
		}

		// Cookie fallback only in customer-context requests (e.g. thankyou page).
		// Admin order edits, cron, and REST/AJAX run with a different person's
		// cookies (or none) and would misattribute the order to that visitor.
		if ( empty( $attribution['first_touch'] ) && empty( $attribution['last_touch'] ) && $this->is_customer_request_context() ) {
			$cookie_attr = Attribution_Provider::get_payload();
			if ( $cookie_attr ) {
				$attribution = wp_parse_args( $cookie_attr, $attribution );
			}
		}

		return $this->normalize_attribution_structure( $attribution );
	}

	/**
	 * Whether the current request plausibly belongs to the customer whose
	 * order is being processed (front-end page view, not admin/cron/API).
	 *
	 * @return bool
	 */
	private function is_customer_request_context(): bool {
		if ( is_admin() ) {
			return false;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether the current request's IP address and user agent are the buyer's.
	 *
	 * WooCommerce stores both on classic and block checkout orders before ClickTrail's hooks run, so this
	 * matters only for an order without them (created in wp-admin, by the REST API or by an import). Block
	 * "pay for order" takes the buyer's payment in a REST request and stores neither (WooCommerce 11.3.2,
	 * `StoreApi/Routes/V1/CheckoutOrder.php`). A `?wc-api=` request without a consent cookie is treated as
	 * the payment provider's server.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return bool
	 */
	private function is_buyers_own_request( $order ): bool {
		if ( $this->store_api_order_id && (int) $order->get_id() === $this->store_api_order_id ) {
			return true;
		}
		if ( function_exists( 'did_action' ) && did_action( 'woocommerce_api_request' ) && ! Consent::has_state() ) {
			return false;
		}

		return $this->is_customer_request_context();
	}

	/**
	 * Decide who holds consent authority for a server-side order event.
	 *
	 * A front-end request with a live consent state keeps the live-cookie rule
	 * (null), so the buyer's withdrawal there still wins. A front-end request
	 * without a live state (e.g. a ?wc-api= gateway callback) is decided by the
	 * order's checkout snapshot when one is stored, so the requester's own
	 * geography never overrides it; only an order without a snapshot falls back
	 * to that request's policy. Every other request (wp-admin, REST, cron,
	 * WP-CLI) is decided by the snapshot too: a shop manager's cookie never
	 * decides a buyer's consent. The buyer's geography is unknown there, so geo
	 * mode counts as required (as for queue workers); a snapshot captured where
	 * consent was not required already reads as granted. A missing or malformed
	 * snapshot fails closed when consent is required.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return bool|null Explicit decision, or null for live request semantics.
	 */
	private function get_order_consent_authority( $order ): ?bool {
		$snapshot = $this->get_order_consent_snapshot( $order );

		if ( $this->is_customer_request_context() ) {
			if ( Consent::has_state() ) {
				return null;
			}
			if ( ! empty( $snapshot ) ) {
				return ! empty( $snapshot['marketing'] );
			}
			$required = Consent::is_required();
		} else {
			$required = Consent::is_required_for_queue();
		}

		if ( ! $required ) {
			return true;
		}

		return ! empty( $snapshot['marketing'] );
	}

	/**
	 * Resolve purchase identity for server-side delivery.
	 *
	 * The IP address and user agent come from the order; the current request supplies a missing one only
	 * when it is the buyer's own.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return array
	 */
	private function resolve_purchase_identity( $order ) {
		$input = array(
			'email'   => sanitize_email( (string) $order->get_billing_email() ),
			'phone'   => sanitize_text_field( (string) $order->get_billing_phone() ),
			'country' => sanitize_text_field( (string) $order->get_billing_country() ),
		);

		$ip = '';
		if ( method_exists( $order, 'get_customer_ip_address' ) ) {
			$ip = (string) $order->get_customer_ip_address();
		}
		$buyer_request = $this->is_buyers_own_request( $order );
		if ( '' === $ip && $buyer_request && isset( $_SERVER['REMOTE_ADDR'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by Identity_Resolver.
			$ip = wp_unslash( $_SERVER['REMOTE_ADDR'] );
		}
		if ( '' !== $ip ) {
			$input['ip'] = $ip;
		}

		$user_agent = '';
		if ( method_exists( $order, 'get_customer_user_agent' ) ) {
			$user_agent = (string) $order->get_customer_user_agent();
		}
		if ( '' === $user_agent ) {
			$user_agent = (string) $order->get_meta( '_customer_user_agent', true );
		}
		if ( '' === $user_agent && $buyer_request && isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by Identity_Resolver.
			$user_agent = wp_unslash( $_SERVER['HTTP_USER_AGENT'] );
		}
		if ( '' !== $user_agent ) {
			$input['user_agent'] = $user_agent;
		}

		$resolver          = new Identity_Resolver();
		$consent_authority = $this->get_order_consent_authority( $order );

		return $resolver->resolve(
			$input,
			array(
				'marketing_allowed' => null === $consent_authority ? Consent::marketing_allowed() : $consent_authority,
				'include_ip_ua'     => true,
			)
		);
	}

	/**
	 * Flatten attribution data to ft_* / lt_* fields for GA4.
	 *
	 * @param array $attribution Nested attribution.
	 *
	 * @return array
	 */
	private function flatten_attribution_for_event( $attribution ) {
		$raw_attribution = is_array( $attribution ) ? $attribution : array();
		$attribution     = $this->normalize_attribution_structure( $raw_attribution );
		$first_touch     = Attribution_Provider::sanitize( $attribution['first_touch'] ?? array() );
		$last_touch      = Attribution_Provider::sanitize( $attribution['last_touch'] ?? array() );
		$raw_attribution = Attribution_Provider::sanitize( array_merge( $first_touch, $last_touch, $raw_attribution ) );
		$attribution     = array(
			'first_touch' => $first_touch,
			'last_touch'  => $last_touch,
		);

		// Orders saved before 1.10.5 can hold a first-visit top-level click ID; the last touch wins.
		foreach ( Attribution_Provider::get_click_id_fields() as $key ) {
			if ( ! empty( $last_touch[ $key ] ) ) {
				$raw_attribution[ $key ] = $last_touch[ $key ];
			}
		}

		$flat = array_fill_keys(
			array_filter(
				Attribution_Provider::get_field_mapping(),
				static function ( $key ) {
					return 0 === strpos( $key, 'ft_' ) || 0 === strpos( $key, 'lt_' );
				}
			),
			''
		);

		$map_key = function ( $key ) {
			$map = array(
				'utm_source'   => 'source',
				'utm_medium'   => 'medium',
				'utm_campaign' => 'campaign',
				'utm_term'     => 'term',
				'utm_content'  => 'content',
			);

			return isset( $map[ $key ] ) ? $map[ $key ] : $key;
		};

		$assign_touch = function ( $touch_key, $prefix ) use ( &$flat, $attribution, $map_key ) {
			if ( isset( $attribution[ $touch_key ] ) && is_array( $attribution[ $touch_key ] ) ) {
				foreach ( $attribution[ $touch_key ] as $key => $value ) {
					$mapped                    = $map_key( $key );
					$flat[ $prefix . $mapped ] = $value;
				}
			}
		};

		$assign_touch( 'first_touch', 'ft_' );
		$assign_touch( 'last_touch', 'lt_' );

		foreach ( array_merge( Attribution_Provider::get_click_id_fields(), Attribution_Provider::get_browser_identifier_fields() ) as $key ) {
			if ( isset( $raw_attribution[ $key ] ) && '' !== (string) $raw_attribution[ $key ] ) {
				$flat[ $key ] = $raw_attribution[ $key ];
			}
		}

		return $flat;
	}

	/**
	 * Normalize mixed attribution payloads into first_touch/last_touch shape.
	 *
	 * Accepts nested shape (first_touch / last_touch) and flat ft_/lt_ prefixed keys.
	 *
	 * @param array $attribution Raw attribution payload.
	 * @return array
	 */
	private function normalize_attribution_structure( $attribution ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- local variables inside a class method, not globals.
		$normalized = array(
			'first_touch' => array(),
			'last_touch'  => array(),
		);

		if ( ! is_array( $attribution ) ) {
			return $normalized;
		}

		if ( isset( $attribution['first_touch'] ) && is_array( $attribution['first_touch'] ) ) {
			$normalized['first_touch'] = $attribution['first_touch'];
		}
		if ( isset( $attribution['last_touch'] ) && is_array( $attribution['last_touch'] ) ) {
			$normalized['last_touch'] = $attribution['last_touch'];
		}

		foreach ( $attribution as $key => $value ) {
			if ( ! is_scalar( $value ) && null !== $value ) {
				continue;
			}

			$key = (string) $key;
			if ( 0 === strpos( $key, 'ft_' ) ) {
				$touch_key = substr( $key, 3 );
				if ( 'sc_click_id' === $touch_key || 'sccid' === $touch_key || 'ScCid' === $touch_key ) {
					$touch_key = 'sccid';
				}
				$normalized['first_touch'][ $touch_key ] = (string) $value;
				continue;
			}
			if ( 0 === strpos( $key, 'lt_' ) ) {
				$touch_key = substr( $key, 3 );
				if ( 'sc_click_id' === $touch_key || 'sccid' === $touch_key || 'ScCid' === $touch_key ) {
					$touch_key = 'sccid';
				}
				$normalized['last_touch'][ $touch_key ] = (string) $value;
				continue;
			}

			if ( ! in_array( $key, array( 'first_touch', 'last_touch' ), true ) ) {
				$normalized[ $key ] = (string) $value;
			}
		}

		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		return $normalized;
	}
}
