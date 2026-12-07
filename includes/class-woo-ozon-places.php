<?php
/**
 * Места отправления: коробки и раскладка по ним.
 *
 * Коробки — реальные, из нашего цеха, с вместимостью в катушках. Раскладка
 * идёт по вместимости и весу, а не по объёму: три катушки физически влезают
 * в коробку 20×20×20, хотя по объёму «не проходят».
 *
 * Сайт может подменить раскладку фильтром `woo_ozon_places`.
 *
 * @package Sovetov_Ozon_Pickup_Points
 */

defined( 'ABSPATH' ) || exit;

/**
 * Коробки и раскладка заказа по местам.
 */
class Woo_Ozon_Places {

	/**
	 * Ключ настройки со списком коробок.
	 */
	public const OPTION_BOXES = 'boxes';

	/**
	 * Коробки по умолчанию: наши, проверенные на упаковке.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function default_boxes(): array {
		return array(
			array(
				'name'         => '20×20×10',
				'length'       => 200,
				'width'        => 200,
				'height'       => 100,
				'max_weight_g' => 2000,
				'capacity'     => 1,
			),
			array(
				'name'         => '20×20×20',
				'length'       => 200,
				'width'        => 200,
				'height'       => 200,
				'max_weight_g' => 6000,
				'capacity'     => 3,
			),
			array(
				'name'         => '30×20×20',
				'length'       => 300,
				'width'        => 200,
				'height'       => 200,
				'max_weight_g' => 8000,
				'capacity'     => 4,
			),
			array(
				'name'         => '35×20×20',
				'length'       => 350,
				'width'        => 200,
				'height'       => 200,
				'max_weight_g' => 12000,
				'capacity'     => 6,
			),
			array(
				'name'         => '53×23×23',
				'length'       => 530,
				'width'        => 230,
				'height'       => 230,
				'max_weight_g' => 16000,
				'capacity'     => 8,
			),
		);
	}

	/**
	 * Список коробок из настроек.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function boxes(): array {
		$settings = Woo_Ozon_Api::settings();
		$raw      = isset( $settings[ self::OPTION_BOXES ] ) ? (string) $settings[ self::OPTION_BOXES ] : '';
		$boxes    = array();

		if ( '' !== $raw ) {
			$decoded = json_decode( $raw, true );

			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $box ) {
					if ( ! is_array( $box ) ) {
						continue;
					}

					$clean = self::clean_box( $box );

					if ( null !== $clean ) {
						$boxes[] = $clean;
					}
				}
			}
		}

		if ( empty( $boxes ) ) {
			$boxes = self::default_boxes();
		}

		return $boxes;
	}

	/**
	 * Приводит коробку к числам и отбрасывает пустые.
	 *
	 * @param array<string, mixed> $box Данные из формы или базы.
	 * @return array<string, mixed>|null
	 */
	public static function clean_box( array $box ): ?array {
		$length   = isset( $box['length'] ) ? (int) $box['length'] : 0;
		$width    = isset( $box['width'] ) ? (int) $box['width'] : 0;
		$height   = isset( $box['height'] ) ? (int) $box['height'] : 0;
		$weight   = isset( $box['max_weight_g'] ) ? (int) $box['max_weight_g'] : 0;
		$capacity = isset( $box['capacity'] ) ? (int) $box['capacity'] : 0;

		if ( $length < 1 || $width < 1 || $height < 1 ) {
			return null;
		}

		return array(
			'name'         => isset( $box['name'] ) ? sanitize_text_field( (string) $box['name'] ) : '',
			'length'       => $length,
			'width'        => $width,
			'height'       => $height,
			'max_weight_g' => max( 1, $weight ),
			'capacity'     => max( 1, $capacity ),
		);
	}

	/**
	 * Вес единицы товара в граммах.
	 *
	 * @param WC_Product $product Товар.
	 * @return int
	 */
	public static function product_weight( WC_Product $product ): int {
		$unit   = get_option( 'woocommerce_weight_unit', 'kg' );
		$weight = (float) $product->get_weight();

		if ( $weight <= 0 ) {
			$settings = Woo_Ozon_Api::settings();

			return (int) $settings['default_weight_g'];
		}

		if ( 'g' === $unit ) {
			return (int) round( $weight );
		}

		if ( 'lbs' === $unit ) {
			return (int) round( $weight * 453.592 );
		}

		if ( 'oz' === $unit ) {
			return (int) round( $weight * 28.3495 );
		}

		return (int) round( $weight * 1000 );
	}

	/**
	 * Мета заказа: сохранённые места.
	 */
	public const META_PLACES = '_woo_ozon_places';

	/**
	 * Сохранённые места заказа.
	 *
	 * @param int $order_id Заказ.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_stored( int $order_id ): array {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return array();
		}

		$stored = $order->get_meta( self::META_PLACES );

		return is_array( $stored ) ? array_values( $stored ) : array();
	}

	/**
	 * Записывает места в заказ.
	 *
	 * @param int                              $order_id Заказ.
	 * @param array<int, array<string, mixed>> $places   Места.
	 * @return void
	 */
	public static function save( int $order_id, array $places ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$clean = array();

		foreach ( $places as $place ) {
			if ( ! is_array( $place ) ) {
				continue;
			}

			$items  = array();
			$weight = 0;

			foreach ( (array) ( $place['items'] ?? array() ) as $item ) {
				$qty = max( 1, (int) ( $item['qty'] ?? 1 ) );

				$items[] = array(
					'name'         => (string) ( $item['name'] ?? '' ),
					'product_id'   => (int) ( $item['product_id'] ?? 0 ),
					'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
					'weight_g'     => (int) ( $item['weight_g'] ?? 0 ),
					'qty'          => $qty,
				);

				$weight += (int) ( $item['weight_g'] ?? 0 ) * $qty;
			}

			if ( empty( $items ) ) {
				continue;
			}

			$clean[] = array(
				'label'    => (string) ( $place['label'] ?? 'Box' ),
				'length'   => max( 1, (int) ( $place['length'] ?? 0 ) ),
				'width'    => max( 1, (int) ( $place['width'] ?? 0 ) ),
				'height'   => max( 1, (int) ( $place['height'] ?? 0 ) ),
				'weight_g' => $weight,
				'items'    => $items,
			);
		}

		$order->update_meta_data( self::META_PLACES, $clean );
		$order->save();
	}

	/**
	 * Собирает места для заказа: сохранённые, если есть, иначе авто-раскладка.
	 *
	 * @param WC_Order $order Заказ.
	 * @return array<int, array<string, mixed>>
	 */
	public static function places_for_order( WC_Order $order ): array {
		$stored = self::get_stored( $order->get_id() );

		$places = ! empty( $stored ) ? $stored : self::pack( $order );

		/**
		 * Позволяет сайту подменить раскладку своей логикой.
		 *
		 * @param array<int, array<string, mixed>> $places Места.
		 * @param WC_Order                          $order  Заказ.
		 */
		$places = apply_filters( 'woo_ozon_places', $places, $order );

		return is_array( $places ) ? array_values( $places ) : array();
	}

	/**
	 * Раскладка по вместимости: пока есть единицы, берём самую маленькую
	 * коробку, которая вмещает остаток, и набираем её до предела по весу.
	 *
	 * @param WC_Order $order Заказ.
	 * @return array<int, array<string, mixed>>
	 */
	public static function pack( WC_Order $order ): array {
		$units = array();

		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();

			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$qty    = max( 1, (int) $item->get_quantity() );
			$weight = self::product_weight( $product );
			$dims   = self::product_dims( $product );

			for ( $i = 0; $i < $qty; $i++ ) {
				$units[] = array(
					'name'         => $item->get_name(),
					'product_id'   => (int) $product->get_id(),
					'variation_id' => (int) $item->get_variation_id(),
					'weight_g'     => $weight,
					'dims'         => $dims,
				);
			}
		}

		if ( empty( $units ) ) {
			return array();
		}

		$boxes = self::boxes();

		// От маленькой коробки к большой: первая подходящая — самая экономная.
		usort(
			$boxes,
			static function ( $a, $b ) {
				return self::volume( $a ) <=> self::volume( $b );
			}
		);

		$places = array();

		while ( ! empty( $units ) ) {
			$unit = array_shift( $units );
			$box  = self::box_for_unit( $boxes, $unit );

			// Ни одна коробка не подходит по габаритам: товар едет в своей упаковке.
			if ( null === $box ) {
				$places[] = self::own_package( $unit );
				continue;
			}

			$place = array(
				'label'        => 'Box ' . $box['name'],
				'length'       => (int) $box['length'],
				'width'        => (int) $box['width'],
				'height'       => (int) $box['height'],
				'max_weight_g' => (int) $box['max_weight_g'],
				'weight_g'     => (int) $unit['weight_g'],
				'items'        => array( self::unit_to_item( $unit ) ),
				'stack_h'      => $unit['dims'][2] ?? 0,
				'footprint'    => $unit['dims'] ? array( $unit['dims'][0], $unit['dims'][1] ) : array( 0, 0 ),
			);

			$taken = 1;

			foreach ( $units as $index => $next ) {
				if ( $taken >= (int) $box['capacity'] ) {
					break;
				}

				if ( $place['weight_g'] + (int) $next['weight_g'] > (int) $box['max_weight_g'] ) {
					continue;
				}

				if ( ! self::fits_in( $box, $place, $next ) ) {
					continue;
				}

				unset( $units[ $index ] );

				$place['weight_g'] += (int) $next['weight_g'];
				$place['items'][]   = self::unit_to_item( $next );
				$place['stack_h']  += (int) ( $next['dims'][2] ?? 0 );
				++$taken;
			}

			$units    = array_values( $units );
			$places[] = $place;
		}

		return $places;
	}

	/**
	 * Габариты товара в миллиметрах, по убыванию. null — габариты не заполнены.
	 *
	 * @param WC_Product $product Товар.
	 * @return array<int, int>|null
	 */
	public static function product_dims( WC_Product $product ): ?array {
		$length = (float) $product->get_length();
		$width  = (float) $product->get_width();
		$height = (float) $product->get_height();

		if ( $length <= 0 || $width <= 0 || $height <= 0 ) {
			return null;
		}

		$unit = (string) get_option( 'woocommerce_dimension_unit', 'cm' );

		$length = (int) round( (float) wc_get_dimension( $length, 'mm', $unit ) );
		$width  = (int) round( (float) wc_get_dimension( $width, 'mm', $unit ) );
		$height = (int) round( (float) wc_get_dimension( $height, 'mm', $unit ) );

		$dims = array( $length, $width, $height );
		rsort( $dims );

		return $dims;
	}

	/**
	 * Объём коробки — для сортировки от маленькой к большой.
	 *
	 * @param array<string, mixed> $box Коробка.
	 * @return int
	 */
	private static function volume( array $box ): int {
		return (int) $box['length'] * (int) $box['width'] * (int) $box['height'];
	}

	/**
	 * Габариты по убыванию.
	 *
	 * @param int $a Сторона.
	 * @param int $b Сторона.
	 * @param int $c Сторона.
	 * @return array<int, int>
	 */
	private static function sorted_dims( int $a, int $b, int $c ): array {
		$dims = array( $a, $b, $c );
		rsort( $dims );

		return $dims;
	}

	/**
	 * Первая по возрастанию объёма коробка, в которую влезает единица товара.
	 *
	 * @param array<int, array<string, mixed>> $boxes Коробки.
	 * @param array<string, mixed>             $unit  Единица товара.
	 * @return array<string, mixed>|null
	 */
	private static function box_for_unit( array $boxes, array $unit ): ?array {
		foreach ( $boxes as $box ) {
			if ( (int) $box['max_weight_g'] < (int) $unit['weight_g'] ) {
				continue;
			}

			if ( empty( $unit['dims'] ) ) {
				return $box;
			}

			$box_dims = self::sorted_dims( (int) $box['length'], (int) $box['width'], (int) $box['height'] );
			$dims     = $unit['dims'];

			if ( $dims[0] <= $box_dims[0] && $dims[1] <= $box_dims[1] && $dims[2] <= $box_dims[2] ) {
				return $box;
			}
		}

		return null;
	}

	/**
	 * Влезает ли следующая единица в коробку рядом с уже положенными.
	 *
	 * @param array<string, mixed> $box   Коробка.
	 * @param array<string, mixed> $place Текущее место.
	 * @param array<string, mixed> $unit  Единица товара.
	 * @return bool
	 */
	private static function fits_in( array $box, array $place, array $unit ): bool {
		if ( empty( $unit['dims'] ) ) {
			return true;
		}

		$box_dims = self::sorted_dims( (int) $box['length'], (int) $box['width'], (int) $box['height'] );
		$dims     = $unit['dims'];
		$fp       = $place['footprint'];

		$footprint_l = max( (int) $fp[0], (int) $dims[0] );
		$footprint_w = max( (int) $fp[1], (int) $dims[1] );

		if ( $footprint_l > $box_dims[0] || $footprint_w > $box_dims[1] ) {
			return false;
		}

		return (int) $place['stack_h'] + (int) $dims[2] <= $box_dims[2];
	}

	/**
	 * Место для товара в собственной упаковке.
	 *
	 * @param array<string, mixed> $unit Единица товара.
	 * @return array<string, mixed>
	 */
	private static function own_package( array $unit ): array {
		$dims = $unit['dims'] ?? array( 0, 0, 0 );

		return array(
			'label'        => __( 'Own packaging', 'sovetov-ozon-pickup-points' ),
			'length'       => max( 10, (int) $dims[0] + 10 ),
			'width'        => max( 10, (int) $dims[1] + 10 ),
			'height'       => max( 10, (int) $dims[2] + 10 ),
			'max_weight_g' => (int) $unit['weight_g'],
			'weight_g'     => (int) $unit['weight_g'],
			'items'        => array( self::unit_to_item( $unit ) ),
		);
	}

	/**
	 * Единица товара в формате позиции места.
	 *
	 * @param array<string, mixed> $unit Единица товара.
	 * @return array<string, mixed>
	 */
	private static function unit_to_item( array $unit ): array {
		return array(
			'name'         => (string) $unit['name'],
			'product_id'   => (int) $unit['product_id'],
			'variation_id' => (int) $unit['variation_id'],
			'weight_g'     => (int) $unit['weight_g'],
			'qty'          => 1,
		);
	}

	/**
	 * Добавляет вкладку «Коробки» на страницу настроек.
	 *
	 * @param array<string, string> $tabs Закладки.
	 * @return array<string, string>
	 */
	public static function add_tab( array $tabs ): array {
		$tabs['boxes'] = __( 'Boxes', 'sovetov-ozon-pickup-points' );

		return $tabs;
	}

	/**
	 * Сохраняет список коробок из формы.
	 *
	 * @return void
	 */
	public static function maybe_save(): void {
		if ( ! isset( $_POST['woo_ozon_boxes_nonce'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( (string) $_POST['woo_ozon_boxes_nonce'] ) );

		if ( ! wp_verify_nonce( $nonce, 'woo_ozon_save_boxes' ) ) {
			return;
		}

		$boxes = array();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- каждое поле проверяется в clean_box().
		$posted = isset( $_POST['boxes'] ) && is_array( $_POST['boxes'] ) ? wp_unslash( $_POST['boxes'] ) : array();

		foreach ( $posted as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$clean = self::clean_box( $row );

			if ( null !== $clean ) {
				$boxes[] = $clean;
			}
		}

		if ( empty( $boxes ) ) {
			$boxes = self::default_boxes();
		}

		$settings          = Woo_Ozon_Api::settings();
		$settings['boxes'] = (string) wp_json_encode( $boxes );

		$keep = array( 'client_id', 'client_secret', 'default_weight_g', 'default_length_mm', 'default_width_mm', 'default_height_mm', 'markup_percent', 'map_key', 'boxes' );

		update_option( 'woo_ozon_settings', array_intersect_key( $settings, array_flip( $keep ) ) );
	}

	/**
	 * Рисует вкладку «Коробки».
	 *
	 * @param string $tab Ключ закладки.
	 * @return void
	 */
	public static function render_tab( string $tab ): void {
		if ( 'boxes' !== $tab ) {
			return;
		}

		self::maybe_save();

		$rows = self::boxes();

		// Три пустые строки — чтобы добавить коробку без JavaScript.
		for ( $i = 0; $i < 3; $i++ ) {
			$rows[] = array(
				'name'         => '',
				'length'       => '',
				'width'        => '',
				'height'       => '',
				'max_weight_g' => '',
				'capacity'     => '',
			);
		}

		?>
		<h2><?php esc_html_e( 'Boxes for packing', 'sovetov-ozon-pickup-points' ); ?></h2>

		<p class="description">
			<?php esc_html_e( 'Packing goes by capacity and weight: the smallest box that fits the rest of the order is used. Capacity is how many items fit in the box.', 'sovetov-ozon-pickup-points' ); ?>
		</p>

		<form method="post">
			<?php wp_nonce_field( 'woo_ozon_save_boxes', 'woo_ozon_boxes_nonce' ); ?>

			<table class="widefat striped" style="max-width:1000px">
				<thead>
					<tr>
						<th style="width:140px"><?php esc_html_e( 'Name', 'sovetov-ozon-pickup-points' ); ?></th>
						<th><?php esc_html_e( 'Length, mm', 'sovetov-ozon-pickup-points' ); ?></th>
						<th><?php esc_html_e( 'Width, mm', 'sovetov-ozon-pickup-points' ); ?></th>
						<th><?php esc_html_e( 'Height, mm', 'sovetov-ozon-pickup-points' ); ?></th>
						<th><?php esc_html_e( 'Max weight, g', 'sovetov-ozon-pickup-points' ); ?></th>
						<th><?php esc_html_e( 'Capacity, items', 'sovetov-ozon-pickup-points' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $index => $box ) : ?>
						<tr>
							<td>
								<input type="text" name="boxes[<?php echo esc_attr( (string) $index ); ?>][name]"
									value="<?php echo esc_attr( (string) $box['name'] ); ?>" class="regular-text" />
							</td>
							<td>
								<input type="number" min="1" name="boxes[<?php echo esc_attr( (string) $index ); ?>][length]"
									value="<?php echo esc_attr( (string) $box['length'] ); ?>" class="small-text" />
							</td>
							<td>
								<input type="number" min="1" name="boxes[<?php echo esc_attr( (string) $index ); ?>][width]"
									value="<?php echo esc_attr( (string) $box['width'] ); ?>" class="small-text" />
							</td>
							<td>
								<input type="number" min="1" name="boxes[<?php echo esc_attr( (string) $index ); ?>][height]"
									value="<?php echo esc_attr( (string) $box['height'] ); ?>" class="small-text" />
							</td>
							<td>
								<input type="number" min="1" name="boxes[<?php echo esc_attr( (string) $index ); ?>][max_weight_g]"
									value="<?php echo esc_attr( (string) $box['max_weight_g'] ); ?>" class="small-text" />
							</td>
							<td>
								<input type="number" min="1" name="boxes[<?php echo esc_attr( (string) $index ); ?>][capacity]"
									value="<?php echo esc_attr( (string) $box['capacity'] ); ?>" class="small-text" />
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save boxes', 'sovetov-ozon-pickup-points' ); ?></button>
			</p>
		</form>
		<?php
	}
}

add_filter( 'woo_ozon_settings_tabs', array( 'Woo_Ozon_Places', 'add_tab' ) );
add_action( 'woo_ozon_settings_tab', array( 'Woo_Ozon_Places', 'render_tab' ) );
