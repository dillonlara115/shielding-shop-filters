<?php
/**
 * Plugin Name: Shielding Shop Filters
 * Description: Lightweight AJAX product category filtering for WooCommerce + Oxygen Builder. Replaces FacetWP.
 * Version: 1.2.1
 * Author: SEO Succor
 * Requires PHP: 7.4
 * Requires at least: 5.8
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Shielding_Shop_Filters {

	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'wp_ajax_ssf_filter_products', [ $this, 'ajax_filter_products' ] );
		add_action( 'wp_ajax_nopriv_ssf_filter_products', [ $this, 'ajax_filter_products' ] );
		add_action( 'pre_get_posts', [ $this, 'modify_main_query' ] );
		add_filter( 'paginate_links', [ $this, 'add_filter_params_to_pagination' ] );
		add_shortcode( 'ssf_category_filters', [ $this, 'render_filter_shortcode' ] );
	}

	/**
	 * Add _product_categories to pagination links on shop when filters are active.
	 * Ensures OxyExtras infinite scroll loads filtered results on initial page load.
	 */
	public function add_filter_params_to_pagination( $link ) {
		if ( ! is_shop() || empty( $_GET['_product_categories'] ) ) {
			return $link;
		}
		return add_query_arg( '_product_categories', sanitize_text_field( $_GET['_product_categories'] ), $link );
	}

	/**
	 * Enqueue front-end JS and CSS on shop/archive pages.
	 */
	public function enqueue_assets() {
		if ( ! is_shop() && ! is_product_taxonomy() ) {
			return;
		}

		wp_enqueue_style(
			'ssf-filters',
			plugin_dir_url( __FILE__ ) . 'assets/ssf-filters.css',
			[],
			'1.2.1'
		);

		wp_enqueue_script(
		'ssf-filters',
		plugin_dir_url( __FILE__ ) . 'assets/ssf-filters.js',
		[ 'jquery' ],
		'1.2.1',
			true
		);

		wp_localize_script( 'ssf-filters', 'ssfConfig', [
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'ssf_filter_nonce' ),
			'shopUrl'  => get_permalink( wc_get_page_id( 'shop' ) ),
		] );
	}

	/**
	 * Modify the main WooCommerce query on initial page load
	 * to respect URL parameters for bookmarkable/shareable filtered views.
	 */
	public function modify_main_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}

		if ( ! is_shop() && ! is_product_taxonomy() ) {
			return;
		}

		if ( ! empty( $_GET['_product_categories'] ) ) {
			$slugs = array_map( 'sanitize_title', explode( ',', $_GET['_product_categories'] ) );

			$tax_query = $query->get( 'tax_query' ) ?: [];
			$tax_query[] = [
				'taxonomy' => 'product_cat',
				'field'    => 'slug',
				'terms'    => $slugs,
				'operator' => 'IN',
			];
			$query->set( 'tax_query', $tax_query );
		}
	}

	/**
	 * Ordered parent-category groups shown in the filter widget.
	 * Each entry: slug => display label.
	 */
	private const FILTER_GROUPS = [
		'room'     => 'Product Room',
		'emf-type' => 'EMF Type',
		'use'      => 'Product Use Type',
	];

	/**
	 * Render the category filter checkboxes via shortcode.
	 * Usage: [ssf_category_filters] or place in Oxygen via a shortcode element.
	 *
	 * Attributes:
	 *   hide_empty  - "yes" (default) or "no"
	 *   orderby     - "name" (default), "count", "id"
	 *   show_counts - "yes" (default) or "no"
	 *   exclude     - Comma-separated category IDs to exclude
	 */
	public function render_filter_shortcode( $atts ) {
		$atts = shortcode_atts( [
			'hide_empty'  => 'yes',
			'orderby'     => 'name',
			'show_counts' => 'yes',
			'exclude'     => '',
		], $atts, 'ssf_category_filters' );

		$hide_empty = $atts['hide_empty'] === 'yes';

		$exclude_ids = [];
		if ( ! empty( $atts['exclude'] ) ) {
			$exclude_ids = array_map( 'absint', explode( ',', $atts['exclude'] ) );
		}

		$uncategorized = get_term_by( 'slug', 'uncategorized', 'product_cat' );
		if ( $uncategorized ) {
			$exclude_ids[] = $uncategorized->term_id;
		}

		$active_slugs = [];
		if ( ! empty( $_GET['_product_categories'] ) ) {
			$active_slugs = array_map( 'sanitize_title', explode( ',', $_GET['_product_categories'] ) );
		}

		// Build the grouped category tree
		$groups = $this->build_category_groups( $hide_empty, $atts['orderby'], $exclude_ids );

		if ( empty( $groups ) ) {
			return '';
		}

		ob_start();
		?>
		<div class="ssf-filters" id="ssf-filters">
			<details class="ssf-filters__accordion" id="ssf-accordion">
				<summary class="ssf-filters__accordion-trigger">
					<span class="ssf-filters__accordion-title">Product Filters</span>
					<span class="ssf-filters__accordion-icon" aria-hidden="true"></span>
				</summary>
				<div class="ssf-filters__accordion-content">
					<div class="ssf-filters__header">
						<button class="ssf-filters__clear" id="ssf-clear-filters" style="display:<?php echo ! empty( $active_slugs ) ? 'inline' : 'none'; ?>;">
							Clear All
						</button>
					</div>

					<?php foreach ( $groups as $group ) : ?>
						<div class="ssf-filters__group">
							<h4 class="ssf-filters__group-title"><?php echo esc_html( $group['label'] ); ?></h4>
							<ul class="ssf-filters__list">
								<?php echo $this->render_category_tree( $group['children'], $active_slugs, $atts['show_counts'] === 'yes' ); ?>
							</ul>
						</div>
					<?php endforeach; ?>
				</div>
			</details>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Build the ordered group array with nested children.
	 */
	private function build_category_groups( $hide_empty, $orderby, $exclude_ids ) {
		$groups = [];

		foreach ( self::FILTER_GROUPS as $slug => $label ) {
			$parent_term = get_term_by( 'slug', $slug, 'product_cat' );
			if ( ! $parent_term || is_wp_error( $parent_term ) ) {
				continue;
			}

			$children = $this->get_children_recursive( $parent_term->term_id, $hide_empty, $orderby, $exclude_ids );

			if ( ! empty( $children ) ) {
				$groups[] = [
					'label'    => $label,
					'children' => $children,
				];
			}
		}

		return $groups;
	}

	/**
	 * Recursively fetch child categories for a parent, building a nested tree.
	 */
	private function get_children_recursive( $parent_id, $hide_empty, $orderby, $exclude_ids ) {
		$children = get_terms( [
			'taxonomy'   => 'product_cat',
			'hide_empty' => $hide_empty,
			'orderby'    => $orderby,
			'order'      => 'ASC',
			'parent'     => $parent_id,
			'exclude'    => $exclude_ids,
		] );

		if ( empty( $children ) || is_wp_error( $children ) ) {
			return [];
		}

		$tree = [];
		foreach ( $children as $child ) {
			$grandchildren = $this->get_children_recursive( $child->term_id, $hide_empty, $orderby, $exclude_ids );
			$tree[] = [
				'term'     => $child,
				'children' => $grandchildren,
			];
		}

		return $tree;
	}

	/**
	 * Render a nested <li> tree of category checkboxes.
	 */
	private function render_category_tree( $nodes, $active_slugs, $show_counts ) {
		$html = '';

		foreach ( $nodes as $node ) {
			$cat         = $node['term'];
			$has_children = ! empty( $node['children'] );
			$checked     = in_array( $cat->slug, $active_slugs, true ) ? 'checked' : '';

			$html .= '<li class="ssf-filters__item' . ( $has_children ? ' ssf-filters__item--parent' : '' ) . '">';

			if ( $has_children ) {
				$html .= '<button type="button" class="ssf-filters__toggle" aria-expanded="true" aria-label="Toggle ' . esc_attr( $cat->name ) . ' subcategories">−</button>';
			}

			$html .= '<label class="ssf-filters__label-wrap">';
			$html .= '<input type="checkbox" class="ssf-filter-checkbox" value="' . esc_attr( $cat->slug ) . '" data-name="' . esc_attr( $cat->name ) . '" ' . $checked . ' />';
			$html .= '<span class="ssf-filters__label">' . esc_html( $cat->name ) . '</span>';

			if ( $show_counts ) {
				$html .= ' <span class="ssf-filters__count">(' . esc_html( $cat->count ) . ')</span>';
			}

			$html .= '</label>';

			if ( $has_children ) {
				$html .= '<ul class="ssf-filters__children">';
				$html .= $this->render_category_tree( $node['children'], $active_slugs, $show_counts );
				$html .= '</ul>';
			}

			$html .= '</li>';
		}

		return $html;
	}

	/**
	 * AJAX handler: query products by selected categories and return HTML.
	 */
	public function ajax_filter_products() {
		check_ajax_referer( 'ssf_filter_nonce', 'nonce' );

		$categories = [];
		if ( ! empty( $_POST['categories'] ) ) {
			$categories = array_map( 'sanitize_title', explode( ',', $_POST['categories'] ) );
		}

		$paged = ! empty( $_POST['paged'] ) ? absint( $_POST['paged'] ) : 1;

		$args = [
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => apply_filters( 'ssf_products_per_page', 12 ),
			'paged'          => $paged,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
		];

		if ( ! empty( $categories ) ) {
			$args['tax_query'] = [
				[
					'taxonomy' => 'product_cat',
					'field'    => 'slug',
					'terms'    => $categories,
					'operator' => 'IN',
				],
			];
		}

		$query = new WP_Query( $args );

		ob_start();

		if ( $query->have_posts() ) {
			woocommerce_product_loop_start();

			while ( $query->have_posts() ) {
				$query->the_post();

				/**
				 * Use WooCommerce's default content-product template.
				 * This respects Oxygen overrides if they exist.
				 */
				wc_get_template_part( 'content', 'product' );
			}

			woocommerce_product_loop_end();
		} else {
			echo '<p class="ssf-no-results">No products found matching your selection.</p>';
		}

		$html = ob_get_clean();

		// Build pagination (include filter params so OxyExtras infinite scroll loads filtered results)
		$pagination = '';
		if ( $query->max_num_pages > 1 ) {
			$pagination_args = [
				'total'     => $query->max_num_pages,
				'current'   => $paged,
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
				'type'      => 'list',
			];
			if ( ! empty( $categories ) ) {
				$pagination_args['add_args'] = [
					'_product_categories' => implode( ',', $categories ),
				];
			}
			$pagination = paginate_links( $pagination_args );
		}

		wp_reset_postdata();

		wp_send_json_success( [
			'html'       => $html,
			'pagination' => $pagination,
			'found'      => $query->found_posts,
			'max_pages'  => $query->max_num_pages,
		] );
	}
}

// Initialize
Shielding_Shop_Filters::get_instance();
