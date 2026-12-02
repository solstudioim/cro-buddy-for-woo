/* global jQuery */
(function () {
	'use strict';
	const navigationSearch = document.getElementById('crobuddy-workspace-search');
	if (navigationSearch) {
		navigationSearch.hidden = false;
		const groups = document.querySelectorAll('.crobuddy-nav-group');
		navigationSearch.addEventListener('input', () => {
			const query = navigationSearch.value.trim().toLocaleLowerCase();
			for (const group of groups) {
				const links = Array.from(group.querySelectorAll('a'));
				for (const link of links) link.hidden = !link.textContent.trim().toLocaleLowerCase().includes(query);
				group.hidden = links.every(link => link.hidden);
			}
		});
	}

	// Warn on unsaved edits in either independently saved form. Offer enable/disable
	// has its own immediate-save feedback and is intentionally excluded.
	const forms = document.querySelectorAll('#crobuddy-section-settings, #crobuddy-checkout-settings');
	const dirty = new Set();
	for (const form of forms) {
		form.addEventListener('crobuddy-edits-discarded', () => dirty.delete(form));
		form.addEventListener('change', (event) => {
			if (event.target.id !== 'crobuddy-offer-enabled') dirty.add(form);
		});
		form.addEventListener('input', (event) => {
			if (event.target.id !== 'crobuddy-offer-enabled') dirty.add(form);
		});
		form.addEventListener('submit', (event) => {
			queueMicrotask(() => { if (!event.defaultPrevented) dirty.delete(form); });
		});
	}
	const navigationStatus = document.querySelector('[data-crobuddy-navigation-status]');
	if (navigationStatus) {
		const links = document.querySelectorAll('[data-crobuddy-section-link]');
		for (const link of links) {
			link.addEventListener('click', (event) => {
				if (dirty.size || event.defaultPrevented || event.button !== 0 || event.metaKey ||
					event.ctrlKey || event.shiftKey || event.altKey || link.href === window.location.href) return;
				for (const other of links) other.classList.toggle('is-opening', other === link);
				navigationStatus.textContent = navigationStatus.dataset.label;
			});
		}
		window.addEventListener('pageshow', () => {
			for (const link of links) link.classList.remove('is-opening');
			navigationStatus.textContent = '';
		});
	}
	if (typeof jQuery !== 'undefined' && jQuery.fn.wpColorPicker) {
		jQuery('.crobuddy-color-picker').each(function () {
			const input = this;
			const notify = () => {
				if (!input.form) return;
				dirty.add(input.form);
				queueMicrotask(() => input.form.dispatchEvent(new Event('crobuddy-color-changed')));
			};
			jQuery(input).wpColorPicker({ change: notify, clear: notify });
		});
	}
	// WooCommerce's searchable product control emits jQuery events.
	if (typeof jQuery !== 'undefined') {
		jQuery('.crobuddy-admin-workspace .wc-product-search').on('change', function () {
			if (this.form) dirty.add(this.form);
		});
	}
	const builder = document.querySelector('#crobuddy-reviews-configurator');
	if (builder && window.crobuddyReviewBuilder) {
		const labels = window.crobuddyReviewBuilder;
		const source = builder.elements.source;
		const status = builder.querySelector('#crobuddy-reviews-status');
		const result = builder.querySelector('#crobuddy-reviews-result');
		const preview = builder.querySelector('#crobuddy-reviews-preview');
		const output = builder.querySelector('#crobuddy-reviews-shortcode');
		const generate = builder.querySelector('#crobuddy-generate-reviews');
		let request;
		let revision = 0;
		const update = () => {
			revision++;
			request?.abort();
			builder.querySelectorAll('[data-review-source]').forEach((row) => { row.hidden = row.dataset.reviewSource !== source.value; });
			builder.querySelector('[data-review-rotation]').hidden = builder.elements.layout.value !== 'rotator';
			result.hidden = true;
			preview.replaceChildren();
			output.value = '';
			generate.disabled = false;
			status.textContent = labels.changed;
		};
		builder.addEventListener('input', update);
		builder.addEventListener('change', update);
		if (typeof jQuery !== 'undefined') {
			let previous = [];
			jQuery('#crobuddy-reviews-product-search').on('change', function () {
				const selected = jQuery(this).val() || [];
				const manual = builder.elements.products.value.split(/[\s,]+/).filter((id) => /^\d+$/.test(id) && !previous.includes(id));
				builder.elements.products.value = [...new Set([...manual, ...selected])].join(',');
				previous = selected;
				update();
			});
		}
		builder.addEventListener('submit', async (event) => {
			event.preventDefault();
			request?.abort();
			request = new AbortController();
			const current = ++revision;
			const body = new URLSearchParams({ action: 'crobuddy_preview_reviews', nonce: labels.nonce });
			for (const [key, value] of new FormData(builder)) {
				if (!['crobuddy-reviews-shortcode'].includes(key)) body.set(`config[${key}]`, value);
			}
			generate.disabled = true;
			status.textContent = labels.loading;
			result.hidden = true;
			try {
				const response = await fetch(labels.url, { method: 'POST', credentials: 'same-origin', body, signal: request.signal });
				const data = await response.json();
				if (current !== revision) return;
				if (!response.ok || !data.success) throw new Error(data.data?.message || labels.error);
				output.value = data.data.shortcode;
				preview.innerHTML = data.data.html;
				status.textContent = data.data.message;
				result.hidden = false;
			} catch (error) {
				if (current === revision && error.name !== 'AbortError') status.textContent = error.message || labels.error;
			} finally {
				if (current === revision) generate.disabled = false;
			}
		});
		builder.querySelector('#crobuddy-copy-reviews').addEventListener('click', async () => {
			try {
				await navigator.clipboard.writeText(output.value);
				status.textContent = labels.copied;
			} catch (error) {
				output.focus(); output.select();
				status.textContent = labels.copyHelp;
			}
		});
	}
	window.addEventListener('beforeunload', (event) => {
		if (!dirty.size) return;
		event.preventDefault();
		event.returnValue = '';
	});
})();
