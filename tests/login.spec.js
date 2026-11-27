// @ts-check
const { test, expect } = require('@playwright/test');
require('dotenv').config();

const ADMIN_USER = process.env.ADMIN_USER || 'admin';
const ADMIN_PASSWORD = process.env.TEST_ADMIN_PASSWORD;

if (!ADMIN_PASSWORD) {
  throw new Error('TEST_ADMIN_PASSWORD ist nicht gesetzt. Bitte in .env eintragen.');
}

test.describe('Login', () => {

  test('Login-Seite lädt korrekt', async ({ page }) => {
    await page.goto('/index.php?action=login');

    await expect(page).toHaveTitle(/Login.*Admin/i);
    await expect(page.locator('input[name="username"]')).toBeVisible();
    await expect(page.locator('input[name="password"]')).toBeVisible();
    await expect(page.locator('button[type="submit"]')).toBeVisible();
  });

  test('Erfolgreicher Login leitet auf Home um', async ({ page }) => {
    await page.goto('/index.php?action=login');

    await page.fill('input[name="username"]', ADMIN_USER);
    await page.fill('input[name="password"]', ADMIN_PASSWORD);
    await page.click('button[type="submit"]');

    await expect(page).toHaveURL(/action=home/);
  });

  test('Ungültige Zugangsdaten zeigen Fehlermeldung', async ({ page }) => {
    await page.goto('/index.php?action=login');

    await page.fill('input[name="username"]', 'falschernutzer');
    await page.fill('input[name="password"]', 'falschespasswort');
    await page.click('button[type="submit"]');

    await expect(page.locator('.alert-danger')).toBeVisible();
    await expect(page.locator('.alert-danger')).toContainText('Ungültige Zugangsdaten');
    await expect(page).toHaveURL(/action=login/);
  });

  test('Leere Zugangsdaten werden vom Browser blockiert', async ({ page }) => {
    await page.goto('/index.php?action=login');

    // required-Attribute verhindern Submit ohne Inhalt
    const usernameInput = page.locator('input[name="username"]');
    const passwordInput = page.locator('input[name="password"]');
    await expect(usernameInput).toHaveAttribute('required', '');
    await expect(passwordInput).toHaveAttribute('required', '');
  });

  test('Logout beendet Session und leitet auf Login-Seite', async ({ page }) => {
    // Zuerst einloggen
    await page.goto('/index.php?action=login');
    await page.fill('input[name="username"]', ADMIN_USER);
    await page.fill('input[name="password"]', ADMIN_PASSWORD);
    await page.click('button[type="submit"]');
    await expect(page).toHaveURL(/action=home/);

    // Logout
    await page.goto('/index.php?action=logout');
    await expect(page).toHaveURL(/action=login/);

    // Direktzugriff auf geschützte Seite nach Logout → redirect auf Login
    await page.goto('/index.php?action=list');
    await expect(page).toHaveURL(/action=login/);
  });

});
