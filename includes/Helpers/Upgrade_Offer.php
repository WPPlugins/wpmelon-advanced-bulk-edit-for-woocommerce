<?php
/**
 * The Pro upgrade offer: prices, links and the Black Friday 2026 phases.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of the upgrade offer (#341). The upgrade dialog reads it from
 * window.wcabeG2.upgradeOffer and the Black Friday notice from here, so no
 * price, discount or sale date is written anywhere else.
 *
 * Nothing is fetched: the sale dates are fixed and compared against the
 * server clock (UTC). From SALE_END on, every surface shows the regular offer
 * again, without any sale content. Pro shows none of it.
 */
class Upgrade_Offer {

	public const PRICE_YEARLY   = '$49';
	public const PRICE_LIFETIME = '$149';

	public const DISCOUNT_FIRST_YEAR = '30%';
	public const DISCOUNT_LIFETIME   = '15%';

	public const PRICING_URL = 'https://wpmelon.com/bulk-edit/';
	public const NOTIFY_URL  = 'https://wpmelon.com/bulk-edit/#notify';

	/** 2026-11-10 12:00:00 UTC — the moment wpmelon.com's #notify signup closes. */
	public const SALE_START = 1794312000;

	/** 2026-12-01 12:00:00 UTC — the end of November 30 anywhere on earth. */
	public const SALE_END = 1796126400;

	public const CAMPAIGN = 'bf2026';

	/** The Black Friday notice's id in the wcabe_g2_dismissed_notices user meta. */
	public const NOTICE_ID = 'bf2026';

	public const PHASE_NOTIFY = 'notify';
	public const PHASE_SALE   = 'sale';
	public const PHASE_NONE   = 'none';

	/**
	 * The campaign phase at a given time. Half-open: at exactly SALE_START the
	 * sale has begun, at exactly SALE_END it is over.
	 *
	 * @param int  $now    Unix timestamp.
	 * @param bool $is_pro Whether the Pro package is running.
	 */
	public static function phase_for( int $now, bool $is_pro ): string {
		if ( $is_pro ) {
			return self::PHASE_NONE;
		}
		if ( $now < self::SALE_START ) {
			return self::PHASE_NOTIFY;
		}
		if ( $now < self::SALE_END ) {
			return self::PHASE_SALE;
		}
		return self::PHASE_NONE;
	}

	public static function current_phase(): string {
		return self::phase_for( self::now(), defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO );
	}

	public static function now(): int {
		return time();
	}

	/**
	 * The upgrade dialog's part of window.wcabeG2. Outside the campaign it
	 * carries only the regular offer (prices and the pricing link).
	 *
	 * @return array<string, string>
	 */
	public static function js_config( string $phase ): array {
		$config = [
			'phase'         => self::PHASE_NONE,
			'pricingUrl'    => self::PRICING_URL,
			'priceYearly'   => self::PRICE_YEARLY,
			'priceLifetime' => self::PRICE_LIFETIME,
		];

		if ( self::PHASE_NOTIFY === $phase ) {
			$config['phase']      = self::PHASE_NOTIFY;
			$config['campaign']   = self::CAMPAIGN;
			$config['notifyUrl']  = self::NOTIFY_URL;
			$config['notifyLine'] = self::notify_line();
		} elseif ( self::PHASE_SALE === $phase ) {
			$config['phase']     = self::PHASE_SALE;
			$config['campaign']  = self::CAMPAIGN;
			$config['saleLabel'] = self::sale_label();
		}

		return $config;
	}

	/**
	 * A wpmelon.com link tagged for the campaign.
	 *
	 * @param string $url     PRICING_URL or NOTIFY_URL.
	 * @param string $medium  The kind of surface, e.g. 'admin-notice'.
	 * @param string $content The surface itself.
	 */
	public static function campaign_url( string $url, string $medium, string $content ): string {
		return add_query_arg(
			[
				'utm_source'   => 'wpmelon-bulk-edit',
				'utm_medium'   => $medium,
				'utm_content'  => $content,
				'utm_campaign' => self::CAMPAIGN,
			],
			$url
		);
	}

	/** Notify phase: the extra line in the upgrade dialog. */
	public static function notify_line(): string {
		/* translators: The date the Black Friday deal opens. Keep the <link></link> tags around the link text. */
		return __( 'Black Friday deal opens November 10. <link>Get notified</link>', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
	}

	/** Sale phase: replaces the price label in the upgrade dialog. */
	public static function sale_label(): string {
		return sprintf(
			/* translators: %s: the first-year discount, e.g. "30%". November 30 is the last day of the deal. */
			__( 'Get ready for Black Friday: %s off your first year, ends November 30', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			self::DISCOUNT_FIRST_YEAR
		);
	}

	/** Sale phase: the admin notice's text. */
	public static function notice_text(): string {
		return sprintf(
			/* translators: 1: the first-year discount, e.g. "30%". 2: the lifetime discount, e.g. "15%". November 30 is the last day of the deal. */
			__( 'Get your store ready for Black Friday with Advanced Bulk Edit Pro: %1$s off your first year, %2$s off lifetime. Ends November 30.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			self::DISCOUNT_FIRST_YEAR,
			self::DISCOUNT_LIFETIME
		);
	}

	/** Sale phase: the admin notice's button. */
	public static function notice_button(): string {
		return __( 'See the deal', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
	}
}
