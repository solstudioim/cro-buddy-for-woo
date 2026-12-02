/* global crobuddyOfferToggle */
(function () {
	'use strict';
	const checkbox = document.getElementById('crobuddy-offer-enabled');
	const status = document.getElementById('crobuddy-offer-toggle-status');
	if (!checkbox || !status) return;
	let saved = checkbox.checked;
	let pending = false;
	// Keep the control in form serialization while preventing overlapping writes.
	checkbox.addEventListener('click', (event) => { if (pending) event.preventDefault(); });
	checkbox.form.addEventListener('submit', (event) => { if (pending) event.preventDefault(); });
	checkbox.addEventListener('change', async () => {
		if (pending) return;
		pending = true;
		checkbox.setAttribute('aria-disabled', 'true');
		status.textContent = crobuddyOfferToggle.saving;
		let failureMessage = crobuddyOfferToggle.error;
		try {
			const response = await fetch(crobuddyOfferToggle.url, {
				method: 'POST',
				credentials: 'same-origin',
				body: new URLSearchParams({ action: 'crobuddy_set_offer_enabled', nonce: crobuddyOfferToggle.nonce, enabled: checkbox.checked ? '1' : '0' }),
			});
			const result = await response.json();
			if (!response.ok || !result.success || typeof result.data?.enabled !== 'boolean') {
				failureMessage = result.data?.message || crobuddyOfferToggle.error;
				throw new Error('Save failed');
			}
			saved = result.data.enabled;
			checkbox.checked = saved;
			status.textContent = saved ? crobuddyOfferToggle.enabled : crobuddyOfferToggle.disabled;
		} catch (error) {
			checkbox.checked = saved;
			status.textContent = failureMessage;
		} finally {
			pending = false;
			checkbox.removeAttribute('aria-disabled');
			checkbox.dispatchEvent(new Event('crobuddy-offer-toggle-settled'));
		}
	});
})();
