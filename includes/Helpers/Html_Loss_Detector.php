<?php
/**
 * Reports what an HTML sanitiser removed.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Diffs HTML before and after `wp_kses_post()` and lists what was lost (#248).
 *
 * KSES only ever DELETES tokens (elements, comments) or EDITS attributes: it
 * removes attributes, filters CSS declarations through `safecss_filter_attr()`
 * and strips disallowed URL protocols. It never inserts. So both strings are
 * tokenised with `WP_HTML_Tag_Processor::next_token()` and walked with two
 * pointers: a before-token without a partner in the after-stream was removed,
 * a partnered tag has its decoded attribute maps compared.
 *
 * Harmless normalisation is never reported: entity encoding (`&` → `&amp;`,
 * `&#160;` ↔ `&nbsp;`), attribute quote style, tag / attribute name case and
 * `<br>` ↔ `<br />` all tokenise to identical decoded values.
 *
 * Anything the walk cannot explain is reported as a generic `changed` loss —
 * over-reporting is acceptable, silently missing a loss is not.
 */
class Html_Loss_Detector {

	/**
	 * Attributes whose value is a URL: a changed value is reported as a
	 * rewritten address (KSES strips disallowed protocols in place).
	 */
	private const URL_ATTRIBUTES = [ 'href', 'src', 'cite', 'action', 'formaction', 'poster', 'background', 'longdesc', 'usemap', 'data', 'srcset' ];

	/**
	 * Elements the tag processor consumes whole, exposing their content as the
	 * opener's modifiable text instead of separate tokens. When KSES removes
	 * such an element it keeps the content as plain text, so the walk expands
	 * them into opener / text / closer.
	 */
	private const RAW_CONTENT_ELEMENTS = [ 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'IFRAME', 'NOEMBED', 'NOFRAMES', 'XMP' ];

	/**
	 * List the losses between an original string and its sanitised form.
	 *
	 * @param string $before The submitted HTML.
	 * @param string $after  The sanitised HTML.
	 * @return list<array{type: string, tag: string, attribute: string, detail: string}>
	 */
	public function diff( string $before, string $after ): array {
		if ( $before === $after ) {
			return [];
		}

		if ( ! $this->supports_tokens() ) {
			return $this->fallback_diff( $before, $after );
		}

		$before_tokens = $this->tokenize( $before );
		$after_tokens  = $this->tokenize( $after );
		if ( null === $before_tokens || null === $after_tokens ) {
			return [ self::loss( 'changed' ) ];
		}

		return $this->walk( $before_tokens, $after_tokens );
	}

	/**
	 * One human-readable, translated line per loss, identical lines collapsed
	 * with a count.
	 *
	 * @param list<array{type: string, tag: string, attribute: string, detail: string}> $losses
	 * @return list<string>
	 */
	public static function describe( array $losses ): array {
		$counts = [];
		foreach ( $losses as $loss ) {
			$line            = self::describe_one( $loss );
			$counts[ $line ] = ( $counts[ $line ] ?? 0 ) + 1;
		}

		$lines = [];
		foreach ( $counts as $line => $count ) {
			$lines[] = $count > 1
				? sprintf(
					/* translators: 1: description of an HTML change, 2: how many times it happened */
					__( '%1$s (%2$d times)', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					$line,
					$count
				)
				: (string) $line;
		}
		return $lines;
	}

	/**
	 * Whether the tokenising walk is available (`next_token()` shipped in WP 6.5;
	 * WooCommerce 10 requires 6.7, so the fallback exists for safety only).
	 * Protected as the test seam for the fallback path.
	 */
	protected function supports_tokens(): bool {
		return class_exists( \WP_HTML_Tag_Processor::class )
			&& method_exists( \WP_HTML_Tag_Processor::class, 'next_token' );
	}

	/**
	 * Fallback without a tokenizer: one generic loss whenever the sanitised
	 * string differs from the input beyond KSES's own entity normalisation.
	 * Can over-warn (attribute re-quoting also differs); never under-warns.
	 *
	 * @return list<array{type: string, tag: string, attribute: string, detail: string}>
	 */
	private function fallback_diff( string $before, string $after ): array {
		return wp_kses_normalize_entities( $before ) === $after ? [] : [ self::loss( 'changed' ) ];
	}

	/**
	 * Tokenise into opener / closer / text / comment tokens with decoded values.
	 *
	 * @return list<array{kind: string, tag: string, attrs: array<string, string|bool>, text: string}>|null
	 *         Null when the input cannot be tokenised to the end.
	 */
	private function tokenize( string $html ): ?array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$tokens    = [];

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( '#text' === $type ) {
				$tokens[] = self::token( 'text', '', [], $processor->get_modifiable_text() );
				continue;
			}

			if ( '#comment' === $type || '#funky-comment' === $type ) {
				$tokens[] = self::token( 'comment', '', [], $processor->get_modifiable_text() );
				continue;
			}

			if ( '#tag' !== $type ) {
				// Doctype, CDATA-lookalikes, processing instructions: compare by raw
				// presence only — KSES strips them, and their removal is a loss.
				$tokens[] = self::token( 'other', (string) $processor->get_token_name(), [], '' );
				continue;
			}

			$tag = (string) $processor->get_tag();

			if ( $processor->is_tag_closer() ) {
				$tokens[] = self::token( 'close', $tag, [], '' );
				continue;
			}

			$attrs = [];
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$value          = $processor->get_attribute( $name );
				$attrs[ $name ] = is_string( $value ) ? $value : true;
			}
			$tokens[] = self::token( 'open', $tag, $attrs, '' );

			if ( in_array( $tag, self::RAW_CONTENT_ELEMENTS, true ) ) {
				$text = $processor->get_modifiable_text();
				if ( '' !== $text ) {
					// RAWTEXT / script content comes back undecoded; once KSES strips
					// the element it becomes a decoded text node. RCDATA (TEXTAREA,
					// TITLE) is already decoded by the processor — never decode twice.
					$rcdata   = in_array( $tag, [ 'TEXTAREA', 'TITLE' ], true );
					$tokens[] = self::token( 'text', '', [], $rcdata ? $text : html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				}
				$tokens[] = self::token( 'close', $tag, [], '' );
			}
		}

		return $processor->paused_at_incomplete_token() ? null : $tokens;
	}

	/**
	 * Two-pointer walk: $after is $before minus deleted tokens, with attribute
	 * edits on the survivors. Text runs in $after may be the concatenation of
	 * several $before runs (a removed element used to separate them), so text
	 * is consumed from the current after-run by prefix.
	 *
	 * @param list<array{kind: string, tag: string, attrs: array<string, string|bool>, text: string}> $before
	 * @param list<array{kind: string, tag: string, attrs: array<string, string|bool>, text: string}> $after
	 * @return list<array{type: string, tag: string, attribute: string, detail: string}>
	 */
	private function walk( array $before, array $after ): array {
		$losses = [];
		$j      = 0;
		$offset = 0; // Bytes of $after[ $j ]['text'] already matched.

		foreach ( $before as $b ) {
			$a = $after[ $j ] ?? null;

			if ( 'text' === $b['kind'] ) {
				if ( '' === $b['text'] ) {
					continue;
				}
				$rest = ( null !== $a && 'text' === $a['kind'] ) ? substr( $a['text'], $offset ) : null;
				if ( null === $rest || 0 !== strpos( $rest, $b['text'] ) ) {
					// The walk can no longer explain the output: report and stop,
					// rather than mis-attribute everything that follows.
					$losses[] = self::loss( 'changed' );
					return $losses;
				}
				$offset += strlen( $b['text'] );
				if ( strlen( $a['text'] ) === $offset ) {
					++$j;
					$offset = 0;
				}
				continue;
			}

			// A tag or comment while part of an after-text run is still unconsumed
			// means the output joined two text runs across it: it was removed.
			$partnered = 0 === $offset && null !== $a && $a['kind'] === $b['kind'] && $a['tag'] === $b['tag'];

			if ( $partnered && 'comment' === $b['kind'] && $a['text'] !== $b['text'] ) {
				$losses[] = self::loss( 'comment_changed' );
				++$j;
				continue;
			}

			if ( $partnered ) {
				if ( 'open' === $b['kind'] ) {
					$losses = array_merge( $losses, $this->attribute_losses( $b['tag'], $b['attrs'], $a['attrs'] ) );
				}
				++$j;
				continue;
			}

			// Unpartnered: removed. Closers of removed elements are not separate losses.
			if ( 'open' === $b['kind'] ) {
				$losses[] = self::loss( 'element_removed', $b['tag'] );
			} elseif ( 'comment' === $b['kind'] ) {
				$losses[] = self::loss( 'comment_removed' );
			} elseif ( 'other' === $b['kind'] ) {
				$losses[] = self::loss( 'changed' );
			}
		}

		if ( $j < count( $after ) || 0 !== $offset ) {
			// Output left over that no input token produced.
			$losses[] = self::loss( 'changed' );
		}

		return $losses;
	}

	/**
	 * @param array<string, string|bool> $before
	 * @param array<string, string|bool> $after
	 * @return list<array{type: string, tag: string, attribute: string, detail: string}>
	 */
	private function attribute_losses( string $tag, array $before, array $after ): array {
		$losses = [];

		foreach ( $before as $name => $value ) {
			if ( ! array_key_exists( $name, $after ) ) {
				$losses[] = self::loss( 'attribute_removed', $tag, $name );
				continue;
			}
			if ( $after[ $name ] === $value ) {
				continue;
			}
			if ( 'style' === $name && is_string( $value ) && is_string( $after[ $name ] ) ) {
				$losses = array_merge( $losses, $this->style_losses( $tag, $value, $after[ $name ] ) );
			} elseif ( in_array( $name, self::URL_ATTRIBUTES, true ) ) {
				$losses[] = self::loss( 'url_changed', $tag, $name );
			} else {
				$losses[] = self::loss( 'attribute_changed', $tag, $name );
			}
		}

		foreach ( array_diff_key( $after, $before ) as $name => $unused ) {
			$losses[] = self::loss( 'attribute_changed', $tag, (string) $name );
		}

		return $losses;
	}

	/**
	 * Compare CSS declarations. `safecss_filter_attr()` re-joins the survivors
	 * with `;` and trims them, so formatting differences are not losses.
	 *
	 * @return list<array{type: string, tag: string, attribute: string, detail: string}>
	 */
	private function style_losses( string $tag, string $before, string $after ): array {
		$before_decls = self::declarations( $before );
		$after_decls  = self::declarations( $after );
		$losses       = [];

		foreach ( $before_decls as $property => $declaration ) {
			if ( ! isset( $after_decls[ $property ] ) ) {
				$losses[] = self::loss( 'style_removed', $tag, 'style', $declaration );
			} elseif ( $after_decls[ $property ] !== $declaration ) {
				$losses[] = self::loss( 'style_changed', $tag, 'style', $declaration );
			}
		}
		foreach ( array_diff_key( $after_decls, $before_decls ) as $declaration ) {
			$losses[] = self::loss( 'style_changed', $tag, 'style', $declaration );
		}

		return $losses;
	}

	/**
	 * Split a style attribute into `property => "property: value"` pairs,
	 * whitespace-normalised. Later duplicates win, as in CSS.
	 *
	 * @return array<string, string>
	 */
	private static function declarations( string $style ): array {
		$declarations = [];
		foreach ( explode( ';', $style ) as $part ) {
			$colon = strpos( $part, ':' );
			if ( false === $colon ) {
				if ( '' !== trim( $part ) ) {
					$declarations[ strtolower( trim( $part ) ) ] = trim( $part );
				}
				continue;
			}
			$property = strtolower( trim( substr( $part, 0, $colon ) ) );
			$value    = trim( (string) preg_replace( '/\s+/', ' ', substr( $part, $colon + 1 ) ) );

			$declarations[ $property ] = $property . ': ' . $value;
		}
		return $declarations;
	}

	/**
	 * @param array{type: string, tag: string, attribute: string, detail: string} $loss
	 */
	private static function describe_one( array $loss ): string {
		$tag = '' === $loss['tag'] ? '' : '<' . strtolower( $loss['tag'] ) . '>';

		switch ( $loss['type'] ) {
			case 'element_removed':
				/* translators: %s: HTML tag, e.g. <iframe> */
				return sprintf( __( '%s element removed', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $tag );
			case 'attribute_removed':
				/* translators: 1: HTML attribute name, 2: HTML tag, e.g. <a> */
				return sprintf( __( '%1$s attribute removed from %2$s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $loss['attribute'], $tag );
			case 'attribute_changed':
				/* translators: 1: HTML attribute name, 2: HTML tag, e.g. <a> */
				return sprintf( __( '%1$s attribute changed on %2$s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $loss['attribute'], $tag );
			case 'url_changed':
				/* translators: 1: HTML attribute name (href, src), 2: HTML tag, e.g. <a> */
				return sprintf( __( 'address in %1$s changed on %2$s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $loss['attribute'], $tag );
			case 'style_removed':
				/* translators: 1: CSS declaration, e.g. "position: fixed", 2: HTML tag, e.g. <p> */
				return sprintf( __( 'style "%1$s" removed from %2$s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $loss['detail'], $tag );
			case 'style_changed':
				/* translators: 1: CSS declaration, e.g. "color: red", 2: HTML tag, e.g. <p> */
				return sprintf( __( 'style "%1$s" changed on %2$s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), $loss['detail'], $tag );
			case 'comment_removed':
				return __( 'HTML comment removed', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			case 'comment_changed':
				return __( 'HTML comment changed', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
			default:
				return __( 'HTML changed by the WordPress content filter', 'wpmelon-advanced-bulk-edit-for-woocommerce' );
		}
	}

	/**
	 * @param array<string, string|bool> $attrs
	 * @return array{kind: string, tag: string, attrs: array<string, string|bool>, text: string}
	 */
	private static function token( string $kind, string $tag, array $attrs, string $text ): array {
		return [
			'kind'  => $kind,
			'tag'   => $tag,
			'attrs' => $attrs,
			'text'  => $text,
		];
	}

	/**
	 * @return array{type: string, tag: string, attribute: string, detail: string}
	 */
	private static function loss( string $type, string $tag = '', string $attribute = '', string $detail = '' ): array {
		return [
			'type'      => $type,
			'tag'       => $tag,
			'attribute' => $attribute,
			'detail'    => $detail,
		];
	}
}
