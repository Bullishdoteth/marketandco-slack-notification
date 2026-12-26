<?php
/**
 * Slack notification dispatcher for WooCommerce product reviews.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for new/approved product reviews and broadcasts them to Slack via the bot API.
 */
final class WC_Slack_Review_Notifier {

	/**
	 * Comment meta flag written once a review alert is delivered.
	 */
	const META_SENT = '_wc_slack_review_alert_sent';

	/**
	 * Lock lifetime in seconds.
	 */
	const LOCK_TTL = 60;

	/**
	 * Shared Slack transport client.
	 *
	 * @var WC_Slack_Client
	 */
	private WC_Slack_Client $client;

	/**
	 * Constructor.
	 *
	 * @param WC_Slack_Client|null $client Optional shared client (created when omitted).
	 */
	public function __construct( ?WC_Slack_Client $client = null ) {
		$this->client = $client ?? new WC_Slack_Client();
	}

	/**
	 * Attach review hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'comment_post', array( $this, 'handle_comment_post' ), 20, 3 );
		add_action( 'transition_comment_status', array( $this, 'handle_status_transition' ), 20, 3 );
	}

	/**
	 * Handle a newly posted comment/review.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param int|string $approved   1, 0, 'spam', 'trash', or 'approve' etc.
	 * @param array      $commentdata Comment data.
	 * @return void
	 */
	public function handle_comment_post( $comment_id, $approved, $commentdata = array() ): void {
		$comment_id = absint( $comment_id );

		if ( ! $comment_id || 1 !== (int) $approved ) {
			return;
		}

		$this->maybe_send( $comment_id );
	}

	/**
	 * Handle a comment status transition (e.g. pending -> approved).
	 *
	 * @param string      $new_status New status.
	 * @param string      $old_status Old status.
	 * @param \WP_Comment $comment    Comment object.
	 * @return void
	 */
	public function handle_status_transition( $new_status, $old_status, $comment ): void {
		if ( 'approved' !== $new_status || 'approved' === $old_status ) {
			return;
		}

		if ( ! $comment instanceof \WP_Comment ) {
			return;
		}

		$this->maybe_send( (int) $comment->comment_ID );
	}

	/**
	 * Send a review alert if this is a product review and not already sent.
	 *
	 * @param int $comment_id Comment ID.
	 * @return void
	 */
	private function maybe_send( int $comment_id ): void {
		if ( ! $this->is_enabled() ) {
			$this->client->log_debug( 'Slack review alert skipped: notifications are disabled in the settings.' );
			return;
		}

		$comment = get_comment( $comment_id );

		if ( ! $comment instanceof \WP_Comment ) {
			$this->client->log_debug( sprintf( 'Slack review alert skipped: comment %d could not be loaded.', $comment_id ) );
			return;
		}

		if ( ! $this->is_product_review( $comment ) ) {
			return;
		}

		if ( 'yes' === get_comment_meta( $comment_id, self::META_SENT, true ) ) {
			$this->client->log_debug( sprintf( 'Slack review alert skipped for comment #%d: already delivered.', $comment_id ) );
			return;
		}

		$lock_key = 'wc_slack_review_lock_' . $comment_id;

		if ( false !== get_transient( $lock_key ) ) {
			$this->client->log_debug( sprintf( 'Slack review alert skipped for comment #%d: a dispatch lock is already active.', $comment_id ) );
			return;
		}

		set_transient( $lock_key, time(), self::LOCK_TTL );

		try {
			$this->dispatch( $comment );
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Send the review alert to every configured channel.
	 *
	 * @param \WP_Comment $comment Comment object.
	 * @return void
	 */
	private function dispatch( \WP_Comment $comment ): void {
		$channels = $this->get_channels();

		if ( empty( $channels ) ) {
			$this->client->log_error( sprintf( 'Review #%d: no Slack channels configured, alert skipped.', (int) $comment->comment_ID ) );
			return;
		}

		$payload   = $this->build_payload( $comment );
		$delivered = array();
		$failed    = array();

		foreach ( $channels as $channel ) {
			$result = $this->client->send_message( $channel, $payload );

			if ( ! empty( $result['success'] ) ) {
				$delivered[] = $channel;
			} else {
				$failed[] = $channel . ' (' . $result['error'] . ')';
			}
		}

		if ( ! empty( $delivered ) ) {
			update_comment_meta( (int) $comment->comment_ID, self::META_SENT, 'yes' );
			$this->client->log_debug(
				sprintf(
					'Slack review alert delivered for comment #%1$d to: %2$s',
					(int) $comment->comment_ID,
					implode( ', ', $delivered )
				)
			);
			return;
		}

		$this->client->log_error(
			sprintf(
				'Slack review alert failed for comment #%1$d. %2$s',
				(int) $comment->comment_ID,
				implode( '; ', $failed )
			)
		);
	}

	/**
	 * Build the Slack Block Kit payload for a product review.
	 *
	 * @param \WP_Comment $comment Comment object.
	 * @return array
	 */
	public function build_payload( \WP_Comment $comment ): array {
		$product_id   = (int) $comment->comment_post_ID;
		$product      = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$product_name = $product instanceof \WC_Product ? $product->get_name() : get_the_title( $product_id );
		$product_name = '' !== trim( (string) $product_name ) ? (string) $product_name : __( 'Unknown product', 'wc-slack-order-alerts' );
		$product_url  = get_permalink( $product_id );
		$review_url   = get_comment_link( $comment );

		$author  = '' !== trim( (string) $comment->comment_author ) ? (string) $comment->comment_author : __( 'Anonymous', 'wc-slack-order-alerts' );
		$email   = '' !== trim( (string) $comment->comment_author_email ) ? (string) $comment->comment_author_email : __( 'N/A', 'wc-slack-order-alerts' );
		$content = trim( wp_strip_all_tags( (string) $comment->comment_content ) );
		if ( '' === $content ) {
			$content = __( '(No review text)', 'wc-slack-order-alerts' );
		}

		$rating = (int) get_comment_meta( (int) $comment->comment_ID, 'rating', true );
		$rating = max( 0, min( 5, $rating ) );
		$stars  = $rating > 0 ? str_repeat( '★', $rating ) . str_repeat( '☆', 5 - $rating ) . sprintf( ' (%d/5)', $rating ) : __( 'No rating', 'wc-slack-order-alerts' );

		$verified = function_exists( 'wc_review_is_from_verified_owner' ) && wc_review_is_from_verified_owner( (int) $comment->comment_ID );
		$verified_text = $verified ? __( 'Yes', 'wc-slack-order-alerts' ) : __( 'No', 'wc-slack-order-alerts' );

		$date = function_exists( 'mysql2date' ) ? mysql2date( 'Y-m-d H:i:s', (string) $comment->comment_date ) : (string) $comment->comment_date;

		$blocks = array();

		$blocks[] = array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => sprintf(
					'*⭐ New Product Review* - <%1$s|%2$s>',
					esc_url_raw( $review_url ),
					self::escape_mrkdwn( $product_name )
				),
			),
		);

		$blocks[] = array(
			'type'   => 'section',
			'fields' => array(
				$this->make_field( __( 'Product', 'wc-slack-order-alerts' ), $product_name ),
				$this->make_field( __( 'Rating', 'wc-slack-order-alerts' ), $stars ),
				$this->make_field( __( 'Reviewer', 'wc-slack-order-alerts' ), $author ),
				$this->make_field( __( 'Email', 'wc-slack-order-alerts' ), $email ),
				$this->make_field( __( 'Verified Owner', 'wc-slack-order-alerts' ), $verified_text ),
				$this->make_field( __( 'Date', 'wc-slack-order-alerts' ), $date ),
			),
		);

		$blocks[] = $this->make_section( __( 'Review', 'wc-slack-order-alerts' ), $content );

		if ( $product_url ) {
			$blocks[] = array(
				'type' => 'context',
				'elements' => array(
					array(
						'type' => 'mrkdwn',
						'text' => sprintf(
							'<%1$s|View product> • <%2$s|View review>',
							esc_url_raw( $product_url ),
							esc_url_raw( $review_url )
						),
					),
				),
			);
		}

		$fallback = sprintf(
			/* translators: 1: reviewer name, 2: product name, 3: rating. */
			__( 'New product review from %1$s for %2$s (%3$s/5)', 'wc-slack-order-alerts' ),
			$author,
			$product_name,
			(string) $rating
		);

		return array(
			'text'        => $this->client->truncate( $fallback, 3000 ),
			'attachments' => array(
				array(
					'color'  => '#f59e0b',
					'blocks' => $blocks,
				),
			),
		);
	}

	/**
	 * Build a small Block Kit payload used by the admin connection test.
	 *
	 * @param string $channel Target channel ID.
	 * @return array
	 */
	public function build_test_payload( string $channel ): array {
		$timestamp = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		return array(
			'text'        => __( 'Product review alert - connection test', 'wc-slack-order-alerts' ),
			'attachments' => array(
				array(
					'color'  => '#f59e0b',
					'blocks' => array(
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => '*⭐ Product Review - Connection Test*',
							),
						),
						array(
							'type'   => 'section',
							'fields' => array(
								$this->make_field( __( 'Product', 'wc-slack-order-alerts' ), __( 'Sample Product', 'wc-slack-order-alerts' ) ),
								$this->make_field( __( 'Rating', 'wc-slack-order-alerts' ), '★★★★★ (5/5)' ),
								$this->make_field( __( 'Reviewer', 'wc-slack-order-alerts' ), __( 'Test Customer', 'wc-slack-order-alerts' ) ),
								$this->make_field( __( 'Channel', 'wc-slack-order-alerts' ), $channel ),
							),
						),
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => sprintf(
									/* translators: 1: channel ID, 2: date and time. */
									__( 'The bot successfully posted a review test to *%1$s* at %2$s.', 'wc-slack-order-alerts' ),
									self::escape_mrkdwn( $channel ),
									self::escape_mrkdwn( $timestamp )
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Determine whether review notifications are enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->client->is_enabled( 'review_enable' );
	}

	/**
	 * Read the configured channel IDs as a clean list.
	 *
	 * @return string[]
	 */
	public function get_channels(): array {
		return $this->client->get_channels( 'review_channels' );
	}

	/**
	 * Check whether a comment is a WooCommerce product review.
	 *
	 * @param \WP_Comment $comment Comment object.
	 * @return bool
	 */
	private function is_product_review( \WP_Comment $comment ): bool {
		$post_id = (int) $comment->comment_post_ID;

		if ( $post_id <= 0 ) {
			return false;
		}

		$post_type = get_post_type( $post_id );

		if ( 'product' !== $post_type ) {
			return false;
		}

		$type = (string) $comment->comment_type;

		return '' === $type || 'comment' === $type || 'review' === $type;
	}

	/**
	 * Escape user-controlled text for Slack mrkdwn control characters.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function escape_mrkdwn( string $text ): string {
		return WC_Slack_Client::escape_mrkdwn( $text );
	}

	/**
	 * Build a two-column Slack field text object.
	 *
	 * @param string $label Field label.
	 * @param string $value Field value.
	 * @return array
	 */
	private function make_field( string $label, string $value ): array {
		return array(
			'type' => 'mrkdwn',
			'text' => sprintf( '*%s*', self::escape_mrkdwn( $label ) )
				. "\n"
				. self::escape_mrkdwn( $this->client->truncate( $value, 1900 ) ),
		);
	}

	/**
	 * Build a full-width Slack section block.
	 *
	 * @param string $label Section label.
	 * @param string $value Section value.
	 * @return array
	 */
	private function make_section( string $label, string $value ): array {
		$text = sprintf( '*%s*', self::escape_mrkdwn( $label ) )
			. "\n"
			. self::escape_mrkdwn( $value );

		return array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => $this->client->truncate( $text, 2900 ),
			),
		);
	}
}
