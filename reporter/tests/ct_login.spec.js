const { test, expect } = require('@playwright/test');

const homeUrl  = process.env.CT_HOME_URL || 'https://herzstiftung.de/';
const EMAIL    = process.env.CT_LOGIN_EMAIL || '';
const PASSWORD = process.env.CT_LOGIN_PASSWORD || '';

/** Cookiebot-Dialog + Underlay hart aus dem DOM entfernen (kein Fehler falls nichts da ist). */
async function removeConsentOverlay(page) {
  await page.evaluate(() => {
    document.querySelectorAll('[id^="CybotCookiebotDialog"]').forEach(el => {
      if (/Dialog|Underlay/.test(el.id)) el.remove();
    });
  }).catch(() => {});
}

async function dismissConsent(page) {
  const accept = page.locator('#CybotCookiebotDialogBodyLevelButtonLevelOptinAllowAll');
  await accept.waitFor({ state: 'visible', timeout: 8000 }).catch(() => {});
  if (await accept.isVisible().catch(() => false)) {
    await accept.click().catch(() => {});
    await page.locator('#CybotCookiebotDialog').waitFor({ state: 'hidden', timeout: 5000 }).catch(() => {});
  }
  await removeConsentOverlay(page);
}

/** Login-Status über die Hauptnavigation ermitteln (Schloss offen = eingeloggt). */
function isLoggedIn(page) {
  return page.evaluate(() => {
    const shown = el => !!el && el.offsetParent !== null;
    const logout = document.querySelector('.c-login-field--logout');
    const login  = document.querySelector('.c-login-field--default');
    if (shown(logout) && !shown(login)) return true;
    if (shown(login) && !shown(logout)) return false;
    const unlocked = document.querySelector('button.is-nav-icon-unlocked');
    const locked   = document.querySelector('button.is-nav-icon-locked');
    if (unlocked && unlocked.offsetParent !== null) return true;
    if (locked   && locked.offsetParent   !== null) return false;
    return false;
  });
}

/** Login über das Header-Formular (#dhs-adapter-login-form). */
async function login(page) {
  await page.locator('button.is-nav-icon-locked').first().click({ timeout: 5000 });
  await removeConsentOverlay(page);

  // Inputs sind visibility:hidden — Werte via nativen Value-Setter setzen.
  await page.evaluate(([e, p]) => {
    const form = document.querySelector('form#dhs-adapter-login-form');
    if (!form) throw new Error('Login-Formular (#dhs-adapter-login-form) nicht gefunden.');
    const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set;
    const em = form.querySelector('input[name=email]');
    const pw = form.querySelector('input[name=password]');
    setter.call(em, e); em.dispatchEvent(new Event('input', { bubbles: true }));
    setter.call(pw, p); pw.dispatchEvent(new Event('input', { bubbles: true }));
  }, [EMAIL, PASSWORD]);

  await Promise.all([
    page.waitForLoadState('networkidle', { timeout: 20000 }).catch(() => {}),
    page.evaluate(() => document.querySelector('form#dhs-adapter-login-form').submit()),
  ]);
  await page.waitForLoadState('networkidle').catch(() => {});
}

/** Logout über das Header-Formular ("Ausloggen"-Button, #c-login-form-submit). */
async function logout(page) {
  await page.locator('button.is-nav-icon-unlocked').first().click({ timeout: 5000 });
  await removeConsentOverlay(page);
  await Promise.all([
    page.waitForLoadState('networkidle', { timeout: 20000 }).catch(() => {}),
    page.locator('#c-login-form-submit').click({ timeout: 8000 }),
  ]);
  await page.waitForLoadState('networkidle').catch(() => {});
}

test('Mitglieder-Login und -Logout über die Hauptnavigation', async ({ page }) => {
  test.skip(!EMAIL || !PASSWORD, 'CT_LOGIN_EMAIL und CT_LOGIN_PASSWORD müssen lokal gesetzt sein.');
  await page.goto(homeUrl, { waitUntil: 'domcontentloaded' });
  await dismissConsent(page);

  expect(await isLoggedIn(page), 'Sollte zu Testbeginn abgemeldet sein').toBeFalsy();

  try {
    await login(page);
  } catch (error) {
    const title = await page.title().catch(() => '(kein Titel)');
    const bodyText = await page.locator('body').innerText().then(t => t.slice(0, 300)).catch(() => '(kein Text)');
    console.log(`[ct_login] Diagnose nach Login-Fehlschlag — URL: ${page.url()} | Titel: "${title}"`);
    console.log(`[ct_login] Seiteninhalt (Anfang): ${bodyText.replace(/\s+/g, ' ')}`);
    throw error;
  }
  expect(await isLoggedIn(page), 'Nach dem Login muss "Logout" in der Hauptnavigation erscheinen').toBeTruthy();

  try {
    await logout(page);
  } catch (error) {
    const title = await page.title().catch(() => '(kein Titel)');
    const bodyText = await page.locator('body').innerText().then(t => t.slice(0, 300)).catch(() => '(kein Text)');
    console.log(`[ct_login] Diagnose nach Logout-Fehlschlag — URL: ${page.url()} | Titel: "${title}"`);
    console.log(`[ct_login] Seiteninhalt (Anfang): ${bodyText.replace(/\s+/g, ' ')}`);
    throw error;
  }
  expect(await isLoggedIn(page), 'Nach dem Logout darf "Logout" nicht mehr erscheinen').toBeFalsy();
});
