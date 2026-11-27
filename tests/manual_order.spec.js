// @ts-check
const { test, expect } = require('@playwright/test');
require('dotenv').config();

const ADMIN_USER = process.env.ADMIN_USER || 'admin';
const ADMIN_PASS = process.env.TEST_ADMIN_PASS || '';

test.describe('Manuelle Bestellung', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!ADMIN_PASS, 'TEST_ADMIN_PASS ist nicht gesetzt.');

    await page.goto('/index.php?action=login');
    await page.locator('input[name="username"]').fill(ADMIN_USER);
    await page.locator('input[name="password"]').fill(ADMIN_PASS);
    await page.locator('button[type="submit"]').click();
    await expect(page).not.toHaveURL(/action=login/);
  });

  test('Mehrere Artikel im Warenkorb absenden (ohne Mail)', async ({ page }) => {
    await page.goto('/manuelle_bestellung.php');

    await page.locator('#f-nachname').fill('PlaywrightTest');

    const addButtons = page.locator('.item-card .ic-btn');
    const itemCount = await addButtons.count();
    test.skip(itemCount < 2, 'Mindestens zwei Artikel im Katalog erforderlich.');

    await page.locator('.item-card .ic-qty').nth(0).fill('2');
    await addButtons.nth(0).click();

    await page.locator('.item-card .ic-qty').nth(1).fill('3');
    await addButtons.nth(1).click();

    await expect(page.locator('#cart-count')).toHaveText('5');

    await page.locator('#btn-submit').click();

    await expect(page.locator('#submit-status .alert-success')).toContainText('in z2 geschrieben');
    await expect(page.locator('#submit-status .alert-success')).not.toContainText('Bestellbestaetigung');
  });

  test('Checkbox fuer Bestellbestaetigung uebermittelt Mail-Wunsch', async ({ page }) => {
    await page.goto('/manuelle_bestellung.php');

    await page.locator('#f-nachname').fill('PlaywrightMail');
    await page.locator('#f-email').fill('playwright.mail@example.org');

    const addButtons = page.locator('.item-card .ic-btn');
    const itemCount = await addButtons.count();
    test.skip(itemCount < 1, 'Mindestens ein Artikel im Katalog erforderlich.');

    await page.locator('.item-card .ic-qty').first().fill('1');
    await addButtons.first().click();

    await page.locator('#send-confirmation').check();
    await page.locator('#btn-submit').click();

    const success = page.locator('#submit-status .alert-success');
    await expect(success).toContainText('in z2 geschrieben');
    await expect(success).toContainText(/Bestellbestaetigung/);
  });
});
