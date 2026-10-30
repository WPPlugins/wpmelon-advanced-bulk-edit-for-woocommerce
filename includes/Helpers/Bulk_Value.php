<?php
/**
 * JavaScript value semantics for the PHP bulk engine.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * The one place the PHP bulk engine (Services\Bulk_Engine) reproduces
 * JavaScript: number parsing, `toFixed`, number-to-string, truthiness and
 * `Set` membership, exactly as the TypeScript engine computes them.
 *
 * The two engines must produce the same payloads (Change Simulator design §2
 * decision 1, §6.2), pinned by the golden fixtures in tests/fixtures/bulk-engine/
 * that both suites run. Everything here is pure and static.
 *
 * Every pattern spells its character classes out (`[0-9]`, code-point
 * whitespace lists): `\d` and `\s` mean different sets in PCRE and JavaScript.
 */
class Bulk_Value {

	/**
	 * JavaScript WhiteSpace and LineTerminator code points, the set
	 * String.prototype.trim() and Number() strip and a regex `\s` matches.
	 * Spelled as code points for the reason in the class docblock (same rule as
	 * Product_Service::normalize_gtin()). A character-class fragment for `/u`
	 * patterns only: `\x{…}` does not compile without it.
	 */
	public const JS_SPACE = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	/** JavaScript StrDecimalLiteral without Infinity: sign, digits, dot and exponent. */
	private const DECIMAL_LITERAL = '[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?';

	/** 2^53: integers up to here are exact in a double. */
	private const MAX_SAFE_MAGNITUDE = 9007199254740992.0;

	/** @var object|null The `undefined` sentinel, created once. */
	private static $undefined = null;

	/** @var int Counter behind same_value_zero_key() for objects. */
	private static $object_keys = 0;

	/**
	 * JavaScript `undefined`: a field the row does not have, or "nothing
	 * computed". Distinct from null, which is a value (a cleared field).
	 *
	 * @return object
	 */
	public static function undefined(): object {
		if ( null === self::$undefined ) {
			self::$undefined = new \stdClass();
		}
		return self::$undefined;
	}

	/**
	 * Whether a value is the `undefined` sentinel.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function is_undefined( $value ): bool {
		return $value === self::undefined();
	}

	/**
	 * Array.isArray(). A PHP array is a list when its keys are 0..n-1; an empty
	 * array is a list (JSON `{}` never occurs in rows or operations). Not
	 * array_is_list(): WordPress polyfills it only from 6.5.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function is_list( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		$expected = 0;
		foreach ( $value as $key => $unused ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}
		return true;
	}

	/**
	 * String.prototype.trim(). Invalid UTF-8 (which no JavaScript string can
	 * hold) falls back to trimming ASCII whitespace only.
	 *
	 * @param string $value String to trim.
	 * @return string
	 */
	public static function trim( string $value ): string {
		$trimmed = preg_replace( '/^[' . self::JS_SPACE . ']+|[' . self::JS_SPACE . ']+\z/u', '', $value );
		return null === $trimmed ? trim( $value, " \t\n\r\v\f" ) : $trimmed;
	}

	/**
	 * Number( string ): the StringToNumber grammar. Whitespace is trimmed and ''
	 * is 0. Accepts a sign, `Infinity`, `1.`, `.5`, exponents, and unsigned
	 * `0x` / `0o` / `0b` literals; anything else (`1_000`, `-0x10`, `0x`) is NaN.
	 * PHP's is_numeric() disagrees on several of these, so the grammar is spelled out.
	 *
	 * @param string $value String to parse.
	 * @return float NAN when the string is not a number.
	 */
	public static function string_to_number( string $value ): float {
		$trimmed = self::trim( $value );
		if ( '' === $trimmed ) {
			return 0.0;
		}
		if ( 1 === preg_match( '/^0([xXoObB])([0-9a-zA-Z]+)$/D', $trimmed, $match ) ) {
			$radix = [ 'x' => 16, 'o' => 8, 'b' => 2 ][ strtolower( $match[1] ) ];
			return self::radix_to_float( $match[2], $radix );
		}
		if ( 1 === preg_match( '/^([+-]?)Infinity$/D', $trimmed, $match ) ) {
			return '-' === $match[1] ? -INF : INF;
		}
		if ( 1 === preg_match( '/^' . self::DECIMAL_LITERAL . '$/D', $trimmed ) ) {
			// zend_strtod rounds correctly, like JavaScript.
			return (float) $trimmed;
		}
		return NAN;
	}

	/**
	 * A `0x` / `0o` / `0b` literal's digits as the nearest double, ties to even
	 * past 53 bits as JavaScript rounds them. Not hexdec() / octdec(), which
	 * accumulate in a float and round differently.
	 *
	 * @param string $digits Digits after the prefix.
	 * @param int    $radix  16, 8 or 2.
	 * @return float NAN on a digit outside the radix.
	 */
	private static function radix_to_float( string $digits, int $radix ): float {
		$width = [ 16 => 4, 8 => 3, 2 => 1 ][ $radix ];
		$bits  = '';
		foreach ( str_split( strtolower( $digits ) ) as $char ) {
			$digit = strpos( '0123456789abcdef', $char );
			if ( false === $digit || $digit >= $radix ) {
				return NAN;
			}
			$bits .= str_pad( decbin( $digit ), $width, '0', STR_PAD_LEFT );
		}

		$bits = ltrim( $bits, '0' );
		if ( '' === $bits ) {
			return 0.0;
		}
		$length = strlen( $bits );
		if ( $length <= 53 ) {
			return (float) bindec( $bits );
		}

		$mantissa = bindec( substr( $bits, 0, 53 ) );
		$half     = '1' === $bits[53];
		$sticky   = false !== strpos( substr( $bits, 54 ), '1' );
		if ( $half && ( $sticky || 1 === ( $mantissa & 1 ) ) ) {
			++$mantissa;
		}
		// A power of two: the product is exact, or INF past the double range.
		return (float) $mantissa * pow( 2.0, $length - 53 );
	}

	/**
	 * Number( value ): null is 0, booleans 0/1, strings by the StringToNumber
	 * grammar, a list through its String() form, and an object (or `undefined`) NaN.
	 *
	 * @param mixed $value Any value.
	 * @return float
	 */
	public static function to_number( $value ): float {
		if ( self::is_undefined( $value ) ) {
			return NAN;
		}
		if ( null === $value ) {
			return 0.0;
		}
		if ( is_bool( $value ) ) {
			return $value ? 1.0 : 0.0;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (float) $value;
		}
		if ( is_string( $value ) ) {
			return self::string_to_number( $value );
		}
		if ( self::is_list( $value ) ) {
			return self::string_to_number( self::to_string( $value ) );
		}
		return NAN;
	}

	/**
	 * parseDecimalNumber() (types/stock-truncation.ts): numbers as they are;
	 * strings trimmed, '' → null, the FIRST comma read as the decimal point, then
	 * the Number() grammar. Any other type, and a non-finite result, give null.
	 *
	 * @param mixed $value Any value.
	 * @return float|null
	 */
	public static function parse_decimal_number( $value ): ?float {
		if ( is_int( $value ) || is_float( $value ) ) {
			$number = (float) $value;
		} elseif ( is_string( $value ) ) {
			$trimmed = self::trim( $value );
			if ( '' === $trimmed ) {
				return null;
			}
			$comma = strpos( $trimmed, ',' );
			if ( false !== $comma ) {
				$trimmed = substr_replace( $trimmed, '.', $comma, 1 );
			}
			$number = self::string_to_number( $trimmed );
		} else {
			return null;
		}
		return is_finite( $number ) ? $number : null;
	}

	/**
	 * parseFloat( string ): the longest decimal prefix after leading whitespace
	 * (no hex), `Infinity` included.
	 *
	 * @param string $value String to parse.
	 * @return float NAN when no prefix is a number.
	 */
	public static function parse_float_prefix( string $value ): float {
		$rest = preg_replace( '/^[' . self::JS_SPACE . ']+/u', '', $value );
		$rest = null === $rest ? ltrim( $value, " \t\n\r\v\f" ) : $rest;
		if ( 1 === preg_match( '/^([+-]?)Infinity/', $rest, $match ) ) {
			return '-' === $match[1] ? -INF : INF;
		}
		if ( 1 === preg_match( '/^' . self::DECIMAL_LITERAL . '/', $rest, $match ) ) {
			return (float) $match[0];
		}
		return NAN;
	}

	/**
	 * parseInt( string, 10 ): the leading sign and digits after whitespace. An
	 * int while exact, a float beyond 2^53, and null where JavaScript gives NaN
	 * (never NAN: `(bool) NAN` is true, so `parse_int( $s ) ?: 0` mirrors `|| 0`).
	 *
	 * @param string $value String to parse.
	 * @return int|float|null
	 */
	public static function parse_int( string $value ) {
		$rest = preg_replace( '/^[' . self::JS_SPACE . ']+/u', '', $value );
		$rest = null === $rest ? ltrim( $value, " \t\n\r\v\f" ) : $rest;
		if ( 1 !== preg_match( '/^([+-]?)([0-9]+)/', $rest, $match ) ) {
			return null;
		}
		$number = (float) ( $match[1] . $match[2] );
		return abs( $number ) <= self::MAX_SAFE_MAGNITUDE ? (int) $number : $number;
	}

	/**
	 * Number.prototype.toFixed( digits ).
	 *
	 * Rounds the double's EXACT binary value, and an exact tie away from zero
	 * (design §6.2: `0.125` → `0.13`, `2.5` → `3`, while `1.005`, stored as
	 * 1.00499…, → `1.00`). sprintf( '%.nF' ) gives the correctly rounded value but
	 * rounds exact ties to even, so a tie is detected from the 53-digit
	 * expansion and rounded up here. That test is exact for up to 20 digits: a
	 * double that is not a tie lies more than 5e-54 from every tie it could be
	 * mistaken for. Values of 1e21 and above, and non-finite ones, print as
	 * Number::toString does (`1e+21`, `Infinity`).
	 *
	 * @param float $value  Number to format.
	 * @param int   $digits Fraction digits, 0 or more.
	 * @return string
	 */
	public static function to_fixed( float $value, int $digits ): string {
		if ( ! is_finite( $value ) || abs( $value ) >= 1e21 ) {
			return self::number_to_string( $value );
		}

		// -0 < 0 is false, so -0 prints unsigned, as in JavaScript.
		$sign      = $value < 0 ? '-' : '';
		$magnitude = abs( $value );
		// sprintf() caps float precision at 53 digits (with a notice). Past it
		// the digits are zero-padded: exact for every double whose expansion
		// ends within 53 digits, which covers any realistic price decimals.
		$precision = min( $digits, 53 );
		$fixed     = sprintf( '%.' . $precision . 'F', $magnitude ) . str_repeat( '0', $digits - $precision );

		if ( $digits <= 52 ) {
			$expansion = rtrim( sprintf( '%.53F', $magnitude ), '0' );
			$fraction  = (string) substr( $expansion, strpos( $expansion, '.' ) + 1 );
			if ( strlen( $fraction ) === $digits + 1 && '5' === substr( $fraction, -1 ) ) {
				$fixed = self::round_up_last_digit( substr( $expansion, 0, -1 ), $digits );
			}
		}

		return $sign . $fixed;
	}

	/**
	 * Add one unit in the last place to a non-negative decimal string that ends
	 * in a dot or in `$digits` fraction digits; the dot goes when $digits is 0.
	 *
	 * @param string $decimal Digits, a dot, then $digits digits.
	 * @param int    $digits  Fraction digits.
	 * @return string
	 */
	private static function round_up_last_digit( string $decimal, int $digits ): string {
		$all   = str_replace( '.', '', $decimal );
		$index = strlen( $all ) - 1;
		while ( $index >= 0 && '9' === $all[ $index ] ) {
			$all[ $index ] = '0';
			--$index;
		}
		if ( $index < 0 ) {
			$all = '1' . $all;
		} else {
			$all[ $index ] = (string) ( (int) $all[ $index ] + 1 );
		}
		if ( 0 === $digits ) {
			return $all;
		}
		$integer_length = strlen( $all ) - $digits;
		return substr( $all, 0, $integer_length ) . '.' . substr( $all, $integer_length );
	}

	/**
	 * Number::toString(): the shortest digits that round-trip, laid out as
	 * JavaScript does (`100`, `0.1`, `1e+21`, `1e-7`, `-0` → `0`).
	 *
	 * The digits come from PHP's own shortest-round-trip formatter: var_export()
	 * under serialize_precision -1. A (string) cast reads `precision` (14)
	 * instead and would print `1.2345678901235E+17`.
	 *
	 * @param float $value Number to print.
	 * @return string
	 */
	public static function number_to_string( float $value ): string {
		if ( is_nan( $value ) ) {
			return 'NaN';
		}
		if ( is_infinite( $value ) ) {
			return $value > 0 ? 'Infinity' : '-Infinity';
		}
		if ( 0.0 === $value ) {
			return '0';
		}

		[ $digits, $point ] = self::shortest_digits( abs( $value ) );
		$sign  = $value < 0 ? '-' : '';
		$count = strlen( $digits );

		if ( $count <= $point && $point <= 21 ) {
			return $sign . $digits . str_repeat( '0', $point - $count );
		}
		if ( 0 < $point && $point <= 21 ) {
			return $sign . substr( $digits, 0, $point ) . '.' . substr( $digits, $point );
		}
		if ( -6 < $point && $point <= 0 ) {
			return $sign . '0.' . str_repeat( '0', -$point ) . $digits;
		}

		$exponent = $point - 1;
		$mantissa = 1 === $count ? $digits : $digits[0] . '.' . substr( $digits, 1 );
		return $sign . $mantissa . 'e' . ( $exponent < 0 ? '-' : '+' ) . abs( $exponent );
	}

	/**
	 * The shortest round-trip significant digits of a positive finite double
	 * and the position of the decimal point: the value is 0.DIGITS × 10^point.
	 *
	 * @param float $value Positive, finite.
	 * @return array{0: string, 1: int}
	 */
	private static function shortest_digits( float $value ): array {
		$previous = ini_get( 'serialize_precision' );
		ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- restored below.
		$exported = '-1' === ini_get( 'serialize_precision' ) ? var_export( $value, true ) : null; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		if ( false !== $previous ) {
			ini_set( 'serialize_precision', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- restores the value read above.
		}

		if ( null === $exported ) {
			// ini_set() refused: the shortest precision whose correctly rounded
			// digits read back as the same double.
			for ( $precision = 1; $precision <= 17; $precision++ ) {
				$exported = sprintf( '%.' . ( $precision - 1 ) . 'E', $value );
				if ( (float) $exported === $value ) {
					break;
				}
			}
		}

		preg_match( '/^([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', (string) $exported, $match );
		$integer  = $match[1] ?? '0';
		$digits   = $integer . ( $match[2] ?? '' );
		$point    = strlen( $integer ) + (int) ( $match[3] ?? 0 );
		$stripped = ltrim( $digits, '0' );
		$point   -= strlen( $digits ) - strlen( $stripped );
		return [ rtrim( $stripped, '0' ), $point ];
	}

	/**
	 * String( value ): `undefined`, `null`, booleans as words, numbers as
	 * Number::toString prints them, a list joined with commas (null and
	 * `undefined` items as ''), and an object as `[object Object]`.
	 *
	 * @param mixed $value Any value.
	 * @return string
	 */
	public static function to_string( $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( self::is_undefined( $value ) ) {
			return 'undefined';
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			return self::number_to_string( $value );
		}
		if ( self::is_list( $value ) ) {
			$parts = [];
			foreach ( $value as $item ) {
				$parts[] = null === $item || self::is_undefined( $item ) ? '' : self::to_string( $item );
			}
			return implode( ',', $parts );
		}
		return '[object Object]';
	}

	/**
	 * ToBoolean: false for `undefined`, null, false, 0, NaN and ''. Unlike PHP,
	 * '0' and an empty list are true.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function truthy( $value ): bool {
		if ( null === $value || self::is_undefined( $value ) ) {
			return false;
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 0 !== $value;
		}
		if ( is_float( $value ) ) {
			return 0.0 !== $value && ! is_nan( $value );
		}
		if ( is_string( $value ) ) {
			return '' !== $value;
		}
		return true;
	}

	/**
	 * Strict equality (`===`): numbers by value (NaN never equal, 0 equals -0),
	 * strings and booleans exactly, null and `undefined` only to themselves. An
	 * array stands for a JavaScript object, equal only to itself, so never here.
	 *
	 * @param mixed $a Any value.
	 * @param mixed $b Any value.
	 * @return bool
	 */
	public static function strict_equals( $a, $b ): bool {
		if ( ( is_int( $a ) || is_float( $a ) ) && ( is_int( $b ) || is_float( $b ) ) ) {
			return (float) $a === (float) $b;
		}
		if ( is_array( $a ) || is_array( $b ) ) {
			return false;
		}
		return $a === $b;
	}

	/**
	 * A value as JSON would carry it: an `undefined` property is dropped and an
	 * `undefined` list item becomes null, as JSON.stringify() does to the grid's
	 * save payload.
	 *
	 * @param mixed $value Any value.
	 * @return mixed
	 */
	public static function to_wire( $value ) {
		if ( self::is_undefined( $value ) ) {
			return null;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$list = self::is_list( $value );
		$out  = [];
		foreach ( $value as $key => $item ) {
			if ( ! $list && self::is_undefined( $item ) ) {
				continue;
			}
			$out[ $key ] = self::to_wire( $item );
		}
		return $out;
	}

	/**
	 * A key under which a value is a member of a JavaScript Set (SameValueZero):
	 * `5` and `"5"` differ, `0` and `-0` match, and an object only matches itself.
	 * Never a PHP array key directly, which would merge `5` with `"5"`.
	 *
	 * @param mixed $value Any value.
	 * @return string
	 */
	public static function same_value_zero_key( $value ): string {
		if ( is_string( $value ) ) {
			return 's:' . $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 'n:' . self::number_to_string( (float) $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'b:1' : 'b:0';
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( self::is_undefined( $value ) ) {
			return 'undefined';
		}
		// Arrays stand for JavaScript objects, which compare by reference.
		return 'o:' . ( ++self::$object_keys );
	}
}
