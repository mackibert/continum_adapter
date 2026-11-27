// @ts-check
/**
 * Smoke-Tests für www.herzstiftung.de
 * Prüft die Verfügbarkeit der wichtigsten Seitenbereiche.
 * Läuft täglich nachts via Schedule.
 */
const { test, expect } = require('@playwright/test');

const BASE = 'https://herzstiftung.de';

// Gemeinsame Prüfung: Seite hat Header und Footer
async function expectPageStructure(page) {
  await expect(page.locator('header, nav').first()).toBeVisible();
  await expect(page.locator('footer').first()).toBeVisible();
}

// Gemeinsame Prüfung: kein Fehler-Indikator im Titel
async function expectNoErrorTitle(page) {
  const title = await page.title();
  expect(title).not.toMatch(/404|Fehler|nicht gefunden|Error/i);
}

test.describe('Herzstiftung.de — Smoke-Tests', () => {

  test('Startseite lädt korrekt', async ({ page }) => {
    const resp = await page.goto(BASE + '/', { waitUntil: 'domcontentloaded' });

    expect(resp?.status()).toBe(200);
    await expect(page).toHaveTitle('Deutsche Herzstiftung e.V.');
    await expect(page.locator('h1').first()).toBeVisible();
    await expectPageStructure(page);
    await expectNoErrorTitle(page);
  });

  test('Mitgliedschaft-Seite lädt korrekt', async ({ page }) => {
    const resp = await page.goto(BASE + '/mitgliedschaft', { waitUntil: 'domcontentloaded' });

    expect(resp?.status()).toBe(200);
    await expect(page).toHaveTitle('Mitglied werden | Herzstiftung');
    await expect(page.locator('h1').first()).toBeVisible();
    await expect(page.locator('h1').first()).toContainText('Herz');
    await expectPageStructure(page);
    await expectNoErrorTitle(page);
  });

  test('Spendenseite lädt korrekt', async ({ page }) => {
    const resp = await page.goto(BASE + '/spenden', { waitUntil: 'domcontentloaded' });

    expect(resp?.status()).toBe(200);
    await expect(page).toHaveTitle('Jetzt spenden! | Deutsche Herzstiftung e.V.');
    await expect(page.locator('h1').first()).toBeVisible();
    await expect(page.locator('h1').first()).toContainText('spenden');
    await expectPageStructure(page);
    await expectNoErrorTitle(page);
  });

  test('Suchseite lädt korrekt', async ({ page }) => {
    const resp = await page.goto(BASE + '/suche', { waitUntil: 'domcontentloaded' });

    expect(resp?.status()).toBe(200);
    await expect(page).toHaveTitle('Suche | Deutsche Herzstiftung e.V.');
    await expect(page.locator('h1').first()).toHaveText('Suche');
    await expect(page.locator('input[type="search"], input[type="text"][name*="search"], input[type="text"][name*="such"]').first()).toBeVisible();
    await expectPageStructure(page);
    await expectNoErrorTitle(page);
  });

  test('Veranstaltungsseite lädt korrekt', async ({ page }) => {
    const resp = await page.goto(
      BASE + '/service-und-aktuelles/herztermine-und-veranstaltungen',
      { waitUntil: 'domcontentloaded' }
    );

    expect(resp?.status()).toBe(200);
    await expect(page).toHaveTitle('Veranstaltungen | Deutsche Herzstiftung e.V.');
    await expect(page.locator('h1').first()).toHaveText('Veranstaltungen');
    await expectPageStructure(page);
    await expectNoErrorTitle(page);
  });

});
