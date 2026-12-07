<?php
/**
 * Редактор мест в карточке заказа.
 *
 * Вёрстка повторяет привычную: карточки коробок в ряд, размеры в сантиметрах,
 * вес, неразложенные позиции отдельной карточкой. Позиции перетаскиваются
 * мышкой, при переносе части количества спрашиваем, сколько штук.
 *
 * Важно: здесь НЕ используется <form>. Страница заказа в HPOS сама обёрнута в
 * форму с id="order", и вложенная форма выбрасывается браузером — сохранение
 * молча уходило в edit_order. Поэтому div с data-атрибутами и fetch.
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
			__( 'Shipment: places', 'sovetov-ozon-pickup-points' ),
			array( __CLASS__, 'render' ),
			$screen,
			'normal',
			'low'
		);
	}

	/**
	 * Подключает скрипт на странице заказа.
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
	 * Позиции заказа, ещё не разложенные по коробкам.
	 *
	 * @param WC_Order                         $order  Заказ.
	 * @param array<int, array<string, mixed>> $places Места.
	 * @return array<int, array<string, mixed>>
	 */
	public static function unplaced( WC_Order $order, array $places ): array {
		$used = array();

		foreach ( $places as $place ) {
			foreach ( (array) ( $place['items'] ?? array() ) as $item ) {
				$key          = (int) ( $item['product_id'] ?? 0 ) . ':' . (int) ( $item['variation_id'] ?? 0 );
				$used[ $key ] = (int) ( $used[ $key ] ?? 0 ) + (int) ( $item['qty'] ?? 1 );
			}
		}

		$left = array();

		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();

			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$key = (int) $product->get_id() . ':' . (int) $item->get_variation_id();
			$qty = max( 1, (int) $item->get_quantity() ) - (int) ( $used[ $key ] ?? 0 );

			if ( $qty <= 0 ) {
				continue;
			}

			$left[] = array(
				'name'         => $item->get_name(),
				'product_id'   => (int) $product->get_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'weight_g'     => Woo_Ozon_Places::product_weight( $product ),
				'qty'          => $qty,
			);
		}

		return $left;
	}

	/**
	 * Рисует строку позиции.
	 *
	 * @param array<string, mixed> $item Позиция.
	 */
	private static function render_item( array $item ): void {
		printf(
			'<li class="woo-ozon-item" draggable="true" data-name="%1$s" data-product="%2$d" data-variation="%3$d" data-weight="%4$d" data-qty="%5$d">
				<span class="woo-ozon-item-name">%1$s</span>
				<span class="woo-ozon-item-qty">×%5$d</span>
			</li>',
			esc_attr( (string) ( $item['name'] ?? '' ) ),
			(int) ( $item['product_id'] ?? 0 ),
			(int) ( $item['variation_id'] ?? 0 ),
			(int) ( $item['weight_g'] ?? 0 ),
			(int) ( $item['qty'] ?? 1 )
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

		$places   = Woo_Ozon_Places::places_for_order( $order );
		$unplaced = self::unplaced( $order, $places );

		?>
		<style>
			.woo-ozon-places { display: flex; flex-wrap: wrap; gap: 12px; }
			.woo-ozon-place { flex: 1 1 240px; min-width: 220px; border: 1px solid #c3c4c7; border-radius: 6px; padding: 8px; background: #fff; }
			.woo-ozon-place.is-free { border-style: dashed; background: #f6f7f7; }
			.woo-ozon-place.is-drop { border-color: #2271b1; box-shadow: 0 0 0 1px #2271b1; }
			.woo-ozon-place-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 6px; }
			.woo-ozon-place-head strong { font-size: 13px; }
			.woo-ozon-place-size { display: flex; gap: 6px; align-items: center; margin-bottom: 6px; font-size: 12px; color: #50575e; }
			.woo-ozon-place-size input { width: 64px; padding: 2px 6px; text-align: center; }
			.woo-ozon-place-size input::-webkit-outer-spin-button,
			.woo-ozon-place-size input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
			.woo-ozon-place-size input[type=number] { -moz-appearance: textfield; appearance: textfield; }
			.woo-ozon-place-meta { font-size: 12px; color: #50575e; margin-bottom: 6px; }
			.woo-ozon-items { list-style: none; margin: 0; padding: 0; min-height: 32px; }
			.woo-ozon-item { display: flex; justify-content: space-between; gap: 8px; padding: 5px 8px; margin-bottom: 4px; background: #f0f0f1; border-radius: 4px; cursor: grab; font-size: 13px; color: #1d2327; }
			.woo-ozon-item.is-dragging { opacity: .4; }
			.woo-ozon-item-qty { color: #50575e; white-space: nowrap; font-variant-numeric: tabular-nums; }
			.woo-ozon-badge { background: #fcf9e8; color: #7a5c00; padding: 1px 6px; border-radius: 3px; font-size: 11px; }
			.woo-ozon-empty { font-size: 12px; color: #646970; font-style: italic; padding: 6px 2px; }
			.woo-ozon-badge.is-zero { background: #f0f0f1; color: #646970; }
			.woo-ozon-own { font-size: 11px; color: #646970; }
		</style>

		<p class="description">
			<?php esc_html_e( 'Drag items from one box to another. An empty box is removed on save. If an item has more than one unit, you will be asked how many to move.', 'sovetov-ozon-pickup-points' ); ?>
		</p>

		<div id="woo-ozon-places-form"
			data-order="<?php echo esc_attr( (string) $order->get_id() ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'woo_ozon_places_' . $order->get_id() ) ); ?>"
			data-endpoint="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			data-redirect="<?php echo esc_url( $order->get_edit_order_url() ); ?>">

			<div class="woo-ozon-places" id="woo-ozon-places">
				<?php foreach ( $places as $index => $place ) : ?>
					<?php
					// Показываем целыми сантиметрами, округляя вверх: 6,5 см — это 7 см коробки.
					$length_cm = (int) ceil( ( (int) ( $place['length'] ?? 0 ) ) / 10 );
					$width_cm  = (int) ceil( ( (int) ( $place['width'] ?? 0 ) ) / 10 );
					$height_cm = (int) ceil( ( (int) ( $place['height'] ?? 0 ) ) / 10 );
					$weight    = (int) ( $place['weight_g'] ?? 0 );
					?>
					<div class="woo-ozon-place" data-place="<?php echo esc_attr( (string) $index ); ?>">
						<div class="woo-ozon-place-head">
							<strong>
								<?php
								printf(
									/* translators: %d — номер места */
									esc_html__( 'Place %d', 'sovetov-ozon-pickup-points' ),
									(int) $index + 1
								);
								?>
							</strong>
							<button type="button" class="button-link woo-ozon-place-remove"><?php esc_html_e( 'Remove', 'sovetov-ozon-pickup-points' ); ?></button>
						</div>

						<div class="woo-ozon-place-meta"><?php esc_html_e( 'Size, cm', 'sovetov-ozon-pickup-points' ); ?></div>
						<div class="woo-ozon-place-size">
							<input type="number" min="1" step="1" class="woo-ozon-l" value="<?php echo esc_attr( (string) $length_cm ); ?>" />
							<span>×</span>
							<input type="number" min="1" step="1" class="woo-ozon-w" value="<?php echo esc_attr( (string) $width_cm ); ?>" />
							<span>×</span>
							<input type="number" min="1" step="1" class="woo-ozon-h" value="<?php echo esc_attr( (string) $height_cm ); ?>" />
						</div>

						<div class="woo-ozon-place-meta">
							<?php esc_html_e( 'Weight:', 'sovetov-ozon-pickup-points' ); ?>
							<strong><?php echo esc_html( (string) $weight ); ?></strong>
							<?php esc_html_e( 'g', 'sovetov-ozon-pickup-points' ); ?>
						</div>

						<ul class="woo-ozon-items">
							<?php foreach ( (array) ( $place['items'] ?? array() ) as $item ) : ?>
								<?php self::render_item( (array) $item ); ?>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>

				<div class="woo-ozon-place is-free" data-place="unplaced">
					<div class="woo-ozon-place-head">
						<strong><?php esc_html_e( 'Not packed', 'sovetov-ozon-pickup-points' ); ?></strong>
						<span class="woo-ozon-badge<?php echo empty( $unplaced ) ? ' is-zero' : ''; ?>"><?php echo count( $unplaced ); ?></span>
					</div>
					<ul class="woo-ozon-items">
						<?php foreach ( $unplaced as $item ) : ?>
							<?php self::render_item( $item ); ?>
						<?php endforeach; ?>
						<?php if ( empty( $unplaced ) ) : ?>
							<li class="woo-ozon-empty"><?php esc_html_e( 'Everything is packed. Drop an item here to take it out of a place.', 'sovetov-ozon-pickup-points' ); ?></li>
						<?php endif; ?>
					</ul>
				</div>
			</div>

			<p>
				<button type="button" class="button button-primary" id="woo-ozon-places-save"><?php esc_html_e( 'Save places', 'sovetov-ozon-pickup-points' ); ?></button>
				<button type="button" class="button" id="woo-ozon-places-repack"><?php esc_html_e( 'Pack again', 'sovetov-ozon-pickup-points' ); ?></button>
			</p>
		</div>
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

		$back = $order->get_edit_order_url();

		// «Разложить заново»: стираем сохранённое, раскладка посчитается заново.
		if ( isset( $_POST['repack'] ) ) {
			$order->delete_meta_data( Woo_Ozon_Places::META_PLACES );
			$order->save();

			wp_safe_redirect( $back );
			exit;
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

				foreach ( (array) ( $place['items'] ?? array() ) as $item ) {
					$items[] = array(
						'name'         => sanitize_text_field( (string) ( $item['name'] ?? '' ) ),
						'product_id'   => absint( $item['product_id'] ?? 0 ),
						'variation_id' => absint( $item['variation_id'] ?? 0 ),
						'weight_g'     => absint( $item['weight_g'] ?? 0 ),
						'qty'          => max( 1, absint( $item['qty'] ?? 1 ) ),
					);
				}

				if ( empty( $items ) ) {
					continue;
				}

				$places[] = array(
					'label'  => sprintf(
						/* translators: %d — номер места */
						__( 'Place %d', 'sovetov-ozon-pickup-points' ),
						count( $places ) + 1
					),
					'length' => max( 1, absint( $place['length'] ?? 0 ) * 10 ),
					'width'  => max( 1, absint( $place['width'] ?? 0 ) * 10 ),
					'height' => max( 1, absint( $place['height'] ?? 0 ) * 10 ),
					'items'  => $items,
				);
			}
		}

		Woo_Ozon_Places::save( $order_id, $places );

		wp_safe_redirect( $back );
		exit;
	}
}

Woo_Ozon_Places_Ui::init();
