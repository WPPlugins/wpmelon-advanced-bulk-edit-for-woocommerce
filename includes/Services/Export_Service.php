<?php
/**
 * CSV export service — generates CSV strings from product data.
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

defined( 'ABSPATH' ) || exit;

class Export_Service {

	/**
	 * Pro-contributed export columns, keyed by column key with label values.
	 *
	 * @var array<string, string>
	 */
	protected array $pro_columns = [];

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
		'sku'                => 'SKU',
		'type'               => 'Type',
		'status'             => 'Status',
		'regular_price'      => 'Regular Price',
		'sale_price'         => 'Sale Price',
		'stock_quantity'     => 'Stock Qty',
		'stock_status'       => 'Stock Status',
		'catalog_visibility' => 'Visibility',
		'manage_stock'       => 'Manage Stock',
		'categories'         => 'Categories',
		'tags'               => 'Tags',
		'description'        => 'Description',
		'short_description'  => 'Short Description',
		'weight'             => 'Weight',
		'length'             => 'Length',
		'width'              => 'Width',
		'height'             => 'Height',
		'date_on_sale_from'  => 'Sale From',
		'date_on_sale_to'    => 'Sale To',
		'featured'           => 'Featured',
		'virtual'            => 'Virtual',
		'downloadable'       => 'Downloadable',
		'backorders'         => 'Backorders',
	];

	/**
	 * Generate a CSV string from an array of formatted product data.
	 *
	 * @param array  $products    Array of formatted product arrays.
	 * @param array  $columns     Columns to include (keys from EXPORTABLE_COLUMNS). Empty = all.
	 * @param bool   $include_bom Prepend UTF-8 BOM for Excel compatibility.
	 * @param array  $units       Optional [ 'weight_unit' => 'kg', 'dimension_unit' => 'cm' ].
	 * @return string CSV content.
	 */
	public function generate_csv( array $products, array $columns = [], bool $include_bom = true, array $units = [] ): string {
		/**
		 * Allow extensions (Pro) to declare additional export columns.
		 *
		 * @return array<string, string> Map of column key => header label.
		 */
		$this->pro_columns = apply_filters( 'wcabe_g2_export_extra_columns', [] );

		// Filter to valid exportable columns only.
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

		// Build header labels, adjusting for units.
		$weight_unit    = $units['weight_unit'] ?? '';
		$dimension_unit = $units['dimension_unit'] ?? '';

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
				$tax_obj  = get_taxonomy( $taxonomy );
				$label    = '(attr) ' . ( $tax_obj ? $tax_obj->label : $col );
			} elseif ( isset( $this->pro_columns[ $col ] ) ) {
				$label = $this->pro_columns[ $col ];
			} else {
				$label = $col;
			}

			$headers[] = $label;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is an in-memory PHP stream, not a filesystem operation. Used as the standard fputcsv() handle pattern for building CSV in memory; WP_Filesystem does not apply to memory streams.
		$handle = fopen( 'php://temp', 'r+' );

		if ( $include_bom ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writing to in-memory php://temp stream from line 135.
			fwrite( $handle, "\xEF\xBB\xBF" );
		}

		fputcsv( $handle, $headers );

		foreach ( $products as $product ) {
			$row = [];
			foreach ( $columns as $col ) {
				$row[] = $this->format_cell_value( $product, $col );
			}
			fputcsv( $handle, $row );
		}

		rewind( $handle );
		$csv = stream_get_contents( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing in-memory php://temp stream from line 135.
		fclose( $handle );

		return $csv;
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

			case 'description':
			case 'short_description':
				return wp_strip_all_tags( (string) $value );

			default:
				return (string) $value;
		}
	}
}
