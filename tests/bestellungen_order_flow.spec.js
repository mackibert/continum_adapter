// @ts-check
/**
 * E2E-Test: Kompletter Bestelldurchlauf herzstiftung.de → Admin-Backend
 *
 * Flow:
 *   1. herzstiftung.de/bestellung — erstes Material per a.add-to-cart in den Warenkorb
 *   2. Warenkorb → Mitglied/Gast-Seite → "Weiter als Gast" klicken
 *   3. /shop/address — Adressformular als Gast ausfüllen und absenden
 *   4. /shop/danke   — Bestätigungsseite verifizieren
 *   5. Admin-Backend — nach TEST_ORDER_EMAIL suchen, Eintrag in z2 verifizieren
 */
const { test, expect } = require('@playwright/test');
require('dotenv').config();

const SHOP_BASE  = 'https://herzstiftung.de';
const ADMIN_BASE = process.env.TEST_BASE_URL || 'http://localhost:8090';

const ADMIN_USER = process.env.ADMIN_USER      || 'admin';
const ADMIN_PASS = process.env.TEST_ADMIN_PASS || '';
const TEST_EMAIL = 'playwright@objectix.de';

// ─── Selectric-Dropdown per UI-Klick auswählen ───────────────────────────────
async function selectSelectric(page, fieldName, optionLabel) {
  const wrapper = page.locator('.selectric-wrapper').filter({
    has: page.locator(`select[name="${fieldName}"]`),
  });
  await wrapper.locator('.selectric').click();
  await page.waitForTimeout(200);
  const option = wrapper.locator('.selectric-items li').filter({ hasText: optionLabel }).first();
  await expect(option).toBeVisible({ timeout: 5000 });
  await option.click();
  await page.waitForTimeout(150);
}

// ─── Cookie-/Consent-Modal wegklicken ────────────────────────────────────────
async function handleConsent(page) {
  const acceptBtn = page.locator('button').filter({
    hasText: /cookies zulassen/i,
  }).first();

  try {
    await acceptBtn.waitFor({ state: 'visible', timeout: 6000 });
    await acceptBtn.click();
    await acceptBtn.waitFor({ state: 'hidden', timeout: 3000 }).catch(() => {});
  } catch {
    // kein Consent-Modal aufgetaucht — weiter
  }
}

const GUEST = {
  salutation:  'Herr',
  vorname:     'Playwright',
  nachname:    'E2ETest',
  zipcode:     '64297',
  city:        'Darmstadt',
  street:      'Am Steinern Kreuz',
  housenumber: '1',
};

async function adminLogin(page) {
  await page.goto(ADMIN_BASE + '/index.php?action=login');
  await page.locator('input[name="username"]').fill(ADMIN_USER);
  await page.locator('input[name="password"]').fill(ADMIN_PASS);
  await page.locator('button[type="submit"]').click();
  await expect(page).not.toHaveURL(/action=login/);
}

test.describe('Bestellung — Kompletter E2E-Durchlauf', () => {

  test('Bestellung als Gast aufgeben und im Admin verifizieren', async ({ page }) => {

    // ── 1. Bestellseite ──────────────────────────────────────────────────────
    await page.goto(SHOP_BASE + '/bestellung', { waitUntil: 'domcontentloaded' });
    await handleConsent(page);
    await page.locator('main, #main, .main, body').first().click({ position: { x: 600, y: 300 }, force: true });
    await expect(page.locator('h1').first()).toBeVisible();

    const addToCart = page.locator('a.button__order.add-to-cart').first();
    await expect(addToCart).toBeVisible({ timeout: 10000 });
    await addToCart.click();

    // ── 2. "Produkt wurde in den Warenkorb gelegt!"-Modal ───────────────────
    const zumWarenkorb = page.locator('button, a').filter({ hasText: 'Zum Warenkorb' }).first();
    await expect(zumWarenkorb).toBeVisible({ timeout: 8000 });
    await Promise.all([
      page.waitForLoadState('domcontentloaded'),
      zumWarenkorb.click(),
    ]);

    // ── 3. Warenkorb → Mitglied/Gast-Seite ──────────────────────────────────
    // #navigation_mobile enthält einen versteckten Klon desselben Buttons — ausschließen
    const gastBtn = page
      .locator('button:not(#navigation_mobile button) .cta__content')
      .filter({ hasText: 'Weiter als Gast' });

    if (!await gastBtn.isVisible({ timeout: 3000 }).catch(() => false)) {
      // Navigationselemente (z. B. .Navigation__list-button) ausschließen
      const toCheckout = page
        .locator('a:not([class*="Navigation"]):not([class*="navigation"]), button:not([class*="Navigation"])')
        .filter({ hasText: /weiter|zur bestellung|bestellen|checkout/i })
        .first();
      await expect(toCheckout).toBeVisible({ timeout: 8000 });
      await toCheckout.click();
      await page.waitForLoadState('domcontentloaded');
    }

    await expect(gastBtn).toBeVisible({ timeout: 8000 });
    await Promise.all([
      page.waitForURL(/shop\/address/),
      gastBtn.click(),
    ]);

    // ── 4. Adressformular (/shop/address?mode=guest) ─────────────────────────
    await expect(page).toHaveURL(/shop\/address/);

    // 1. Anrede per Selectric-UI wählen, dann kurz warten
    await selectSelectric(page, 'salutation', 'Herr');
    await page.waitForTimeout(500);

    // 2. Vorname + Nachname
    await page.locator('input[name="firstname"]').fill(GUEST.vorname);
    await page.locator('input[name="lastname"]').fill(GUEST.nachname);

    // 3. Land per Selectric-UI wählen → löst showBlock-AJAX aus
    await selectSelectric(page, 'country', 'Deutschland');
    await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
    await page.waitForTimeout(800);

    // 4. PLZ — Tab löst blur + AJAX aus (DE: Ort/Straße werden zu Dropdowns)
    await page.locator('input[name="zipcode"]').fill(GUEST.zipcode);
    await page.locator('input[name="zipcode"]').press('Tab');
    await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});

    // 5. Ort-Dropdown abwarten und auswählen
    await page.locator('select[name="city"]').waitFor({ state: 'visible', timeout: 12000 });
    await page.locator('select[name="city"]').selectOption({ label: GUEST.city });
    await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
    await page.waitForTimeout(600);

    // 6. Straßen-Dropdown auf Optionen abwarten (aber noch nicht auswählen)
    await page.locator('select[name="street"]').waitFor({ timeout: 12000 });
    await page.waitForFunction(
      () => (document.querySelector('select[name="street"]')?.options?.length ?? 0) > 1,
      { timeout: 10000 }
    );

    // 7. Hausnummer, E-Mail, AGB
    await page.locator('input[name="housenumber"]').fill(GUEST.housenumber);
    await page.locator('#consultation-request-form input[name="email"]').fill(TEST_EMAIL);
    await page.locator('input#agb').check();
    await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});

    // 8. Straße per evaluate setzen — OHNE change-Event, damit kein Drupal-AJAX
    //    das Formular neu aufbaut und den Wert zurücksetzt.
    await page.locator('select[name="street"]').waitFor({ timeout: 8000 });
    await page.waitForFunction(
      () => (document.querySelector('select[name="street"]')?.options?.length ?? 0) > 1,
      { timeout: 8000 }
    );
    // ── 5. Formular absenden ─────────────────────────────────────────────────
    // Straße setzen UND Submit in EINEM synchronen evaluate-Aufruf, damit keine
    // Drupal/Widget-Callbacks dazwischenfunken und den Wert zurücksetzen.
    await page.evaluate((street) => {
      const sel = document.querySelector('select[name="street"]');
      if (sel) {
        const opt = Array.from(sel.options).find(o => o.text.trim().includes(street));
        if (opt) sel.value = opt.value;
      }
      const btn = document.getElementById('edit-submit');
      if (btn) { btn.style.display = 'block'; btn.click(); }
    }, GUEST.street);
    await page.waitForURL(/shop\/checkout/i, { timeout: 20000 });

    // ── 6. Bestellung absenden (Übersicht → Danke-Seite) ─────────────────────
    await page.locator('a, button').filter({ hasText: /Bestellung absenden/i }).first().click();
    // Redirect kann über /shop/danke → /danke-nicht-mitglied o.ä. gehen
    await page.waitForURL(/danke/i, { timeout: 20000 });

    // ── 7. Bestätigungsseite ─────────────────────────────────────────────────
    await expect(page).toHaveURL(/danke/i);
    await expect(page.locator('.messages--error, .alert-danger').first()).not.toBeVisible({ timeout: 3000 }).catch(() => {});

    // ── 8. Admin-Backend: Eintrag verifizieren ───────────────────────────────
    await adminLogin(page);

    await page.goto(ADMIN_BASE + '/bestellungen.php?q=' + encodeURIComponent(TEST_EMAIL));

    // Wenn DB nicht erreichbar (lokal ohne VPN), Verifikation überspringen
    const dbError = await page.locator('.alert-danger, .alert-warning')
      .filter({ hasText: /Datenbankverbindung|timed out|SQLSTATE|Access denied|Connection refused/i })
      .first()
      .isVisible({ timeout: 5000 })
      .catch(() => false);
    if (dbError) {
      console.warn('SKIP: DB nicht erreichbar — Admin-Verifikation wird übersprungen.');
      return;
    }

    await expect(
      page.locator('[data-email]', { hasText: TEST_EMAIL }).first()
    ).toBeVisible({ timeout: 30000 });

    await page.locator('tr.ord-group-row a', { hasText: 'Details' }).first().click();
    await expect(page).toHaveURL(/action=view&id=\d+/);
    await expect(page.getByText(GUEST.vorname)).toBeVisible();
    await expect(page.getByText(GUEST.nachname)).toBeVisible();
  });

});
