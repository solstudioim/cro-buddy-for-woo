(() => {
	'use strict';
	const testTypes = document.querySelector('[data-crobuddy-test-types]');
	if (testTypes) {
		const links = [...testTypes.querySelectorAll('[data-crobuddy-test-type]')];
		const panels = [...document.querySelectorAll('[data-crobuddy-test-panel]')];
		const reports = document.querySelectorAll('[data-crobuddy-campaign-results-link]');

		function selectType(type) {
			for (const panel of panels) panel.hidden = panel.dataset.crobuddyTestPanel !== type;
			for (const link of links) {
				if (link.dataset.crobuddyTestType === type) link.setAttribute('aria-current', 'page');
				else link.removeAttribute('aria-current');
			}
			for (const report of reports) {
				const url = new URL(report.href);
				url.searchParams.set('test_type', type);
				report.href = url.href;
			}
		}

		for (const link of links) {
			link.addEventListener('click', (event) => {
				if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey ||
					event.shiftKey || event.altKey) return;
				if (link.href !== window.location.href) {
					try {
						window.history.pushState(null, '', link.href);
					} catch {
						return; // Keep the ordinary link usable if history is unavailable.
					}
				}
				event.preventDefault();
				selectType(link.dataset.crobuddyTestType);
			});
		}
		window.addEventListener('popstate', () => {
			const type = new URL(window.location.href).searchParams.get('test_type');
			selectType(links.some(link => link.dataset.crobuddyTestType === type) ? type : 'landing');
		});
	}

	const form = document.querySelector('[data-crobuddy-campaign-editor]');
	if (!form) return;
	const fields = form.elements;
	const inline = form.querySelector('[data-crobuddy-inline-funnel]');
	const preview = form.querySelector('[data-crobuddy-shared-product]');

	function update() {
		const choice = fields.shared_funnel.value;
		const creating = choice === 'new';
		inline.hidden = !creating;
		fields.shared_product.disabled = fields.shared_quantity.disabled = !creating;
		fields.shared_product.required = fields.shared_quantity.required = creating;

		let name = '';
		let quantity = '';
		if (creating && fields.shared_product.value) {
			name = fields.shared_product.selectedOptions[0]?.textContent || '';
			quantity = fields.shared_quantity.value;
		} else if (choice && !creating) {
			const { productName, quantity: count } = fields.shared_funnel.selectedOptions[0].dataset;
			name = productName;
			quantity = count;
		} else if (!choice) {
			const a = fields.page_a.selectedOptions[0]?.dataset;
			const b = fields.page_b.selectedOptions[0]?.dataset;
			if (a?.productId && a.productId === b?.productId && a.quantity === b.quantity) {
				name = a.productName;
				quantity = a.quantity;
			}
		}

		const text = name && quantity ? `${name} · ${preview.dataset.quantityLabel} ${quantity}` : preview.dataset.empty;
		if (preview.textContent !== text) preview.textContent = text;
	}

	form.addEventListener('input', update);
	form.addEventListener('change', update);
	// WooCommerce's SelectWoo control dispatches a jQuery change event.
	if (window.jQuery) window.jQuery(fields.shared_product).on('change', update);
	update();
})();
