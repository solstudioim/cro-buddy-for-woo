/* Fetch only the selected report; abort obsolete work, keep controls usable. */
(() => {
 'use strict';
 const root = document.querySelector('.csi-async-report'); if (!root) return;
 const form = document.querySelector('.csi-workspace > .csi-filters');
 let controller, sequence = 0;
 async function load(url) {
  const ticket = ++sequence; if (controller) controller.abort(); controller = new AbortController();
  const currentController = controller; const timer = setTimeout(() => currentController.abort(), 65000); root.setAttribute('aria-busy', 'true');
  root.replaceChildren(Object.assign(document.createElement('p'), { textContent: 'Loading the selected report…' }));
  try {
   const response = await fetch(url, { credentials: 'same-origin', signal: controller.signal });
   const result = await response.json(); if (ticket !== sequence) return;
   if (!response.ok || !result.success || typeof result.data?.html !== 'string') throw new Error(result.data?.message || root.dataset.error);
   root.innerHTML = result.data.html; // Escaped, authenticated same-origin renderer; no model output endpoint.
  } catch (e) { if (ticket === sequence) root.replaceChildren(Object.assign(document.createElement('p'), { textContent: root.dataset.error })); }
  finally { clearTimeout(timer); if (ticket === sequence) root.removeAttribute('aria-busy'); }
 }
 if (form) form.addEventListener('submit', (event) => {
  event.preventDefault(); const params = new URLSearchParams(new FormData(form));
  const display = new URL(window.location.href); display.search = params.toString();
  display.searchParams.delete('csi_sync'); window.history.pushState(null, '', display);
  const request = new URL(root.dataset.url);
  for (const key of ['focus','days','device','traffic_source','test','report_source']) request.searchParams.set(key, params.get(key) || (key === 'test' ? '0' : 'all'));
  document.querySelectorAll('.csi-tabs a').forEach((link) => {
   const target = new URL(link.href); if (!['overview','journeys','changes','review'].includes(target.searchParams.get('tab'))) return;
   for (const key of ['focus','days','device','traffic_source','test','report_source']) target.searchParams.set(key, request.searchParams.get(key));
   link.href = target.toString();
  });
  root.dataset.url = request.toString(); load(request.toString());
 });
 window.addEventListener('popstate', () => window.location.reload());
 load(root.dataset.url);
})();
