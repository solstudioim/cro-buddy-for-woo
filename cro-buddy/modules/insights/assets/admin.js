/* Native selectors remain usable without JavaScript. Autocomplete only searches titles. */
(function () {
	'use strict';
	var root = document.querySelector('.csi-workspace');
	if (!root) return;
	var source = root.querySelector('select[name="report_source"]'), test = root.querySelector('input[name="test"]');
	if (source) source.addEventListener('change', function () {
		if (test) { test.disabled = source.value !== 'local'; if (test.disabled) test.checked = false; }
		var device = root.querySelector('select[name="device"]'), traffic = root.querySelector('input[name="traffic_source"]');
		[device, traffic].forEach(function (field) { if (field) { field.disabled = source.value === 'woo'; if (field.disabled) field.value = 'all'; } });
	});
	root.querySelectorAll('form').forEach(function (form) {
		var search = form.querySelector('.csi-scope-search'), select = form.querySelector('select[name="focus"]');
		if (search && select && window.csiCreateLookup) {
			var list = form.querySelector('.csi-scope-results'), status = form.querySelector('.csi-scope-status');
			var config = window.csiAdminSearch, items = [], active = -1, buttons = [], composing = false;
			function close() { list.hidden = true; search.setAttribute('aria-expanded', 'false'); search.removeAttribute('aria-activedescendant'); active = -1; }
			function choose(item) {
				if (!Array.from(select.options).some(function (option) { return option.value === item.key; })) select.add(new Option(item.label, item.key));
				select.value = item.key; search.value = item.label; close(); lookup.cancel();
				status.textContent = config.selected; select.dispatchEvent(new Event('change', { bubbles: true })); search.focus();
			}
			function render(matches, state) {
				items = matches; buttons = []; list.replaceChildren(); active = -1;
				status.textContent = config[state]; search.removeAttribute('aria-activedescendant');
				matches.forEach(function (item, index) {
					var button = document.createElement('button'); button.type = 'button'; button.id = 'csi-scope-result-' + index;
					button.setAttribute('role', 'option'); button.setAttribute('aria-selected', 'false'); button.tabIndex = -1;
					button.textContent = item.label;
					button.addEventListener('mousedown', function (event) { event.preventDefault(); });
					button.addEventListener('click', function (event) { event.preventDefault(); event.stopPropagation(); choose(item); });
					buttons.push(button); list.appendChild(button);
				});
				list.hidden = !matches.length; search.setAttribute('aria-expanded', String(!!matches.length));
			}
			var lookup = window.csiCreateLookup({ kind: function () { return form.dataset.scopeKind === 'product' || (source && source.value === 'woo') ? 'product' : 'all'; }, url: form.dataset.scopeUrl, nonce: form.dataset.scopeNonce,
				fetch: window.fetch.bind(window), AbortController: window.AbortController, now: Date.now,
				setTimeout: window.setTimeout.bind(window), clearTimeout: window.clearTimeout.bind(window),
				status: function (state) { items = []; buttons = []; list.replaceChildren(); close(); status.textContent = config[state]; }, result: render });
			if (source) source.addEventListener('change', function () { lookup.cancel(); items = []; buttons = []; close(); search.value = ''; Array.from(select.options).forEach(function (option) { option.disabled = source.value === 'woo' && option.value.startsWith('page:'); }); if (source.value === 'woo' && select.value.startsWith('page:')) select.value = 'all'; });
			search.addEventListener('input', function () { if (!composing) lookup.search(search.value); });
			search.addEventListener('compositionstart', function () { composing = true; lookup.cancel(); close(); });
			search.addEventListener('compositionend', function () { composing = false; lookup.search(search.value); });
			search.addEventListener('focus', function () { if (items.length) { list.hidden = false; search.setAttribute('aria-expanded', 'true'); } });
			search.addEventListener('blur', function () { lookup.cancel(); close(); });
			search.addEventListener('keydown', function (event) {
				if (event.key === 'Escape') { lookup.cancel(); close(); status.textContent = ''; return; }
				if (!items.length || list.hidden) return;
				if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
					event.preventDefault(); active = active < 0 ? (event.key === 'ArrowDown' ? 0 : items.length - 1) : (active + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
					buttons.forEach(function (button, index) { button.setAttribute('aria-selected', String(index === active)); });
					search.setAttribute('aria-activedescendant', buttons[active].id); buttons[active].scrollIntoView({ block: 'nearest' });
				} else if (event.key === 'Enter' && active >= 0) { event.preventDefault(); choose(items[active]); }
			});
			select.addEventListener('change', function () { lookup.cancel(); close(); });
			form.addEventListener('submit', function () { lookup.cancel(); });
		}
		form.addEventListener('submit', function () { if (form.checkValidity()) { var button = form.querySelector('button[type="submit"]'); if (button) button.setAttribute('aria-busy', 'true'); } });
	});
}());
