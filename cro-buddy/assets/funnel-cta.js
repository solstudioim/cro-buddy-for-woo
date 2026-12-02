(() => {
 'use strict';
 const groups=new Map();
 document.querySelectorAll('.crobuddy-funnel-cta').forEach(root=>{
  const form=root.querySelector('form'),item={root,form,feedback:root.querySelector('[role="status"]'),fallback:root.querySelector('[data-funnel-fallback]')};
  if(!groups.has(root.dataset.funnel))groups.set(root.dataset.funnel,{items:[],pending:false,ready:false});
  const group=groups.get(root.dataset.funnel);group.items.push(item);
  form.addEventListener('submit',()=>group.items.forEach(i=>{i.form.querySelector('button').disabled=true;i.feedback.textContent='Adding the product and opening checkout…';}));
 });
 async function prepare(group){
  if(group.pending||group.ready||document.visibilityState==='hidden')return;group.pending=true;
  const root=group.items[0].root,controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);
  try{
   const body=new FormData();body.set('action','crobuddy_funnel_entry');body.set('funnel',root.dataset.funnel);
   const response=await fetch(root.dataset.entry,{method:'POST',credentials:'same-origin',body,signal:controller.signal,cache:'no-store'}),json=await response.json();
   if(!response.ok||!json.success)throw new Error(json.data?.message||'Checkout preparation failed.');
   group.items.forEach(i=>{i.form.elements.intent.value=json.data.token;i.form.hidden=false;i.fallback.parentElement.hidden=true;i.feedback.textContent='';});group.ready=true;
  }catch(error){group.items.forEach(i=>{i.feedback.textContent='Use the checkout link to continue. '+(error.name==='AbortError'?'The request timed out.':error.message);});}
  finally{clearTimeout(timer);group.pending=false;}
 }
 document.addEventListener('visibilitychange',()=>groups.forEach(prepare));
 document.addEventListener('wp_listen_for_consent_change',()=>groups.forEach(group=>{group.ready=false;prepare(group);}));
 groups.forEach(prepare);
})();
