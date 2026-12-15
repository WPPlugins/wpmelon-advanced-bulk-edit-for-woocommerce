<?php
/**
 * The technical details a "Send feedback" message may carry (#448).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the technical details the feedback window shows under "See what will
 * be sent", and keeps a posted copy to the same shape.
 *
 * Only these keys, and only these kinds of values, ever leave the site:
 *
 *   site_url     the site's address
 *   wp_version, wc_version, php_version, locale
 *   theme        { name, version } of the active theme
 *   multisite    bool
 *   plugins      [ { name, version } ] of the active plugins (the Name header, never a path)
 *   plugin       { version, edition } of this plugin
 *   columns      the grid's visible column keys
 *   filters      [ { field, operator } ] of the active filters, never their values
 *
 * Never product, order or customer data, user names or emails, license or API
 * keys, file paths or filter values. The client sends the column keys and the
 * filters' field / operator pairs it reads from the grid; sanitize() keeps only
 * names that look like keys, so a value smuggled into either is dropped.
 */
class Feedback_Context {

	private const MAX_PLUGINS = 200;
	private const MAX_COLUMNS = 300;
	private const MAX_FILTERS = 60;
	private const MAX_STRING  = 200;

	/** A column key or a filter field: letters (any script), digits and `_ . : -`. */
	private const KEY_PATTERN = '/^[\p{L}\p{N}_.:\-]{1,150}$/u';

	/** A filter operator: `contains`, `not_in`, `>=`, … */
	private const OPERATOR_PATTERN = '/^[A-Za-z_<>=!]{1,24}$/';

	/**
	 * The technical details for this site and the grid's state.
	 *
	 * @param mixed $columns Visible column keys, as the client sent them.
	 * @param mixed $filters Active filters as `[ { field, operator } ]`, as the client sent them.
	 * @return array<string, mixed>
	 */
	public static function build( $columns, $filters ): array {
		$theme = wp_get_theme();

		return self::sanitize(
			[
				'site_url'    => home_url(),
				'wp_version'  => get_bloginfo( 'version' ),
				'wc_version'  => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'php_version' => PHP_VERSION,
				'locale'      => get_locale(),
				'theme'       => [
					'name'    => (string) $theme->get( 'Name' ),
					'version' => (string) $theme->get( 'Version' ),
				],
				'multisite'   => is_multisite(),
				'plugins'     => self::active_plugins(),
				'plugin'      => [
					'version' => WCABE_G2_VERSION,
					'edition' => self::edition(),
				],
				'columns'     => $columns,
				'filters'     => $filters,
			]
		);
	}

	/**
	 * 'pro' or 'free'.
	 */
	public static function edition(): string {
		return defined( 'WCABE_G2_PRO' ) && WCABE_G2_PRO ? 'pro' : 'free';
	}

	/**
	 * Keeps a technical-details object to the shape build() makes: only its keys,
	 * each of its type, lists capped, keys and operators that look like keys.
	 * build()'s own output passes unchanged, so the copy the window posts back is
	 * what it showed.
	 *
	 * @param mixed $raw Posted object.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : [];

		$theme  = isset( $raw['theme'] ) && is_array( $raw['theme'] ) ? $raw['theme'] : [];
		$plugin = isset( $raw['plugin'] ) && is_array( $raw['plugin'] ) ? $raw['plugin'] : [];

		$plugins = [];
		foreach ( self::list_of( $raw['plugins'] ?? null ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$name = self::text( $entry['name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$plugins[] = [
				'name'    => $name,
				'version' => self::text( $entry['version'] ?? '' ),
			];
			if ( count( $plugins ) >= self::MAX_PLUGINS ) {
				break;
			}
		}

		$columns = [];
		foreach ( self::list_of( $raw['columns'] ?? null ) as $key ) {
			if ( is_string( $key ) && preg_match( self::KEY_PATTERN, $key ) && ! in_array( $key, $columns, true ) ) {
				$columns[] = $key;
				if ( count( $columns ) >= self::MAX_COLUMNS ) {
					break;
				}
			}
		}

		$filters = [];
		foreach ( self::list_of( $raw['filters'] ?? null ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$field    = $entry['field'] ?? null;
			$operator = $entry['operator'] ?? null;
			if ( ! is_string( $field ) || ! preg_match( self::KEY_PATTERN, $field )
				|| ! is_string( $operator ) || ! preg_match( self::OPERATOR_PATTERN, $operator ) ) {
				continue;
			}
			$filters[] = [
				'field'    => $field,
				'operator' => $operator,
			];
			if ( count( $filters ) >= self::MAX_FILTERS ) {
				break;
			}
		}

		$edition = $plugin['edition'] ?? '';

		return [
			'site_url'    => self::url( $raw['site_url'] ?? '' ),
			'wp_version'  => self::text( $raw['wp_version'] ?? '' ),
			'wc_version'  => self::text( $raw['wc_version'] ?? '' ),
			'php_version' => self::text( $raw['php_version'] ?? '' ),
			'locale'      => self::text( $raw['locale'] ?? '' ),
			'theme'       => [
				'name'    => self::text( $theme['name'] ?? '' ),
				'version' => self::text( $theme['version'] ?? '' ),
			],
			'multisite'   => true === ( $raw['multisite'] ?? false ),
			'plugins'     => $plugins,
			'plugin'      => [
				'version' => self::text( $plugin['version'] ?? '' ),
				'edition' => 'pro' === $edition ? 'pro' : 'free',
			],
			'columns'     => $columns,
			'filters'     => $filters,
		];
	}

	/**
	 * Active plugins (and network-active ones on multisite) as name and version,
	 * sorted by name. Only the Name and Version headers: never the plugin file.
	 *
	 * @return list<array{name: string, version: string}>
	 */
	private static function active_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}

		$plugins = [];
		foreach ( array_unique( $active ) as $file ) {
			if ( ! is_string( $file ) || ! isset( $all[ $file ] ) ) {
				continue;
			}
			$plugins[] = [
				'name'    => (string) ( $all[ $file ]['Name'] ?? '' ),
				'version' => (string) ( $all[ $file ]['Version'] ?? '' ),
			];
		}
		usort(
			$plugins,
			static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] )
		);
		return $plugins;
	}

	/**
	 * A list, or [] for anything else (a map's values are not taken).
	 *
	 * @param mixed $value Value.
	 * @return list<mixed>
	 */
	private static function list_of( $value ): array {
		// array_is_list() is PHP 8.1.
		return is_array( $value ) && array_values( $value ) === $value ? $value : [];
	}

	/**
	 * A short single-line string, or ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = sanitize_text_field( $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_STRING ) : substr( $value, 0, self::MAX_STRING );
	}

	/**
	 * An http(s) URL, or ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function url( $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 500 ) {
			return '';
		}
		return (string) esc_url_raw( $value, [ 'http', 'https' ] );
	}
}
