<?php
/**
 * Shared WooCommerce order field resolution.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves delivery area, delivery fee, address, and item details from WC_Order CRUD.
 *
 * HPOS-compatible: all reads go through WC_Order methods only.
 */
final class WC_Slack_Order_Fields {

	/**
	 * Meta keys searched for the custom delivery area/zone.
	 */
	const ZONE_KEYS = array(
		'_marketco_delivery_zone',
		'_billing_delivery_zone',
		'_shipping_delivery_zone',
		'delivery_zone',
		'_delivery_zone',
		'billing_delivery_zone',
		'shipping_delivery_zone',
	);

	/**
	 * Meta keys searched for the delivery axis.
	 */
	const AXIS_KEYS = array(
		'_marketco_delivery_axis',
		'_billing_delivery_axis',
		'_shipping_delivery_axis',
		'delivery_axis',
		'_delivery_axis',
		'billing_delivery_axis',
		'shipping_delivery_axis',
	);

	/**
	 * Return the first non-empty custom meta value from a list of keys.
	 *
	 * @param \WC_Order $order Order object.
	 * @param string[]  $keys  Meta keys to test.
	 * @return string
	 */
	public static function get_first_meta_value( \WC_Order $order, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = $order->get_meta( (string) $key, true );

			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				return (string) $value;
			}
		}

		return '';
	}

	/**
	 * Read a numeric order meta value, tolerating currency separators.
	 *
	 * @param \WC_Order $order Order object.
	 * @param string    $key   Meta key.
	 * @return float|null
	 */
	public static function get_numeric_meta( \WC_Order $order, string $key ): ?float {
		$value = $order->get_meta( $key, true );

		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( '' === $value ) {
			return null;
		}

		$normalized = preg_replace( '/[^0-9.\-]/', '', $value );

		if ( null === $normalized || '' === $normalized || ! is_numeric( $normalized ) ) {
			return null;
		}

		return (float) $normalized;
	}

	/**
	 * Resolve the custom delivery fee (single source of truth).
	 *
	 * @param \WC_Order $order Order object.
	 * @return float
	 */
	public static function get_delivery_fee( \WC_Order $order ): float {
		$marketco_fee = self::get_numeric_meta( $order, '_marketco_delivery_fee' );

		if ( null !== $marketco_fee ) {
			return $marketco_fee;
		}

		return (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
	}

	/**
	 * Resolve the custom delivery area/zone with shipping-method fallback.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public static function get_delivery_area( \WC_Order $order ): string {
		$zone = self::get_first_meta_value( $order, self::ZONE_KEYS );

		if ( '' === $zone ) {
			$zone = self::get_shipping_method_title( $order );
		}

		if ( '' === $zone ) {
			$zone = __( 'N/A', 'wc-slack-order-alerts' );
		}

		return $zone;
	}

	/**
	 * Resolve the custom delivery axis.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public static function get_delivery_axis( \WC_Order $order ): string {
		$axis = self::get_first_meta_value( $order, self::AXIS_KEYS );

		return '' !== $axis ? $axis : __( 'N/A', 'wc-slack-order-alerts' );
	}

	/**
	 * Fall back to the order's shipping method title(s).
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public static function get_shipping_method_title( \WC_Order $order ): string {
		$names = array();

		foreach ( $order->get_shipping_methods() as $method ) {
			$name = (string) $method->get_name();

			if ( '' !== trim( $name ) ) {
				$names[] = $name;
			}
		}

		return implode( ', ', $names );
	}

	/**
	 * Determine whether the order is a gift order.
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	public static function is_gift_order( \WC_Order $order ): bool {
		$flag = $order->get_meta( '_marketco_is_gift', true );

		if ( is_scalar( $flag ) && '' !== trim( (string) $flag ) ) {
			$normalized = strtolower( trim( (string) $flag ) );

			if ( in_array( $normalized, array( '1', 'yes', 'true', 'on' ), true ) ) {
				return true;
			}

			if ( in_array( $normalized, array( '0', 'no', 'false', 'off' ), true ) ) {
				return false;
			}
		}

		$mode = $order->get_meta( '_marketco_delivery_mode', true );

		if ( is_scalar( $mode ) && '' !== trim( (string) $mode ) ) {
			return false !== stripos( (string) $mode, 'gift' );
		}

		return '' !== trim( (string) $order->get_meta( '_marketco_recipient_name', true ) )
			|| '' !== trim( (string) $order->get_meta( '_marketco_recipient_address', true ) );
	}

	/**
	 * Read gift recipient details from order meta.
	 *
	 * @param \WC_Order $order Order object.
	 * @return array{name:string,phone:string,address:string}
	 */
	public static function get_gift_recipient( \WC_Order $order ): array {
		return array(
			'name'    => trim( (string) $order->get_meta( '_marketco_recipient_name', true ) ),
			'phone'   => trim( (string) $order->get_meta( '_marketco_recipient_phone', true ) ),
			'address' => trim( (string) $order->get_meta( '_marketco_recipient_address', true ) ),
		);
	}

	/**
	 * Normalize a plain-text or lightly formatted address meta value.
	 *
	 * @param string $value Raw address.
	 * @return string
	 */
	public static function clean_address_meta( string $value ): string {
		$value = str_replace(
			array( '<br/>', '<br />', '<br>', "\r\n", "\r" ),
			array( "\n", "\n", "\n", "\n", "\n" ),
			$value
		);

		return trim( self::decode( $value ) );
	}

	/**
	 * Resolve the delivery address, preferring gift recipient and shipping over billing.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public static function get_delivery_address( \WC_Order $order ): string {
		$recipient = self::get_gift_recipient( $order );

		if ( self::is_gift_order( $order ) && '' !== $recipient['address'] ) {
			return self::clean_address_meta( $recipient['address'] );
		}

		$raw = $order->get_address( 'shipping' );

		if ( empty( $raw['address_1'] ) && empty( $raw['city'] ) && empty( $raw['postcode'] ) ) {
			$raw = $order->get_address( 'billing' );
		}

		$address = '';

		if ( function_exists( 'WC' ) && ! empty( WC()->countries ) ) {
			$formatted = WC()->countries->get_formatted_address( $raw );
			$address   = self::decode(
				str_replace(
					array( '<br/>', '<br />', '<br>' ),
					"\n",
					(string) $formatted
				)
			);
		}

		if ( '' === trim( $address ) ) {
			$address_html = $order->get_formatted_shipping_address();

			if ( '' === trim( (string) $address_html ) ) {
				$address_html = $order->get_formatted_billing_address();
			}

			$address = self::decode(
				str_replace(
					array( '<br/>', '<br />', '<br>' ),
					"\n",
					(string) $address_html
				)
			);
		}

		$address = trim( $address );

		return '' !== $address ? $address : __( 'N/A', 'wc-slack-order-alerts' );
	}

	/**
	 * Decode formatted WooCommerce HTML into plain text.
	 *
	 * @param string $html HTML string.
	 * @return string
	 */
	public static function decode( string $html ): string {
		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Resolve the billing customer name.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public static function get_customer_name( \WC_Order $order ): string {
		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

		if ( '' === $name ) {
			$name = (string) $order->get_formatted_billing_full_name();
		}

		if ( '' === trim( $name ) ) {
			$name = __( 'N/A', 'wc-slack-order-alerts' );
		}

		return trim( $name );
	}

	/**
	 * Resolve the billing phone number.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public static function get_customer_phone( \WC_Order $order ): string {
		$phone = trim( (string) $order->get_billing_phone() );

		return '' !== $phone ? $phone : __( 'N/A', 'wc-slack-order-alerts' );
	}

	/**
	 * Flatten product line items into a single readable "2x Item A, 1x Item B" string.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	public static function get_items_summary( \WC_Order $order ): string {
		$parts = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$parts[] = sprintf(
				'%dx %s',
				(int) $item->get_quantity(),
				self::decode( (string) $item->get_name() )
			);
		}

		return implode( ', ', $parts );
	}

	/**
	 * Format a date/timestamp in the Africa/Lagos timezone.
	 *
	 * @param \DateTimeInterface|string|null $date   Date object or date string.
	 * @param string                         $format PHP date format.
	 * @return string
	 */
	public static function format_lagos_datetime( $date, string $format = 'Y-m-d H:i' ): string {
		$timezone = new \DateTimeZone( 'Africa/Lagos' );

		if ( $date instanceof \DateTimeInterface ) {
			return ( new \DateTimeImmutable( '@' . $date->getTimestamp() ) )
				->setTimezone( $timezone )
				->format( $format );
		}

		if ( is_string( $date ) && '' !== trim( $date ) ) {
			return ( new \DateTimeImmutable( trim( $date ), $timezone ) )->format( $format );
		}

		return '';
	}

	/**
	 * Return today's date (YYYY-MM-DD) in Africa/Lagos.
	 *
	 * @return string
	 */
	public static function get_lagos_today(): string {
		return self::format_lagos_datetime( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Africa/Lagos' ) ), 'Y-m-d' );
	}

	/**
	 * Convert an amount to a clean JSON number (int when whole, else float).
	 *
	 * @param float $amount Amount.
	 * @return int|float
	 */
	public static function to_number( float $amount ) {
		$rounded = round( $amount, 2 );

		return $rounded === floor( $rounded ) ? (int) $rounded : $rounded;
	}

	/**
	 * Format an amount in Naira for Slack display.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function format_naira( float $amount ): string {
		return '₦' . number_format( $amount, 2 );
	}
}
