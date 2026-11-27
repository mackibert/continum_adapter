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
  let starts=0, steps=0, failOnce=true, expectedFrom='', expectedTo='', stall=false, pauseMode=false, proxyFail=false;
  await flow.route('https://shopping-audit.test/**', async route => {
    const url=new URL(route.request().url());
    const action=url.searchParams.get('action');
    if (action) {
      const form=new URLSearchParams(route.request().postData());
      assert.equal(form.get('csrf_token'),'fixture-csrf');
      if (action==='start') { assert.equal(form.get('from'),expectedFrom); assert.equal(form.get('to'),expectedTo); starts++; await route.fulfill({json:{job:'a'.repeat(32)}}); return; }
      steps++;
      if(proxyFail) return route.fulfill({status:524,contentType:'text/html',headers:{'cf-ray':'synthetic-ray'},body:'<html>Proxy timeout</html>'});
      if (pauseMode) await new Promise(resolve=>setTimeout(resolve,200));
      assert.equal(form.get('job'),'a'.repeat(32));
      if (failOnce) { failOnce=false; await route.fulfill({status:503,json:{error:'Synthetic SQL timeout'}}); return; }
      await route.fulfill({json:{job:'a'.repeat(32),done:!stall && steps>=3,scanned:100,total:200,entities:80,phase:'sessions'}}); return;
    }
    await route.fulfill({contentType:'text/html',body:fs.readFileSync(path.join(dir,url.searchParams.has('job')?'list.html':'empty.html'),'utf8')});
  });
  await flow.goto('https://shopping-audit.test/shopping_abgleich.php');
  await flow.getByRole('link',{name:'Letzte 7 Tage prüfen',exact:true}).click();
  await flow.getByText('Synthetic SQL timeout',{exact:true}).waitFor();
  await flow.getByRole('button',{name:'Fortsetzen',exact:true}).click();
  await flow.getByRole('link',{name:'Details',exact:true}).first().waitFor();
  assert.equal(starts,1,'Resume must not create a new job');
  assert.equal(steps,3,'Failed step retried then continued');
  assert.match(flow.url(),/job=a{32}/);
  await flow.goto('https://shopping-audit.test/shopping_abgleich.php');
  expectedFrom='2026-09-01'; expectedTo='2026-09-30';
  await flow.getByLabel('Von',{exact:true}).fill(expectedFrom);
  await flow.getByLabel('Bis (einschließlich)',{exact:true}).fill(expectedTo);
  await flow.getByRole('button',{name:'Zeitraum prüfen',exact:true}).click();
  await flow.getByRole('link',{name:'Details',exact:true}).first().waitFor();
  assert.equal(starts,2,'Custom range starts a new scoped run');
  await flow.goto('https://shopping-audit.test/shopping_abgleich.php');
  expectedFrom='';expectedTo='';stall=true;steps=0;
  await flow.getByRole('link',{name:'Letzte 7 Tage prüfen',exact:true}).click();
  await flow.getByText('Kein Fortschritt. Lauf angehalten; bitte neu prüfen.',{exact:true}).waitFor();
  assert.equal(steps,2,'Repeated cursor stops instead of looping');
  await flow.goto('https://shopping-audit.test/shopping_abgleich.php');
  stall=false;pauseMode=true;steps=0;
  await flow.getByRole('link',{name:'Letzte 7 Tage prüfen',exact:true}).click();
  await flow.locator('#sa-pause').click();
  await flow.locator('#sa-progress-text').filter({hasText:'Pausiert.'}).waitFor();
  assert.equal(steps,1,'Pause finishes in-flight request only');
  await flow.goto('https://shopping-audit.test/shopping_abgleich.php');
  proxyFail=true;pauseMode=false;steps=0;
  await flow.getByRole('link',{name:'Letzte 7 Tage prüfen',exact:true}).click();
  await flow.locator('#sa-progress-text').filter({hasText:'HTTP 524'}).waitFor();
  assert.match(await flow.locator('#sa-progress-text').innerText(),/synthetic-ray/);
  assert.doesNotMatch(await flow.locator('#sa-progress-text').innerText(),/Anmeldung prüfen/);
  assert.equal(steps,1,'Non-JSON proxy failure stops and retains resume');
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
  await recovery.getByRole('button',{name:'Jetzt als z2-Bestellung anlegen',exact:true}).click();
  await recovery.getByText('Abgeschlossen',{exact:true}).waitFor();
  assert.equal(creates,1);
  assert.equal(await recovery.locator('#sr-confirm').isVisible(),false);
  assert.equal(await recovery.locator('#sr-bc').innerText(),'Bestätigt');
  assert.equal(await recovery.locator('#sr-mail, #sr-sent').count(),0);
  await recovery.screenshot({path:path.join(dir,'recovery.png'),fullPage:true});
  await recovery.close();
  const reconcile=await browser.newPage();
  reconcile.on('pageerror',e=>errors.push(e.message));
  reconcile.on('dialog',d=>d.accept());
  let rc={processed:0,created:0,found:0,missing:0,review:0,unknown:0,done:false,results:[]};
  let repairCalls=0, failRepair=true;
  await reconcile.route('https://shopping-reconcile.test/**',async route=>{
    const action=new URL(route.request().url()).searchParams.get('action');
    if (!action) return route.fulfill({contentType:'text/html',body:fs.readFileSync(path.join(dir,'reconcile.html'),'utf8')});
    const form=new URLSearchParams(route.request().postData());
    assert.equal(form.get('csrf_token'),'fixture-csrf');assert.equal(form.get('job'),'a'.repeat(32));
    if (action==='reconcile_status') return route.fulfill({json:rc});
    assert.equal(action,'reconcile_step');repairCalls++;
    if (failRepair && repairCalls===2) {failRepair=false;return route.fulfill({status:503,json:{error:'Synthetic reconcile interruption'}});}
    rc.processed++;rc.created++;rc.found++;
    rc.results.push({id:rc.processed,session:'Synthetic '+rc.processed,message:'BC bestätigt'});
    rc.done=rc.processed===2;return route.fulfill({json:rc});
  });
  await reconcile.goto('https://shopping-reconcile.test/shopping_abgleich.php');
  assert.equal(repairCalls,0,'No automatic mutations on page load');
  await reconcile.locator('#sc-run').click();
  await reconcile.getByText(/Angehalten: Synthetic reconcile interruption/).waitFor();
  assert.equal(rc.processed,1);
  await reconcile.locator('#sc-run').click();
  await reconcile.getByRole('button',{name:'Abgleich abgeschlossen',exact:true}).waitFor();
  assert.equal(rc.processed,2);assert.equal(repairCalls,3);assert(await reconcile.locator('#sc-run').isDisabled());
  await reconcile.reload();
  await reconcile.getByRole('button',{name:'Abgleich abgeschlossen',exact:true}).waitFor();
  assert.equal(repairCalls,3,'Reload reads saved result only');
  await reconcile.close();
  assert.deepEqual(errors, []);
  await browser.close();
  console.log('Browser views, mobile, timeout/resume and explicit order preview/confirmation flow passed.');
})().catch(error => { console.error(error); process.exit(1); });
