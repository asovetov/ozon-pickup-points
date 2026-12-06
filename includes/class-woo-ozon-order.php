<?php
/**
 * Заявка Ozon из админки и синхронизация статусов.
 *
 * Создание посылки — мутация: вызывается только по кнопке с nonce и правом manage_woocommerce,
 * повтор защищён ключом идемпотентности. Статусы подтягиваются по крону и переносятся в статус
 * заказа, чтобы покупатель видел правду без ручной работы.
 *
 * @package WooOzonDelivery
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Админка заказа и крон.
 */
class Woo_Ozon_Order {

	public const META_ORDER_NUMBER   = '_woo_ozon_order_number';
	public const META_POSTING_NUMBER = '_woo_ozon_posting_number';
	public const META_POSTINGS       = '_woo_ozon_postings';
	public const META_STATUS         = '_woo_ozon_status';
	public const META_COST           = '_woo_ozon_cost';
	public const CRON_HOOK           = 'woo_ozon_sync_statuses';

	/**
	 * Соответствие статусов Ozon статусам WooCommerce по умолчанию.
	 *
	 * Только штатные статусы: у чужого сайта может не быть ни «Доставляется», ни
	 * «Готов к выдаче». Свои названия подключаются фильтром `woo_ozon_status_map`.
	 *
	 * @var array<string, string>
	 */
	private const CORE_MAP = array(
		// «created» и «awaiting_approve» — заявка ещё не подтверждена в кабинете Ozon,
		// поэтому заказ ждёт, а не уходит в «доставляется».
		'created'            => 'wc-on-hold',
		'awaiting_approve'   => 'wc-on-hold',
		'awaiting_packaging' => 'wc-processing',
		'sent'               => 'wc-processing',
		'delivering'         => 'wc-processing',
		'ready_for_pickup'   => 'wc-processing',
		'delivered'          => 'wc-completed',
		// Ozon пишет «canceled» с одной «l», старые ответы — «cancelled».
		'canceled'           => 'wc-cancelled',
		'cancelled'          => 'wc-cancelled',
		'arbitration'        => 'wc-on-hold',
	);

	/**
	 * Статусы, после которых опрашивать Ozon больше не нужно.
	 *
	 * @var string[]
	 */
	private const TERMINAL = array( 'delivered', 'canceled', 'cancelled', 'cancelled_from_split_pending' );

	/**
	 * Карта статусов с учётом фильтра.
	 *
	 * @return array<string, string>
	 */
	public static function status_map(): array {
		/**
		 * Позволяет перевести статусы Ozon в свои статусы магазина.
		 *
		 * @param array<string, string> $map Соответствие «статус Ozon → wc-статус».
		 */
		$map = apply_filters( 'woo_ozon_status_map', self::CORE_MAP );

		return is_array( $map ) ? $map : self::CORE_MAP;
	}

	/**
	 * Подключает хуки.
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'admin_post_woo_ozon_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_woo_ozon_label', array( __CLASS__, 'handle_label' ) );
		add_action( 'admin_post_woo_ozon_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'sync_statuses' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
	}

	/**
	 * Добавляет расписание раз в 30 минут.
	 *
	 * @param array<string, array<string, mixed>> $schedules Расписания.
	 * @return array<string, array<string, mixed>>
	 */
	public static function add_schedule( array $schedules ): array {
		$schedules['woo_ozon_half_hour'] = array(
			'interval' => 1800,
			'display'  => __( 'Every 30 minutes', 'sovetov-ozon-pickup-points' ),
		);

		return $schedules;
	}

	/**
	 * Блок в карточке заказа.
	 */
	public static function add_meta_box(): void {
		$screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
			&& wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';

		add_meta_box(
			'woo-ozon-box',
			__( 'Ozon', 'sovetov-ozon-pickup-points' ),
			array( __CLASS__, 'render_meta_box' ),
			$screen,
			'side',
			'high'
		);
	}

	/**
	 * Содержимое блока.
	 *
	 * @param WP_Post|WC_Order $post_or_order Объект экрана.
	 */
	public static function render_meta_box( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to do this.', 'sovetov-ozon-pickup-points' ) . '</p>';
			return;
		}

		$point   = (string) $order->get_meta( Woo_Ozon_Checkout::META_POINT_LABEL );
		$number  = (string) $order->get_meta( self::META_ORDER_NUMBER );
		$numbers = (array) $order->get_meta( self::META_POSTINGS );
		if ( empty( $numbers ) ) {
			$single  = (string) $order->get_meta( self::META_POSTING_NUMBER );
			$numbers = '' !== $single ? array( $single ) : array();
		}
		$status = (string) $order->get_meta( self::META_STATUS );
		$cost   = (string) $order->get_meta( self::META_COST );

		echo '<p><strong>' . esc_html__( 'Pickup point', 'sovetov-ozon-pickup-points' ) . '</strong><br>';
		echo '' !== $point ? esc_html( $point ) : esc_html__( 'not selected', 'sovetov-ozon-pickup-points' );
		echo '</p>';

		if ( '' !== $number ) {
			printf(
				'<p><strong>%s</strong><br>%s</p>',
				esc_html__( 'Ozon shipment', 'sovetov-ozon-pickup-points' ),
				esc_html( $number )
			);

			if ( ! empty( $numbers ) ) {
				printf(
					'<p><strong>%s</strong><br>',
					esc_html(
						count( $numbers ) > 1
							/* translators: %d: количество посылок */
							? sprintf( __( 'Parcels at Ozon (%d places)', 'sovetov-ozon-pickup-points' ), count( $numbers ) )
							: __( 'Parcel at Ozon', 'sovetov-ozon-pickup-points' )
					)
				);

				foreach ( $numbers as $posting_number ) {
					printf( '<code>%s</code><br>', esc_html( (string) $posting_number ) );
				}

				echo '</p>';

				$label_url = wp_nonce_url(
					admin_url( 'admin-post.php?action=woo_ozon_label&order_id=' . $order->get_id() ),
					'woo_ozon_label_' . $order->get_id()
				);

				printf(
					'<p><a class="button" href="%s">%s</a></p>',
					esc_url( $label_url ),
					esc_html__( 'Download label', 'sovetov-ozon-pickup-points' )
				);

				$reasons = self::cancel_reasons_cached();

				if ( ! empty( $reasons ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					wp_nonce_field( 'woo_ozon_cancel_' . $order->get_id() );
					echo '<input type="hidden" name="action" value="woo_ozon_cancel" />';
					printf( '<input type="hidden" name="order_id" value="%d" />', (int) $order->get_id() );
					printf( '<input type="hidden" name="posting_number" value="%s" />', esc_attr( (string) $numbers[0] ) );

					echo '<p><label for="woo-ozon-reason">' . esc_html__( 'Cancel shipment', 'sovetov-ozon-pickup-points' ) . '</label><br>';
					echo '<select id="woo-ozon-reason" name="reason_id">';

					foreach ( $reasons as $reason_id => $reason_label ) {
						printf( '<option value="%d">%s</option>', (int) $reason_id, esc_html( $reason_label ) );
					}

					echo '</select></p>';
					printf(
						'<p><input type="text" name="comment" class="regular-text" placeholder="%s" /></p>',
						esc_attr__( 'Comment', 'sovetov-ozon-pickup-points' )
					);
					printf(
						'<p><button type="submit" class="button button-link-delete">%s</button></p>',
						esc_html__( 'Cancel at Ozon', 'sovetov-ozon-pickup-points' )
					);
					echo '</form>';
				}
			}

			if ( '' !== $status ) {
				printf(
					'<p><strong>%s</strong><br>%s</p>',
					esc_html__( 'Ozon status', 'sovetov-ozon-pickup-points' ),
					esc_html( $status )
				);
			}

			if ( '' !== $cost ) {
				printf(
					'<p><strong>%s</strong><br>%s ₽</p>',
					esc_html__( 'Ozon price', 'sovetov-ozon-pickup-points' ),
					esc_html( $cost )
				);
			}

			return;
		}

		if ( '' === $point ) {
			echo '<p>' . esc_html__( 'The customer has to choose a pickup point first.', 'sovetov-ozon-pickup-points' ) . '</p>';
			return;
		}

		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=woo_ozon_create&order_id=' . $order->get_id() ),
			'woo_ozon_create_' . $order->get_id()
		);

		printf(
			'<p><a class="button button-primary" href="%s">%s</a></p>',
			esc_url( $url ),
			esc_html__( 'Create an Ozon shipment', 'sovetov-ozon-pickup-points' )
		);
	}

	/**
	 * Обработчик кнопки: собирает посылку и создаёт заявку.
	 */
	public static function handle_create(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sovetov-ozon-pickup-points' ) );
		}

		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;

		check_admin_referer( 'woo_ozon_create_' . $order_id );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'Order not found.', 'sovetov-ozon-pickup-points' ) );
		}

		$result = self::create_shipment( $order );

		$redirect = add_query_arg(
			array(
				'post'     => $order_id,
				'action'   => 'edit',
				'woo_ozon' => $result['ok'] ? 'created' : 'error',
			),
			admin_url( 'post.php' )
		);

		if ( ! $result['ok'] ) {
			set_transient( 'woo_ozon_error_' . $order_id, $result['message'], 300 );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Создаёт заявку Ozon для заказа.
	 *
	 * @param WC_Order $order Заказ.
	 * @return array{ok: bool, message: string}
	 */
	/**
	 * Детерминированный UUID для Idempotency-Key: один заказ — один ключ.
	 *
	 * @param WC_Order $order Заказ.
	 */
	private static function idempotency_key( WC_Order $order ): string {
		$hash = md5( 'ozon-order-' . $order->get_id() . '-' . (string) $order->get_order_key() );

		return sprintf(
			'%s-%s-4%s-%s%s-%s',
			substr( $hash, 0, 8 ),
			substr( $hash, 8, 4 ),
			substr( $hash, 13, 3 ),
			dechex( ( hexdec( $hash[16] ) & 0x3 ) | 0x8 ),
			substr( $hash, 17, 3 ),
			substr( $hash, 20, 12 )
		);
	}

	/**
	 * Создаёт заявку на доставку в Ozon по данным заказа.
	 *
	 * @param WC_Order $order Заказ.
	 * @return array{ok: bool, message: string, postings?: array<int, string>}
	 */
	public static function create_shipment( WC_Order $order ): array {
		$point_id = (int) $order->get_meta( Woo_Ozon_Checkout::META_POINT_ID );
		if ( $point_id <= 0 ) {
			return array(
				'ok'      => false,
				'message' => __( 'The order has no Ozon pickup point.', 'sovetov-ozon-pickup-points' ),
			);
		}

		$point = Woo_Ozon_Points::get( $point_id );
		if ( null === $point || empty( $point['shipment_method_id'] ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'The pickup point is not in the cache or has no delivery method.', 'sovetov-ozon-pickup-points' ),
			);
		}

		$settings = Woo_Ozon_Api::settings();
		$phone    = self::normalize_phone( (string) $order->get_billing_phone() );
		$weight   = self::order_weight_g( $order, (int) $settings['default_weight_g'] );

		// Места считает сам плагин: коробки из настроек, габариты из товаров.
		// Сайт может подменить раскладку фильтром `woo_ozon_places`.
		$places = Woo_Ozon_Places::places_for_order( $order );

		if ( empty( $places ) ) {
			$places = array(
				array(
					'label'    => __( 'Place 1', 'sovetov-ozon-pickup-points' ),
					'length'   => (int) $settings['default_length_mm'],
					'width'    => (int) $settings['default_width_mm'],
					'height'   => (int) $settings['default_height_mm'],
					'weight_g' => $weight,
				),
			);
		}

		$postings = array();
		$number   = 0;

		foreach ( $places as $place ) {
			++$number;

			$posting = Woo_Ozon_Api::build_posting(
				$number,
				(int) $point['shipment_method_id'],
				(string) max( 0, (float) $order->get_total() / max( 1, count( $places ) ) ),
				max( 1, (int) ( $place['weight_g'] ?? $weight ) ),
				max( 1, (int) ( $place['length'] ?? $settings['default_length_mm'] ) ),
				max( 1, (int) ( $place['width'] ?? $settings['default_width_mm'] ) ),
				max( 1, (int) ( $place['height'] ?? $settings['default_height_mm'] ) )
			);

			// order/create требует описание посылки (1..500 символов).
			$posting['description'] = mb_substr(
				sprintf(
					/* translators: 1: номер заказа, 2: номер места */
					__( 'Order #%1$s, place %2$d', 'sovetov-ozon-pickup-points' ),
					$order->get_order_number(),
					$number
				),
				0,
				500
			);

			$postings[] = $posting;
		}

		$payload = array(
			'recipient' => array( 'phone_number' => $phone ),
			'postings'  => $postings,
			'delivery'  => array( 'delivery_point' => array( 'delivery_point_id' => $point_id ) ),
		);

		// Ключ идемпотентности привязан к заказу: повтор кнопки не создаст вторую посылку.
		// Ozon принимает только UUID, поэтому собираем его из хеша заказа.
		$idempotency = self::idempotency_key( $order );

		try {
			$response = Woo_Ozon_Api::create_order( $payload, $idempotency );
		} catch ( Woo_Ozon_Error $e ) {
			$order->add_order_note( 'Ozon: ошибка создания заявки — ' . $e->getMessage() );

			return array(
				'ok'      => false,
				'message' => $e->getMessage(),
			);
		}

		$order_number = (string) ( $response['order_number'] ?? '' );
		$numbers      = array();

		foreach ( (array) ( $response['postings'] ?? array() ) as $created ) {
			if ( ! empty( $created['posting_number'] ) ) {
				$numbers[] = (string) $created['posting_number'];
			}
		}

		$order->update_meta_data( self::META_ORDER_NUMBER, $order_number );
		$order->update_meta_data( self::META_POSTING_NUMBER, (string) ( $numbers[0] ?? '' ) );
		$order->update_meta_data( self::META_POSTINGS, $numbers );
		$order->update_meta_data( self::META_STATUS, 'created' );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: номер заявки Ozon, 2: номера посылок */
				__( 'Ozon: shipment created. Order %1$s, parcels: %2$s.', 'sovetov-ozon-pickup-points' ),
				$order_number,
				implode( ', ', $numbers )
			)
		);

		return array(
			'ok'      => true,
			'message' => __( 'Shipment created.', 'sovetov-ozon-pickup-points' ),
		);
	}

	/**
	 * Телефон в формате, который принимает Ozon.
	 *
	 * @param string $phone Исходный номер.
	 */
	private static function normalize_phone( string $phone ): string {
		$digits = preg_replace( '/\D+/', '', $phone ) ?? '';

		if ( 11 === strlen( $digits ) && '8' === $digits[0] ) {
			$digits = '7' . substr( $digits, 1 );
		}

		if ( 10 === strlen( $digits ) ) {
			$digits = '7' . $digits;
		}

		return '+' . $digits;
	}

	/**
	 * Вес заказа в граммах.
	 *
	 * @param WC_Order $order Заказ.
	 * @param int      $fallback Вес по умолчанию.
	 */
	private static function order_weight_g( WC_Order $order, int $fallback ): int {
		$weight = 0.0;

		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$item_weight = (float) $product->get_weight();
			if ( $item_weight <= 0 ) {
				$item_weight = 0.3;
			}

			$weight += $item_weight * (int) $item->get_quantity();
		}

		$grams = (int) round( $weight * 1000 );

		return $grams > 0 ? $grams : $fallback;
	}

	/**
	 * Крон: опрашивает Ozon и переносит статус в заказ.
	 */
	public static function sync_statuses(): void {
		if ( ! Woo_Ozon_Api::is_configured() ) {
			return;
		}

		// Берём заказы, у которых есть номер посылки, и не смотрим на название статуса:
		// у каждого магазина свои статусы, а признак один — заявка создана.
		$orders = wc_get_orders(
			array(
				'limit'      => 50,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => self::META_POSTING_NUMBER,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		foreach ( $orders as $order ) {
			$numbers = (array) $order->get_meta( self::META_POSTINGS );

			if ( empty( $numbers ) ) {
				$single  = (string) $order->get_meta( self::META_POSTING_NUMBER );
				$numbers = '' !== $single ? array( $single ) : array();
			}

			if ( empty( $numbers ) ) {
				continue;
			}

			// Доставленные и отменённые не опрашиваем повторно.
			if ( in_array( (string) $order->get_meta( self::META_STATUS ), self::TERMINAL, true ) ) {
				continue;
			}

			try {
				$data = Woo_Ozon_Api::post( '/v1/posting/info', array( 'posting_numbers' => $numbers ) );
			} catch ( Woo_Ozon_Error $e ) {
				$order->add_order_note( 'Ozon: не удалось получить статус — ' . $e->getMessage() );
				continue;
			}

			$postings = isset( $data['postings'] ) && is_array( $data['postings'] ) ? $data['postings'] : array();
			if ( empty( $postings ) ) {
				continue;
			}

			$statuses = array();
			foreach ( $postings as $posting ) {
				if ( ! empty( $posting['status'] ) ) {
					$statuses[] = (string) $posting['status'];
				}
			}

			if ( empty( $statuses ) ) {
				continue;
			}

			// Заказ считается доставленным только когда доставлены все посылки.
			$all_terminal = ! array_diff( $statuses, self::TERMINAL );
			$raw          = $all_terminal
				? ( in_array( 'delivered', $statuses, true ) ? 'delivered' : $statuses[0] )
				: ( current( array_diff( $statuses, self::TERMINAL ) ) ? current( array_diff( $statuses, self::TERMINAL ) ) : $statuses[0] );

			$order->update_meta_data( self::META_STATUS, $raw );
			$order->save();

			$map    = self::status_map();
			$target = $map[ $raw ] ?? '';
			if ( '' === $target || $order->get_status() === str_replace( 'wc-', '', $target ) ) {
				continue;
			}

			$order->update_status(
				str_replace( 'wc-', '', $target ),
				sprintf(
					/* translators: %s — статус Ozon */
					__( 'Ozon: parcel status — %s.', 'sovetov-ozon-pickup-points' ),
					$raw
				)
			);
		}
	}

	/**
	 * Причины отмены с кэшем на час: список меняется редко.
	 *
	 * @return array<int, string>
	 */
	public static function cancel_reasons_cached(): array {
		$cached = get_transient( 'woo_ozon_cancel_reasons' );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$result = Woo_Ozon_Api::cancel_reasons();

		if ( empty( $result['ok'] ) ) {
			return array();
		}

		$reasons = array();
		$rows    = $result['data']['result'] ?? array();

		foreach ( (array) $rows as $row ) {
			$id   = (int) ( $row['id'] ?? $row['cancel_reason_id'] ?? 0 );
			$name = (string) ( $row['name'] ?? $row['cancel_reason'] ?? '' );

			if ( $id > 0 && '' !== $name ) {
				$reasons[ $id ] = $name;
			}
		}

		set_transient( 'woo_ozon_cancel_reasons', $reasons, HOUR_IN_SECONDS );

		return $reasons;
	}

	/**
	 * Отдаёт PDF этикетки в браузер.
	 */
	public static function handle_label(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sovetov-ozon-pickup-points' ) );
		}

		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;

		check_admin_referer( 'woo_ozon_label_' . $order_id );

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'Order not found.', 'sovetov-ozon-pickup-points' ) );
		}

		$numbers = (array) $order->get_meta( self::META_POSTINGS );

		if ( empty( $numbers ) ) {
			$single = (string) $order->get_meta( self::META_POSTING_NUMBER );

			if ( '' !== $single ) {
				$numbers = array( $single );
			}
		}

		if ( empty( $numbers ) ) {
			wp_die( esc_html__( 'This order has no Ozon parcels yet.', 'sovetov-ozon-pickup-points' ) );
		}

		$result = Woo_Ozon_Api::package_label( $numbers );

		if ( empty( $result['ok'] ) ) {
			wp_die( esc_html( (string) ( $result['message'] ?? __( 'Ozon did not return a label.', 'sovetov-ozon-pickup-points' ) ) ) );
		}

		$data    = (array) ( $result['data'] ?? array() );
		$content = (string) ( $data['result']['file_content'] ?? $data['file_content'] ?? '' );
		$url     = (string) ( $data['result']['file_url'] ?? $data['file_url'] ?? '' );

		if ( '' !== $url ) {
			wp_safe_redirect( esc_url_raw( $url ) );
			exit;
		}

		if ( '' === $content ) {
			wp_die( esc_html__( 'Ozon returned an empty label.', 'sovetov-ozon-pickup-points' ) );
		}

		$pdf = base64_decode( $content, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $pdf ) {
			wp_die( esc_html__( 'Ozon returned a broken label.', 'sovetov-ozon-pickup-points' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="ozon-label-' . (int) $order_id . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );

		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- бинарный PDF.
		exit;
	}

	/**
	 * Отменяет посылку в Ozon.
	 */
	public static function handle_cancel(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'sovetov-ozon-pickup-points' ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		check_admin_referer( 'woo_ozon_cancel_' . $order_id );

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'Order not found.', 'sovetov-ozon-pickup-points' ) );
		}

		$posting = isset( $_POST['posting_number'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['posting_number'] ) ) : '';
		$reason  = isset( $_POST['reason_id'] ) ? absint( wp_unslash( $_POST['reason_id'] ) ) : 0;
		$comment = isset( $_POST['comment'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['comment'] ) ) : '';

		if ( '' === $posting || $reason <= 0 ) {
			wp_safe_redirect( admin_url( 'post.php?post=' . $order_id . '&action=edit&woo_ozon=cancel-error' ) );
			exit;
		}

		$result = Woo_Ozon_Api::cancel_posting( $posting, $reason, $comment );

		$order->add_order_note(
			$result['ok']
				? sprintf(
					/* translators: %s — номер посылки */
					__( 'Ozon: parcel %s cancelled.', 'sovetov-ozon-pickup-points' ),
					$posting
				)
				: sprintf(
					/* translators: 1: номер посылки, 2: причина ошибки */
					__( 'Ozon: parcel %1$s was not cancelled — %2$s', 'sovetov-ozon-pickup-points' ),
					$posting,
					(string) ( $result['message'] ?? '' )
				)
		);

		wp_safe_redirect(
			admin_url(
				'post.php?post=' . $order_id . '&action=edit&woo_ozon=' . ( $result['ok'] ? 'cancelled' : 'cancel-error' )
			)
		);
		exit;
	}

}
