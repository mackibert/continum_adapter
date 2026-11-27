// @ts-check
/**
 * Tiefer Smoke-/E2E-Test für die Online-Sprechstunde auf herzstiftung.de.
 *
 * Ablauf:
 *   0. Startseite des Formulars öffnen und Overlays (Cookiebot + Eye-Able) wegklicken.
 *   1. Sicherstellen, dass ein Mitglied angemeldet ist. Erkennung über die
 *      Hauptnavigation: zeigt sie "Login" (Schloss-Icon), ist niemand angemeldet →
 *      dann wird eingeloggt. Danach muss "Logout" (offenes Schloss) erscheinen.
 *      Fehlt "Logout", ist das der erste handfeste Fehler (Test bricht ab).
 *   2. Sprechstunden-Formular aufrufen und ausfüllen
 *      (Frage = "Automatischer Testlauf", Geburtsdatum 13.03.1970, Größe 192, Gewicht 100)
 *      sowie beide Pflicht-Einwilligungen setzen.
 *   3. Button "Zur Zusammenfassung" klicken (Vorschau).
 *   4. Button "Formular senden" klicken → Bestätigung "Danke für Ihre Anfrage".
 *
 * Jeder Schritt wird per Screenshot dokumentiert (Report-Anhang + Datei unter
 * test-results/sprechstunde/).
 *
 * ⚠ ACHTUNG: Schritt 4 sendet eine ECHTE Sprechstunden-Anfrage ab (Text
 * "Automatischer Testlauf"). Mit SPRECH_SUBMIT=0 wird der finale Versand
 * übersprungen (Vorschau bleibt der letzte Schritt).
 *
 * Anmeldedaten kommen aus der Umgebung (SPRECH_EMAIL / SPRECH_PASSWORD) mit
 * Fallback auf die vorgegebenen Testzugangsdaten. Für den produktiven Einsatz
 * sollten die Zugangsdaten ausschließlich über .env gesetzt werden.
 */
const { test, expect } = require('@playwright/test');
const fs   = require('fs');
const path = require('path');

const FORM_URL = 'https://herzstiftung.de/herz-sprechstunde/online-sprechstunde';
const EMAIL    = process.env.SPRECH_EMAIL    || 'schramm@objectix.de';
const PASSWORD = process.env.SPRECH_PASSWORD || 'MackiBert1!';

const SHOT_DIR = path.resolve(__dirname, '../test-results/sprechstunde');

let shotIndex = 0;

/** Screenshot machen: als Report-Anhang UND als Datei ablegen. */
async function shot(page, testInfo, name) {
  shotIndex += 1;
  const file = `${String(shotIndex).padStart(2, '0')}_${name}.png`;
  if (!fs.existsSync(SHOT_DIR)) fs.mkdirSync(SHOT_DIR, { recursive: true });
  const buf = await page.screenshot({ fullPage: true });
  fs.writeFileSync(path.join(SHOT_DIR, file), buf);
  await testInfo.attach(file, { body: buf, contentType: 'image/png' });
}

/** Cookiebot- und Eye-Able-Overlays best-effort schließen. */
async function dismissOverlays(page) {
  // Cookiebot: "Cookies zulassen" (Allow all) — Einwilligung wird im Context gespeichert.
  try {
    const accept = page.locator('#CybotCookiebotDialogBodyLevelButtonLevelOptinAllowAll');
    if (await accept.isVisible({ timeout: 8000 }).catch(() => false)) {
      await accept.click();
      await page.locator('#CybotCookiebotDialog')
        .waitFor({ state: 'hidden', timeout: 5000 }).catch(() => {});
    }
  } catch { /* kein Cookiebot sichtbar */ }

  // Sicherheitsnetz: verbliebene Cookiebot-Knoten inkl. Underlay entfernen,
  // damit sie keine Klicks abfangen (Einwilligung wurde oben bereits gesetzt).
  await page.evaluate(() => {
    document.querySelectorAll(
      '#CybotCookiebotDialog, #CybotCookiebotDialogBodyUnderlay, [id^="CybotCookiebotDialog"]'
    ).forEach(el => { if (/Dialog|Underlay/.test(el.id)) el.remove(); });
  }).catch(() => {});

  // Eye-Able-Assistent: falls beim Erststart ein Intro-Dialog erscheint, wegklicken.
  try {
    const eyeClose = page.locator(
      '[aria-label*="Eye-Able" i][aria-label*="schließen" i], ' +
      '[title*="Eye-Able" i][title*="schließen" i], ' +
      '.eyeAble-modal-close, .eyeable-close, [id*="eyeAble" i] [class*="close" i]'
    ).first();
    if (await eyeClose.isVisible({ timeout: 2000 }).catch(() => false)) {
      await eyeClose.click().catch(() => {});
    } else {
      // Fallback: ein evtl. offenes Overlay per Escape schließen
      await page.keyboard.press('Escape').catch(() => {});
    }
  } catch { /* kein Eye-Able-Dialog */ }
}

/**
 * Login-Status über die Hauptnavigation ermitteln.
 * Logged-in ⇔ "Logout"-Zustand (offenes Schloss / .c-login-field--logout) ist aktiv.
 */
function isLoggedIn(page) {
  return page.evaluate(() => {
    const shown = el => !!el && el.offsetParent !== null;
    const logout  = document.querySelector('.c-login-field--logout');
    const login   = document.querySelector('.c-login-field--default');
    if (shown(logout) && !shown(login)) return true;
    if (shown(login) && !shown(logout)) return false;
    // Fallback: Navigations-Icons (Schloss offen = eingeloggt)
    const unlocked = document.querySelector('button.is-nav-icon-unlocked');
    const locked   = document.querySelector('button.is-nav-icon-locked');
    if (unlocked && unlocked.offsetParent !== null) return true;
    if (locked   && locked.offsetParent   !== null) return false;
    return false;
  });
}

/** Hakt eine (opacity:0) Consent-Checkbox zuverlässig an (Klick aufs Label). */
async function checkConsent(page, name) {
  const cb = page.locator(`input[name="${name}"]`);
  if (!(await cb.isChecked().catch(() => false))) {
    await page.evaluate((nm) => {
      const el = document.querySelector(`input[name="${nm}"]`);
      if (!el) throw new Error('Checkbox nicht gefunden: ' + nm);
      (el.closest('label') || el).click();               // gestyltes Label togglet die Box
      if (!el.checked) {                                  // Sicherheitsnetz
        el.checked = true;
        el.dispatchEvent(new Event('change', { bubbles: true }));
      }
    }, name);
  }
  await expect(cb, `Einwilligungs-Checkbox "${name}" muss gesetzt sein`).toBeChecked();
}

/** Klickt ein Element robust (normaler Klick, Fallback: DOM-Klick). */
async function clickRobust(page, locator) {
  await locator.scrollIntoViewIfNeeded({ timeout: 3000 }).catch(() => {});
  try {
    await locator.click({ timeout: 8000 });
  } catch {
    // Fallback: direkter DOM-Klick, falls Overlays/Animationen den Klick blockieren.
    await locator.evaluate(el => el.click());
  }
}

/** Setzt den Wert eines (ggf. verdeckten) Inputs zuverlässig via nativem Setter. */
async function setNativeValue(page, selector, value) {
  await page.evaluate(([sel, val]) => {
    const el = document.querySelector(sel);
    if (!el) throw new Error('Feld nicht gefunden: ' + sel);
    const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set;
    setter.call(el, val);
    el.dispatchEvent(new Event('input',  { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
  }, [selector, value]);
}

/** Login über das Header-Formular (#dhs-adapter-login-form) durchführen. */
async function login(page) {
  // "Login" in der Navigation anklicken (öffnet das Login-Widget) — best effort.
  await page.locator('button.is-nav-icon-locked').first().click({ timeout: 3000 }).catch(() => {});

  // Inputs sind visibility:hidden → Werte via nativen Value-Setter setzen.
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
    page.waitForNavigation({ waitUntil: 'networkidle', timeout: 20000 }).catch(() => {}),
    page.evaluate(() => document.querySelector('form#dhs-adapter-login-form').submit()),
  ]);
  await page.waitForLoadState('networkidle').catch(() => {});
}

test.describe('Herzstiftung.de — Online-Sprechstunde (Deep-Test)', () => {

  test('Login-Check + Sprechstunden-Formular bis zur Zusammenfassung', async ({ page }, testInfo) => {
    shotIndex = 0;

    // ── Schritt 0: Formularseite öffnen, Overlays schließen ──────────────────
    await test.step('Formularseite öffnen und Overlays schließen', async () => {
      const resp = await page.goto(FORM_URL, { waitUntil: 'domcontentloaded' });
      expect(resp?.status(), 'Sprechstunden-Seite muss mit HTTP 200 laden').toBe(200);
      await dismissOverlays(page);
      await page.waitForLoadState('networkidle').catch(() => {});
      await shot(page, testInfo, 'startseite');
    });

    // ── Schritt 1: Sicherstellen, dass angemeldet ────────────────────────────
    await test.step('Anmeldung prüfen und ggf. einloggen', async () => {
      if (!(await isLoggedIn(page))) {
        await login(page);
        // Nach dem Login zurück auf die Formularseite (Login kann umleiten).
        await page.goto(FORM_URL, { waitUntil: 'domcontentloaded' });
        await dismissOverlays(page);
        await page.waitForLoadState('networkidle').catch(() => {});
      }

      const loggedIn = await isLoggedIn(page);
      await shot(page, testInfo, loggedIn ? 'angemeldet' : 'login-fehlgeschlagen');

      // Erster handfester Fehler, wenn "Logout" nicht erscheint.
      expect(
        loggedIn,
        'Nach dem Login muss in der Hauptnavigation "Logout" erscheinen — Anmeldung fehlgeschlagen.'
      ).toBeTruthy();
    });

    // ── Schritt 2: Formular ausfüllen ────────────────────────────────────────
    await test.step('Sprechstunden-Formular ausfüllen', async () => {
      // Anliegen (optional) — auf "Sonstiges" setzen, falls vorhanden.
      await page.selectOption('#edit-issue', { label: 'Sonstiges' }).catch(() => {});

      // Ihre Frage *
      await page.fill('#edit-question', 'Automatischer Testlauf');

      // Geburtsdatum * — natives <input type="date"> (liegt unter einem Widget):
      // Wert per nativem Setter als ISO-Datum (JJJJ-MM-TT) setzen.
      await setNativeValue(page, '#edit-birthdate', '1970-03-13');

      // Größe / Gewicht (native Setter, da teils verdeckt)
      await setNativeValue(page, '#edit-height', '192');
      await setNativeValue(page, '#edit-weight', '100');

      // Kurzkontrolle der Pflichtangaben
      await expect(page.locator('#edit-question')).toHaveValue('Automatischer Testlauf');
      await expect(page.locator('#edit-birthdate')).toHaveValue('1970-03-13');

      // Pflicht-Einwilligungen: ohne diese löst "Zur Zusammenfassung" nichts aus.
      await checkConsent(page, 'privacy[]');     // "Ich willige ein, dass meine personenbezogenen Daten …"
      await checkConsent(page, 'disclaimer[]');  // "Ich stimme folgendem Haftungsausschluss zu …"

      await page.locator('#edit-question').scrollIntoViewIfNeeded().catch(() => {});
      await shot(page, testInfo, 'formular-ausgefuellt');
    });

    // ── Schritt 3: Zur Zusammenfassung ───────────────────────────────────────
    await test.step('Button "Zur Zusammenfassung" klicken', async () => {
      // Sicherstellen, dass kein Overlay den Klick abfängt.
      await dismissOverlays(page);

      const btn = page.getByRole('button', { name: 'Zur Zusammenfassung' });
      await expect(btn, 'Button "Zur Zusammenfassung" muss vorhanden sein').toBeVisible();
      await clickRobust(page, btn);

      // Auf die Zusammenfassungs-/Vorschauansicht warten.
      await page.waitForLoadState('networkidle').catch(() => {});
      await expect(
        page.locator('button[data-drupal-selector="edit-form-submit-button"]'),
        'Zusammenfassung muss erscheinen (Button "Formular senden")'
      ).toBeVisible({ timeout: 10000 });
      await shot(page, testInfo, 'zusammenfassung');
    });

    // ── Schritt 4: Formular senden ───────────────────────────────────────────
    await test.step('Button "Formular senden" klicken', async () => {
      const submitBtn = page.locator('button[data-drupal-selector="edit-form-submit-button"]');
      await expect(submitBtn, 'In der Zusammenfassung muss "Formular senden" erscheinen').toBeVisible();

      // Sicherheitsschalter: SPRECH_SUBMIT=0 unterdrückt den echten Versand.
      if (process.env.SPRECH_SUBMIT === '0') {
        testInfo.annotations.push({ type: 'info', description: 'SPRECH_SUBMIT=0 → Formular NICHT gesendet.' });
        await shot(page, testInfo, 'senden-uebersprungen');
        return;
      }

      await dismissOverlays(page);
      await clickRobust(page, submitBtn);
      await page.waitForLoadState('networkidle').catch(() => {});
      await page.waitForTimeout(2500);

      // Erfolg: Bestätigungsmeldung "Danke für Ihre Anfrage" erscheint.
      await expect(
        page.getByText(/Danke für Ihre Anfrage/i).first(),
        'Nach dem Absenden muss die Bestätigung "Danke für Ihre Anfrage" erscheinen'
      ).toBeVisible({ timeout: 15000 });
      await shot(page, testInfo, 'gesendet');
    });
  });

});
