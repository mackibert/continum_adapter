// @ts-check
/**
 * E2E-Test: Bestellungen — kompletter Durchlauf
 *
 * Flow:
 *   1. Login
 *   2. Bestellungen-Liste öffnen — Tabelle mit Einträgen verifizieren
 *   3. Ersten „Details"-Button klicken → Detail-View
 *   4. „Bearbeiten"-Button klicken → Edit-Formular
 *   5. Feld identisch zurückschreiben (non-destructive) und speichern
 *   6. Redirect auf View mit ?saved=1 und Erfolgs-Alert verifizieren
 *
 * Voraussetzung: Mindestens eine Bestellung in der Datenbank.
 * Daten werden nicht verändert — identischer Feld-Wert erzeugt keinen Diff-Eintrag.
 */
const { test, expect } = require('@playwright/test');
require('dotenv').config();

const ADMIN_USER = process.env.ADMIN_USER || 'admin';
const ADMIN_PASS = process.env.TEST_ADMIN_PASS || '';

async function login(page) {
  await page.goto('/index.php?action=login');
  await page.locator('input[name="username"]').fill(ADMIN_USER);
  await page.locator('input[name="password"]').fill(ADMIN_PASS);
  await page.locator('button[type="submit"]').click();
  await expect(page).not.toHaveURL(/action=login/);
}

test.describe('Bestellungen — E2E Durchlauf', () => {

  test('Liste lädt und zeigt Bestellungen', async ({ page }) => {
    await login(page);
    await page.goto('/bestellungen.php');
    await expect(page).toHaveURL(/bestellungen\.php/);
    await expect(page.locator('table.table')).toBeVisible();

    const firstRow = page.locator('tr.ord-group-row').first();
    const emptyMsg = page.locator('td', { hasText: 'Keine Bestellungen gefunden.' });

    const hasOrders = await firstRow.isVisible().catch(() => false);
    const isEmpty   = await emptyMsg.isVisible().catch(() => false);
    expect(hasOrders || isEmpty).toBeTruthy();
  });

  test('Details → Bearbeiten → Speichern', async ({ page }) => {
    await login(page);
    await page.goto('/bestellungen.php');

    // Erste sichtbare „Details"-Schaltfläche aus der Gruppen-Zeile klicken
    const detailsBtn = page.locator('tr.ord-group-row a', { hasText: 'Details' }).first();
    await expect(detailsBtn).toBeVisible({ timeout: 10000 });
    await detailsBtn.click();

    // Detail-View
    await expect(page).toHaveURL(/action=view&id=\d+/);
    const editBtn = page.locator('a[href*="action=edit"]', { hasText: 'Bearbeiten' });
    await expect(editBtn).toBeVisible();

    await editBtn.click();

    // Edit-Formular
    await expect(page).toHaveURL(/action=edit&id=\d+/);
    const ortField = page.locator('input[name="ort"]');
    await expect(ortField).toBeVisible();

    // Aktuellen Wert lesen und identisch zurückschreiben — kein Diff, kein Datenmüll
    const currentOrt = await ortField.inputValue();
    await ortField.fill(currentOrt);

    // Speichern
    await page.locator('button[type="submit"]', { hasText: 'Speichern' }).click();

    // Redirect auf View mit Erfolgs-Alert
    await expect(page).toHaveURL(/action=view&id=\d+.*saved=1/);
    await expect(page.locator('.alert-success')).toBeVisible();
    await expect(page.locator('.alert-success')).toContainText('gespeichert');
  });

});
