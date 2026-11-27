const {chromium}=require('playwright');
const fs=require('node:fs');
const path=require('node:path');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true});
 const html=fs.readFileSync(path.join(process.argv[2]||'/tmp/shopping-audit-preview','bulk.html'),'utf8');
 const page=await browser.newPage(); const errors=[];page.on('pageerror',e=>errors.push(e.message));
 let mode='success',requests=[],created=new Set(),active=0,maxActive=0,statusPolls=0;
 const workflow=id=>({identifikation:'B2020-'+id,z2_ids:[100+Number(id)],bc:'sent',message:'BC vorgemerkt'});
 await page.route('https://bulk.test/**',async route=>{
  const action=new URL(route.request().url()).searchParams.get('action');
  if(!action) return route.fulfill({contentType:'text/html',body:html});
  const form=new URLSearchParams(route.request().postData());const id=form.get('id');
  assert.equal(form.get('csrf_token'),'fixture-csrf');assert.equal(form.get('job'),'a'.repeat(32));
  requests.push([action,id]);active++;maxActive=Math.max(active,maxActive);
  await new Promise(resolve=>setTimeout(resolve,40));
  try {
   if(mode==='invalid' && id==='2') return await route.fulfill({status:409,json:{error:'Quelle verändert'}});
   if(action==='recover_preview') {
    if(created.has(id)) return await route.fulfill({json:{workflow:{...workflow(id),bc:'queued'}}});
    return await route.fulfill({json:{fingerprint:'fp-'+id,proof:'proof-'+id,at:123}});
   }
   if(action==='recover_status') {statusPolls++;return await route.fulfill({json:{workflow:{...workflow(id),bc:statusPolls%2?'running':'sent'}}});}
   if(action==='recover_launch') return await route.fulfill({json:{workflow:workflow(id)}});
   assert.equal(action,'recover_create');assert.equal(form.get('proof'),'proof-'+id);assert.equal(form.get('fingerprint'),'fp-'+id);
   assert(!created.has(id),'No duplicate creation');created.add(id);
   if(mode==='lost') {mode='success';return await route.abort('failed');}
   return await route.fulfill({json:{workflow:{...workflow(id),bc:mode==='poll'?'queued':'sent'}}});
  }finally{active--;}
 });
 const reset=async m=>{mode=m;requests=[];created.clear();await page.goto('https://bulk.test/shopping_abgleich.php');};
 const all=()=>page.getByRole('checkbox',{name:'Alle Bestellungen dieser Listenseite auswählen',exact:true});
 const button=()=>page.getByRole('button',{name:'Alle selektierten auslösen',exact:true});
 const done=()=>page.getByText(/ausgewählte Bestellungen bearbeitet/).waitFor();
 await reset('success');assert.equal(requests.length,0);assert(await button().isDisabled());
 await page.getByRole('checkbox',{name:'Bestellung 43 auswählen',exact:true}).check();
 assert(await all().evaluate(el=>el.indeterminate));await button().click();await done();
 assert.deepEqual(requests.map(r=>r[1]),['2','2']);assert(await page.locator('.sr-bulk-choice[value="2"]').isDisabled());
 await reset('success');await all().check();assert.equal(await page.locator('.sr-bulk-choice:checked').count(),2);
 await all().uncheck();assert(await button().isDisabled());await all().check();await button().click();await done();
 assert.equal(created.size,2);assert.equal(maxActive,1,'Sequential requests');assert(await button().isDisabled());
 await page.screenshot({path:path.join(process.argv[2]||'/tmp/shopping-audit-preview','bulk.png'),fullPage:true});
 await reset('invalid');await all().check();await button().click();await done();
 assert.equal(created.size,1);assert(created.has('3'));assert(await page.locator('.sr-bulk-choice[value="2"]').isChecked());
 assert.match(await page.locator('#sr-bulk-results').innerText(),/Quelle verändert/);
 await reset('lost');await all().check();await button().click();
 await page.getByText(/Sammelverarbeitung angehalten/).waitFor();
 assert.equal(created.size,1);assert(!requests.some(r=>r[1]==='3'),'Uncertain response stops remaining work');
 await button().click();await done();
 assert.equal(requests.filter(r=>r[0]==='recover_create'&&r[1]==='2').length,1,'Retry finds durable workflow');
 assert(requests.some(r=>r[0]==='recover_launch'&&r[1]==='2'),'Retry starts pending BC work');
 assert.equal(created.size,2);
 await reset('poll');await all().check();await button().click();await done();
 const second=requests.findIndex(r=>r[1]==='3');
 assert.equal(requests.slice(0,second).filter(r=>r[0]==='recover_status').length,2,'Wait for first BC confirmation before next order');
 assert.deepEqual(errors,[]);
 await browser.close();console.log('Bulk UI passed: subset, select all, deselect, sequential execution, validation failure, lost response and safe retry.');
})().catch(e=>{console.error(e);process.exit(1);});
