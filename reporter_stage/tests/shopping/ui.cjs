const { chromium } = require('playwright');
const path = require('node:path');
const assert = require('node:assert/strict');
const fs = require('node:fs');
(async () => {
  const dir = process.argv[2] || '/tmp/shopping-audit-preview';
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1440, height: 1050 } });
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  for (const mode of ['list', 'detail', 'empty', 'error']) {
    await page.goto('file://' + path.join(dir, mode + '.html'), { waitUntil: 'networkidle' });
    await page.getByRole('heading', { name: 'Shopping → z2', exact: true }).waitFor();
    if (mode === 'list') {
      assert.equal(await page.locator('tbody tr').count(), 4);
      assert.equal(await page.getByRole('link', { name: 'Details', exact: true }).count(), 4);
      await page.getByLabel('Ergebnis', { exact: true }).selectOption('positions');
      await page.getByLabel('Suche im geprüften Zeitraum').fill('Muster');
      assert.equal(await page.locator('input[name=job]').count(), 1);
      await page.getByLabel('Ergebnis', { exact: true }).selectOption('');
      await page.getByLabel('Suche im geprüften Zeitraum').fill('');
    }
    if (mode === 'detail') {
      assert.match(await page.locator('body').innerText(), /•••• 1234/);
      assert.equal(await page.locator('details[open]').count(), 1);
    }
    if (mode === 'error') assert.match(await page.getByRole('alert').innerText(), /Prüfung nicht abgeschlossen/);
    await page.screenshot({ path: path.join(dir, mode + '.png'), fullPage: true });
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('file://' + path.join(dir, 'detail.html'), { waitUntil: 'networkidle' });
  await page.screenshot({ path: path.join(dir, 'detail-mobile.png'), fullPage: true });
  // Exercise the actual progress JavaScript with controlled HTTP responses.
  const flow = await browser.newPage();
  flow.on('pageerror', error => errors.push(error.message));
  let starts=0, steps=0, failOnce=true;
  await flow.route('https://shopping-audit.test/**', async route => {
    const url=new URL(route.request().url());
    const action=url.searchParams.get('action');
    if (action) {
      const form=new URLSearchParams(route.request().postData());
      assert.equal(form.get('csrf_token'),'fixture-csrf');
      if (action==='start') { starts++; await route.fulfill({json:{job:'a'.repeat(32)}}); return; }
      steps++;
      assert.equal(form.get('job'),'a'.repeat(32));
      if (failOnce) { failOnce=false; await route.fulfill({status:503,json:{error:'Synthetic SQL timeout'}}); return; }
      await route.fulfill({json:{job:'a'.repeat(32),done:steps>=3,scanned:100,total:200,entities:80,phase:'sessions'}}); return;
    }
    await route.fulfill({contentType:'text/html',body:fs.readFileSync(path.join(dir,url.searchParams.has('job')?'list.html':'empty.html'),'utf8')});
  });
  await flow.goto('https://shopping-audit.test/shopping_abgleich.php');
  await flow.getByRole('link',{name:'Letzte 3 Tage prüfen',exact:true}).click();
  await flow.getByText('Synthetic SQL timeout',{exact:true}).waitFor();
  await flow.getByRole('button',{name:'Fortsetzen',exact:true}).click();
  await flow.getByRole('link',{name:'Details',exact:true}).first().waitFor();
  assert.equal(starts,1,'Resume must not create a new job');
  assert.equal(steps,3,'Failed step retried then continued');
  assert.match(flow.url(),/job=a{32}/);
  await flow.close();
  const recovery=await browser.newPage();
  recovery.on('pageerror',error=>errors.push(error.message));
  let creates=0, previews=0;
  await recovery.route('https://shopping-recovery.test/**',async route=>{
    const action=new URL(route.request().url()).searchParams.get('action');
    if (!action) return route.fulfill({contentType:'text/html',body:fs.readFileSync(path.join(dir,'recovery.html'),'utf8')});
    const form=new URLSearchParams(route.request().postData());
    assert.equal(form.get('csrf_token'),'fixture-csrf');
    if(action==='recover_status') return route.fulfill({json:{workflow:null}});
    if(action==='recover_preview') {
      previews++;
      return route.fulfill({json:{fingerprint:'fixture-fingerprint',proof:'fixture-proof',at:123,
        target:'BC test',preview:{identifikation:'V2020-43',recipient:'test@example.invalid',
          full_name:'Test Person',address:{strasse:'Test 1',plz:'12345',ort:'Testort',land:'DE'},payment:'VORKASSE',
          lines:[{name:'Testartikel',item_id:'A',qty:2,line:7}]}}});
    }
    assert.equal(action,'recover_create'); creates++;
    assert.equal(form.get('proof'),'fixture-proof');
    assert.equal(form.get('fingerprint'),'fixture-fingerprint');
    return route.fulfill({json:{workflow:{identifikation:'V2020-43',z2_ids:[99],bc:'sent',message:'Abgeschlossen'}}});
  });
  await recovery.goto('https://shopping-recovery.test/shopping_abgleich.php');
  assert.equal(creates,0);
  await recovery.getByRole('button',{name:'Aktuelle Bestellung prüfen',exact:true}).click();
  await recovery.locator('#sr-plan').waitFor({state:'visible'});
  assert.equal(previews,1); assert.equal(creates,0,'Preview must not submit an order');
  assert.equal(await recovery.locator('#sr-recipient').innerText(),'test@example.invalid');
  await recovery.getByRole('button',{name:'Jetzt Bestellung anlegen und an BC übertragen',exact:true}).click();
  await recovery.getByText('Abgeschlossen',{exact:true}).waitFor();
  assert.equal(creates,1);
  assert.equal(await recovery.locator('#sr-confirm').isVisible(),false);
  assert.equal(await recovery.locator('#sr-bc').innerText(),'Bestätigt');
  assert.equal(await recovery.locator('#sr-mail, #sr-sent').count(),0);
  await recovery.screenshot({path:path.join(dir,'recovery.png'),fullPage:true});
  await recovery.close();
  assert.deepEqual(errors, []);
  await browser.close();
  console.log('Browser views, mobile, timeout/resume and explicit order preview/confirmation flow passed.');
})().catch(error => { console.error(error); process.exit(1); });
