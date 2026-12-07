/**
 * Редактор мест: перетаскивание позиций между коробками и перенос части
 * количества. Сохранение — через fetch с FormData, без вложенной формы:
 * страница заказа в HPOS сама обёрнута в форму, и вложенная не отправляется.
 */
(function () {
	'use strict';

	function qtyOf(row) {
		return parseInt(row.dataset.qty || '1', 10) || 1;
	}

	function setQty(row, qty) {
		row.dataset.qty = String(qty);

		var badge = row.querySelector('.woo-ozon-item-qty');

		if (badge) {
			badge.textContent = '×' + qty;
		}
	}

	function bindRow(row) {
		row.addEventListener('dragstart', function (event) {
			event.dataTransfer.setData('text/plain', '');
			event.dataTransfer.effectAllowed = 'move';
			window.wooOzonDragged = row;
			row.classList.add('is-dragging');
		});

		row.addEventListener('dragend', function () {
			row.classList.remove('is-dragging');
			window.wooOzonDragged = null;
		});
	}

	/** Зона приёма — вся карточка места, а не только список внутри неё. */
	function bindCard(card) {
		var list = card.querySelector('.woo-ozon-items');

		if (!list) {
			return;
		}

		card.addEventListener('dragover', function (event) {
			event.preventDefault();
			event.dataTransfer.dropEffect = 'move';
			card.classList.add('is-drop');
		});

		card.addEventListener('dragleave', function (event) {
			if (!card.contains(event.relatedTarget)) {
				card.classList.remove('is-drop');
			}
		});

		card.addEventListener('drop', function (event) {
			event.preventDefault();
			card.classList.remove('is-drop');

			var source = window.wooOzonDragged;

			if (!source || card.contains(source)) {
				return;
			}

			var qty = qtyOf(source);
			var move = qty;

			if (qty > 1) {
				var answer = window.prompt('Сколько штук перенести? (1–' + qty + ')', String(qty));
				move = parseInt(answer || '0', 10);

				if (!move || move < 1 || move > qty) {
					return;
				}
			}

			if (move === qty) {
				list.appendChild(source);
			} else {
				setQty(source, qty - move);

				var copy = source.cloneNode(true);
				copy.setAttribute('draggable', 'true');
				setQty(copy, move);
				bindRow(copy);
				list.appendChild(copy);
			}

			refreshBadges();
		});
	}

	/** Счётчик в карточке «Не разложено». */
	function refreshBadges() {
		var free = document.querySelector('.woo-ozon-place[data-place="unplaced"]');

		if (!free) {
			return;
		}

		var badge = free.querySelector('.woo-ozon-badge');
		var count = free.querySelectorAll('.woo-ozon-item').length;

		if (badge) {
			badge.textContent = String(count);
			badge.classList.toggle('is-zero', count === 0);
		}

		var empty = free.querySelector('.woo-ozon-empty');

		if (count === 0 && !empty) {
			var li = document.createElement('li');
			li.className = 'woo-ozon-empty';
			li.textContent = 'Всё разложено. Перетащите сюда товар, чтобы убрать его из места.';
			free.querySelector('.woo-ozon-items').appendChild(li);
		}

		if (count > 0 && empty) {
			empty.remove();
		}
	}

	function bindPlaces(root) {
		root.querySelectorAll('.woo-ozon-place').forEach(bindCard);
		root.querySelectorAll('.woo-ozon-item').forEach(bindRow);
	}

	/** Собирает места из разметки. Карточка «Не разложено» не сохраняется. */
	function serialize(root) {
		var places = [];

		root.querySelectorAll('.woo-ozon-place').forEach(function (place) {
			if (place.dataset.place === 'unplaced') {
				return;
			}

			var items = [];

			place.querySelectorAll('.woo-ozon-item').forEach(function (row) {
				items.push({
					name: row.dataset.name || '',
					product_id: parseInt(row.dataset.product || '0', 10) || 0,
					variation_id: parseInt(row.dataset.variation || '0', 10) || 0,
					weight_g: parseInt(row.dataset.weight || '0', 10) || 0,
					qty: qtyOf(row)
				});
			});

			if (!items.length) {
				return;
			}

			places.push({
				length: parseInt(place.querySelector('.woo-ozon-l').value || '0', 10) || 0,
				width: parseInt(place.querySelector('.woo-ozon-w').value || '0', 10) || 0,
				height: parseInt(place.querySelector('.woo-ozon-h').value || '0', 10) || 0,
				items: items
			});
		});

		return places;
	}

	function send(container, extra) {
		var body = new FormData();
		body.append('action', 'woo_ozon_places_save');
		body.append('order_id', container.dataset.order);
		body.append('_wpnonce', container.dataset.nonce);

		Object.keys(extra || {}).forEach(function (key) {
			body.append(key, extra[key]);
		});

		var buttons = container.querySelectorAll('button');

		buttons.forEach(function (button) {
			button.disabled = true;
		});

		return fetch(container.dataset.endpoint, {
			method: 'POST',
			body: body,
			credentials: 'same-origin'
		}).then(function (response) {
			if (!response.ok) {
				throw new Error('HTTP ' + response.status);
			}

			window.location.href = container.dataset.redirect;
		}).catch(function (error) {
			buttons.forEach(function (button) {
				button.disabled = false;
			});
			window.alert('Не удалось сохранить места: ' + error.message);
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		var container = document.getElementById('woo-ozon-places-form');
		var root = document.getElementById('woo-ozon-places');

		if (!container || !root) {
			return;
		}

		bindPlaces(root);

		root.addEventListener('click', function (event) {
			if (event.target.classList.contains('woo-ozon-place-remove')) {
				var card = event.target.closest('.woo-ozon-place');

				if (card) {
					card.remove();
					refreshBadges();
				}
			}
		});

		var save = document.getElementById('woo-ozon-places-save');
		var repack = document.getElementById('woo-ozon-places-repack');

		if (save) {
			save.addEventListener('click', function () {
				send(container, { places_json: JSON.stringify(serialize(root)) });
			});
		}

		if (repack) {
			repack.addEventListener('click', function () {
				send(container, { repack: '1' });
			});
		}
	});
}());
