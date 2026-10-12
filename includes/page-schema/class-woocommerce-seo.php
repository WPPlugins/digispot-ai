<?php
/**
 * WooCommerce SEO
 *
 * Store-side SEO for WooCommerce: product identifier fields (GTIN, MPN,
 * brand), the WooCommerce half of the Product schema node (sale prices,
 * reviews, variants as a ProductGroup, shipping and return policy), product
 * Open Graph tags, the store settings (option `digispot_woocommerce`) and
 * redirect suggestions when a product is unpublished.
 *
 * The Product node itself is built by Digispot_Schema_Types::build_product();
 * this class only enriches it through the `digispot_schema_product_node`
 * filter, so the schema engine stays the one place that builds nodes.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-schema
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_WooCommerce_SEO {

	const OPTION = 'digispot_woocommerce';

	/** Most variations listed in a ProductGroup; bigger products get an AggregateOffer. */
	const MAX_VARIANTS = 50;

	/** Most customer reviews copied into the schema. */
	const MAX_REVIEWS = 5;

	/** Variation attribute → schema.org property Google reads for variants. */
	const VARIANT_PROPERTIES = array(
		'color'    => 'color',
		'colour'   => 'color',
		'size'     => 'size',
		'material' => 'material',
		'pattern'  => 'pattern',
		'gender'   => 'suggestedGender',
		'age'      => 'suggestedAge',
	);

	public function __construct() {
		// This plugin loads before WooCommerce (alphabetical order), so wait for it.
		add_action( 'plugins_loaded', array( $this, 'boot' ), 20 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public static function active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
	}

	public function boot() {
		if ( ! self::active() ) {
			return;
		}

		// Identifier fields in the product's Inventory tab.
		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'add_product_identifiers' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_identifiers' ) );

		add_filter( 'digispot_schema_product_node', array( __CLASS__, 'product_node' ), 10, 3 );
		// One Product graph per page: WooCommerce's own JSON-LD stands down while ours renders.
		add_filter( 'woocommerce_structured_data_product', array( $this, 'drop_wc_product_data' ), 99 );
		add_filter( 'woocommerce_structured_data_breadcrumblist', array( $this, 'drop_wc_breadcrumb_data' ), 99 );
		add_action( 'digispot_head', array( $this, 'print_product_og' ), 35 );

		add_action( 'transition_post_status', array( $this, 'on_status_change' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_delete' ), 10, 2 );

		if ( class_exists( 'Digispot_WooCommerce_Permalinks' ) ) {
			Digispot_WooCommerce_Permalinks::init( self::settings() );
		}
	}

	/* ------------------------------------------------------------ settings */

	/** Defaults: nothing changes on a store until the owner opts in, except redirect suggestions. */
	public static function defaults(): array {
		return array(
			'remove_product_base'  => false,
			'remove_category_base' => false,
			'unpublished_redirect' => 'suggest', // suggest | auto | off.
			'return_policy'        => '',        // '' (not stated) | finite | unlimited | none.
			'return_days'          => 30,
			'return_fees'          => 'free',    // free | customer.
			'shipping_rate'        => '',        // '' = not stated; 0 = free shipping.
			'handling_min'         => 0,
			'handling_max'         => 1,
			'transit_min'          => 1,
			'transit_max'          => 5,
		);
	}

	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? array_intersect_key( $saved, self::defaults() ) : array() );
	}

	/**
	 * Validate and store settings. Unknown keys are dropped; each value is
	 * coerced to its default's kind.
	 *
	 * @param array $input Partial settings.
	 * @return array Stored settings.
	 */
	public static function save_settings( array $input ): array {
		$settings = self::settings();
		foreach ( self::defaults() as $key => $default ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = $input[ $key ];
			if ( is_bool( $default ) ) {
				$settings[ $key ] = (bool) rest_sanitize_boolean( $value );
			} elseif ( is_int( $default ) ) {
				$settings[ $key ] = max( 0, min( 365, (int) $value ) );
			} elseif ( 'shipping_rate' === $key ) {
				$settings[ $key ] = ( '' === trim( (string) $value ) || ! is_numeric( $value ) ) ? '' : (string) max( 0, (float) $value );
			} else {
				$allowed = array(
					'unpublished_redirect' => array( 'suggest', 'auto', 'off' ),
					'return_policy'        => array( '', 'finite', 'unlimited', 'none' ),
					'return_fees'          => array( 'free', 'customer' ),
				);
				$value = sanitize_key( (string) $value );
				if ( isset( $allowed[ $key ] ) && in_array( $value, $allowed[ $key ], true ) ) {
					$settings[ $key ] = $value;
				}
			}
		}
		$settings['handling_max'] = max( $settings['handling_min'], $settings['handling_max'] );
		$settings['transit_max']  = max( $settings['transit_min'], $settings['transit_max'] );
		update_option( self::OPTION, $settings, false );
		return $settings;
	}

	public function register_routes() {
		$admin = array( 'Digispot_Role_Manager', 'rest_can_manage_settings' );
		register_rest_route(
			'digispot-ai/v1',
			'/woocommerce/settings',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $admin,
					'callback'            => array( $this, 'rest_settings' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $admin,
					'callback'            => function ( WP_REST_Request $request ) {
						$params = $request->get_json_params();
						self::save_settings( is_array( $params ) ? $params : array() );
						return $this->rest_settings();
					},
				),
			)
		);
	}

	public function rest_settings() {
		$active = self::active();
		$data   = array(
			'active'   => $active,
			'settings' => self::settings(),
			'store'    => array(),
		);
		if ( $active ) {
			$data['store'] = array(
				'currency'     => get_woocommerce_currency(),
				'country'      => self::base_country(),
				'product_base' => class_exists( 'Digispot_WooCommerce_Permalinks' ) ? Digispot_WooCommerce_Permalinks::product_base() : '',
				'category_base' => class_exists( 'Digispot_WooCommerce_Permalinks' ) ? Digispot_WooCommerce_Permalinks::category_base() : '',
				'can_remove_product_base' => class_exists( 'Digispot_WooCommerce_Permalinks' ) && Digispot_WooCommerce_Permalinks::can_remove_product_base(),
				'conflicts'    => class_exists( 'Digispot_WooCommerce_Permalinks' ) ? Digispot_WooCommerce_Permalinks::conflicts() : array(),
			);
		}
		return rest_ensure_response( $data );
	}

	private static function base_country(): string {
		return ( function_exists( 'WC' ) && WC()->countries ) ? (string) WC()->countries->get_base_country() : '';
	}

	/* ----------------------------------------------------- schema: product */

	/**
	 * Add what only WooCommerce knows to the Product node: the regular price
	 * behind a sale, customer reviews, variants, shipping and returns.
	 *
	 * @param array   $node Product node from Digispot_Schema_Types.
	 * @param WP_Post $post Product post.
	 * @param array   $v    Resolved field values.
	 * @return array
	 */
	public static function product_node( $node, $post, $v ) {
		if ( ! is_array( $node ) || ! $post instanceof WP_Post || 'product' !== $post->post_type || ! self::active() ) {
			return $node;
		}
		$product = wc_get_product( $post->ID );
		if ( ! $product ) {
			return $node;
		}

		$policy = self::offer_policies();

		if ( isset( $node['offers'] ) && is_array( $node['offers'] ) ) {
			// Strikethrough price only while the offer shows WooCommerce's own sale price.
			$auto_price = Digispot_Schema_Types::auto_value( 'wc_price', $post );
			if ( $product->is_on_sale() && ! $product->is_type( 'variable' ) && (string) $node['offers']['price'] === $auto_price ) {
				$regular = self::display_price( $product, $product->get_regular_price() );
				if ( '' !== $regular && (float) $regular > (float) $auto_price ) {
					$node['offers']['priceSpecification'] = array(
						'@type'         => 'UnitPriceSpecification',
						'price'         => $regular,
						'priceCurrency' => $node['offers']['priceCurrency'],
						'priceType'     => 'https://schema.org/StrikethroughPrice',
					);
				}
			}
			$node['offers'] = array_merge( $node['offers'], $policy );
		}

		$reviews = self::reviews( $post->ID );
		if ( $reviews ) {
			$node['review'] = $reviews;
		}

		if ( $product->is_type( 'variable' ) ) {
			$node = self::variable_node( $node, $product, $v, $policy );
		}
		return $node;
	}

	/** Price as the shop displays it (tax setting applied), or '' when unset. */
	private static function display_price( $product, $price ): string {
		if ( '' === (string) $price ) {
			return '';
		}
		return (string) wc_format_decimal( wc_get_price_to_display( $product, array( 'price' => $price ) ), wc_get_price_decimals() );
	}

	/**
	 * shippingDetails + hasMerchantReturnPolicy from the store settings; empty
	 * when the owner hasn't stated them (never guessed).
	 */
	public static function offer_policies(): array {
		$s       = self::settings();
		$country = self::base_country();
		$out     = array();

		if ( '' !== $s['shipping_rate'] && '' !== $country ) {
			$out['shippingDetails'] = array(
				'@type'               => 'OfferShippingDetails',
				'shippingRate'        => array(
					'@type'    => 'MonetaryAmount',
					'value'    => (string) $s['shipping_rate'],
					'currency' => get_woocommerce_currency(),
				),
				'shippingDestination' => array(
					'@type'          => 'DefinedRegion',
					'addressCountry' => $country,
				),
				'deliveryTime'        => array(
					'@type'        => 'ShippingDeliveryTime',
					'handlingTime' => array( '@type' => 'QuantitativeValue', 'minValue' => $s['handling_min'], 'maxValue' => $s['handling_max'], 'unitCode' => 'DAY' ),
					'transitTime'  => array( '@type' => 'QuantitativeValue', 'minValue' => $s['transit_min'], 'maxValue' => $s['transit_max'], 'unitCode' => 'DAY' ),
				),
			);
		}

		if ( '' !== $s['return_policy'] && '' !== $country ) {
			$categories = array(
				'finite'    => 'MerchantReturnFiniteReturnWindow',
				'unlimited' => 'MerchantReturnUnlimitedWindow',
				'none'      => 'MerchantReturnNotPermitted',
			);
			$policy     = array(
				'@type'                => 'MerchantReturnPolicy',
				'applicableCountry'    => $country,
				'returnPolicyCategory' => 'https://schema.org/' . $categories[ $s['return_policy'] ],
			);
			if ( 'none' !== $s['return_policy'] ) {
				if ( 'finite' === $s['return_policy'] ) {
					$policy['merchantReturnDays'] = max( 1, (int) $s['return_days'] );
				}
				$policy['returnMethod'] = 'https://schema.org/ReturnByMail';
				$policy['returnFees']   = 'free' === $s['return_fees'] ? 'https://schema.org/FreeReturn' : 'https://schema.org/ReturnFeesCustomerResponsibility';
			}
			$out['hasMerchantReturnPolicy'] = $policy;
		}
		return $out;
	}

	/**
	 * Latest approved customer reviews with a star rating, as Review nodes.
	 *
	 * @return array[]
	 */
	public static function reviews( int $product_id ): array {
		if ( 'yes' !== get_option( 'woocommerce_enable_reviews', 'yes' ) ) {
			return array();
		}
		$comments = get_comments(
			array(
				'post_id'  => $product_id,
				'status'   => 'approve',
				'type'     => 'review',
				'number'   => self::MAX_REVIEWS,
				'meta_key' => 'rating', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded to one product's approved reviews.
				'orderby'  => 'comment_date_gmt',
				'order'    => 'DESC',
			)
		);
		$out      = array();
		foreach ( $comments as $comment ) {
			$rating = (int) get_comment_meta( $comment->comment_ID, 'rating', true );
			if ( $rating < 1 ) {
				continue;
			}
			$out[] = array(
				'@type'         => 'Review',
				'author'        => array( '@type' => 'Person', 'name' => '' !== trim( $comment->comment_author ) ? wp_strip_all_tags( $comment->comment_author ) : __( 'Customer', 'digispot-ai' ) ),
				'datePublished' => mysql2date( 'c', $comment->comment_date_gmt . '+00:00', false ),
				'reviewBody'    => wp_trim_words( wp_strip_all_tags( $comment->comment_content ), 80, '…' ),
				'reviewRating'  => array( '@type' => 'Rating', 'ratingValue' => min( 5, $rating ), 'bestRating' => 5, 'worstRating' => 1 ),
			);
		}
		return $out;
	}

	/**
	 * A variable product as a ProductGroup with one Product per purchasable
	 * variation (Google's variant markup); very large ones as an AggregateOffer.
	 */
	private static function variable_node( array $node, $product, array $v, array $policy ): array {
		$currency   = ! empty( $v['priceCurrency'] ) ? strtoupper( $v['priceCurrency'] ) : get_woocommerce_currency();
		$variations = array();
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( $variation && $variation->variation_is_visible() && '' !== (string) $variation->get_price() ) {
				$variations[] = $variation;
			}
		}
		if ( ! $variations ) {
			return $node;
		}

		if ( count( $variations ) > self::MAX_VARIANTS ) {
			$prices          = array_map(
				static function ( $variation ) {
					return (float) wc_get_price_to_display( $variation );
				},
				$variations
			);
			$node['offers'] = array_merge(
				array(
					'@type'         => 'AggregateOffer',
					'lowPrice'      => wc_format_decimal( min( $prices ), wc_get_price_decimals() ),
					'highPrice'     => wc_format_decimal( max( $prices ), wc_get_price_decimals() ),
					'offerCount'    => count( $variations ),
					'priceCurrency' => $currency,
				),
				$policy
			);
			return $node;
		}

		$group_id  = '' !== (string) $product->get_sku() ? (string) $product->get_sku() : (string) $product->get_id();
		$permalink = get_permalink( $product->get_id() );
		$varies    = array();
		$variants  = array();
		foreach ( $variations as $variation ) {
			$variant = array(
				'@type'                => 'Product',
				'@id'                  => $permalink . '#variant-' . $variation->get_id(),
				'name'                 => wp_strip_all_tags( html_entity_decode( $variation->get_name(), ENT_QUOTES, 'UTF-8' ) ),
				'inProductGroupWithID' => $group_id,
			);
			if ( '' !== (string) $variation->get_sku() && $variation->get_sku() !== $product->get_sku() ) {
				$variant['sku'] = (string) $variation->get_sku();
			}
			$gtin = is_callable( array( $variation, 'get_global_unique_id' ) ) ? preg_replace( '/\D/', '', (string) $variation->get_global_unique_id() ) : '';
			if ( '' !== $gtin ) {
				$len                                = strlen( $gtin );
				$variant[ in_array( $len, array( 8, 12, 14 ), true ) ? 'gtin' . $len : 'gtin13' ] = $gtin;
			}
			$image_id = $variation->get_image_id();
			$image    = $image_id ? wp_get_attachment_image_url( $image_id, 'full' ) : '';
			if ( $image ) {
				$variant['image'] = $image;
			} elseif ( ! empty( $node['image'] ) ) {
				$variant['image'] = $node['image'];
			}
			foreach ( $variation->get_attributes() as $attribute => $slug ) {
				$key = str_replace( 'pa_', '', sanitize_key( $attribute ) );
				if ( ! isset( self::VARIANT_PROPERTIES[ $key ] ) || '' === (string) $slug ) {
					continue;
				}
				$property             = self::VARIANT_PROPERTIES[ $key ];
				$variant[ $property ] = wp_strip_all_tags( (string) $variation->get_attribute( $attribute ) );
				$varies[ $property ]  = 'https://schema.org/' . $property;
			}
			$stock  = array( 'instock' => 'InStock', 'outofstock' => 'OutOfStock', 'onbackorder' => 'BackOrder' );
			$status = $variation->get_stock_status();
			$offer  = array(
				'@type'         => 'Offer',
				'price'         => self::display_price( $variation, $variation->get_price() ),
				'priceCurrency' => $currency,
				'availability'  => 'https://schema.org/' . ( isset( $stock[ $status ] ) ? $stock[ $status ] : 'InStock' ),
				'url'           => $variation->get_permalink(),
			);
			if ( ! empty( $v['itemCondition'] ) ) {
				$offer['itemCondition'] = 'https://schema.org/' . $v['itemCondition'];
			}
			if ( $variation->is_on_sale() ) {
				$regular = self::display_price( $variation, $variation->get_regular_price() );
				if ( '' !== $regular && (float) $regular > (float) $offer['price'] ) {
					$offer['priceSpecification'] = array(
						'@type'         => 'UnitPriceSpecification',
						'price'         => $regular,
						'priceCurrency' => $currency,
						'priceType'     => 'https://schema.org/StrikethroughPrice',
					);
				}
			}
			$variant['offers'] = array_merge( $offer, $policy );
			$variants[]        = $variant;
		}

		$node['@type']          = 'ProductGroup';
		$node['productGroupID'] = $group_id;
		if ( $varies ) {
			$node['variesBy'] = array_values( $varies );
		}
		$node['hasVariant'] = $variants;
		// Price, SKU and identifiers belong to each variant, not the group.
		unset( $node['offers'], $node['sku'], $node['mpn'], $node['gtin8'], $node['gtin12'], $node['gtin13'], $node['gtin14'] );
		return $node;
	}

	/**
	 * WooCommerce prints its own Product JSON-LD in the footer; drop it while
	 * Digispot's graph (which has a Product node for this page) is on.
	 *
	 * @param array $markup WooCommerce's product markup.
	 * @return array
	 */
	public function drop_wc_product_data( $markup ) {
		if ( class_exists( 'Digispot_Schema_Renderer' ) && Digispot_Schema_Renderer::enabled() ) {
			return array();
		}
		return $markup;
	}

	/**
	 * WooCommerce prints a second BreadcrumbList from its visual trail; Digispot
	 * already prints one for the page, so keep only Digispot's.
	 *
	 * @param array $markup WooCommerce breadcrumb structured data.
	 * @return array
	 */
	public function drop_wc_breadcrumb_data( $markup ) {
		if ( class_exists( 'Digispot_Breadcrumbs' ) && Digispot_Breadcrumbs::prints_jsonld() ) {
			return array();
		}
		return $markup;
	}

	/* ------------------------------------------------------- open graph */

	/**
	 * product:price:amount / :currency / product:availability after the OG block.
	 *
	 * @param Digispot_Head_Context $context Head context.
	 */
	public function print_product_og( $context ) {
		if ( ! $context instanceof Digispot_Head_Context || Digispot_Head_Context::SINGULAR !== $context->type() || empty( $context->social() ) ) {
			return;
		}
		$product = wc_get_product( $context->object_id() );
		if ( ! $product || '' === (string) $product->get_price() ) {
			return;
		}
		$availability = array(
			'instock'     => 'in stock',
			'outofstock'  => 'out of stock',
			'onbackorder' => 'available for order',
		);
		$status       = $product->get_stock_status();
		$tags         = array(
			'product:price:amount'   => self::display_price( $product, $product->get_price() ),
			'product:price:currency' => get_woocommerce_currency(),
			'product:availability'   => isset( $availability[ $status ] ) ? $availability[ $status ] : 'in stock',
		);
		foreach ( $tags as $property => $content ) {
			if ( '' !== $content ) {
				echo '<meta property="' . esc_attr( $property ) . '" content="' . esc_attr( $content ) . '" />' . "\n";
			}
		}
	}

	/* --------------------------------------------- unpublished products */

	/**
	 * A published product going to draft, pending, private or trash leaves a
	 * dead URL: suggest (or, when the owner chose it, create) a redirect to its
	 * category. Coming back to published removes what we suggested or created.
	 */
	public function on_status_change( $new_status, $old_status, $post ) {
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || $new_status === $old_status ) {
			return;
		}
		if ( 'publish' === $new_status ) {
			Digispot_Redirects_Manager::forget_suggestions_for( (int) $post->ID );
			return;
		}
		if ( 'publish' === $old_status ) {
			$this->handle_unpublished( $post );
		}
	}

	/** Deleted straight from published (skipping the trash, e.g. WP-CLI --force). */
	public function on_delete( $post_id, $post = null ) {
		$post = $post instanceof WP_Post ? $post : get_post( $post_id );
		if ( $post && 'product' === $post->post_type && 'publish' === $post->post_status ) {
			$this->handle_unpublished( $post );
		}
	}

	private function handle_unpublished( WP_Post $post ) {
		$mode = self::settings()['unpublished_redirect'];
		if ( 'off' === $mode || ( function_exists( 'digispot_module_enabled' ) && ! digispot_module_enabled( 'redirects' ) ) ) {
			return;
		}
		// The URL it had while published (trash appends __trashed to the slug; drafts get ?p= links).
		$live              = clone $post;
		$live->post_status = 'publish';
		$live->post_name   = preg_replace( '/__trashed(-\d+)?$/', '', $post->post_name );
		$source            = wp_parse_url( get_permalink( $live ), PHP_URL_PATH );
		if ( ! $source || '/' === $source ) {
			return;
		}

		$target = '';
		$term   = class_exists( 'Digispot_Primary_Term' ) ? Digispot_Primary_Term::main_term( (int) $post->ID, 'product_cat' ) : null;
		if ( $term && 'uncategorized' !== $term->slug ) {
			$link   = get_term_link( $term );
			$target = is_wp_error( $link ) ? '' : (string) $link;
		}
		if ( '' === $target ) {
			$shop   = wc_get_page_id( 'shop' );
			$target = $shop > 0 ? (string) get_permalink( $shop ) : '';
		}
		if ( '' === $target ) {
			return;
		}

		Digispot_Redirects_Manager::suggest(
			array(
				'post_id' => (int) $post->ID,
				'title'   => wp_strip_all_tags( get_the_title( $post ) ),
				'source'  => $source,
				'target'  => $target,
				/* translators: %s: the product's new status, e.g. "trash" or "draft". */
				'reason'  => sprintf( __( 'Product moved to %s', 'digispot-ai' ), $post->post_status ),
			),
			'auto' === $mode
		);
	}

	/* ------------------------------------------------- identifier fields */

	/**
	 * Add custom product identifier fields to the WooCommerce product data meta box.
	 */
	public function add_product_identifiers() {
		echo '<div class="options_group digispot_product_identifiers">';
		echo '<p class="form-field"><strong>' . esc_html__( 'Digispot AI SEO Identifiers', 'digispot-ai' ) . '</strong></p>';

		// GTIN
		woocommerce_wp_text_input(
			array(
				'id'          => '_digispot_gtin',
				'label'       => __( 'GTIN, UPC, EAN, or ISBN', 'digispot-ai' ),
				'placeholder' => __( 'e.g. 1234567890123', 'digispot-ai' ),
				'description' => __( 'Global Trade Item Number. Required by Google Merchant Center.', 'digispot-ai' ),
				'desc_tip'    => true,
			)
		);

		// MPN
		woocommerce_wp_text_input(
			array(
				'id'          => '_digispot_mpn',
				'label'       => __( 'MPN', 'digispot-ai' ),
				'placeholder' => __( 'e.g. BRAND-PART-123', 'digispot-ai' ),
				'description' => __( 'Manufacturer Part Number. Highly recommended for Google Shopping.', 'digispot-ai' ),
				'desc_tip'    => true,
			)
		);

		// Brand
		woocommerce_wp_text_input(
			array(
				'id'          => '_digispot_brand',
				'label'       => __( 'Brand', 'digispot-ai' ),
				'placeholder' => __( 'e.g. Apple', 'digispot-ai' ),
				'description' => __( 'The brand of the product.', 'digispot-ai' ),
				'desc_tip'    => true,
			)
		);

		echo '</div>';
	}

	/**
	 * Save the custom product identifiers.
	 *
	 * @param int $post_id The post ID.
	 */
	public function save_product_identifiers( $post_id ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if (
			! isset( $_POST['woocommerce_meta_nonce'] )
			|| ! wp_verify_nonce(
				sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ),
				'woocommerce_save_data'
			)
		) {
			return;
		}

		if ( isset( $_POST['_digispot_gtin'] ) ) {
			update_post_meta( $post_id, '_digispot_gtin', sanitize_text_field( wp_unslash( $_POST['_digispot_gtin'] ) ) );
		}
		if ( isset( $_POST['_digispot_mpn'] ) ) {
			update_post_meta( $post_id, '_digispot_mpn', sanitize_text_field( wp_unslash( $_POST['_digispot_mpn'] ) ) );
		}
		if ( isset( $_POST['_digispot_brand'] ) ) {
			update_post_meta( $post_id, '_digispot_brand', sanitize_text_field( wp_unslash( $_POST['_digispot_brand'] ) ) );
		}
	}
}
