(() => {
 'use strict';if(typeof crobuddyFunnels==='undefined')return;
 async function request(operation,fields={}){const body=new FormData();Object.entries({action:'crobuddy_funnels',_wpnonce:crobuddyFunnels.nonce,operation,...fields}).forEach(([k,v])=>body.set(k,String(v)));const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);try{const response=await fetch(crobuddyFunnels.url,{method:'POST',credentials:'same-origin',body,signal:controller.signal}),json=await response.json();if(!response.ok||!json.success)throw new Error(json.data?.message||'Request failed.');return json.data;}finally{clearTimeout(timer);}}
 const form=document.querySelector('[data-funnel-config]');
 if(form){
  const feedback=form.querySelector('[data-funnel-feedback]'),generated=form.querySelector('[data-funnel-generated]');let busy=false, editGeneration=0;
  const preview = document.querySelector('[data-funnel-preview]');
  const selections = Array.from(form.querySelectorAll('[data-funnel-picker]'));
  let previewStep = 'landing';
  function selectionLabel(kind) {
   return selections.find(picker => picker.dataset.funnelPicker === kind)
    .querySelector('[data-selection]').textContent.trim();
  }
  function showPreview(step, accepted = '') {
   previewStep = step;
   for (const value of preview.querySelectorAll('[data-funnel-preview-value]')) {
    const kind = value.dataset.funnelPreviewValue;
    const label = selectionLabel(kind);
    const offerField = /^(upsell|downsell)_product_id$/.exec(kind);
    const discount = offerField ? Number(form.elements[offerField[1] + '_discount']?.value) : 0;
    value.textContent = label && discount > 0 && discount <= 100
     ? `${label} · −${new Intl.NumberFormat(document.documentElement.lang || undefined, {style: 'percent'}).format(discount / 100)}`
     : label;
   }
   for (const text of preview.querySelectorAll('[data-funnel-preview-step]')) {
    text.hidden = text.dataset.funnelPreviewStep !== step;
   }
   const canTry = Number(form.elements.landing_id.value) > 0 && Number(form.elements.product_id.value) > 0 && form.elements.quantity.validity.valid;
   preview.querySelector('[data-funnel-preview-action="start"]').disabled = !canTry;
   for (const button of preview.querySelectorAll('[data-funnel-preview-action]')) {
    const action = button.dataset.funnelPreviewAction;
    button.hidden = action === 'start' ? step !== 'landing' :
     action === 'restart' ? step === 'landing' : !['upsell', 'downsell'].includes(step);
   }
   const base = selectionLabel('product_id');
   const basket = base ? [`${form.elements.quantity.value} × ${base}`, accepted].filter(Boolean) : [];
   preview.querySelector('[data-funnel-preview-basket]').textContent = basket.join(' + ');
  }
  preview.addEventListener('click', event => {
   const button = event.target.closest('[data-funnel-preview-action]');
   if (!button) return;
   const action = button.dataset.funnelPreviewAction;
   if (action === 'restart') showPreview('landing');
   if (action === 'start') showPreview(Number(form.elements.upsell_product_id.value) > 0 ? 'upsell' : 'checkout');
   if (action === 'accept') showPreview('checkout', selectionLabel(`${previewStep}_product_id`));
   if (action === 'decline') showPreview(previewStep === 'upsell' && Number(form.elements.downsell_product_id.value) > 0 ? 'downsell' : 'checkout');
   preview.querySelector('[data-funnel-preview-action]:not([hidden])')?.focus();
  });
  for (const field of [form.elements.quantity, form.elements.upsell_discount, form.elements.downsell_discount]) {
   field.addEventListener('input', () => showPreview('landing'));
  }
  showPreview('landing');
  const nextStep = form.querySelector('[data-funnel-next]');
  const previousStep = form.querySelector('[data-funnel-back]');
  const save = form.querySelector('button[type=submit]');
  const customLabel = form.elements.cta_label;
  let stage = 'path';

  function updateCta() {
   const preset = form.elements.cta_preset.value;
   const custom = preset === 'custom';
   form.querySelector('[data-funnel-custom-label]').hidden = !custom;
   customLabel.required = custom;
   form.querySelector('[data-funnel-cta-label]').textContent =
    (custom ? customLabel.value.trim() : crobuddyFunnels.ctaLabels[preset]) || crobuddyFunnels.ctaLabels.continue;
   const caption = form.querySelector('[data-funnel-cta-caption]');
   caption.textContent = form.elements.cta_caption.value.trim();
   caption.hidden = !caption.textContent;
  }

  function showStage(target) {
   stage = target;
   for (const panel of form.querySelectorAll('[data-funnel-stage]')) panel.hidden = panel.dataset.funnelStage !== target;
   for (const marker of form.querySelectorAll('[data-funnel-progress]')) {
    if (marker.dataset.funnelProgress === target) marker.setAttribute('aria-current', 'step');
    else marker.removeAttribute('aria-current');
   }
   nextStep.hidden = target !== 'path';
   previousStep.hidden = save.hidden = target !== 'cta';
   if (target === 'cta') form.querySelector('[data-funnel-cta-heading]').focus();
  }

  function advance() {
   for (const field of [form.elements.name, form.elements.quantity, form.elements.upsell_discount, form.elements.downsell_discount]) {
    if (!field.reportValidity()) return;
   }
   if (!form.elements.name.value.trim() || !Number(form.elements.landing_id.value) || !Number(form.elements.product_id.value)) {
    feedback.textContent = crobuddyFunnels.stepError;
    const missing = selections.find(picker => ['landing_id', 'product_id'].includes(picker.dataset.funnelPicker) &&
     !Number(form.elements[picker.dataset.funnelPicker].value));
    (form.elements.name.value.trim() && missing ? missing.querySelector('input[type=search]') : form.elements.name).focus();
    return;
   }
   feedback.textContent = '';
   updateCta();
   showStage('cta');
  }

  nextStep.addEventListener('click', advance);
  previousStep.addEventListener('click', () => {
   feedback.textContent = '';
   showStage('path');
   form.elements.name.focus();
  });
  for (const field of [form.elements.cta_preset, customLabel, form.elements.cta_caption]) {
   field.addEventListener('input', updateCta);
   field.addEventListener('change', updateCta);
  }
  updateCta();
  const shortcode = generated.querySelector('[data-funnel-shortcode]');
  const landingLink = generated.querySelector('[data-funnel-landing-link]');
  const copyStatus = generated.querySelector('[data-funnel-copy-status]');

  function showShortcode(value, url) {
   generated.hidden = !value;
   shortcode.value = value;
   copyStatus.textContent = '';
   landingLink.hidden = !url;
   if (url) landingLink.href = url;
   else landingLink.removeAttribute('href');
  }

  generated.querySelector('[data-funnel-copy]').addEventListener('click', async () => {
   const value = shortcode.value;
   try {
    await navigator.clipboard.writeText(value);
    if (shortcode.value === value) copyStatus.textContent = crobuddyFunnels.copied;
   } catch (error) {
    if (shortcode.value !== value) return;
    shortcode.focus();
    shortcode.select();
    copyStatus.textContent = crobuddyFunnels.copyHelp;
   }
  });

  function load(f, landingUrl = '') {
   editGeneration++;
   form.reset();
   form.elements.id.value = f.id || crypto.randomUUID();
   form.elements.revision.value = f.revision || 0;
   for (const [key, value] of Object.entries(f)) {
    if (form.elements[key]) form.elements[key].value = value;
   }
   for (const picker of selections) {
    picker.querySelector('input[type=search]').value = '';
    picker.querySelector('[data-results]').replaceChildren();
    const kind = picker.dataset.funnelPicker;
    picker.querySelector('[data-selection]').textContent = f[kind.replace(/_id$/, '_name')] || Number(f[kind]) || '';
   }
   updateEditorTitle(f);
   showShortcode(f.id ? `[crobuddy_funnel id="${f.id}"]` : '', landingUrl);
   feedback.textContent = '';
   showStage('path');
   updateCta();
   showPreview('landing');
  }

  function updateEditorTitle(f) {
   form.querySelector('#crobuddy-funnel-editor').textContent = f.id
    ? crobuddyFunnels.editHeading.replace('%s', () => f.name)
    : crobuddyFunnels.newHeading;
   save.textContent = f.id ? crobuddyFunnels.saveChanges : crobuddyFunnels.saveNew;
  }
  const list = document.querySelector('[data-funnel-list]');
  function selectRecord(selected) {
   for (const button of list.querySelectorAll('[data-funnel-edit]')) {
    button.setAttribute('aria-pressed', String(button === selected));
   }
  }
  function updateRecord(definition, landingUrl) {
   const previous = Array.from(list.querySelectorAll('[data-funnel-edit]'))
    .find(button => JSON.parse(button.dataset.funnelEdit).id === definition.id);
   const row = document.createElement('li');
   const button = document.createElement('button');
   button.type = 'button';
   button.className = 'button crobuddy-funnel-record';
   button.dataset.funnelEdit = JSON.stringify(definition);
   button.dataset.funnelLanding = landingUrl || '';
   const name = document.createElement('strong');
   name.textContent = definition.name;
   const meta = document.createElement('span');
   const status = crobuddyFunnels.statuses[definition.status] || definition.status;
   meta.textContent = crobuddyFunnels.recordFormat.replace(/%[12]\$[sd]/g, token =>
    token === '%1$s' ? status : String(definition.revision));
   const editLabel = document.createElement('span');
   editLabel.className = 'crobuddy-funnel-edit-label';
   editLabel.textContent = crobuddyFunnels.editLabel;
   button.append(name, meta, editLabel);
   row.append(button);
   if (previous) previous.parentElement.replaceWith(row);
   else list.append(row);
   selectRecord(button);
  }
  document.querySelector('[data-funnel-new]').addEventListener('click', () => {
   if (busy) return;
   load({});
   selectRecord(null);
   form.elements.name.focus();
  });
  list.addEventListener('click', event => {
   const button = event.target.closest('[data-funnel-edit]');
   if (!button || busy) return;
   load(JSON.parse(button.dataset.funnelEdit), button.dataset.funnelLanding);
   selectRecord(button);
   form.elements.name.focus();
  });
  for (const picker of selections) {
   const kind = picker.dataset.funnelPicker;
   const input = picker.querySelector('input[type=search]');
   const results = picker.querySelector('[data-results]');
   const selection = picker.querySelector('[data-selection]');
   let timer;
   let sequence = 0;

   function closeResults() {
    clearTimeout(timer);
    sequence++;
    results.replaceChildren();
   }

   function showMessage(text) {
    const message = document.createElement('p');
    message.className = 'crobuddy-funnel-search-message';
    message.textContent = text;
    results.replaceChildren(message);
   }

   input.addEventListener('input', () => {
    closeResults();
    const current = sequence;
    const generation = editGeneration;
    const term = input.value.trim();
    form.elements[kind].value = '0';
    selection.textContent = '';
    showPreview('landing');
    if (term.length < 2 && !(kind === 'product_id' && /^\d+$/.test(term))) return;

    timer = setTimeout(async () => {
     if (current !== sequence || generation !== editGeneration) return;
     showMessage(crobuddyFunnels.searching);
     try {
      const data = await request('search', { term, kind });
      if (current !== sequence || generation !== editGeneration) return;
      if (!data.items.length) {
       showMessage(crobuddyFunnels.noResults);
       return;
      }
      const list = document.createElement('ul');
      for (const item of data.items) {
       const row = document.createElement('li');
       const button = document.createElement('button');
       button.type = 'button';
       button.className = 'crobuddy-funnel-search-result';
       button.textContent = item.label;
       button.addEventListener('click', () => {
        form.elements[kind].value = item.id;
        selection.textContent = item.label;
        input.value = item.label;
        input.focus();
        closeResults();
        showPreview('landing');
       });
       row.append(button);
       list.append(row);
      }
      results.replaceChildren(list);
     } catch (error) {
      if (current === sequence && generation === editGeneration) showMessage(error.message);
     }
    }, 250);
   });

   picker.addEventListener('focusout', event => {
    if (!picker.contains(event.relatedTarget)) closeResults();
   });
   picker.addEventListener('keydown', event => {
    if (event.key === 'Enter' && event.target === input && results.querySelector('button')) {
     event.preventDefault();
     results.querySelector('button').focus();
     return;
    }
    if (event.key === 'Escape' && results.childElementCount) {
     event.preventDefault();
     input.focus();
     closeResults();
     return;
    }
    if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
    const options = Array.from(results.querySelectorAll('button'));
    if (!options.length) return;
    event.preventDefault();
    const index = options.indexOf(event.target);
    const next = event.key === 'ArrowDown' ? Math.min(index + 1, options.length - 1)
     : index < 0 ? options.length - 1 : index - 1;
    (options[next] || input).focus();
   });
  }
  form.addEventListener('submit',async event=>{event.preventDefault();if(busy)return;if(stage==='path'){advance();return;}busy=true;const payload=Object.fromEntries(new FormData(form)),controls=Array.from(form.querySelectorAll('input,select,button'));controls.forEach(control=>control.disabled=true);feedback.textContent='Saving…';try{const data=await request('save',payload);form.elements.revision.value=data.definition.revision;updateRecord(data.definition, data.landing_url);updateEditorTitle(data.definition);showShortcode(data.shortcode, data.landing_url);feedback.textContent='Saved. No page was edited. Published definitions run only where you insert the shortcode.';}catch(error){feedback.textContent=error.message;}finally{busy=false;controls.forEach(control=>control.disabled=false);}});
 }
})();
