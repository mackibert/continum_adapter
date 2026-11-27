const {chromium}=require('playwright');const fs=require('node:fs');const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true});const page=await browser.newPage({viewport:{width:1400,height:1000}});const errors=[];page.on('pageerror',e=>errors.push(e.message));
 let calls=[];
 const order=(id,ident,date='2026-10-20 11:00:00')=>({id,identifikation:ident,email:'order@example.invalid',timestamp:date,medium:'Artikel',mediumcodierung:'A',anzahlprivate:2,betrag:4});
 await page.route('https://links.test/**',async route=>{
  const url=new URL(route.request().url());
  if(url.pathname.endsWith('shopping_links.js'))return route.fulfill({contentType:'application/javascript',body:fs.readFileSync('assets/shopping_links.js','utf8')});
  if(url.pathname.endsWith('shopping_links.css'))return route.fulfill({contentType:'text/css',body:fs.readFileSync('assets/shopping_links.css','utf8')});
  if(url.searchParams.get('action')==='page'){
   const p=new URLSearchParams(route.request().postData());assert.equal(p.get('csrf_token'),'fixture-csrf');assert.equal(p.get('from'),'2026-10-14T12:00');calls.push(p.get('side'));
   if(p.get('side')==='sessions')return route.fulfill({json:{rows:[
    {id:1,sessionid:'s1',ordernumber:'42',email:'linked@example.invalid',timestamp:'2026-10-20 11:00:00'},
    {id:2,sessionid:'s2',ordernumber:'43',email:'missing@example.invalid',timestamp:'2026-10-20 10:00:00'},
    {id:3,sessionid:'s3',ordernumber:'44',email:'<script>bad()</script>',timestamp:'2026-10-20 09:00:00'}],
    heads:[{id:4,sessionid:'s1',ordernumber:'42',email:'linked@example.invalid',timestamp:'2026-10-19 11:00:00'}],
    items:[{id:1,session_identifier:'s1',item_id:'A',amount:2}],linked:[order(1,'B2020-42'),order(3,'V2020-44','2020-01-01 00:00:00')],done:true,cursor_time:'2026-10-20 09:00:00',cursor_id:3}});
   return route.fulfill({json:{rows:[order(1,'B2020-42'),order(2,'MANUELL-1')],items:[],linked:[],done:true,cursor_time:'2026-10-20 11:00:00',cursor_id:1}});
  }
  return route.fulfill({contentType:'text/html',body:fs.readFileSync('/tmp/shopping-links.html','utf8')});
 });
 await page.goto('https://links.test/shopping_verbindungen.php');await page.locator('#sl-status').filter({hasText:'Vollständig geladen.'}).waitFor();
 assert.deepEqual(calls,['sessions','orders']);assert.equal(await page.locator('#sl-left article').count(),3);assert.equal(await page.locator('#sl-right article').count(),3);
 assert.equal(await page.locator('#sl-lines path').count(),2);assert.equal(await page.getByText('Kein z2-Nachweis für die Bestellnummer',{exact:true}).count(),1);
 assert.equal(await page.getByText('Passende Bestellung außerhalb des Zeitraums',{exact:true}).count(),1);
 assert.equal(await page.getByText('Keine Shopping-Session im geladenen Zeitraum zugeordnet',{exact:true}).count(),1);
 await page.getByRole('button',{name:'↗ B2020-42',exact:true}).click();assert.equal(await page.locator('.sl-highlight').count(),1);
 await page.locator('#sl-gaps').check();assert.equal(await page.locator('#sl-left article').count(),1);await page.locator('#sl-gaps').uncheck();
 await page.locator('#sl-search').fill('linked@example.invalid');assert.equal(await page.locator('#sl-left article').count(),1);assert.equal(await page.locator('#sl-right article').count(),1);
 await page.locator('#sl-search').fill('');await page.screenshot({path:'/tmp/shopping-links.png',fullPage:true});assert.deepEqual(errors,[]);
 await browser.close();console.log('Connections, independent z2 list, missing order, outside-window match, search, focus and XSS checks passed.');
})().catch(e=>{console.error(e);process.exit(1)});
