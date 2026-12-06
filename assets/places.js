/**
 * Редактор мест: перетаскивание позиций между коробками и перенос части
 * количества. После перетаскивания спрашиваем, сколько штук перенести.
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

	function bindList(list) {
		list.addEventListener('dragover', function (event) {
			event.preventDefault();
			event.dataTransfer.dropEffect = 'move';
		});

		list.addEventListener('drop', function (event) {
			event.preventDefault();

			var source = window.wooOzonDragged;

			if (!source) {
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
				return;
			}

			setQty(source, qty - move);

			var copy = source.cloneNode(true);
			copy.setAttribute('draggable', 'true');
			setQty(copy, move);
			bindRow(copy);
			list.appendChild(copy);
		});
	}

	function bindPlaces(root) {
		root.querySelectorAll('.woo-ozon-items').forEach(bindList);
		root.querySelectorAll('.woo-ozon-item').forEach(bindRow);
	}

	function serialize(root) {
		var places = [];

		root.querySelectorAll('.woo-ozon-place').forEach(function (place) {
			// Карточка «Не разложено» не сохраняется: её содержимое остаётся за бортом.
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

	document.addEventListener('DOMContentLoaded', function () {
		var root = document.getElementById('woo-ozon-places');
		var form = document.getElementById('woo-ozon-places-form');

		if (!root || !form) {
			return;
		}

		bindPlaces(root);

		root.addEventListener('click', function (event) {
			if (event.target.classList.contains('woo-ozon-place-remove')) {
				var card = event.target.closest('.woo-ozon-place');

				if (card) {
					card.remove();
				}
			}
		});

		form.addEventListener('submit', function () {
			document.getElementById('woo-ozon-places-json').value = JSON.stringify(serialize(root));
		});
	});
}());
