/* global crobuddyOfferEditor, jQuery, wp */
(() => {
	'use strict';

	const editor = document.querySelector('[data-offer-editor]');
	const form = document.querySelector('#crobuddy-section-settings');
	if (!editor || !form) return;

	const { __, sprintf } = wp.i18n;
	const t = text => __(text, 'cro-buddy');
	const canvas = editor.querySelector('[data-offer-canvas]');
	const discard = form.querySelector('[data-offer-discard]');
	const toggle = form.querySelector('#crobuddy-offer-enabled');
	const basket = editor.querySelector('#crobuddy-preview-basket');
	const keys = ['offer_placement', 'offer_source', 'offer_fallback', 'upsell_product_id', 'downsell_product_id',
		'upsell_discount', 'downsell_discount', 'upsell_countdown', 'downsell_countdown'];
	const field = key => form.elements.namedItem('crobuddy_settings[' + key + ']');
	const read = () => Object.fromEntries(keys.map(key => [key, field(key).value]));
	const saved = read();
	const productDetails = new Map();
	const expiries = new Map();
	let version = 'draft';
	let step = 'upsell';
	let decision = '';
	let request;
	let clock;
	let revision = 0;

	function element(tag, text, className) {
		const node = document.createElement(tag);
		if (text) node.textContent = text;
		if (className) node.className = className;
		return node;
	}

	function action(text, handler, primary = false) {
		const button = element('button', text, primary ? 'button button-primary' : 'button');
		button.type = 'button';
		button.addEventListener('click', handler);
		return button;
	}

	function place(config) {
		const placements = {
			pre_checkout: [t('Before checkout'), t('One optional step before WooCommerce checkout.')],
			mini_cart: [t('Mini-cart'), t('The shopper has just added an item to their bag.')],
			cart_inline: [t('Cart page'), t('The shopper is reviewing their cart.')],
			checkout_inline: [t('Checkout page'), t('The offer appears before the shopper places their order.')],
			post_purchase: [t('After purchase'), t('The original order is paid. Accepting starts a separate checkout.')],
		};
		return placements[config.offer_placement] || placements.pre_checkout;
	}

	function productCard(surface, product, config, signature) {
		const card = element('section', '', 'crobuddy-offer-studio-product');
		card.append(element('h4', step === 'upsell' ? t('Complete your set') : t('Try this alternative')));
		const row = element('div', '', 'crobuddy-offer-studio-product-row');
		const image = element('img');
		image.src = product.image;
		image.alt = '';
		const item = element('div');
		item.append(element('strong', product.name), element('small', product.sku));
		const price = element('div', '', 'crobuddy-offer-studio-price');
		if (product.original) price.append(element('del', product.original));
		price.append(element('strong', product.price));
		row.append(image, item, price);
		card.append(row);
		if (product.reason) card.append(element('p', product.reason, 'description'));

		const controls = element('div', '', 'crobuddy-offer-actions');
		const accept = action(config.offer_placement === 'post_purchase'
			? t('Continue to separate checkout')
			: sprintf(t('Add for %s'), product.price), () => {
			decision = config.offer_placement === 'post_purchase'
				? t('Separate checkout contains only the accepted offer.')
				: t('The accepted offer is added to the existing basket.');
			render(true);
		}, true);
		controls.append(accept, action(t('No thanks'), () => {
			if (step === 'upsell' && validDownsell(config) && String(product.id) !== config.downsell_product_id) step = 'downsell';
			else decision = config.offer_placement === 'post_purchase'
				? t('The shopper stays on their original receipt.')
				: t('The shopper continues with their original basket.');
			render(true);
		}));
		const minutes = Math.min(1440, Math.max(0, Number(config[step + '_countdown']) || 0));
		if (minutes) {
			const timer = element('p', '', 'crobuddy-offer-studio-timer');
			timer.setAttribute('role', 'timer');
			timer.setAttribute('aria-live', 'off');
			const key = JSON.stringify([config.offer_placement, step, signature, minutes]);
			if (!expiries.has(key)) expiries.set(key, Date.now() + minutes * 60000);
			const update = () => {
				const seconds = Math.max(0, Math.ceil((expiries.get(key) - Date.now()) / 1000));
				timer.textContent = seconds ? sprintf(t('%s left in offer window'), Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')) : t('Offer window ended');
				accept.disabled = !seconds;
			};
			update();
			clock = setInterval(update, 1000);
			card.append(timer);
		}
		card.append(controls);
		surface.append(card);
	}

	function validDownsell(config) {
		return config.downsell_product_id;
	}

	async function render(focus = false) {
		request?.abort();
		clearInterval(clock);
		const current = ++revision;
		const draft = read();
		const config = version === 'saved' ? saved : draft;
		const automatic = config.offer_source !== 'manual' && ['cart_inline', 'mini_cart'].includes(config.offer_placement);
		editor.querySelector('[data-offer-basket-row]').hidden = !automatic;
		discard.disabled = keys.every(key => saved[key] === draft[key]);
		for (const control of editor.querySelectorAll('[data-offer-version]')) {
			control.setAttribute('aria-pressed', String(control.dataset.offerVersion === version));
		}
		for (const control of editor.querySelectorAll('[data-offer-step]')) {
			control.setAttribute('aria-pressed', String(control.dataset.offerStep === step));
		}

		const [title, context] = place(config);
		const surface = element('div', '', 'crobuddy-offer-studio-store');
		surface.dataset.placement = config.offer_placement;
		const heading = element('h4', title);
		heading.tabIndex = -1;
		const browser = element('div', '', 'browser-strip');
		for (let dot = 0; dot < 3; dot++) browser.append(element('i'));
		browser.append(element('span', crobuddyOfferEditor.hostname));
		const brand = element('div', '', 'shop-brand');
		brand.append(element('b', crobuddyOfferEditor.store));
		surface.append(browser, brand, heading, element('p', context, 'crobuddy-offer-studio-context'));
		if (!toggle.checked) surface.append(element('p', t('Offers are off. This preview shows the configured placement.'), 'description'));
		canvas.replaceChildren(surface);
		if (focus) heading.focus({ preventScroll: true });
		if (decision) {
			surface.append(element('p', decision), action(t('Restart preview'), () => {
				decision = '';
				step = 'upsell';
				render(true);
			}));
			return;
		}

		const id = config[step + '_product_id'];
		if (automatic && step === 'upsell' && !basket.value) {
			surface.append(element('p', t('Choose a sample item to see what this basket would be offered.')));
			return;
		}
		if ((!id && !(automatic && step === 'upsell')) || (step === 'downsell' && !validDownsell(config))) {
			surface.append(element('p', step === 'upsell' ? t('Select an upsell product to preview it.') : t('Choose a different product for the optional downsell.')));
			return;
		}
		const discount = Math.min(100, Math.max(0, Number(config[step + '_discount']) || 0));
		const matching = automatic && step === 'upsell' ? {
			source: config.offer_source, placement: config.offer_placement, fallback: config.offer_fallback, basket: basket.value,
		} : {};
		const signature = JSON.stringify([id, discount, matching]);
		let product = productDetails.get(signature);
		if (!product) {
			const loading = element('p', t('Loading catalog preview…'));
			surface.append(loading);
			request = new AbortController();
			try {
				const response = await fetch(crobuddyOfferEditor.url, {
					method: 'POST',
					credentials: 'same-origin',
					signal: request.signal,
					body: new URLSearchParams({
						action: 'crobuddy_offer_editor_product',
						nonce: crobuddyOfferEditor.nonce,
						product: id,
						discount,
						...matching,
					}),
				});
				const result = await response.json();
				if (current !== revision) return;
				if (!response.ok || !result.success) {
					loading.textContent = result.data?.message || t('Could not load this product. Try selecting it again.');
					return;
				}
				product = result.data;
				productDetails.set(signature, product);
				loading.remove();
			} catch (error) {
				if (current === revision) loading.textContent = t('Could not load this product. Try selecting it again.');
				return;
			}
		}
		if (product.no_match) {
			surface.append(element('p', t('No offer shown. This basket has no eligible match.')));
			return;
		}
		productCard(surface, product, config, signature);
	}

	editor.addEventListener('click', event => {
		const control = event.target.closest('[data-offer-version], [data-offer-step]');
		if (!control) return;
		version = control.dataset.offerVersion || version;
		step = control.dataset.offerStep || step;
		decision = '';
		render();
	});
	const edited = () => {
		version = 'draft';
		decision = '';
		render();
	};
	form.addEventListener('input', event => {
		if (keys.some(key => event.target === field(key))) edited();
	});
	form.addEventListener('change', event => {
		if (event.target === toggle) render();
	});
	toggle.addEventListener('crobuddy-offer-toggle-settled', () => render());
	jQuery(field('upsell_product_id')).add(field('downsell_product_id')).on('change', edited);
	basket.addEventListener('change', () => {
		decision = '';
		step = 'upsell';
		render();
	});
	discard.hidden = false;
	discard.addEventListener('click', () => {
		for (const key of keys) {
			const control = field(key);
			control.value = saved[key];
			if (control.classList.contains('wc-product-search')) jQuery(control).trigger('change.select2');
		}
		form.dispatchEvent(new Event('crobuddy-edits-discarded'));
		version = 'draft';
		step = 'upsell';
		decision = '';
		render();
	});
	render();
})();
