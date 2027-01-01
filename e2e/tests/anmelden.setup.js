import { test as setup, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';

// Der echte Weg nach dem Entpacken: Passwort aus der Datei, dann eigene Zugangsdaten. Die Werte gelten nur im Wegwerf-Blog.
setup('erster Login und eigene Zugangsdaten', async ({ page }) => {
	await page.goto('/admin/login');
	await page.getByLabel('Benutzername oder E-Mail').fill('admin');
	await page.getByLabel('Passwort', { exact: true }).fill(readFileSync('.site/storage/auth/erster-login.txt', 'utf8'));
	await page.getByRole('button', { name: 'Anmelden' }).click();

	await expect(page.getByRole('heading', { name: 'Eigenen Login festlegen' })).toBeVisible();
	await page.getByLabel('Benutzername').fill('tester');
	await page.getByLabel('E-Mail').fill('tester@example.org');
	await page.getByLabel('Neues Passwort', { exact: true }).fill('nur-fuer-das-testblog');
	await page.getByLabel('Neues Passwort wiederholen').fill('nur-fuer-das-testblog');
	await page.getByRole('button', { name: 'Festlegen' }).click();

	await expect(page.getByRole('heading', { name: 'Beiträge', level: 1 })).toBeVisible();
	await page.context().storageState({ path: '.auth/admin.json' });
});
