<?php
/**
 * WooCommerce → Slack Alerts settings screen and AJAX connection test.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the settings page, sanitizes input, and powers the live bot test.
 */
final class Admin_Settings {

	/**
	 * Slack notifier used to post test messages.
	 *
	 * @var Slack_Notifier
	 */
	private Slack_Notifier $notifier;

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
	 * @param Slack_Notifier $notifier Slack notifier instance.
	 */
	public function __construct( Slack_Notifier $notifier ) {
		$this->notifier = $notifier;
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
	 * Register the option, settings section, and fields.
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
	}

	/**
	 * Render the settings section description.
	 *
	 * @return void
	 */
	public function render_section_description(): void {
		echo '<p>';
		echo esc_html__( 'Connect a Slack bot to broadcast paid order alerts. The bot must be invited to every channel listed below.', 'wc-slack-order-alerts' );
		echo '</p>';
	}

	/**
	 * Render the enable checkbox.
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
	 * Render the channel IDs textarea.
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
			<p>
				<button type="button" class="button button-primary" id="wcsoa-test-button">
					<?php esc_html_e( 'Send Test Alert via Bot', 'wc-slack-order-alerts' ); ?>
				</button>
				<span class="spinner" id="wcsoa-test-spinner" style="float:none;margin-left:6px;"></span>
			</p>
			<div id="wcsoa-test-results" aria-live="polite"></div>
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
			'nonce'   => wp_create_nonce( 'wcsoa_test_nonce' ),
			'action'  => 'wcsoa_send_test',
		);
		?>
		<script>
			(function () {
				var cfg = <?php echo wp_json_encode( $config ); ?>;
				var button = document.getElementById('wcsoa-test-button');
				var spinner = document.getElementById('wcsoa-test-spinner');
				var output = document.getElementById('wcsoa-test-results');

				if (!button || !output) {
					return;
				}

				function escapeHtml(value) {
					return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
						return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char];
					});
				}

				function showNotice(type, message) {
					var box = document.createElement('div');
					box.className = 'notice notice-' + type + ' inline';
					var paragraph = document.createElement('p');
					paragraph.innerHTML = message;
					box.appendChild(paragraph);
					output.appendChild(box);
				}

				button.addEventListener('click', function () {
					button.disabled = true;
					output.innerHTML = '';

					if (spinner) {
						spinner.classList.add('is-active');
					}

					var body = new URLSearchParams();
					body.append('action', cfg.action);
					body.append('nonce', cfg.nonce);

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
								showNotice('error', escapeHtml(message));
								return;
							}

							var results = (payload.data && payload.data.results) ? payload.data.results : [];

							if (!results.length) {
								showNotice('warning', 'No results were returned.');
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

								showNotice(result.success ? 'success' : 'error', text);
							});
						})
						.catch(function (error) {
							showNotice('error', escapeHtml(String(error)));
						})
						.finally(function () {
							button.disabled = false;

							if (spinner) {
								spinner.classList.remove('is-active');
							}
						});
				});
			})();
		</script>
		<?php
	}

	/**
	 * AJAX handler that sends a test message to every configured channel.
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

		$channels = $this->notifier->get_channels();

		if ( empty( $channels ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No Slack Channel IDs are configured. Save your settings first.', 'wc-slack-order-alerts' ) ),
				400
			);
		}

		$results = array();

		foreach ( $channels as $channel ) {
			$result = $this->notifier->send_payload( $channel, $this->build_test_payload( $channel ) );

			$results[] = array(
				'channel' => $channel,
				'success' => ! empty( $result['success'] ),
				'http'    => isset( $result['http'] ) ? (int) $result['http'] : 0,
				'error'   => isset( $result['error'] ) ? (string) $result['error'] : '',
				'message' => ! empty( $result['success'] )
					? __( 'Test alert delivered successfully.', 'wc-slack-order-alerts' )
					: $this->describe_error( $result ),
			);
		}

		wp_send_json_success( array( 'results' => $results ) );
	}

	/**
	 * Turn a Slack error code into an actionable admin message.
	 *
	 * @param array $result Result array from the notifier.
	 * @return string
	 */
	private function describe_error( array $result ): string {
		$code = isset( $result['error'] ) ? (string) $result['error'] : '';
		$http = isset( $result['http'] ) ? (int) $result['http'] : 0;

		$messages = array(
			'invalid_auth'          => __( 'Slack rejected the bot token (invalid_auth). Double-check the xoxb- token.', 'wc-slack-order-alerts' ),
			'not_authed'            => __( 'No valid token was provided (not_authed).', 'wc-slack-order-alerts' ),
			'account_inactive'      => __( 'The Slack bot account is inactive (account_inactive).', 'wc-slack-order-alerts' ),
			'not_in_channel'        => __( 'The bot is not a member of this channel (not_in_channel). Invite the bot to the channel.', 'wc-slack-order-alerts' ),
			'channel_not_found'     => __( 'Slack could not find that channel ID (channel_not_found). Verify the ID.', 'wc-slack-order-alerts' ),
			'is_archived'           => __( 'That channel is archived (is_archived). Unarchive it or choose another channel.', 'wc-slack-order-alerts' ),
			'missing_scope'         => __( 'The bot token lacks the required scope (missing_scope). Add chat:write and reinstall the app.', 'wc-slack-order-alerts' ),
			'not_allowed_token_type' => __( 'This token type cannot post messages (not_allowed_token_type). Use a Bot User OAuth token.', 'wc-slack-order-alerts' ),
			'missing_token'         => __( 'No bot token is saved. Add your xoxb- token and save the settings.', 'wc-slack-order-alerts' ),
			'wp_error'              => __( 'The HTTP request could not be completed (network or WordPress HTTP API error).', 'wc-slack-order-alerts' ),
			'invalid_response'      => __( 'Slack returned a response that was not valid JSON.', 'wc-slack-order-alerts' ),
			'invalid_payload'       => __( 'The alert payload could not be JSON-encoded.', 'wc-slack-order-alerts' ),
		);

		if ( isset( $messages[ $code ] ) ) {
			$text = $messages[ $code ];
		} elseif ( '' !== $code ) {
			$text = sprintf(
				/* translators: %s: Slack API error code. */
				__( 'Slack returned an error: %s', 'wc-slack-order-alerts' ),
				$code
			);
		} else {
			$text = __( 'Slack did not confirm delivery.', 'wc-slack-order-alerts' );
		}

		$details = isset( $result['response'] ) ? trim( (string) $result['response'] ) : '';

		if ( '' !== $details && 'missing_token' !== $code ) {
			$text .= ' ' . sprintf(
				/* translators: %s: raw Slack API response snippet. */
				__( 'Slack response: %s', 'wc-slack-order-alerts' ),
				$this->truncate_text( $details, 300 )
			);
		}

		return sprintf(
			/* translators: 1: error explanation, 2: HTTP status code. */
			__( '%1$s (HTTP %2$d)', 'wc-slack-order-alerts' ),
			$text,
			$http
		);
	}

	/**
	 * Truncate a diagnostic string for safe display.
	 *
	 * @param string $text  Text to trim.
	 * @param int    $limit Maximum length.
	 * @return string
	 */
	private function truncate_text( string $text, int $limit ): string {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit - 1 ) . '…' : $text;
		}

		return strlen( $text ) > $limit ? substr( $text, 0, $limit - 1 ) . '…' : $text;
	}

	/**
	 * Build a small Block Kit payload used by the connection test.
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
									Slack_Notifier::escape_mrkdwn( $channel ),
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
										Slack_Notifier::escape_mrkdwn( $channel )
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
