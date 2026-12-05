<?php
/**
 * CSV export service — generates CSV strings from product data.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Product_Helper;

defined( 'ABSPATH' ) || exit;

class Export_Service {

	/**
	 * CSV field delimiter names mapped to their character. The REST layer and
	 * frontend deal only in the names; the character mapping is private to
	 * this service.
	 */
	public const DELIMITERS = [
		'comma'     => ',',
		'semicolon' => ';',
		'tab'       => "\t",
	];

	/**
	 * Active field delimiter character for the in-progress export, set by
	 * begin_csv(). Instance state, matching the $pro_columns pattern below —
	 * must be set before put_row() is called.
	 *
	 * @var string
	 */
	private string $delimiter = ',';

	/**
	 * Pro-contributed export columns, keyed by column key with label values.
	 *
	 * @var array<string, string>
	 */
	protected array $pro_columns = [];

	/**
	 * Lazily built slug => name map for the Shipping Class column. Null until the
	 * first shipping_class cell is formatted, so exports without that column
	 * never touch the taxonomy.
	 *
	 * @var array<string, string>|null
	 */
	protected ?array $shipping_class_names = null;

	/**
	 * Lazily built slug => name map for the Tax Class column (#392), like
	 * $shipping_class_names.
	 *
	 * @var array<string, string>|null
	 */
	protected ?array $tax_class_names = null;

	/**
	 * Ordered map of exportable field => CSV header label.
	 *
	 * IMPORTANT: Labels are intentionally English-only and are NOT
	 * wrapped in __(). CSV is a data-interchange format; localized
	 * headers would break portability for users who share CSVs across
	 * teams or tools, and would complicate any future CSV import
	 * feature that needs to match header names to internal fields.
	 * Follows the WooCommerce core convention (WC's product CSV
	 * exporter also keeps English headers regardless of locale).
	 *
	 * Keep in sync with EXPORTABLE_COLUMNS in
	 * assets/src/utils/exportable-columns.ts.
	 */
	const EXPORTABLE_COLUMNS = [
		'id'                 => 'ID',
		'parent_id'          => 'Parent ID',
		'thumbnail_url'      => 'Image URL',
		'gallery_thumbnail_urls' => 'Gallery URLs',
		'name'               => 'Title',
		'slug'               => 'Slug',
		'sku'                => 'SKU',
		// WooCommerce's own product CSV header, so the column maps on re-import (#250).
		'global_unique_id'   => 'GTIN, UPC, EAN, or ISBN',
		'type'               => 'Type',
		'status'             => 'Status',
		'regular_price'      => 'Regular Price',
		'sale_price'         => 'Sale Price',
		'cogs_value'         => 'Cost of Goods',
		'product_tax_status' => 'Tax Status',
		'product_tax_class'  => 'Tax Class',
		'stock_quantity'     => 'Stock Qty',
		'stock_status'       => 'Stock Status',
		'catalog_visibility' => 'Visibility',
		'manage_stock'       => 'Manage Stock',
		'categories'         => 'Categories',
		'tags'               => 'Tags',
		'description'        => 'Description',
		'short_description'  => 'Short Description',
		'purchase_note'      => 'Purchase Note',
		'weight'             => 'Weight',
		'length'             => 'Length',
		'width'              => 'Width',
		'height'             => 'Height',
		'date_on_sale_from'  => 'Sale From',
		'date_on_sale_to'    => 'Sale To',
		'date_created'       => 'Published on',
		'date_modified'      => 'Modified on',
		'image_date'         => 'Image uploaded',
		'featured'           => 'Featured',
		'virtual'            => 'Virtual',
		'downloadable'       => 'Downloadable',
		'backorders'         => 'Backorders',
		'shipping_class'     => 'Shipping Class',
		'menu_order'         => 'Menu Order',
		'button_text'        => 'Button Text',
		'product_url'        => 'Product URL',
		'upsell_ids'         => 'Upsells',
		'cross_sell_ids'     => 'Cross-sells',
	];

	/**
	 * Generate a CSV string from an array of formatted product data.
	 *
	 * One-shot entry point, kept for callers that already hold every row in memory.
	 * It is a thin composition over begin_csv() + write_rows() — the incremental
	 * primitives the export controller streams through — so both paths produce
	 * byte-identical output by construction.
	 *
	 * @param array  $products    Array of formatted product arrays.
	 * @param array  $columns     Columns to include (keys from EXPORTABLE_COLUMNS). Empty = all.
	 * @param bool   $include_bom Prepend UTF-8 BOM for Excel compatibility.
	 * @param array  $units       Optional [ 'weight_unit' => 'kg', 'dimension_unit' => 'cm' ].
	 * @param string $delimiter   Delimiter name from self::DELIMITERS. Unknown names fall back to comma.
	 * @return string CSV content.
	 * @throws \RuntimeException When the temporary stream cannot be opened, written, rewound or read.
	 */
	public function generate_csv( array $products, array $columns = [], bool $include_bom = true, array $units = [], string $delimiter = 'comma' ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory PHP stream, not a filesystem operation. Used as the standard fputcsv() handle pattern for building CSV in memory; WP_Filesystem does not apply to memory streams.
		$handle = fopen( 'php://temp', 'r+' );

		if ( false === $handle ) {
			throw new \RuntimeException( 'Unable to open a temporary stream for CSV generation.' );
		}

		try {
			$resolved = $this->begin_csv( $handle, $columns, $include_bom, $units, $delimiter );
			$this->write_rows( $handle, $products, $resolved );

			if ( ! rewind( $handle ) ) {
				throw new \RuntimeException( 'Unable to rewind the temporary CSV stream.' );
			}

			$csv = stream_get_contents( $handle );

			if ( false === $csv ) {
				throw new \RuntimeException( 'Unable to read the temporary CSV stream.' );
			}

			return $csv;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the in-memory php://temp stream opened above. In finally so a write failure mid-document never leaks the handle.
			fclose( $handle );
		}
	}

	/**
	 * Open a CSV document on a stream: resolve the column set, apply the Pro
	 * extra-columns filter, and write the BOM + header row.
	 *
	 * Call EXACTLY ONCE per export, before any write_rows() call, and on the SAME
	 * instance those write_rows() calls use — this is what initializes
	 * $this->pro_columns, which format_cell_value() reads for every
	 * Pro-contributed cell. Calling it per chunk would repeat the BOM and header
	 * row mid-file; calling write_rows() on a different instance would silently
	 * blank every Pro column.
	 *
	 * @param resource $handle      Open, writable stream.
	 * @param array    $columns     Columns to include (keys from EXPORTABLE_COLUMNS). Empty = all.
	 * @param bool     $include_bom Prepend UTF-8 BOM for Excel compatibility.
	 * @param array    $units       Optional [ 'weight_unit' => 'kg', 'dimension_unit' => 'cm' ].
	 * @param string   $delimiter   Delimiter name from self::DELIMITERS. Unknown names fall back to comma.
	 * @return array Resolved column keys. Pass these to every write_rows() call.
	 * @throws \RuntimeException When a write fails (e.g. the temp stream's backing disk is full).
	 */
	public function begin_csv( $handle, array $columns = [], bool $include_bom = true, array $units = [], string $delimiter = 'comma' ): array {
		$this->delimiter = self::DELIMITERS[ $delimiter ] ?? self::DELIMITERS['comma'];

		/**
		 * Allow extensions (Pro) to declare additional export columns.
		 *
		 * @return array<string, string> Map of column key => header label.
		 */
		$this->pro_columns = apply_filters( 'wcabe_g2_export_extra_columns', [] );

		$columns = $this->resolve_columns( $columns );

		if ( $include_bom ) {
			$bom = "\xEF\xBB\xBF";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writing to the caller's in-memory php://temp stream.
			$written = fwrite( $handle, $bom );

			// Compare the exact byte count, not just !== false: a full stream can
			// report a SHORT write, which would corrupt the BOM silently.
			if ( strlen( $bom ) !== $written ) {
				throw new \RuntimeException( 'Unable to write the CSV byte-order mark.' );
			}
		}

		$this->put_row( $handle, $this->build_headers( $columns, $units ) );

		return $columns;
	}

	/**
	 * Append a chunk of formatted product rows to an open CSV document.
	 *
	 * Callable any number of times after begin_csv(), which is what lets the
	 * export stream page-by-page instead of holding every formatted row in memory.
	 *
	 * @param resource $handle   Open, writable stream previously passed to begin_csv().
	 * @param array    $products Formatted product arrays for this chunk.
	 * @param array    $columns  Resolved columns returned by begin_csv().
	 * @throws \RuntimeException When a write fails.
	 */
	public function write_rows( $handle, array $products, array $columns ): void {
		foreach ( $products as $product ) {
			$row = [];
			foreach ( $columns as $col ) {
				$row[] = $this->format_cell_value( $product, $col );
			}
			$this->put_row( $handle, $row );
		}
	}

	/**
	 * Filter a requested column list down to the ones this export can emit.
	 *
	 * Depends on $this->pro_columns, so it must run after the extra-columns
	 * filter has been applied in begin_csv().
	 *
	 * @param array $columns Requested columns. Empty = all native exportable columns.
	 * @return array
	 */
	private function resolve_columns( array $columns ): array {
		if ( ! empty( $columns ) ) {
			$pro_columns = $this->pro_columns;
			$columns     = array_values( array_filter( $columns, function ( string $col ) use ( $pro_columns ): bool {
				return isset( self::EXPORTABLE_COLUMNS[ $col ] ) || isset( $pro_columns[ $col ] ) || strncmp( $col, 'attr_pa_', 8 ) === 0;
			} ) );
		}

		// Default to all native exportable columns (ACF columns require explicit selection).
		if ( empty( $columns ) ) {
			$columns = array_keys( self::EXPORTABLE_COLUMNS );
		}

		return $columns;
	}

	/**
	 * Build the header labels for a resolved column list, adjusting for units.
	 *
	 * @param array $columns Resolved column keys.
	 * @param array $units   Optional [ 'weight_unit' => 'kg', 'dimension_unit' => 'cm' ].
	 * @return array
	 */
	private function build_headers( array $columns, array $units ): array {
		$weight_unit    = $units['weight_unit'] ?? '';
		$dimension_unit = $units['dimension_unit'] ?? '';

		// Attribute headers use the SAME label derivation as the grid column
		// header (Attribute_Service schema + the plugin's own translatable
		// '(attr) %s' format — the PHP mirror of assets/src/types/attribute-header.ts,
		// keep the two literals byte-equal), so a fresh export round-trips through Paste from
		// Excel's exact-label auto-map under every locale (#243). NOT
		// get_taxonomy()->label: WP sets that to labels->name, which WooCommerce
		// registers as 'Product %s' — the header no longer matched the grid.
		$attribute_labels = [];
		foreach ( Attribute_Service::get_attribute_schema() as $attr ) {
			$attribute_labels[ $attr['taxonomy'] ] = $attr['label'];
		}

		$headers = [];
		foreach ( $columns as $col ) {
			if ( isset( self::EXPORTABLE_COLUMNS[ $col ] ) ) {
				$label = self::EXPORTABLE_COLUMNS[ $col ];

				if ( 'weight' === $col && $weight_unit ) {
					$label = "Weight ({$weight_unit})";
				} elseif ( in_array( $col, [ 'length', 'width', 'height' ], true ) && $dimension_unit ) {
					$label = ucfirst( $col ) . " ({$dimension_unit})";
				}
			} elseif ( strncmp( $col, 'attr_pa_', 8 ) === 0 ) {
				$taxonomy = substr( $col, 5 ); // strip 'attr_' → 'pa_color'
				$label    = sprintf(
					/* translators: %s: attribute name */
					__( '(attr) %s', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
					$attribute_labels[ $taxonomy ] ?? $taxonomy
				);
			} elseif ( isset( $this->pro_columns[ $col ] ) ) {
				$label = $this->pro_columns[ $col ];
			} else {
				$label = $col;
			}

			$headers[] = $label;
		}

		return $headers;
	}

	/**
	 * Write one CSV record, failing loudly.
	 *
	 * A silent truncation here would surface as a valid-looking CSV that is
	 * missing rows, so every write is checked and the controller converts the
	 * failure into a JSON error rather than a partial 200 response.
	 *
	 * The escape argument is explicit because the implicit default is deprecated
	 * from PHP 8.4. '\\' is the historical default and is kept deliberately —
	 * switching to RFC 4180's '' would change how existing exports escape.
	 *
	 * @param resource $handle Open, writable stream.
	 * @param array    $row    Field values.
	 * @throws \RuntimeException When the write fails.
	 */
	private function put_row( $handle, array $row ): void {
		if ( false === fputcsv( $handle, $row, $this->delimiter, '"', '\\' ) ) {
			throw new \RuntimeException( 'Unable to write a CSV row.' );
		}
	}

	/**
	 * Format a single cell value for CSV output.
	 *
	 * @param array  $product Formatted product array.
	 * @param string $column  Column key.
	 * @return string
	 */
	protected function format_cell_value( array $product, string $column ): string {
		$value = $product[ $column ] ?? '';

		// Attribute columns — unwrap {terms, visible, variation} wrapper, export term names only.
		if ( strncmp( $column, 'attr_pa_', 8 ) === 0 ) {
			if ( is_array( $value ) && isset( $value['terms'] ) && is_array( $value['terms'] ) ) {
				return implode( ' | ', array_column( $value['terms'], 'name' ) );
			}
			return '';
		}

		// Pro-contributed columns — delegate to extension formatter.
		if ( isset( $this->pro_columns[ $column ] ) ) {
			/**
			 * Format a Pro-contributed export column's cell value.
			 *
			 * @param string $default Default cell value (empty string).
			 * @param array  $product Formatted product array.
			 * @param string $column  Column key (e.g. 'tax_brand').
			 */
			return (string) apply_filters( 'wcabe_g2_export_format_cell_value', '', $product, $column );
		}

		switch ( $column ) {
			case 'gallery_thumbnail_urls':
				if ( is_array( $value ) ) {
					return implode( ', ', array_filter( $value ) );
				}
				return '';

			case 'categories':
			case 'tags':
				if ( is_array( $value ) ) {
					return implode( ' | ', array_column( $value, 'name' ) );
				}
				return '';

			case 'upsell_ids':
			case 'cross_sell_ids':
				// Intentional: export is type-blind. The grid hides `cross_sell_ids` on
				// grouped/external products (WooCommerce doesn't render Cross-sells there, so it
				// isn't editable), but the stored meta still exists and CSV must reflect what's
				// persisted — this is also the only surface that reveals orphan cross-sells on
				// those types. Do not add a product-type guard here.
				// Matches WooCommerce's own product CSV exporter: comma-separated, SKU where
				// the product has one, `id:123` otherwise — so the output stays importable by
				// WC's native importer. An explicit case is required: the default arm would
				// (string)-cast the array to "Array" and emit a notice.
				if ( ! is_array( $value ) ) {
					return '';
				}
				$refs = [];
				foreach ( $value as $ref ) {
					if ( ! is_array( $ref ) || empty( $ref['id'] ) ) {
						continue;
					}
					// Drop DEAD refs (target no longer a product). WC's own exporter does the
					// same — array_filter( array_map( 'wc_get_product', … ) ) — and for good
					// reason: `id:N` for a non-existent N makes WC's importer CREATE an "Import
					// placeholder" product (status "importing") when update_existing is off, so a
					// G2-export → WC-import round trip would manufacture one junk product per dead
					// ref. Preserving dead refs in STORAGE stays correct (normalize_product_refs
					// keeps them, so a chip the user never touches survives); resolving them into
					// product creation via an interchange format is the bug. Live refs stranded on
					// a type that hides the field (cross-sells on grouped/external) are NOT missing
					// and still export — the type-blindness above is unaffected.
					if ( ! empty( $ref['missing'] ) ) {
						continue;
					}
					$sku    = isset( $ref['sku'] ) ? (string) $ref['sku'] : '';
					$refs[] = '' !== $sku ? $sku : 'id:' . (int) $ref['id'];
				}
				return implode( ', ', $refs );

			case 'manage_stock':
			case 'featured':
			case 'virtual':
			case 'downloadable':
				return $value ? 'Yes' : 'No';

			case 'stock_quantity':
				if ( null === $value || '' === $value ) {
					return '';
				}
				return (string) $value;

			case 'menu_order':
				// Always an integer (default 0); 0 is a real position, so export it
				// rather than blanking like stock_quantity.
				return (string) (int) $value;

			// purchase_note is deliberately NOT stripped (#336): it falls to the
			// default branch so the links in it, and their URLs, survive the export.
			case 'description':
			case 'short_description':
				return wp_strip_all_tags( (string) $value );

			case 'shipping_class':
				// The stored value is a slug; export the human-readable NAME, which
				// is what the grid shows and what a spreadsheet user recognises.
				// A slug whose term has since been deleted falls back to the slug
				// rather than blanking — losing the value silently would be worse.
				// '' stays '' (no class / same as parent).
				$slug = (string) $value;
				if ( '' === $slug ) {
					return '';
				}
				if ( null === $this->shipping_class_names ) {
					$this->shipping_class_names = [];
					foreach ( Product_Helper::get_shipping_class_terms() as $term ) {
						$this->shipping_class_names[ $term['slug'] ] = $term['name'];
					}
				}
				return $this->shipping_class_names[ $slug ] ?? $slug;

			case 'product_tax_class':
				// What the grid shows (#392): the class NAME, Standard for '', and
				// Same as parent for a variation's 'parent'. English like Yes / No:
				// CSV is an interchange format. A slug whose class has since been
				// deleted falls back to the slug rather than blanking. Tax status
				// exports its raw value (taxable / shipping / none), like backorders.
				if ( ! array_key_exists( $column, $product ) ) {
					return '';
				}
				$slug = (string) $value;
				if ( '' === $slug ) {
					return 'Standard';
				}
				if ( 'parent' === $slug ) {
					return 'Same as parent';
				}
				if ( null === $this->tax_class_names ) {
					$this->tax_class_names = array_column( Product_Helper::get_tax_classes(), 'name', 'slug' );
				}
				return $this->tax_class_names[ $slug ] ?? $slug;

			default:
				return (string) $value;
		}
	}
}
