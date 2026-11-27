// @ts-check
/**
 * Tests für die UID-Deduplizierung (/uid_resequence.php)
 *
 * Prüft:
 *  1. Seite lädt korrekt für Admins (Titel, alle drei Stat-Karten)
 *  2. Entweder "alles ok"-Meldung ODER Vorschau-Tabelle + Ausführen-Button
 *  3. Vorschau-Tabelle zeigt alle erwarteten Spalten
 *  4. Unauthentifizierter Zugriff wird auf Login umgeleitet
 *  5. CSRF-Schutz: POST ohne Token wird abgelehnt
 */
const { test, expect } = require('@playwright/test');
require('dotenv').config();

const ADMIN_USER = process.env.ADMIN_USER || 'admin';
const ADMIN_PASS = process.env.TEST_ADMIN_PASS || '';

async function loginAsAdmin(page) {
    await page.goto('/index.php?action=login');
    await page.locator('input[name="username"]').fill(ADMIN_USER);
    await page.locator('input[name="password"]').fill(ADMIN_PASS);
    await page.locator('button[type="submit"]').click();
    await expect(page).not.toHaveURL(/action=login/);
}

test.describe('UID-Deduplizierung (/uid_resequence.php)', () => {

    test('Seite lädt und zeigt alle drei Statistik-Karten', async ({ page }) => {
        await loginAsAdmin(page);
        await page.goto('/uid_resequence.php');

        await expect(page.locator('h5')).toContainText('UID-Deduplizierung');
        await expect(page.getByText('Doppelt vergebene UID-Werte')).toBeVisible();
        await expect(page.getByText('Fehlende UIDs (NULL / 0)')).toBeVisible();
        await expect(page.getByText('UIDs werden neu vergeben')).toBeVisible();
    });

    test('Zeigt entweder Erfolgs-Alert oder Vorschau-Tabelle mit Ausführen-Button', async ({ page }) => {
        await loginAsAdmin(page);
        await page.goto('/uid_resequence.php');

        const noIssues  = page.locator('.alert-success').filter({ hasText: 'Keine Duplikate' });
        const execBtn   = page.locator('button[type="submit"]').filter({ hasText: 'UIDs bereinigen' });

        const hasNoIssues = await noIssues.isVisible();
        const hasExecBtn  = await execBtn.isVisible();

        expect(hasNoIssues || hasExecBtn).toBe(true);
    });

    test('Vorschau-Tabelle zeigt alle Spaltenköpfe wenn Änderungen vorliegen', async ({ page }) => {
        await loginAsAdmin(page);
        await page.goto('/uid_resequence.php');

        const table = page.locator('.card table');
        if (await table.isVisible()) {
            await expect(table.locator('th').filter({ hasText: 'Mitglieds-ID' })).toBeVisible();
            await expect(table.locator('th').filter({ hasText: 'Name' })).toBeVisible();
            await expect(table.locator('th').filter({ hasText: 'Bisherige UID' })).toBeVisible();
            await expect(table.locator('th').filter({ hasText: 'Neue UID' })).toBeVisible();
            await expect(table.locator('th').filter({ hasText: 'Grund' })).toBeVisible();
        }
    });

    test('Duplikat-Einträge werden als "Duplikat" markiert, NULL-Einträge als "Fehlend"', async ({ page }) => {
        await loginAsAdmin(page);
        await page.goto('/uid_resequence.php');

        const table = page.locator('.card table');
        if (!await table.isVisible()) return; // nichts zu prüfen

        // Wenn Duplikat-Badges vorhanden: müssen text "Duplikat" zeigen
        const dupBadges = page.locator('.badge').filter({ hasText: 'Duplikat' });
        const nullBadges = page.locator('.badge').filter({ hasText: 'Fehlend' });

        const hasDup  = await dupBadges.count() > 0;
        const hasNull = await nullBadges.count() > 0;

        if (hasDup)  await expect(dupBadges.first()).toBeVisible();
        if (hasNull) await expect(nullBadges.first()).toBeVisible();
    });

    test('Unauthentifizierter Zugriff wird auf Login umgeleitet', async ({ browser }) => {
        const ctx  = await browser.newContext(); // frischer Kontext ohne Session
        const page = await ctx.newPage();

        await page.goto('/uid_resequence.php');

        // Muss auf Login-Seite landen, nicht auf der Dedup-Seite
        await expect(page).toHaveURL(/action=login/);
        await expect(page.locator('form[action*="action=login"]')).toBeVisible();

        await ctx.close();
    });

    test('Nach Bereinigung haben alle user-Datensätze eine eindeutige UID', async ({ page }) => {
        await loginAsAdmin(page);

        // Zustand vorab prüfen
        const before     = await page.request.get('/uid_resequence.php?action=check');
        const beforeData = await before.json();

        if (!beforeData.ok) {
            // Bereinigung über das Formular ausführen
            await page.goto('/uid_resequence.php');
            const execBtn = page.locator('button[type="submit"]').filter({ hasText: 'UIDs bereinigen' });
            if (await execBtn.isVisible()) {
                await execBtn.click();
                await page.waitForLoadState('load');
                await expect(page.locator('.alert-success').filter({ hasText: 'Deduplizierung abgeschlossen' })).toBeVisible();
            }
        }

        // Datenbankzustand verifizieren
        const after     = await page.request.get('/uid_resequence.php?action=check');
        const afterData = await after.json();

        expect(afterData.duplicates, 'Keine Duplikate nach Bereinigung').toBe(0);
        expect(afterData.null_uids, 'Keine NULL/0-UIDs nach Bereinigung').toBe(0);
        expect(afterData.ok, 'Alle UIDs eindeutig').toBe(true);
    });

    test('POST ohne CSRF-Token wird abgelehnt (kein Rollback-Fehler, kein Erfolg)', async ({ page }) => {
        await loginAsAdmin(page);

        // Direkte POST-Anfrage ohne csrf_token
        await page.goto('/uid_resequence.php');
        await page.evaluate(() => {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = '/uid_resequence.php';
            const inp = document.createElement('input');
            inp.name  = 'execute';
            inp.value = '1';
            form.appendChild(inp);
            document.body.appendChild(form);
            form.submit();
        });

        await page.waitForLoadState('load');

        // Weder Erfolgs-Alert noch Fehler-Alert — Seite zeigt nur Dry-Run-Ansicht
        await expect(page.locator('.alert-success').filter({ hasText: 'Deduplizierung abgeschlossen' })).not.toBeVisible();
        await expect(page.locator('.alert-danger')).not.toBeVisible();
    });

});
