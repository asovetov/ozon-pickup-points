<?php
/**
 * Редактор мест в карточке заказа.
 *
 * Позволяет поправить размеры коробки, перетащить товар в другую коробку и
 * перенести часть количества: после перетаскивания спрашиваем, сколько штук.
 *
 * @package Sovetov_Ozon_Pickup_Points
 */

defined( 'ABSPATH' ) || exit;

/**
 * Метабокс с местами заказа.
 */
class Woo_Ozon_Places_Ui {

	/**
	 * Подключает хуки.
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_woo_ozon_places_save', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Регистрирует метабокс.
	 */
	public static function add_meta_box(): void {
		$screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
			&& wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';

		add_meta_box(
			'woo-ozon-places',
			__( 'Ozon: places', 'sovetov-ozon-pickup-points' ),
			array( __CLASS__, 'render' ),
			$screen,
			'normal',
			'default'
		);
	}

	/**
	 * Подключает скрипт и стили на странице заказа.
	 *
	 * @param string $hook Текущая страница.
	 */
	public static function enqueue( string $hook ): void {
		if ( 'post.php' !== $hook && 'woocommerce_page_wc-orders' !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'woo-ozon-places',
			WOO_OZON_URL . 'assets/places.js',
			array(),
			WOO_OZON_VERSION,
			true
		);
	}

	/**
	 * Рисует метабокс.
	 *
	 * @param WP_Post|WC_Order $post_or_order Заказ.
	 */
	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to do this.', 'sovetov-ozon-pickup-points' ) . '</p>';

			return;
		}

		$places = Woo_Ozon_Places::places_for_order( $order );
		$form   = admin_url( 'admin-post.php' );

		?>
		<p class="description">
			<?php esc_html_e( 'Drag items between boxes. If an item has more than one unit, you will be asked how many to move.', 'sovetov-ozon-pickup-points' ); ?>
		</p>

		<form method="post" action="<?php echo esc_url( $form ); ?>" id="woo-ozon-places-form">
			<?php wp_nonce_field( 'woo_ozon_places_' . $order->get_id() ); ?>
			<input type="hidden" name="action" value="woo_ozon_places_save" />
			<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
			<input type="hidden" name="places_json" id="woo-ozon-places-json" value="" />

			<div class="woo-ozon-places" id="woo-ozon-places">
				<?php foreach ( $places as $index => $place ) : ?>
					<div class="woo-ozon-place" data-place="<?php echo esc_attr( (string) $index ); ?>">
						<div class="woo-ozon-place-head">
							<input type="text" class="woo-ozon-place-label" value="<?php echo esc_attr( (string) ( $place['label'] ?? 'Box' ) ); ?>" />
							<button type="button" class="button-link woo-ozon-place-remove"><?php esc_html_e( 'Remove', 'sovetov-ozon-pickup-points' ); ?></button>
						</div>

						<div class="woo-ozon-place-size">
							<label>L <input type="number" min="1" class="woo-ozon-l" value="<?php echo esc_attr( (string) ( $place['length'] ?? 0 ) ); ?>" /></label>
							<label>W <input type="number" min="1" class="woo-ozon-w" value="<?php echo esc_attr( (string) ( $place['width'] ?? 0 ) ); ?>" /></label>
							<label>H <input type="number" min="1" class="woo-ozon-h" value="<?php echo esc_attr( (string) ( $place['height'] ?? 0 ) ); ?>" /></label>
						</div>

						<ul class="woo-ozon-items">
							<?php foreach ( (array) ( $place['items'] ?? array() ) as $item ) : ?>
								<li class="woo-ozon-item" draggable="true"
									data-name="<?php echo esc_attr( (string) ( $item['name'] ?? '' ) ); ?>"
									data-product="<?php echo esc_attr( (string) ( $item['product_id'] ?? 0 ) ); ?>"
									data-variation="<?php echo esc_attr( (string) ( $item['variation_id'] ?? 0 ) ); ?>"
									data-weight="<?php echo esc_attr( (string) ( $item['weight_g'] ?? 0 ) ); ?>"
									data-qty="<?php echo esc_attr( (string) ( $item['qty'] ?? 1 ) ); ?>">
									<span class="woo-ozon-item-name"><?php echo esc_html( (string) ( $item['name'] ?? '' ) ); ?></span>
									<span class="woo-ozon-item-qty">×<?php echo esc_html( (string) ( $item['qty'] ?? 1 ) ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
			</div>

			<p>
				<button type="button" class="button" id="woo-ozon-add-place"><?php esc_html_e( 'Add a box', 'sovetov-ozon-pickup-points' ); ?></button>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save places', 'sovetov-ozon-pickup-points' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * Сохраняет места из формы.
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sovetov-ozon-pickup-points' ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		check_admin_referer( 'woo_ozon_places_' . $order_id );

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'Order not found.', 'sovetov-ozon-pickup-points' ) );
		}

		$raw = isset( $_POST['places_json'] ) ? (string) wp_unslash( $_POST['places_json'] ) : '';
		$raw = json_decode( $raw, true );

		$places = array();

		if ( is_array( $raw ) ) {
			foreach ( $raw as $place ) {
				if ( ! is_array( $place ) ) {
					continue;
				}

				$items = array();
				$weight = 0;

				foreach ( (array) ( $place['items'] ?? array() ) as $item ) {
					$qty = max( 1, (int) ( $item['qty'] ?? 1 ) );

					$items[] = array(
						'name'         => sanitize_text_field( (string) ( $item['name'] ?? '' ) ),
						'product_id'   => absint( $item['product_id'] ?? 0 ),
						'variation_id' => absint( $item['variation_id'] ?? 0 ),
						'weight_g'     => absint( $item['weight_g'] ?? 0 ),
						'qty'          => $qty,
					);

					$weight += absint( $item['weight_g'] ?? 0 ) * $qty;
				}

				if ( empty( $items ) ) {
					continue;
				}

				$places[] = array(
					'label'    => sanitize_text_field( (string) ( $place['label'] ?? 'Box' ) ),
					'length'   => max( 1, (int) ( $place['length'] ?? 0 ) ),
					'width'    => max( 1, (int) ( $place['width'] ?? 0 ) ),
					'height'   => max( 1, (int) ( $place['height'] ?? 0 ) ),
					'weight_g' => $weight,
					'items'    => $items,
				);
			}
		}

		Woo_Ozon_Places::save( $order_id, $places );

		wp_safe_redirect( admin_url( 'post.php?post=' . $order_id . '&action=edit&woo-ozon-places=saved' ) );
		exit;
	}
}

Woo_Ozon_Places_Ui::init();
