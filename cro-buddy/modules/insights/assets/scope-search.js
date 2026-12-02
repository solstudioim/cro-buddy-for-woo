/* Bounded autocomplete transport. No analytics request is made while typing. */
(function (root) {
	'use strict';
	function createLookup(options) {
		var timer, controller, sequence = 0, cache = new Map();
		function cancel() {
			sequence++;
			options.clearTimeout(timer);
			if (controller) controller.abort();
			controller = null;
		}
		function search(value) {
			cancel();
			var term = value.trim().slice(0, 80), id = sequence;
			if (term.length < 2) { options.result([], 'minimum'); return; }
			var kind = options.kind ? options.kind() : 'all', key = kind + '|' + term;
			var found = cache.get(key), now = options.now();
			if (found && found.expires > now) {
				cache.delete(key); cache.set(key, found);
				options.result(found.items, found.items.length ? 'results' : 'empty'); return;
			}
			options.status('loading');
			timer = options.setTimeout(function () {
				controller = new options.AbortController();
				var url = new URL(options.url);
				url.searchParams.set('action', 'csi_scope_search');
				url.searchParams.set('_ajax_nonce', options.nonce);
				url.searchParams.set('q', term);
				url.searchParams.set('kind', kind);
				options.fetch(url, { credentials: 'same-origin', signal: controller.signal })
					.then(function (response) { if (!response.ok) throw new Error('search'); return response.json(); })
					.then(function (data) {
						if (id !== sequence) return;
						if (!data.success || !Array.isArray(data.data)) throw new Error('search');
						var items = data.data.filter(function (item) { return typeof item.label === 'string' && /^(product|page):[1-9][0-9]{0,9}$/.test(item.key); }).slice(0, 20);
						cache.delete(key); cache.set(key, { items: items, expires: options.now() + 60000 });
						if (cache.size > 20) cache.delete(cache.keys().next().value);
						options.result(items, items.length ? 'results' : 'empty');
					}).catch(function (error) { if (id === sequence && error.name !== 'AbortError') options.result([], 'error'); });
			}, 250);
		}
		return { search: search, cancel: cancel };
	}
	if (typeof module === 'object' && module.exports) { module.exports = createLookup; }
	else { root.csiCreateLookup = createLookup; }
}(typeof window === 'undefined' ? this : window));
