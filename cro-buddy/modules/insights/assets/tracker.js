(function () {
	'use strict';

	function sourceCategory(referrer, pageUrl) {
		try {
			var page = new URL(pageUrl);
			var medium = (page.searchParams.get('utm_medium') || '').toLowerCase();
			if (medium === 'email') return 'email';
			if (['cpc', 'ppc', 'paid', 'paid_social', 'paidsearch'].includes(medium) || page.searchParams.has('gclid') || page.searchParams.has('msclkid')) return 'paid';
			var source = (page.searchParams.get('utm_source') || '').toLowerCase();
			var ref = referrer ? new URL(referrer).hostname.toLowerCase() : '';
			if (!source && ref === page.hostname.toLowerCase()) return 'direct';
			var candidate = source || ref;
			if (/(^|\.)(google\.[a-z.]+|google)$/.test(candidate)) return 'google';
			if (/(^|\.)(bing\.com|bing)$/.test(candidate)) return 'bing';
			if (/(^|\.)(facebook\.com|fb\.com|facebook|fb)$/.test(candidate)) return 'facebook';
			if (/(^|\.)(instagram\.com|instagram|ig)$/.test(candidate)) return 'instagram';
			if (/(^|\.)(tiktok\.com|tiktok)$/.test(candidate)) return 'tiktok';
			return source ? 'other' : (ref ? 'referral' : 'direct');
		} catch (error) {
			return 'other';
		}
	}

	function deviceCategory(userAgent) {
		if (/iPad|Tablet|Android(?!.*Mobile)/i.test(userAgent)) return 'tablet';
		return /Mobi|Android|iPhone|iPod/i.test(userAgent) ? 'mobile' : 'desktop';
	}

	function hasConsent(config, consentFunction) {
		if (config.test === true) return true;
		try {
			return typeof consentFunction === 'function' && consentFunction('statistics') === true;
		} catch (error) {
			return false;
		}
	}

	function reportUrl(value) {
		try {
			var parsed = new URL(value);
			return ['https:', 'http:'].includes(parsed.protocol) ? parsed.origin + parsed.pathname : '';
		} catch (error) {
			return '';
		}
	}

	// Deterministic helper tests run without a browser or third-party dependencies.
	if (typeof module !== 'undefined' && module.exports) module.exports = { sourceCategory: sourceCategory, deviceCategory: deviceCategory, hasConsent: hasConsent, reportUrl: reportUrl };
	if (typeof window === 'undefined' || typeof document === 'undefined') return;
	var config = window.ConvertSellInsightsTracker;
	if (!config || window.csiTrackerLoaded) return;
	window.csiTrackerLoaded = true;
	var ready = false;
	var starting = null;
	var pendingRequest = null;
	var googleReady = false;
	var clockOffset = 0;
	var sessionExpires = 0;
	var lastActivity = Date.now();
	var emittedPage = false;
	var pageEvents = new Set();
	var forwarded = new Set();

	function permitted() {
		return hasConsent(config, window.wp_has_consent);
	}

	function request(path, payload) {
		return window.fetch(config.root + path, {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: true,
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(payload)
		}).then(function (response) {
			if (!response.ok) throw new Error('Measurement unavailable');
			return response.json();
		});
	}

	function identifier() {
		if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
		if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') return null;
		var bytes = new Uint8Array(16);
		window.crypto.getRandomValues(bytes);
		return Array.from(bytes, function (n) { return n.toString(16).padStart(2, '0'); }).join('');
	}

	function loadGoogle() {
		if (!config.google || config.test || !permitted()) return false;
		if (googleReady) return true;
		// Avoid adding a second Google tag when a theme/unknown integration owns it.
		if (document.querySelector('script[src*="googletagmanager.com/gtag/js"],script[src*="googletagmanager.com/gtm.js"]')) return false;
		window['ga-disable-' + config.measurementId] = false;
		window.dataLayer = window.dataLayer || [];
		window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
		window.gtag('consent', 'update', { analytics_storage: 'granted' });
		window.gtag('js', new Date());
		window.gtag('config', config.measurementId, { send_page_view: false, page_location: reportUrl(window.location.href), page_referrer: reportUrl(document.referrer) });
		var script = document.createElement('script');
		script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(config.measurementId);
		script.async = true;
		script.dataset.csiGoogle = 'true';
		document.head.appendChild(script);
		googleReady = true;
		return true;
	}

	function googleEvent(name, details) {
		if (!permitted() || !loadGoogle()) return;
		window.gtag('event', name, Object.assign({}, details || {}, { send_to: config.measurementId, page_location: reportUrl(window.location.href), page_referrer: reportUrl(document.referrer) }));
	}

	function record(name, productId, googleDetails) {
		if (!ready || !permitted() || pageEvents.has(name)) return Promise.resolve();
		var id = identifier();
		if (!id) return Promise.resolve();
		pageEvents.add(name);
		return request('collect', { consent: true, events: [{ event_id: id, event: name, product_id: productId || 0, page_id: name === 'view_page' ? config.pageId : 0, at: Math.floor(Date.now() + clockOffset) }] }).then(function () {
			if (name !== 'view_page') googleEvent(name, googleDetails);
		}).catch(function () {
			// A failed write is not presented as a successful measurement.
			pageEvents.delete(name);
		});
	}

	function flushCartEvents() {
		if (!ready || !config.google || config.test || !permitted()) return Promise.resolve();
		if (pendingRequest) return pendingRequest;
		pendingRequest = request('pending', { consent: true }).then(function (data) {
			if (!Array.isArray(data.events)) return;
			data.events.forEach(function (event) {
				if (!event.event_id || forwarded.has(event.event_id)) return;
				forwarded.add(event.event_id);
				googleEvent('add_to_cart', { currency: event.currency, value: event.value, items: event.items });
			});
		}).catch(function () {}).finally(function () { pendingRequest = null; });
		return pendingRequest;
	}

	function emitPage() {
		if (emittedPage || !ready || !permitted()) return;
		emittedPage = true;
		googleEvent('page_view', {});
		var operation = Promise.resolve();
		if (config.pageId) record('view_page', 0);
		if (config.page === 'product' && config.product) {
			operation = record('view_item', Number(config.product.item_id), { currency: config.currency, value: config.product.price, items: [config.product] });
		} else if (config.page === 'cart' && config.cartCount > 0) {
			operation = record('view_cart', 0, { currency: config.currency, value: config.cartValue, items: config.cartItems });
		} else if (config.page === 'checkout' && config.cartCount > 0) {
			operation = record('begin_checkout', 0, { currency: config.currency, value: config.cartValue, items: config.cartItems });
		}
		operation.then(flushCartEvents);
		if (config.google && !config.test && config.purchase) {
			try {
				var purchases = JSON.parse(window.localStorage.getItem('csi_ga_purchases') || '[]');
				if (!Array.isArray(purchases)) purchases = [];
				var order = String(config.purchase.transaction_id);
				if (purchases.indexOf(order) === -1 && loadGoogle()) {
					googleEvent('purchase', config.purchase);
					purchases.push(order);
					window.localStorage.setItem('csi_ga_purchases', JSON.stringify(purchases.slice(-100)));
				}
			} catch (error) {
				// Google also deduplicates ecommerce purchases by transaction_id.
				googleEvent('purchase', config.purchase);
			}
		}
	}

	function start(renew) {
		if (!permitted()) return Promise.resolve();
		if (ready && !renew) { emitPage(); return Promise.resolve(); }
		if (starting) return starting;
		starting = request('session', { consent: true, device: deviceCategory(navigator.userAgent), source: sourceCategory(document.referrer, window.location.href) }).then(function (data) {
			if (Number.isFinite(data.serverTimeMs)) clockOffset = data.serverTimeMs - Date.now();
			sessionExpires = Number(data.expires) || 0;
			if (data.newSession) { emittedPage = false; pageEvents.clear(); }
			ready = data.ready === true;
			if (ready) emitPage();
		}).catch(function () { ready = false; }).finally(function () { starting = null; });
		return starting;
	}

	function checkConsent() {
		if (permitted()) {
			if (ready && sessionExpires * 1000 <= Date.now() + clockOffset + 120000 && Date.now() - lastActivity < 60000 && !document.hidden) start(true);
			else start();
		} else if (ready) {
			ready = false;
			if (config.measurementId) window['ga-disable-' + config.measurementId] = true;
			request('forget', {}).catch(function () {});
		}
	}

	// These signals only trigger a read of confirmed server cart events. They do
	// not themselves create local cart events (Woo may emit several per action).
	document.addEventListener('wc-blocks_added_to_cart', flushCartEvents);
	if (window.jQuery) window.jQuery(document.body).on('added_to_cart.csiInsights', flushCartEvents);
	window.addEventListener('wp_listen_for_consent_change', checkConsent);
	document.addEventListener('wp_listen_for_consent_change', checkConsent);
	window.addEventListener('pageshow', checkConsent);
	window.addEventListener('pointerdown', function () { lastActivity = Date.now(); checkConsent(); }, { passive: true });
	window.addEventListener('keydown', function () { lastActivity = Date.now(); checkConsent(); }, { passive: true });
	document.addEventListener('visibilitychange', function () { if (!document.hidden) checkConsent(); });
	window.setInterval(checkConsent, 5000);
	start();
}());
