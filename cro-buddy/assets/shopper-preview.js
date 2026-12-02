(() => {
	'use strict';
	const root = document.querySelector('[data-crobuddy-preview]');
	if (!root) return;
	const { __, _n, sprintf } = window.wp.i18n;
	const t = (message) => __(message, 'cro-buddy');
	const data = JSON.parse(root.dataset.crobuddyPreview);
	const f = { ...data.features };
	const products = data.products;
	const money = new Intl.NumberFormat(data.locale, { style: 'currency', currency: data.currency });
	const surface = root.querySelector('[data-preview-surface]');
	for (const [slug, color] of Object.entries(data.palette || {})) {
		if (color) surface.style.setProperty('--wp--preset--color--' + slug, color);
	}
	const navigation = root.querySelector('[data-preview-navigation]');
	const status = root.querySelector('[data-preview-status]');
	const cart = new Map();
	const saved = new Set();
	let screen = data.section === 'products' ? 'product' : data.section === 'checkout' ? 'cart' : data.section === 'checkout-addons' ? 'checkout' : 'browse';
	const sampleProduct = { id: 'sample', name: t('Sample product'), price: 24, priceText: money.format(24), stock: null };
	let product = products[0] || (data.section === 'products' ? sampleProduct : undefined);
	const starter = screen === 'checkout'
		? products.find(item => !data.addons.some(addon => addon.id === item.id)) || sampleProduct
		: products[0];
	if (['cart', 'checkout'].includes(screen) && starter) cart.set(starter.id, { ...starter, qty: 1 });
	let phone = data.section === 'products' && Boolean(f.sticky_cart);
	let selectedCategory = '';
	let search = '';
	let step = 'upsell';
	let receipt = false;
	let couponCopied = false;
	let purchaseDismissed = false;

	function node(tag, value) {
		const element = document.createElement(tag);
		if (value !== undefined) element.textContent = value;
		return element;
	}

	function button(label, action, key = '') {
		const element = node('button', label);
		element.type = 'button';
		element.className = 'button';
		element.dataset.previewKey = key;
		element.addEventListener('click', () => {
			action();
			root.querySelectorAll('[data-preview-key]').forEach(candidate => {
				if (key && candidate.dataset.previewKey === key) candidate.focus({ preventScroll: true });
			});
		});
		return element;
	}

	function go(destination) {
		screen = destination;
		render();
		const heading = surface.querySelector('h4');
		if (heading) {
			heading.tabIndex = -1;
			heading.focus({ preventScroll: true });
		}
	}

	function card(item, showImage = true) {
		const article = node('article');
		article.className = 'crobuddy-shopper-card';
		if (showImage && item.image) {
			const image = node('img');
			image.src = item.image;
			image.alt = '';
			image.loading = 'lazy';
			article.append(image);
		}
		article.append(node('strong', item.name), node('p', item.priceText || money.format(item.price)));
		return article;
	}

	function offer(target) {
		const available = f.offer_funnel && data.offers[step];
		if (!available || cart.has(available.id)) return;
		const wrapper = node('section');
		wrapper.className = 'crobuddy-shopper-offer';
		wrapper.append(node('h5', step === 'upsell' ? t('Optional offer') : t('Alternative offer')), card(available, false));
		wrapper.append(
			button(t('Add this offer'), () => {
				cart.set(available.id, { ...available, qty: 1 });
				step = 'resolved';
				status.textContent = t('Offer added to the preview basket.');
				if (receipt || screen === 'before') {
					go('checkout');
				} else render();
			}, 'offer-accept'),
			button(t('No thanks'), () => {
				step = step === 'upsell' && data.offers.downsell ? 'downsell' : 'resolved';
				if (step === 'resolved' && f.offer_placement === 'pre_checkout') go('checkout');
				else render();
			}, 'offer-decline')
		);
		target.append(wrapper);
	}

	function browse() {
		const controls = node('div');
		controls.className = 'crobuddy-shopper-controls';
		const listing = node('div');
		listing.className = 'crobuddy-shopper-products';
		const update = () => {
			const query = search.toLocaleLowerCase().trim();
			const matches = products.filter(item => (!selectedCategory || item.categories.includes(selectedCategory)) &&
				(!query || (item.name + ' ' + item.sku).toLocaleLowerCase().includes(query)));
			listing.replaceChildren();
			matches.forEach(item => {
				const article = card(item);
				article.append(button(t('View product'), () => {
					product = item;
					go('product');
				}, 'view-' + item.id));
				listing.append(article);
			});
			if (!matches.length) listing.append(node('p', t('No matching products in the preview sample.')));
		};
		if (f.instant_search) {
			const label = node('label', t('Search name or SKU'));
			const input = node('input');
			input.type = 'search';
			input.value = search;
			input.addEventListener('input', () => { search = input.value; update(); });
			label.append(input);
			controls.append(label);
		}
		if (f.category_navigation) {
			const label = node('label', t('Category'));
			const select = node('select');
			['', ...new Set(products.flatMap(item => item.categories))].forEach(category => {
				const option = node('option', category || t('All categories'));
				option.value = category;
				select.append(option);
			});
			select.value = selectedCategory;
			select.addEventListener('change', () => { selectedCategory = select.value; update(); });
			label.append(select);
			controls.append(label);
		}
		surface.append(node('h4', t('Shop')), controls, listing);
		update();
	}

	function productView() {
		if (!product) { surface.append(node('p', t('Publish a purchasable simple product to preview the product page.'))); return; }
		const article = card(product);
		const productHeading = node('h4', t('Product'));
		productHeading.id = 'crobuddy-preview-product';
		surface.append(productHeading, article);
		if (f.sale_percentage && (product.savings > 0 || data.section === 'products')) {
			const badge = node('span', sprintf(t('Save %d%%'), product.savings || 25));
			badge.className = 'crobuddy-discount-badge';
			article.insertBefore(badge, article.querySelector('strong'));
			if (!product.savings) {
				article.append(node('p', t('Example badge. Shoppers see it only on eligible sale products.')));
			}
		}
		if (f.product_guidance) {
			const guidance = node('section');
			guidance.className = 'crobuddy-buy-box';
			if (product.rating) {
				const rating = node('div');
				rating.className = 'crobuddy-review-summary';
				const stars = node('span', '★★★★★');
				stars.setAttribute('aria-hidden', 'true');
				rating.append(stars, node('strong', product.rating + '/5'),
					node('span', '· ' + sprintf(_n('%d review', '%d reviews', product.reviews, 'cro-buddy'), product.reviews)));
				guidance.append(rating);
			}
			if (product.stock !== null && product.stock > 0 && product.stock <= f.stock_threshold) {
				const stock = node('p', '● ' + sprintf(_n('Only %d item left in stock', 'Only %d items left in stock', product.stock, 'cro-buddy'), product.stock));
				stock.className = 'crobuddy-stock';
				guidance.append(stock);
			}
			if (product.saleEnd) {
				const expiry = node('p', sprintf(t('Scheduled sale ends %s'), product.saleEnd));
				expiry.className = 'crobuddy-countdown';
				guidance.append(expiry);
			}
			const reassurance = node('ul');
			reassurance.className = 'crobuddy-reassurance';
			reassurance.setAttribute('aria-label', t('Purchase information'));
			for (const copy of [f.reassurance_one, f.reassurance_two, f.reassurance_three].filter(Boolean)) {
				reassurance.append(node('li', copy));
			}
			if (reassurance.children.length) guidance.append(reassurance);
			article.append(guidance);
		}
		const buy = () => {
			cart.set(product.id, { ...product, qty: (cart.get(product.id)?.qty || 0) + 1 });
			status.textContent = t('Added to the preview basket.');
			go(f.offer_funnel && f.offer_placement === 'mini_cart' ? 'mini' : 'cart');
		};
		article.append(button(t('Add to cart'), buy, 'buy'));
		if (phone && f.sticky_cart) {
			const bar = node('div');
			bar.className = 'crobuddy-shopper-sticky';
			bar.append(node('strong', product.priceText), button(t('Add to cart · Phone bar'), buy, 'sticky-buy'));
			surface.append(bar);
		}
		if (f.wishlist) article.append(button(saved.has(product.id) ? t('Remove from wishlist') : t('Save to wishlist'), () => {
			if (saved.has(product.id)) saved.delete(product.id); else saved.add(product.id);
			render();
		}, 'wishlist-toggle'));
	}

	function basket() {
		surface.append(node('h4', screen === 'checkout' ? t('Checkout') : screen === 'mini' ? t('Mini-cart') : t('Cart')));
		let subtotal = 0;
		for (const [id, item] of cart) {
			subtotal += item.price * item.qty;
			const row = node('p', item.qty + ' × ' + item.name + ' · ' + money.format(item.price * item.qty) + ' ');
			row.append(button(t('Remove'), () => {
				cart.delete(id);
				if (!cart.size) step = 'upsell';
				render();
			}, 'remove-' + id));
			surface.append(row);
		}
		if (!cart.size) { surface.append(node('p', t('Your preview basket is empty.'))); return; }
		surface.append(node('p', sprintf(t('Merchandise subtotal %s'), money.format(subtotal))));
		if (f.free_shipping_threshold > 0 && !receipt) {
			const progress = node('progress');
			progress.max = f.free_shipping_threshold;
			progress.value = Math.min(subtotal, progress.max);
			progress.setAttribute('aria-label', t('Configured free-delivery threshold'));
			surface.append(progress, node('p', sprintf(t('%s to the configured threshold'), money.format(Math.max(0, progress.max - subtotal)))));
		}
		if (screen === 'cart' && f.checkout_trust) surface.append(node('p', t('Ready for checkout? Review delivery and store policies.')));
		if ((screen === 'cart' && f.offer_placement === 'cart_inline') || (screen === 'mini' && f.offer_placement === 'mini_cart') ||
			(screen === 'checkout' && data.section !== 'checkout-addons' && f.offer_placement === 'checkout_inline')) offer(surface);
		if (screen !== 'checkout') {
			surface.append(button(t('Continue to checkout'), () => go(f.offer_funnel && f.offer_placement === 'pre_checkout' && data.offers[step] && !cart.has(data.offers[step].id) ? 'before' : 'checkout'), 'continue'));
			return;
		}
		const label = node('label', f.checkout_labels ? t('Email address (required)') : t('Email address'));
		const field = node('input');
		field.type = 'email';
		field.disabled = true;
		label.append(field);
		surface.append(label);
		if (data.section === 'checkout-addons' && !data.addons.length) {
			surface.append(node('p', t('Enable and save an eligible checkout add-on to see it here.')));
		}
		data.addons.forEach(item => {
			if (cart.has(item.id)) return;
			const row = card(item);
			if (item.discount) {
				const badge = node('span', sprintf(t('Save %d%%'), item.discount));
				badge.className = 'crobuddy-discount-badge';
				row.append(badge);
			}
			if (item.description) row.append(node('p', item.description));
			row.append(button(t('Add checkout add-on'), () => {
				cart.set(item.id, { ...item, qty: 1 });
				render();
			}, 'addon-' + item.id));
			surface.append(row);
		});
		const action = button(t('Place sample order'), () => {
			const first = !receipt;
			receipt = true;
			cart.clear();
			step = first && f.offer_placement === 'post_purchase' ? 'upsell' : 'resolved';
			go('receipt');
		}, 'place-sample');
		const actions = node('div');
		if (phone && f.mobile_sticky_checkout) actions.className = 'crobuddy-shopper-sticky';
		actions.append(action);
		surface.append(actions);
	}

	function render() {
		navigation.replaceChildren();
		navigation.className = 'crobuddy-shopper-controls';
		const destinations = [['browse', t('Browse')], ['product', t('Product')], ['cart', t('Cart')]];
		if (data.section === 'checkout-addons') destinations.push(['checkout', t('Checkout')]);
		if (f.offer_funnel && f.offer_placement === 'mini_cart') destinations.push(['mini', t('Mini-cart')]);
		if (f.wishlist) destinations.push(['wishlist', sprintf(t('Wishlist (%d)'), saved.size)]);
		destinations.forEach(([key, label]) => {
			const control = button(label, () => go(key), 'nav-' + key);
			control.setAttribute('aria-pressed', String(screen === key));
			navigation.append(control);
		});
		navigation.append(button(phone ? t('Desktop view') : t('Phone view'), () => { phone = !phone; render(); }, 'device'));

		surface.replaceChildren();
		surface.classList.toggle('is-phone', phone);
		const content = root.querySelector('[data-preview-checkout-content]');
		if (content) content.hidden = screen !== 'checkout';
		if (f.promo_enabled && !['checkout', 'receipt', 'before'].includes(screen)) {
			const promotion = node('div', f.promo_text);
			promotion.className = 'crobuddy-shopper-promo';
			if (/^#[a-f0-9]{6}$/i.test(f.promo_background)) {
				promotion.style.backgroundColor = f.promo_background;
				const rgb = f.promo_background.slice(1).match(/.{2}/g).map(value => parseInt(value, 16));
				promotion.style.color = 0.299 * rgb[0] + 0.587 * rgb[1] + 0.114 * rgb[2] > 145 ? '#211637' : '#fff';
			}
			if (f.promo_code) promotion.append(button(couponCopied ? t('Coupon copied') : f.promo_code, async () => {
				try { await navigator.clipboard.writeText(f.promo_code); couponCopied = true; render(); }
				catch (error) { status.textContent = f.promo_code; }
			}, 'coupon'));
			surface.append(promotion);
		}
		if (screen === 'browse') browse();
		else if (screen === 'product') productView();
		else if (screen === 'wishlist') {
			surface.append(node('h4', t('Wishlist')));
			for (const item of products.filter(item => saved.has(item.id))) {
				const article = card(item);
				article.append(button(t('Remove from wishlist'), () => { saved.delete(item.id); render(); }, 'saved-' + item.id));
				surface.append(article);
			}
			if (!saved.size) surface.append(node('p', t('Your preview wishlist is empty.')));
		} else if (screen === 'before') {
			surface.append(node('h4', t('Before checkout')));
			offer(surface);
			surface.append(button(t('Continue to checkout'), () => go('checkout'), 'skip'));
		} else if (screen === 'receipt') {
			surface.append(node('h4', t('Sample order received')));
			if (f.post_purchase_account) surface.append(node('p', t('Create an account to save your details for next time.')));
			if (f.offer_placement === 'post_purchase') offer(surface);
		} else basket();
		if (f.recent_sales && !purchaseDismissed && product && ['browse', 'product', 'wishlist'].includes(screen)) {
			const notice = node('aside');
			notice.className = 'crobuddy-social-proof is-visible';
			notice.setAttribute('aria-label', t('Sample recent purchase notice'));
			const thumbnail = node('img');
			thumbnail.src = product.image;
			thumbnail.alt = '';
			const body = node('div');
			const description = node('p');
			const buyer = f.social_proof_show_names ? t('Alex') : t('A shopper');
			const text = sprintf(t('%1$s purchased %2$s'), '{buyer}', '{product}');
			for (const part of text.split(/(\{buyer\}|\{product\})/)) {
				if (part === '{buyer}') description.append(node('strong', buyer));
				else if (part === '{product}') {
					const link = node('a', product.name);
					link.href = '#crobuddy-preview-product';
					link.addEventListener('click', event => { event.preventDefault(); go('product'); });
					description.append(link);
				} else description.append(document.createTextNode(part));
			}
			body.append(node('span', t('Recent purchase')), description, node('small', t('2 hours ago · Sample purchase')));
			const dismiss = button('×', () => {
				purchaseDismissed = true;
				notice.remove();
				status.textContent = t('Sample purchase notice dismissed.');
			});
			dismiss.className = '';
			dismiss.setAttribute('aria-label', t('Dismiss recent purchase notice'));
			notice.append(thumbnail, body, dismiss);
			surface.append(notice);
		}
		if (f.footer_policies && !['checkout', 'before'].includes(screen)) {
			const footer = node('div');
			footer.className = 'crobuddy-shopper-controls';
			for (const [name, url] of Object.entries(data.policies)) {
				const link = node('a', name);
				link.href = url;
				link.target = '_blank';
				link.rel = 'noopener';
				footer.append(link);
			}
			surface.append(footer);
		}
	}
	const settingsForm = data.section && data.section !== 'checkout-addons' && document.querySelector('#crobuddy-section-settings');
	if (settingsForm) {
		const sync = (event) => {
			for (const key of Object.keys(f)) {
				const input = settingsForm.elements.namedItem('crobuddy_settings[' + key + ']');
				if (!input) continue;
				const value = input.type === 'checkbox' ? input.checked : input.value;
				if (key === 'promo_code' && value !== f[key]) couponCopied = false;
				if (key === 'recent_sales' && value !== f[key]) purchaseDismissed = false;
				f[key] = value;
			}
			if (data.section === 'products' && event.target.name === 'crobuddy_settings[sticky_cart]' && f.sticky_cart) {
				phone = true;
				screen = 'product';
			}
			if (data.section === 'products' && event.target.name === 'crobuddy_settings[sale_percentage]') {
				screen = 'product';
			}
			if (screen === 'wishlist' && !f.wishlist) screen = 'browse';
			render();
		};
		settingsForm.addEventListener('input', sync);
		settingsForm.addEventListener('change', sync);
		settingsForm.addEventListener('crobuddy-color-changed', sync);
	}
	render();
})();
