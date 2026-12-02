/* Explicit admin actions only: no polling, storefront observers or dependencies. */
(() => {
 'use strict';
 document.addEventListener('submit', async (event) => {
  const form = event.target;
  if (!(form instanceof HTMLFormElement) || !form.matches('.csi-change-form')) return;
  event.preventDefault();
  const button = form.querySelector('button[type="submit"]');
  if (button.disabled) return;
  const status = form.querySelector('.csi-change-feedback');
  button.disabled = true;
  form.setAttribute('aria-busy', 'true');
  const controller = new AbortController();
  const timeout = window.setTimeout(() => controller.abort(), 60000);
  status.textContent = csiChanges.saving;
  try {
   const body = new FormData(form);
   const response = await fetch(csiChanges.url, { method: 'POST', body, credentials: 'same-origin', signal: controller.signal });
   const result = await response.json();
   if (!response.ok || !result.success) throw new Error(result.data?.message || csiChanges.error);
   if (body.get('operation') === 'create') { window.location.assign(result.data.url); return; }
   // HTML comes only from this authenticated same-origin escaped server template.
   const entry = form.closest('.csi-change-entry');
   const template = document.createElement('template');
   template.innerHTML = result.data.html;
   const replacement = template.content.querySelector('.csi-change-entry');
   if (!replacement || replacement.id !== entry.id) throw new Error(csiChanges.error);
   entry.replaceWith(replacement);
   const feedback = replacement.querySelector('.csi-change-feedback');
   if (feedback) feedback.textContent = result.data.message;
   replacement.setAttribute('tabindex', '-1'); replacement.focus();
  } catch (error) { status.textContent = error.message || csiChanges.error; }
  finally { window.clearTimeout(timeout); button.disabled = false; form.removeAttribute('aria-busy'); }
 });
})();
