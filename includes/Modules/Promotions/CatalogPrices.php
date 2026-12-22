<?php
/**
 * Shows "Item price" promotions on shop and product pages, so a store-wide sale is visible before the cart.
 *
 * Display only: product prices are not filtered, the cart stays the one place where a promotion changes a price
 * (otherwise it would be discounted twice). Only rules without conditions are shown, because the others depend on the
 * cart or the customer. The new price comes from the same Engine and options the cart uses.
 *
 * @package PagaPress
 */

namespace PagaPress\Modules\Promotions;

defined( 'ABSPATH' ) || exit;

final class CatalogPrices {

	/** @var Module */
	private $module;

	/** @var array<int,array{min:float,max:float,was_min:float,was_max:float}|null> Product id => display prices. */
	private $memo = array();

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function hooks(): void {
		if ( ! $this->module->get( 'catalog_prices' ) ) {
			return;
		}
		add_filter( 'woocommerce_get_price_html', array( $this, 'price_html' ), 50, 2 );
		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'structured_data' ), 50, 2 );
	}

	/**
	 * Rules that apply to everybody, whatever is in the cart (pure).
	 *
	 * @param array $rules Compiled rules.
	 */
	public static function public_rules( array $rules ): array {
		return array_values(
			array_filter(
				$rules,
				static function ( $rule ) {
					return 'item' === ( $rule['phase'] ?? '' ) && empty( $rule['conditions'] );
				}
			)
		);
	}

	/**
	 * Unit price of one item with these rules (pure).
	 *
	 * @param array $line    CartContext line; its quantity is taken as 1.
	 * @param array $rules   Output of public_rules().
	 * @param array $options Engine options.
	 * @param array $context Extra CartContext data (now, timezone, rate, decimals).
	 */
	public static function price_for( array $line, array $rules, array $options, array $context ): float {
		$line['qty'] = 1;
		$result      = ( new Engine( $options ) )->run( CartContext::from_array( array( 'lines' => array( 'item' => $line ) ) + $context ), $rules );
		return (float) $result['lines']['item']['price'];
	}

	/** Unit price of a simple product or variation in the price-entry tax mode, or null when no promotion changes it. */
	public function unit_price( \WC_Product $product ): ?float {
		$raw = $product->get_price( 'edit' );
		return '' === (string) $raw ? null : $this->reduced( $product, (float) $raw, (float) $product->get_regular_price( 'edit' ), $product->is_on_sale( 'edit' ), (int) $product->get_id() );
	}

	private function reduced( \WC_Product $product, float $price, float $regular, bool $on_sale, int $id ): ?float {
		$rules = self::public_rules( (array) ( Repository::compiled()['rules'] ?? array() ) );
		if ( ! $rules || $price <= 0 ) {
			return null;
		}
		$parent = (int) $product->get_parent_id();
		$main   = $parent ? $parent : (int) $product->get_id();
		$cats   = $product->get_category_ids();
		if ( $parent ) {
			$parent_product = wc_get_product( $parent );
			$cats           = $cats ? $cats : ( $parent_product ? $parent_product->get_category_ids() : array() );
		}
		$new = self::price_for(
			array(
				'product_id'   => $main,
				'variation_id' => $id === $main ? 0 : $id,
				'price'        => $price,
				'regular'      => $regular > 0 ? $regular : $price,
				'on_sale'      => $on_sale,
				'categories'   => array_map( 'intval', (array) $cats ),
				'subscription' => CartBridge::is_subscription( $product ),
				'gift'         => false,
				'bump'         => false,
			),
			$rules,
			$this->module->bridge()->engine_options(),
			array(
				'now'      => time(),
				'timezone' => wp_timezone_string(),
				'rate'     => (float) apply_filters( 'pagapress_promotions_currency_rate', 1.0, get_woocommerce_currency() ),
				'decimals' => wc_get_price_decimals(),
				'currency' => get_woocommerce_currency(),
			)
		);
		return $new < $price - 0.0000001 ? $new : null;
	}

	/** Prices to show (shop tax display), or null when nothing changes. */
	private function display( \WC_Product $product ): ?array {
		$id = (int) $product->get_id();
		if ( array_key_exists( $id, $this->memo ) ) {
			return $this->memo[ $id ];
		}
		$out = null;
		if ( $product->is_type( array( 'variable', 'variable-subscription' ) ) ) {
			$raw     = $product->get_variation_prices( false );
			$shown   = $product->get_variation_prices( true );
			$now     = array();
			$was     = array();
			$changed = false;
			foreach ( (array) ( $shown['price'] ?? array() ) as $vid => $price ) {
				$orig    = (float) ( $raw['price'][ $vid ] ?? 0 );
				$regular = (float) ( $raw['regular_price'][ $vid ] ?? $orig );
				$new     = $this->reduced( $product, $orig, $regular, $orig < $regular, (int) $vid );
				$changed = $changed || null !== $new;
				$now[]   = null === $new ? (float) $price : (float) $price * $new / $orig;
				$was[]   = max( (float) $price, (float) ( $shown['regular_price'][ $vid ] ?? 0 ) );
			}
			if ( $changed ) {
				$out = array( 'min' => min( $now ), 'max' => max( $now ), 'was_min' => min( $was ), 'was_max' => max( $was ) );
			}
		} elseif ( ! $product->is_type( array( 'grouped', 'external' ) ) ) {
			$new = $this->unit_price( $product );
			if ( null !== $new ) {
				// Other plugins may convert the price on display (currency switchers): keep the same proportion.
				$current = (float) $product->get_price();
				$now     = (float) wc_get_price_to_display( $product, array( 'price' => $current * $new / (float) $product->get_price( 'edit' ) ) );
				$was     = (float) wc_get_price_to_display( $product, array( 'price' => max( $current, (float) $product->get_regular_price() ) ) );
				$out     = array( 'min' => $now, 'max' => $now, 'was_min' => $was, 'was_max' => $was );
			}
		}
		$this->memo[ $id ] = $out;
		return $out;
	}

	/**
	 * @param string      $html    Price HTML.
	 * @param \WC_Product $product Product.
	 */
	public function price_html( $html, $product = null ) {
		if ( ! $product instanceof \WC_Product || '' === (string) $html || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $html;
		}
		try {
			$p = $this->display( $product );
			if ( ! $p ) {
				return $html;
			}
			$range = static function ( float $min, float $max ) {
				return wc_price( $min ) === wc_price( $max ) ? $min : wc_price( $min ) . ' &ndash; ' . wc_price( $max );
			};
			return wc_format_sale_price( $range( $p['was_min'], $p['was_max'] ), $range( $p['min'], $p['max'] ) ) . $product->get_price_suffix( $product->is_type( 'variable' ) ? '' : $this->unit_price( $product ) );
		} catch ( \Throwable $e ) {
			Module::log( 'Catalog price failed: ' . $e->getMessage(), 'error' );
			return $html;
		}
	}

	/**
	 * Keep the price search engines read equal to the price on the page.
	 *
	 * @param array       $offer   Schema.org offer.
	 * @param \WC_Product $product Product.
	 */
	public function structured_data( $offer, $product = null ) {
		if ( ! is_array( $offer ) || ! $product instanceof \WC_Product ) {
			return $offer;
		}
		$p = $this->display( $product );
		return $p ? self::reprice_offer( $offer, wc_format_decimal( $p['min'], wc_get_price_decimals() ), wc_format_decimal( $p['max'], wc_get_price_decimals() ) ) : $offer;
	}

	/** Put new prices into a WooCommerce offer (pure). A single offer for one variation of a range is left alone. */
	public static function reprice_offer( array $offer, string $min, string $max ): array {
		if ( isset( $offer['lowPrice'] ) ) {
			$offer['lowPrice'] = $min;
			if ( isset( $offer['highPrice'] ) ) {
				$offer['highPrice'] = $max;
			}
			unset( $offer['priceSpecification'] );
			return $offer;
		}
		if ( $min !== $max ) {
			return $offer;
		}
		if ( isset( $offer['price'] ) ) {
			$offer['price'] = $min;
		}
		$specs = is_array( $offer['priceSpecification'] ?? null ) ? $offer['priceSpecification'] : array();
		if ( isset( $specs[0] ) && is_array( $specs[0] ) ) {
			$new          = $specs[0];
			$new['price'] = $min;
			$list         = end( $specs );
			unset( $new['priceType'] );
			$list['priceType']           = 'https://schema.org/ListPrice';
			$offer['priceSpecification'] = array( $new, $list );
		}
		return $offer;
	}
}
