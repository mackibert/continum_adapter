const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true});
 try {
 const page=await browser.newPage({viewport:{width:1400,height:1000}});const errors=[];let requests=[],fail=true;
 page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
 await page.route('https://cleanup.test/**',async route=>{
  const url=new URL(route.request().url());
  if(url.searchParams.has('action')) {
   assert.equal(url.pathname,'/orderstatus.php');assert.equal(url.searchParams.get('action'),'force_sync');
   const raw=route.request().postData();const form=new URLSearchParams();for(const m of raw.matchAll(/name="([^"]+)"\r\n\r\n([^\r]*)/g))form.append(m[1],m[2]);assert.equal(form.get('csrf_token'),'fixture-csrf');
   assert.equal(form.getAll('identifikations[]').length,1);const ident=form.get('identifikations[]');requests.push(ident);
   if(fail&&ident==='B')return route.fulfill({status:409,json:{error:'Unklarer BC-Nachweis'}});
   return route.fulfill({json:{ok:true,count:2,output:'Positionen bestätigt'}});
  }
  const file=url.pathname.includes('orderstatus')?'/tmp/orders-cleanup-transfer.html':'/tmp/orders-cleanup-list.html';
  return route.fulfill({contentType:'text/html',body:fs.readFileSync(file,'utf8')});
 });
 await page.goto('https://cleanup.test/bestellungen.php');
 assert.equal(await page.getByRole('navigation',{name:'Bestellbereiche',exact:true}).getByRole('link').count(),3);
 assert.equal(await page.locator('.ord-sync-btn,#ord-push-selected').count(),0);
 await page.getByText('Teilweise bestätigt · 1/2',{exact:true}).waitFor();
 await page.screenshot({path:'/tmp/orders-cleanup-list.png',fullPage:true});
 await page.getByRole('link',{name:'BC-Übertragung und Verlauf'}).click();
 await page.locator('#os-check-all').check();await page.locator('#os-force-btn').click();
 await page.locator('#fs-status').filter({hasText:'Gestoppt nach 1'}).waitFor();
 assert.deepEqual(requests,['A','B']);
 assert.equal(await page.locator('.os-row-check[value="A"]').isChecked(),false);
 assert.equal(await page.locator('.os-row-check[value="B"]').isChecked(),true);
 await page.locator('#forceSyncModal').evaluate(el=>{el.style.display='none';el.classList.remove('show')});
 fail=false;await page.locator('#os-force-btn').click();await page.locator('#fs-status').filter({hasText:'1 Bestellungen bestätigt'}).waitFor();
 assert.deepEqual(requests,['A','B','B']);assert.deepEqual(errors,[]);
 await page.screenshot({path:'/tmp/orders-cleanup-transfer.png',fullPage:true});
 console.log('Cleanup UI passed: three sections, one transfer surface, sequential processing and retained failed selection.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
