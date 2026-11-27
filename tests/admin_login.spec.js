// @ts-check
/**
 * E2E-Login-Test für das DHS Admin-Backend
 *
 * Flow:
 *   1. Startseite aufrufen  →  Redirect zur Login-Seite
 *   2. Credentials eingeben und absenden
 *   3. Erfolg: Logout-Link erscheint in der Sidebar-Navigation (statt Login-Formular)
 *   4. Misserfolg: Login-Formular bleibt sichtbar, Fehlermeldung erscheint
 */
const { test, expect } = require('@playwright/test');
require('dotenv').config();

const ADMIN_USER = process.env.ADMIN_USER || 'admin';
const ADMIN_PASS = process.env.TEST_ADMIN_PASS || '';

test.describe('DHS Admin-Backend — Login', () => {

  test('Startseite leitet zur Login-Seite weiter', async ({ page }) => {
    await page.goto('/');
    await expect(page).toHaveURL(/action=login/);
    await expect(page.locator('form[action*="action=login"]')).toBeVisible();
    await expect(page.locator('input[name="username"]')).toBeVisible();
    await expect(page.locator('input[name="password"]')).toBeVisible();
  });

  test('Erfolgreicher Login — Logout-Link erscheint in der Navigation', async ({ page }) => {
    await page.goto('/index.php?action=login');
    await page.locator('input[name="username"]').fill(ADMIN_USER);
    await page.locator('input[name="password"]').fill(ADMIN_PASS);
    await page.locator('button[type="submit"]').click();

    // Nach erfolgreichem Login landet man auf der Home-/Dashboard-Seite
    await expect(page).not.toHaveURL(/action=login/);

    // Logout-Link ist in der Sidebar sichtbar
    const logoutLink = page.locator('a[href*="action=logout"]');
    await expect(logoutLink).toBeVisible();

    // Login-Formular ist nicht mehr vorhanden
    await expect(page.locator('form[action*="action=login"]')).not.toBeVisible();
  });

  test('Fehlgeschlagener Login — Formular bleibt, Fehlermeldung erscheint', async ({ page }) => {
    await page.goto('/index.php?action=login');
    await page.locator('input[name="username"]').fill('falschernutzer');
    await page.locator('input[name="password"]').fill('falschespasswort');
    await page.locator('button[type="submit"]').click();

    // Seite bleibt auf Login
    await expect(page).toHaveURL(/action=login/);

    // Formular ist weiterhin sichtbar
    await expect(page.locator('form[action*="action=login"]')).toBeVisible();

    // Fehlermeldung erscheint
    await expect(page.locator('.alert-danger')).toBeVisible();
  });

});
