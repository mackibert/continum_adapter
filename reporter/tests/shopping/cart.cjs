const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch({headless:true});
 try {
 const page=await browser.newPage();let writes=0;const errors=[];
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('https://cart.test/**',async route=>{
  const action=new URL(route.request().url()).searchParams.get('action');
  if(!action)return route.fulfill({contentType:'text/html',body:fs.readFileSync(require('node:path').join(process.argv[2]||'/tmp/shopping-audit-preview','cart.html'),'utf8')});
  const form=new URLSearchParams(route.request().postData());assert.equal(form.get('csrf_token'),'fixture-csrf');
  if(action==='cart_status')return route.fulfill({json:{workflow:null}});
  if(action==='cart_preview')return route.fulfill({json:{fingerprint:'hash',proof:'proof',at:123,target:'Keine Übertragung',preview:{identifikation:'B2020-NEU',recipient:'test@example.invalid',full_name:'Test',address:{strasse:'Test 1',plz:'12345',ort:'Test',land:'DE'},payment:'RECHNUNG',lines:[{name:'Artikel',item_id:'A',qty:1,line:28}]}}});
  assert.equal(action,'cart_create');assert.equal(form.get('proof'),'proof');writes++;
  return route.fulfill({json:{workflow:{identifikation:'B2020-123',z2_ids:[99],bc:'manual',message:'z2 angelegt.'}}});
 });
 await page.goto('https://cart.test/shopping_abgleich.php');
 await page.locator('#sr-preview').click();await page.locator('#sr-plan').waitFor({state:'visible'});
 assert.equal(writes,0);assert.match(await page.locator('#sr-ident').innerText(),/bei Anlage/);
 await page.getByRole('button',{name:'Jetzt als z2-Bestellung anlegen',exact:true}).click();
 await page.locator('#sr-status').waitFor({state:'visible'});
 assert.equal(writes,1);assert.equal(await page.locator('#sr-bc').innerText(),'Separat prüfen');
 assert.equal(await page.locator('#sr-launch').isVisible(),false);assert.deepEqual(errors,[]);
 console.log('Cart preview and z2-only creation UI passed (mock responses).');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
