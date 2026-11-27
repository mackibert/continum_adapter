// @ts-check
/**
 * Login-Tests für das Mitglieder-Portal auf herzstiftung.de
 *
 * Die Login-Seite verwendet ein Drupal-Formular mit visibility:hidden-Inputs
 * und floating Labels. Befüllung erfolgt via JS-ValueSetter + input-Event,
 * Submit via form.submit(). Erfolg/Fehler ist am HTTP-Statuscode erkennbar:
 *   200 = fehlgeschlagen (bleibt auf Seite)
 *   303 = erfolgreich (Redirect, danach Logout-Container sichtbar)
 */
const { test, expect } = require('@playwright/test');

const LOGIN_URL = 'https://herzstiftung.de/service-und-aktuelles/mitglieder-und-spenderservice/fragen-login';
const EMAIL     = process.env.HERZSTIFTUNG_LOGIN_EMAIL || '';
const PASSWORD  = process.env.HERZSTIFTUNG_LOGIN_PASSWORD || '';

async function fillLoginForm(page, email, password) {
  await page.goto(LOGIN_URL, { waitUntil: 'networkidle' });
  // Native HTML-Inputs sind visibility:hidden — direkte JS-Befüllung nötig
  await page.evaluate(([e, p]) => {
    const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set;
    const em = document.querySelector('#edit-email');
    const pw = document.querySelector('#edit-password');
    setter.call(em, e); em.dispatchEvent(new Event('input', { bubbles: true }));
    setter.call(pw, p); pw.dispatchEvent(new Event('input', { bubbles: true }));
  }, [email, password]);
}

test.describe('Herzstiftung.de — Mitglieder-Login', () => {

  test('Login-Seite lädt korrekt', async ({ page }) => {
    const resp = await page.goto(LOGIN_URL, { waitUntil: 'domcontentloaded' });

    expect(resp?.status()).toBe(200);
    await expect(page).toHaveTitle(/Login.*Herzstiftung/i);
    await expect(page.locator('form#dhs-adapter-login-form')).toBeAttached();
    await expect(page.locator('#edit-email')).toBeAttached();
    await expect(page.locator('#edit-password')).toBeAttached();
  });

  test('Fehlerhafte Anmeldung — Server antwortet mit HTTP 200 (kein Redirect)', async ({ page }) => {
    await fillLoginForm(page, 'falsch@example.com', 'falschespasswort');

    const [response] = await Promise.all([
      page.waitForResponse(
        r => r.request().method() === 'POST' && r.url() === LOGIN_URL,
        { timeout: 12000 }
      ),
      page.evaluate(() => document.querySelector('form#dhs-adapter-login-form').submit()),
    ]);

    // 200 = kein Redirect = Login fehlgeschlagen
    expect(response.status()).toBe(200);
    await page.waitForLoadState('networkidle');
    await expect(page).toHaveURL(LOGIN_URL);
    // Login-Formular ist weiterhin sichtbar
    await expect(page.locator('.c-login-field--default')).toBeVisible();
    // Logout-Bereich bleibt verborgen
    await expect(page.locator('.c-login-field--logout')).not.toBeVisible();
  });

  test('Erfolgreiche Anmeldung — Server antwortet mit HTTP 303, Logout-Button erscheint', async ({ page }) => {
    test.skip(!EMAIL || !PASSWORD, 'HERZSTIFTUNG_LOGIN_EMAIL und HERZSTIFTUNG_LOGIN_PASSWORD müssen lokal gesetzt sein.');
    await fillLoginForm(page, EMAIL, PASSWORD);
    const [response] = await Promise.all([
      page.waitForResponse(
        r => r.request().method() === 'POST' && r.url() === LOGIN_URL,
        { timeout: 12000 }
      ),
      page.evaluate(() => document.querySelector('form#dhs-adapter-login-form').submit()),
    ]);

    // 303 = Redirect = Login erfolgreich
    expect(response.status()).toBe(303);
    await page.waitForLoadState('networkidle');
    // Logout-Bereich ist jetzt sichtbar
    await expect(page.locator('.c-login-field--logout')).toBeVisible();
    await expect(page.locator('#c-login-form-submit')).toBeVisible();
    await expect(page.locator('#c-login-form-submit')).toHaveText('Ausloggen');
    // Login-Formular ist verschwunden
    await expect(page.locator('.c-login-field--default')).not.toBeVisible();
  });

});
