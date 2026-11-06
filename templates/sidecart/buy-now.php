<?php
/**
 * Buy now button inside the product's add-to-cart form (after Woo's own button).
 *
 * It submits the SAME form (all quantities, variation and add-on fields) to the product URL with
 * `?pagapress_buy_now=1`; the standard add-to-cart handler adds the product and PagaPress redirects to checkout.
 * Works without JavaScript and with every product form plugin. In drawer mode the JS submits it in the
 * background and opens the checkout in the drawer.
 *
 * Override: yourtheme/pagapress/sidecart/buy-now.php
 *
 * @var \WC_Product $product Product.
 * @var string      $label   Button label.
 * @var string      $action  Form action URL (product URL + pagapress_buy_now=1).
 * @var bool        $drawer  Drawer checkout mode.
 *
 * @package PagaPress
 */

defined( 'ABSPATH' ) || exit;

$pagapress_label = '' !== trim( $label ) ? $label : __( 'Buy now', 'pagapress' );
?>
<button type="submit" name="add-to-cart" value="<?php echo esc_attr( (string) $product->get_id() ); ?>" formaction="<?php echo esc_url( $action ); ?>" formmethod="post" class="pagapress-buy-now button alt wp-element-button<?php echo $product->is_type( 'variable' ) ? ' pagapress-buy-now--variable' : ''; ?>" data-pagapress-buy-now="<?php echo $drawer ? 'drawer' : 'page'; ?>"><?php echo esc_html( $pagapress_label ); ?></button>
