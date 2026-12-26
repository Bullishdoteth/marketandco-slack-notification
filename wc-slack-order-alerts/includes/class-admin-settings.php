<?php
/**
 * WooCommerce → Slack Alerts settings screen and AJAX connection tests.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the settings page, sanitizes input, and powers the live bot tests.
 */
final class Admin_Settings {

	/**
	 * Shared Slack transport client.
	 *
	 * @var WC_Slack_Client
	 */
	private WC_Slack_Client $client;

	/**
	 * Product request notifier used for its test payload.
	 *
	 * @var WC_Slack_Product_Request_Notifier
	 */
	private WC_Slack_Product_Request_Notifier $product_notifier;

	/**
	 * Failed/cancelled order notifier used for its test payload.
	 *
	 * @var WC_Slack_Order_Status_Notifier|null
	 */
	private ?WC_Slack_Order_Status_Notifier $order_status_notifier;

	/**
	 * Review notifier used for its test payload.
	 *
	 * @var WC_Slack_Review_Notifier|null
	 */
	private ?WC_Slack_Review_Notifier $review_notifier;

	/**
	 * Daily dispatch REST API component.
	 *
	 * @var WC_Slack_Dispatch_API|null
	 */
	private ?WC_Slack_Dispatch_API $dispatch_api;

	/**
	 * Settings API option group.
	 *
	 * @var string
	 */
	private string $option_group = 'wcsoa_settings_group';

	/**
	 * Submenu page slug.
	 *
	 * @var string
	 */
	private string $page_slug = 'wc-slack-alerts';

	/**
	 * Hook suffix of the registered submenu page.
	 *
	 * @var string
	 */
	private string $page_hook = '';

	/**
	 * Constructor.
	 *
	 * @param WC_Slack_Client                    $client               Shared Slack client.
	 * @param WC_Slack_Product_Request_Notifier  $product_notifier     Product request notifier.
	 * @param WC_Slack_Order_Status_Notifier|null $order_status_notifier Failed/cancelled order notifier.
	 * @param WC_Slack_Review_Notifier|null       $review_notifier      Review notifier.
	 * @param WC_Slack_Dispatch_API|null          $dispatch_api         Daily dispatch REST API.
	 */
	public function __construct( WC_Slack_Client $client, WC_Slack_Product_Request_Notifier $product_notifier, ?WC_Slack_Order_Status_Notifier $order_status_notifier = null, ?WC_Slack_Review_Notifier $review_notifier = null, ?WC_Slack_Dispatch_API $dispatch_api = null ) {
		$this->client                = $client;
		$this->product_notifier      = $product_notifier;
		$this->order_status_notifier = $order_status_notifier;
		$this->review_notifier       = $review_notifier;
		$this->dispatch_api          = $dispatch_api;
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_footer', array( $this, 'print_test_script' ) );
		add_action( 'wp_ajax_wcsoa_send_test', array( $this, 'ajax_send_test' ) );
		add_action( 'wp_ajax_wcsoa_send_pr_test', array( $this, 'ajax_send_pr_test' ) );
		add_action( 'wp_ajax_wcsoa_send_status_test', array( $this, 'ajax_send_status_test' ) );
		add_action( 'wp_ajax_wcsoa_send_review_test', array( $this, 'ajax_send_review_test' ) );
		add_action( 'wp_ajax_wcsoa_send_dispatch_test', array( $this, 'ajax_send_dispatch_test' ) );
	}

	/**
	 * Add the submenu under WooCommerce.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$this->page_hook = (string) add_submenu_page(
			'woocommerce',
			__( 'Slack Alerts', 'wc-slack-order-alerts' ),
			__( 'Slack Alerts', 'wc-slack-order-alerts' ),
			'manage_woocommerce',
			$this->page_slug,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the option, settings sections, and fields.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			$this->option_group,
			WCSOA_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);

		add_settings_section(
			'wcsoa_general',
			__( 'Bot & Channel Configuration', 'wc-slack-order-alerts' ),
			array( $this, 'render_section_description' ),
			$this->page_slug
		);

		add_settings_field(
			'wcsoa_enable',
			__( 'Enable Notifications', 'wc-slack-order-alerts' ),
			array( $this, 'render_enable_field' ),
			$this->page_slug,
			'wcsoa_general'
		);

		add_settings_field(
			'wcsoa_bot_token',
			__( 'Bot User OAuth Token', 'wc-slack-order-alerts' ),
			array( $this, 'render_token_field' ),
			$this->page_slug,
			'wcsoa_general'
		);

		add_settings_field(
			'wcsoa_channels',
			__( 'Slack Channel ID(s)', 'wc-slack-order-alerts' ),
			array( $this, 'render_channels_field' ),
			$this->page_slug,
			'wcsoa_general'
		);

		add_settings_section(
			'wcsoa_product_requests',
			__( 'Product Request Notifications', 'wc-slack-order-alerts' ),
			array( $this, 'render_pr_section_description' ),
			$this->page_slug
		);

		add_settings_field(
			'wcsoa_pr_enable',
			__( 'Enable Product Requests', 'wc-slack-order-alerts' ),
			array( $this, 'render_pr_enable_field' ),
			$this->page_slug,
			'wcsoa_product_requests'
		);

		add_settings_field(
			'wcsoa_pr_mode',
			__( 'Delivery Mode', 'wc-slack-order-alerts' ),
			array( $this, 'render_pr_mode_field' ),
			$this->page_slug,
			'wcsoa_product_requests'
		);

		add_settings_field(
			'wcsoa_pr_channels',
			__( 'Product Request Channel ID(s)', 'wc-slack-order-alerts' ),
			array( $this, 'render_pr_channels_field' ),
			$this->page_slug,
			'wcsoa_product_requests'
		);

		add_settings_field(
			'wcsoa_pr_target',
			__( 'Fallback Channel ID', 'wc-slack-order-alerts' ),
			array( $this, 'render_pr_target_field' ),
			$this->page_slug,
			'wcsoa_product_requests'
		);

		add_settings_section(
			'wcsoa_order_status_alerts',
			__( 'Failed & Cancelled Order Alerts', 'wc-slack-order-alerts' ),
			array( $this, 'render_status_section_description' ),
			$this->page_slug
		);

		add_settings_field(
			'wcsoa_failed_cancelled_enable',
			__( 'Enable Failed/Cancelled Alerts', 'wc-slack-order-alerts' ),
			array( $this, 'render_failed_cancelled_enable_field' ),
			$this->page_slug,
			'wcsoa_order_status_alerts'
		);

		add_settings_field(
			'wcsoa_failed_cancelled_channels',
			__( 'Order Alerts Channel ID(s)', 'wc-slack-order-alerts' ),
			array( $this, 'render_failed_cancelled_channels_field' ),
			$this->page_slug,
			'wcsoa_order_status_alerts'
		);

		add_settings_section(
			'wcsoa_reviews',
			__( 'Product Review Notifications', 'wc-slack-order-alerts' ),
			array( $this, 'render_review_section_description' ),
			$this->page_slug
		);

		add_settings_field(
			'wcsoa_review_enable',
			__( 'Enable Review Alerts', 'wc-slack-order-alerts' ),
			array( $this, 'render_review_enable_field' ),
			$this->page_slug,
			'wcsoa_reviews'
		);

		add_settings_field(
			'wcsoa_review_channels',
			__( 'Reviews Channel ID(s)', 'wc-slack-order-alerts' ),
			array( $this, 'render_review_channels_field' ),
			$this->page_slug,
			'wcsoa_reviews'
		);

		add_settings_section(
			'wcsoa_dispatch',
			__( 'Daily Dispatch Pipeline (1:00 PM WAT)', 'wc-slack-order-alerts' ),
			array( $this, 'render_dispatch_section_description' ),
			$this->page_slug
		);

		add_settings_field(
			'wcsoa_dispatch_channel',
			__( 'Dispatch Channel ID or Webhook URL', 'wc-slack-order-alerts' ),
			array( $this, 'render_dispatch_channel_field' ),
			$this->page_slug,
			'wcsoa_dispatch'
		);
	}

	/**
	 * Render the order-alert settings section description.
	 *
	 * @return void
	 */
	public function render_section_description(): void {
		echo '<p>';
		echo esc_html__( 'Connect a Slack bot to broadcast paid order alerts. The bot must be invited to every channel listed below.', 'wc-slack-order-alerts' );
		echo '</p>';
	}

	/**
	 * Render the order-alert enable checkbox.
	 *
	 * @return void
	 */
	public function render_enable_field(): void {
		$settings = $this->get_settings();
		$checked  = isset( $settings['enable'] ) && 'yes' === $settings['enable'];
		?>
		<label for="wcsoa_enable">
			<input type="checkbox" id="wcsoa_enable" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[enable]" value="yes" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Send a Slack alert whenever an order payment is confirmed.', 'wc-slack-order-alerts' ); ?>
		</label>
		<?php
	}

	/**
	 * Render the bot token field.
	 *
	 * @return void
	 */
	public function render_token_field(): void {
		$settings = $this->get_settings();
		$token    = isset( $settings['bot_token'] ) ? (string) $settings['bot_token'] : '';
		?>
		<input type="password" class="regular-text" id="wcsoa_bot_token" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[bot_token]" value="<?php echo esc_attr( $token ); ?>" autocomplete="new-password" spellcheck="false" />
		<p class="description">
			<?php esc_html_e( 'Paste your Slack Bot User OAuth token (starts with xoxb-). The bot needs the chat:write scope and must be a member of each target channel.', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the order-alert channel IDs textarea.
	 *
	 * @return void
	 */
	public function render_channels_field(): void {
		$settings = $this->get_settings();
		$channels = isset( $settings['channels'] ) ? (string) $settings['channels'] : '';
		?>
		<textarea id="wcsoa_channels" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[channels]" rows="5" cols="50" class="large-text code"><?php echo esc_textarea( $channels ); ?></textarea>
		<p class="description">
			<?php esc_html_e( 'Enter one Slack Channel ID per line (for example C0123456789). Every listed channel receives the same alert.', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the product request settings section description.
	 *
	 * @return void
	 */
	public function render_pr_section_description(): void {
		echo '<p>';
		echo esc_html__( 'Broadcast product requests submitted through Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Elementor Forms, a custom action, AJAX, or REST. Only submissions that include a product field are forwarded, so ordinary contact forms are ignored.', 'wc-slack-order-alerts' );
		echo '</p>';
	}

	/**
	 * Render the product request enable checkbox.
	 *
	 * @return void
	 */
	public function render_pr_enable_field(): void {
		$settings = $this->get_settings();
		$checked  = isset( $settings['pr_enable'] ) && 'yes' === $settings['pr_enable'];
		?>
		<label for="wcsoa_pr_enable">
			<input type="checkbox" id="wcsoa_pr_enable" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[pr_enable]" value="yes" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Send a Slack alert whenever a product request is submitted.', 'wc-slack-order-alerts' ); ?>
		</label>
		<?php
	}

	/**
	 * Render the product request delivery mode selector.
	 *
	 * @return void
	 */
	public function render_pr_mode_field(): void {
		$settings = $this->get_settings();
		$mode     = isset( $settings['pr_mode'] ) ? (string) $settings['pr_mode'] : 'auto';
		?>
		<select id="wcsoa_pr_mode" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[pr_mode]">
			<option value="auto" <?php selected( $mode, 'auto' ); ?>><?php esc_html_e( 'Same channels as order alerts', 'wc-slack-order-alerts' ); ?></option>
			<option value="custom" <?php selected( $mode, 'custom' ); ?>><?php esc_html_e( 'Dedicated product request channels', 'wc-slack-order-alerts' ); ?></option>
		</select>
		<p class="description">
			<?php esc_html_e( 'Choose "Same channels" to reuse the order alert channels, or "Dedicated" to use the product request channels below.', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the dedicated product request channel IDs textarea.
	 *
	 * @return void
	 */
	public function render_pr_channels_field(): void {
		$settings = $this->get_settings();
		$channels = isset( $settings['pr_channels'] ) ? (string) $settings['pr_channels'] : '';
		?>
		<textarea id="wcsoa_pr_channels" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[pr_channels]" rows="4" cols="50" class="large-text code"><?php echo esc_textarea( $channels ); ?></textarea>
		<p class="description">
			<?php esc_html_e( 'Used only when the delivery mode is "Dedicated product request channels". One channel ID per line.', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the optional fallback channel field.
	 *
	 * @return void
	 */
	public function render_pr_target_field(): void {
		$settings = $this->get_settings();
		$target   = isset( $settings['pr_target'] ) ? (string) $settings['pr_target'] : '';
		?>
		<input type="text" class="regular-text code" id="wcsoa_pr_target" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[pr_target]" value="<?php echo esc_attr( $target ); ?>" />
		<p class="description">
			<?php esc_html_e( 'Optional single channel ID used when the primary product request channel list is empty.', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the failed/cancelled order section description.
	 *
	 * @return void
	 */
	public function render_status_section_description(): void {
		echo '<p>';
		echo esc_html__( 'Send failed and cancelled WooCommerce order alerts to a dedicated Slack channel (for example #order-alerts).', 'wc-slack-order-alerts' );
		echo '</p>';
	}

	/**
	 * Render the failed/cancelled enable checkbox.
	 *
	 * @return void
	 */
	public function render_failed_cancelled_enable_field(): void {
		$settings = $this->get_settings();
		$checked  = isset( $settings['failed_cancelled_enable'] ) && 'yes' === $settings['failed_cancelled_enable'];
		?>
		<label for="wcsoa_failed_cancelled_enable">
			<input type="checkbox" id="wcsoa_failed_cancelled_enable" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[failed_cancelled_enable]" value="yes" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Send a Slack alert when an order fails or is cancelled.', 'wc-slack-order-alerts' ); ?>
		</label>
		<?php
	}

	/**
	 * Render the failed/cancelled channels textarea.
	 *
	 * @return void
	 */
	public function render_failed_cancelled_channels_field(): void {
		$settings = $this->get_settings();
		$channels = isset( $settings['failed_cancelled_channels'] ) ? (string) $settings['failed_cancelled_channels'] : '';
		?>
		<textarea id="wcsoa_failed_cancelled_channels" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[failed_cancelled_channels]" rows="4" cols="50" class="large-text code"><?php echo esc_textarea( $channels ); ?></textarea>
		<p class="description">
			<?php esc_html_e( 'Enter one Slack Channel ID per line for failed/cancelled order alerts (e.g. the ID for #order-alerts).', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the reviews section description.
	 *
	 * @return void
	 */
	public function render_review_section_description(): void {
		echo '<p>';
		echo esc_html__( 'Send WooCommerce product review notifications to a dedicated Slack channel (for example #reviews).', 'wc-slack-order-alerts' );
		echo '</p>';
	}

	/**
	 * Render the review enable checkbox.
	 *
	 * @return void
	 */
	public function render_review_enable_field(): void {
		$settings = $this->get_settings();
		$checked  = isset( $settings['review_enable'] ) && 'yes' === $settings['review_enable'];
		?>
		<label for="wcsoa_review_enable">
			<input type="checkbox" id="wcsoa_review_enable" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[review_enable]" value="yes" <?php checked( $checked ); ?> />
			<?php esc_html_e( 'Send a Slack alert when a product review is submitted/approved.', 'wc-slack-order-alerts' ); ?>
		</label>
		<?php
	}

	/**
	 * Render the review channels textarea.
	 *
	 * @return void
	 */
	public function render_review_channels_field(): void {
		$settings = $this->get_settings();
		$channels = isset( $settings['review_channels'] ) ? (string) $settings['review_channels'] : '';
		?>
		<textarea id="wcsoa_review_channels" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[review_channels]" rows="4" cols="50" class="large-text code"><?php echo esc_textarea( $channels ); ?></textarea>
		<p class="description">
			<?php esc_html_e( 'Enter one Slack Channel ID per line for review alerts (e.g. the ID for #reviews).', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the daily dispatch section description.
	 *
	 * @return void
	 */
	public function render_dispatch_section_description(): void {
		echo '<p>';
		echo esc_html__( 'Configure the dedicated destination for the daily 1:00 PM WAT consolidated dispatch summary (for example #dispatch-orders). This is isolated from the real-time order alert channel.', 'wc-slack-order-alerts' );
		echo '</p>';
	}

	/**
	 * Render the dedicated dispatch channel/webhook field.
	 *
	 * @return void
	 */
	public function render_dispatch_channel_field(): void {
		$settings = $this->get_settings();
		$target   = isset( $settings['dispatch_channel'] ) ? (string) $settings['dispatch_channel'] : '';
		?>
		<input type="text" class="regular-text code" id="wcsoa_dispatch_channel" name="<?php echo esc_attr( WCSOA_OPTION ); ?>[dispatch_channel]" value="<?php echo esc_attr( $target ); ?>" spellcheck="false" />
		<p class="description">
			<?php esc_html_e( 'Enter the Slack Channel ID for #dispatch-orders (e.g. C0123456789) or a Slack incoming webhook URL (https://hooks.slack.com/services/...). Real-time order alerts continue using the channel configured above.', 'wc-slack-order-alerts' ); ?>
		</p>
		<?php
	}

	/**
	 * Sanitize the settings array before it is stored.
	 *
	 * @param mixed $input Raw submitted value.
	 * @return array
	 */
	public function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();

		$clean              = array();
		$clean['enable']    = ( isset( $input['enable'] ) && 'yes' === $input['enable'] ) ? 'yes' : 'no';
		$clean['bot_token'] = isset( $input['bot_token'] ) ? trim( sanitize_text_field( (string) $input['bot_token'] ) ) : '';

		$channels_raw      = isset( $input['channels'] ) ? (string) $input['channels'] : '';
		$clean['channels'] = $this->sanitize_channels( $channels_raw );

		$clean['pr_enable'] = ( isset( $input['pr_enable'] ) && 'yes' === $input['pr_enable'] ) ? 'yes' : 'no';
		$clean['pr_mode']   = ( isset( $input['pr_mode'] ) && 'custom' === $input['pr_mode'] ) ? 'custom' : 'auto';

		$pr_channels_raw      = isset( $input['pr_channels'] ) ? (string) $input['pr_channels'] : '';
		$clean['pr_channels'] = $this->sanitize_channels( $pr_channels_raw );

		$clean['pr_target'] = isset( $input['pr_target'] ) ? trim( sanitize_text_field( (string) $input['pr_target'] ) ) : '';

		$clean['failed_cancelled_enable']   = ( isset( $input['failed_cancelled_enable'] ) && 'yes' === $input['failed_cancelled_enable'] ) ? 'yes' : 'no';
		$failed_cancelled_channels_raw      = isset( $input['failed_cancelled_channels'] ) ? (string) $input['failed_cancelled_channels'] : '';
		$clean['failed_cancelled_channels'] = $this->sanitize_channels( $failed_cancelled_channels_raw );

		$clean['review_enable']   = ( isset( $input['review_enable'] ) && 'yes' === $input['review_enable'] ) ? 'yes' : 'no';
		$review_channels_raw      = isset( $input['review_channels'] ) ? (string) $input['review_channels'] : '';
		$clean['review_channels'] = $this->sanitize_channels( $review_channels_raw );

		$dispatch_raw = isset( $input['dispatch_channel'] ) ? trim( (string) $input['dispatch_channel'] ) : '';
		if ( 0 === stripos( $dispatch_raw, 'https://hooks.slack.com/' ) ) {
			$clean['dispatch_channel'] = esc_url_raw( $dispatch_raw );
		} else {
			$clean['dispatch_channel'] = sanitize_text_field( $dispatch_raw );
		}

		return $clean;
	}

	/**
	 * Normalize a multi-line channel list into a single string.
	 *
	 * @param string $raw Raw textarea value.
	 * @return string
	 */
	private function sanitize_channels( string $raw ): string {
		$lines    = preg_split( '/\r\n|\r|\n/', $raw );
		$channels = array();

		foreach ( (array) $lines as $line ) {
			$line = trim( sanitize_text_field( (string) $line ) );

			if ( '' === $line ) {
				continue;
			}

			$line = preg_replace( '/\s+/', '', $line );

			if ( '' !== $line ) {
				$channels[] = $line;
			}
		}

		return implode( "\n", array_values( array_unique( $channels ) ) );
	}

	/**
	 * Render the settings page and live test UI.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php settings_errors(); ?>
			<form action="options.php" method="post">
				<?php
				settings_fields( $this->option_group );
				do_settings_sections( $this->page_slug );
				submit_button( __( 'Save Settings', 'wc-slack-order-alerts' ) );
				?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Live Connection Test', 'wc-slack-order-alerts' ); ?></h2>
			<p><?php esc_html_e( 'Save your token and channel IDs first, then send a test alert to every configured channel using the bot.', 'wc-slack-order-alerts' ); ?></p>

			<h3><?php esc_html_e( 'Order Alert', 'wc-slack-order-alerts' ); ?></h3>
			<p>
				<button type="button" class="button button-primary" id="wcsoa-test-button">
					<?php esc_html_e( 'Send Order Test Alert via Bot', 'wc-slack-order-alerts' ); ?>
				</button>
				<span class="spinner" id="wcsoa-test-spinner" style="float:none;margin-left:6px;"></span>
			</p>
			<div id="wcsoa-test-results" aria-live="polite"></div>

			<h3><?php esc_html_e( 'Product Request Alert', 'wc-slack-order-alerts' ); ?></h3>
			<p>
				<button type="button" class="button button-primary" id="wcsoa-pr-test-button">
					<?php esc_html_e( 'Send Product Request Test Alert via Bot', 'wc-slack-order-alerts' ); ?>
				</button>
				<span class="spinner" id="wcsoa-pr-test-spinner" style="float:none;margin-left:6px;"></span>
			</p>
			<div id="wcsoa-pr-test-results" aria-live="polite"></div>

			<h3><?php esc_html_e( 'Failed / Cancelled Order Alert', 'wc-slack-order-alerts' ); ?></h3>
			<p>
				<button type="button" class="button button-primary" id="wcsoa-status-test-button">
					<?php esc_html_e( 'Send Failed/Cancelled Test Alert via Bot', 'wc-slack-order-alerts' ); ?>
				</button>
				<span class="spinner" id="wcsoa-status-test-spinner" style="float:none;margin-left:6px;"></span>
			</p>
			<div id="wcsoa-status-test-results" aria-live="polite"></div>

			<h3><?php esc_html_e( 'Product Review Alert', 'wc-slack-order-alerts' ); ?></h3>
			<p>
				<button type="button" class="button button-primary" id="wcsoa-review-test-button">
					<?php esc_html_e( 'Send Review Test Alert via Bot', 'wc-slack-order-alerts' ); ?>
				</button>
				<span class="spinner" id="wcsoa-review-test-spinner" style="float:none;margin-left:6px;"></span>
			</p>
			<div id="wcsoa-review-test-results" aria-live="polite"></div>

			<h3><?php esc_html_e( 'Daily Dispatch Channel', 'wc-slack-order-alerts' ); ?></h3>
			<p>
				<button type="button" class="button button-primary" id="wcsoa-dispatch-test-button">
					<?php esc_html_e( 'Send Dispatch Test Alert via Bot', 'wc-slack-order-alerts' ); ?>
				</button>
				<span class="spinner" id="wcsoa-dispatch-test-spinner" style="float:none;margin-left:6px;"></span>
			</p>
			<div id="wcsoa-dispatch-test-results" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Print the AJAX test script on the plugin screen only.
	 *
	 * @return void
	 */
	public function print_test_script(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || $screen->id !== $this->page_hook ) {
			return;
		}

		$config = array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'tests'   => array(
				'order'   => array(
					'action'  => 'wcsoa_send_test',
					'nonce'   => wp_create_nonce( 'wcsoa_test_nonce' ),
					'button'  => 'wcsoa-test-button',
					'spinner' => 'wcsoa-test-spinner',
					'output'  => 'wcsoa-test-results',
				),
				'product' => array(
					'action'  => 'wcsoa_send_pr_test',
					'nonce'   => wp_create_nonce( 'wcsoa_pr_test_nonce' ),
					'button'  => 'wcsoa-pr-test-button',
					'spinner' => 'wcsoa-pr-test-spinner',
					'output'  => 'wcsoa-pr-test-results',
				),
				'status'  => array(
					'action'  => 'wcsoa_send_status_test',
					'nonce'   => wp_create_nonce( 'wcsoa_status_test_nonce' ),
					'button'  => 'wcsoa-status-test-button',
					'spinner' => 'wcsoa-status-test-spinner',
					'output'  => 'wcsoa-status-test-results',
				),
				'review'  => array(
					'action'  => 'wcsoa_send_review_test',
					'nonce'   => wp_create_nonce( 'wcsoa_review_test_nonce' ),
					'button'  => 'wcsoa-review-test-button',
					'spinner' => 'wcsoa-review-test-spinner',
					'output'  => 'wcsoa-review-test-results',
				),
				'dispatch' => array(
					'action'  => 'wcsoa_send_dispatch_test',
					'nonce'   => wp_create_nonce( 'wcsoa_dispatch_test_nonce' ),
					'button'  => 'wcsoa-dispatch-test-button',
					'spinner' => 'wcsoa-dispatch-test-spinner',
					'output'  => 'wcsoa-dispatch-test-results',
				),
			),
		);
		?>
		<script>
			(function () {
				var cfg = <?php echo wp_json_encode( $config ); ?>;

				if (!cfg || !cfg.tests) {
					return;
				}

				function escapeHtml(value) {
					return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
						return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char];
					});
				}

				function showNotice(output, type, message) {
					var box = document.createElement('div');
					box.className = 'notice notice-' + type + ' inline';
					var paragraph = document.createElement('p');
					paragraph.innerHTML = message;
					box.appendChild(paragraph);
					output.appendChild(box);
				}

				function wire(test) {
					var button = document.getElementById(test.button);
					var spinner = document.getElementById(test.spinner);
					var output = document.getElementById(test.output);

					if (!button || !output) {
						return;
					}

					button.addEventListener('click', function () {
						button.disabled = true;
						output.innerHTML = '';

						if (spinner) {
							spinner.classList.add('is-active');
						}

						var body = new URLSearchParams();
						body.append('action', test.action);
						body.append('nonce', test.nonce);

						fetch(cfg.ajaxUrl, {
							method: 'POST',
							credentials: 'same-origin',
							headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
							body: body.toString()
						})
							.then(function (response) {
								return response.json();
							})
							.then(function (payload) {
								if (!payload || !payload.success) {
									var message = (payload && payload.data && payload.data.message) ? payload.data.message : 'Unexpected error while sending the test alert.';
									showNotice(output, 'error', escapeHtml(message));
									return;
								}

								var results = (payload.data && payload.data.results) ? payload.data.results : [];

								if (!results.length) {
									showNotice(output, 'warning', 'No results were returned.');
									return;
								}

								results.forEach(function (result) {
									var text = '<strong>' + escapeHtml(result.channel) + ':</strong> ' + escapeHtml(result.message);

									if (result.error) {
										text += ' <code>' + escapeHtml(result.error) + '</code>';
									}

									if (typeof result.http !== 'undefined') {
										text += ' <em>(HTTP ' + escapeHtml(result.http) + ')</em>';
									}

									showNotice(output, result.success ? 'success' : 'error', text);
								});
							})
							.catch(function (error) {
								showNotice(output, 'error', escapeHtml(String(error)));
							})
							.finally(function () {
								button.disabled = false;

								if (spinner) {
									spinner.classList.remove('is-active');
								}
							});
					});
				}

				Object.keys(cfg.tests).forEach(function (key) {
					wire(cfg.tests[key]);
				});
			})();
		</script>
		<?php
	}

	/**
	 * AJAX handler that sends an order test message to every configured channel.
	 *
	 * @return void
	 */
	public function ajax_send_test(): void {
		check_ajax_referer( 'wcsoa_test_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to send Slack test alerts.', 'wc-slack-order-alerts' ) ),
				403
			);
		}

		$channels = $this->client->get_channels( 'channels' );

		if ( empty( $channels ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No Slack Channel IDs are configured. Save your settings first.', 'wc-slack-order-alerts' ) ),
				400
			);
		}

		wp_send_json_success( array( 'results' => $this->run_test( $channels, 'order' ) ) );
	}

	/**
	 * AJAX handler that sends a product request test message to every target channel.
	 *
	 * @return void
	 */
	public function ajax_send_pr_test(): void {
		check_ajax_referer( 'wcsoa_pr_test_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to send Slack test alerts.', 'wc-slack-order-alerts' ) ),
				403
			);
		}

		$channels = $this->product_notifier->get_channels();

		if ( empty( $channels ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No product request channels are configured. Save your settings first.', 'wc-slack-order-alerts' ) ),
				400
			);
		}

		wp_send_json_success( array( 'results' => $this->run_test( $channels, 'product' ) ) );
	}

	/**
	 * AJAX handler that sends a failed/cancelled order test message.
	 *
	 * @return void
	 */
	public function ajax_send_status_test(): void {
		check_ajax_referer( 'wcsoa_status_test_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to send Slack test alerts.', 'wc-slack-order-alerts' ) ),
				403
			);
		}

		$channels = $this->client->get_channels( 'failed_cancelled_channels' );

		if ( empty( $channels ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No failed/cancelled order channels are configured. Save your settings first.', 'wc-slack-order-alerts' ) ),
				400
			);
		}

		wp_send_json_success( array( 'results' => $this->run_test( $channels, 'status' ) ) );
	}

	/**
	 * AJAX handler that sends a review test message.
	 *
	 * @return void
	 */
	public function ajax_send_review_test(): void {
		check_ajax_referer( 'wcsoa_review_test_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to send Slack test alerts.', 'wc-slack-order-alerts' ) ),
				403
			);
		}

		$channels = $this->client->get_channels( 'review_channels' );

		if ( empty( $channels ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No review channels are configured. Save your settings first.', 'wc-slack-order-alerts' ) ),
				400
			);
		}

		wp_send_json_success( array( 'results' => $this->run_test( $channels, 'review' ) ) );
	}

	/**
	 * AJAX handler that sends a dispatch channel test message.
	 *
	 * @return void
	 */
	public function ajax_send_dispatch_test(): void {
		check_ajax_referer( 'wcsoa_dispatch_test_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to send Slack test alerts.', 'wc-slack-order-alerts' ) ),
				403
			);
		}

		$target = $this->client->get_dispatch_target();

		if ( '' === $target ) {
			wp_send_json_error(
				array( 'message' => __( 'No dispatch channel or webhook is configured. Save your settings first.', 'wc-slack-order-alerts' ) ),
				400
			);
		}

		$payload = $this->dispatch_api
			? $this->dispatch_api->build_test_payload( $target )
			: $this->build_test_payload( $target );

		$result = $this->client->send_to_target( $target, $payload );

		wp_send_json_success(
			array(
				'results' => array(
					array(
						'channel' => $target,
						'success' => ! empty( $result['success'] ),
						'http'    => isset( $result['http'] ) ? (int) $result['http'] : 0,
						'error'   => isset( $result['error'] ) ? (string) $result['error'] : '',
						'message' => ! empty( $result['success'] )
							? __( 'Test alert delivered successfully.', 'wc-slack-order-alerts' )
							: $this->client->describe_error( $result ),
					),
				),
			)
		);
	}

	/**
	 * Send the requested test payload to each channel and collect results.
	 *
	 * @param string[] $channels Target channel IDs.
	 * @param string   $type     Either "order" or "product".
	 * @return array
	 */
	private function run_test( array $channels, string $type ): array {
		$results = array();

		foreach ( $channels as $channel ) {
			if ( 'product' === $type ) {
				$payload = $this->product_notifier->build_test_payload( $channel );
			} elseif ( 'status' === $type ) {
				$payload = $this->order_status_notifier
					? $this->order_status_notifier->build_test_payload( $channel, 'failed' )
					: $this->build_test_payload( $channel );
			} elseif ( 'review' === $type ) {
				$payload = $this->review_notifier
					? $this->review_notifier->build_test_payload( $channel )
					: $this->build_test_payload( $channel );
			} else {
				$payload = $this->build_test_payload( $channel );
			}

			$result = $this->client->send_message( $channel, $payload );

			$results[] = array(
				'channel' => $channel,
				'success' => ! empty( $result['success'] ),
				'http'    => isset( $result['http'] ) ? (int) $result['http'] : 0,
				'error'   => isset( $result['error'] ) ? (string) $result['error'] : '',
				'message' => ! empty( $result['success'] )
					? __( 'Test alert delivered successfully.', 'wc-slack-order-alerts' )
					: $this->client->describe_error( $result ),
			);
		}

		return $results;
	}

	/**
	 * Build a small Block Kit payload used by the order connection test.
	 *
	 * @param string $channel Target channel ID.
	 * @return array
	 */
	private function build_test_payload( string $channel ): array {
		$timestamp = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		return array(
			'text'        => __( 'WooCommerce to Slack Bot - connection test', 'wc-slack-order-alerts' ),
			'attachments' => array(
				array(
					'color'  => '#36a64f',
					'blocks' => array(
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => sprintf(
									'*%s*',
									esc_html__( 'WooCommerce Slack Bot - Connection Test', 'wc-slack-order-alerts' )
								),
							),
						),
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => sprintf(
									/* translators: 1: channel ID, 2: date and time. */
									__( 'The bot successfully posted to *%1$s* at %2$s.', 'wc-slack-order-alerts' ),
									WC_Slack_Client::escape_mrkdwn( $channel ),
									$timestamp
								),
							),
						),
						array(
							'type'   => 'section',
							'fields' => array(
								array(
									'type' => 'mrkdwn',
									'text' => sprintf(
										"*%1\$s*\n%2\$s",
										esc_html__( 'Channel', 'wc-slack-order-alerts' ),
										WC_Slack_Client::escape_mrkdwn( $channel )
									),
								),
								array(
									'type' => 'mrkdwn',
									'text' => sprintf(
										"*%1\$s*\n%2\$s",
										esc_html__( 'Status', 'wc-slack-order-alerts' ),
										esc_html__( 'Connected', 'wc-slack-order-alerts' )
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Retrieve the stored settings array.
	 *
	 * @return array
	 */
	private function get_settings(): array {
		$settings = get_option( WCSOA_OPTION, array() );

		return is_array( $settings ) ? $settings : array();
	}
}
