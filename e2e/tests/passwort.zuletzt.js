import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';

// Der ganze Weg: am Login ausgesperrt, Code aus der Mail, neues Passwort, neuer Login. Das Testblog schreibt Mails in eine Datei.
test('Passwort vergessen klappt auch nach zu vielen Fehlversuchen', async ({ page, browser, baseURL }) => {
	test.slow(); // acht Logins, jeder rechnet absichtlich lange am Passwort
	const old = await (await browser.newContext({ storageState: '.auth/admin.json', baseURL })).newPage();
	await old.goto('/admin');
	await expect(old.getByRole('heading', { name: 'Beiträge', level: 1 })).toBeVisible();

	const login = async (password) => {
		await page.goto('/admin/login');
		await page.getByLabel('Benutzername oder E-Mail').fill('tester');
		await page.getByLabel('Passwort', { exact: true }).fill(password);
		await page.getByRole('button', { name: 'Anmelden' }).click();
	};
	for (let i = 0; i < 6; i++) {
		await login('vergessen');
	}
	await expect(page.getByRole('alert')).toContainText('Zu viele');

	await page.getByRole('link', { name: 'Passwort vergessen?' }).click();
	await page.getByLabel('Benutzername oder E-Mail').fill('tester');
	await page.getByRole('button', { name: 'Code anfordern' }).click();
	const code = () => readFileSync('.site/storage/mail.txt', 'utf8').match(/legst du ein neues Passwort fest:\s+([A-Z2-7-]{14})/)?.[1];
	await expect.poll(code).toBeTruthy();
	await page.getByLabel('Code aus der Mail').fill(code());
	await page.getByLabel('Neues Passwort', { exact: true }).fill('ein-ganz-neues-passwort');
	await page.getByLabel('Neues Passwort wiederholen').fill('ein-ganz-neues-passwort');
	await page.getByRole('button', { name: 'Passwort festlegen' }).click();
	await expect(page.getByRole('status')).toContainText('Das neue Passwort gilt');

	await old.goto('/admin');
	await expect(old, 'die alte Sitzung ist beendet').toHaveURL(/\/admin\/login/);
	await login('ein-ganz-neues-passwort');
	await expect(page.getByRole('heading', { name: 'Beiträge', level: 1 })).toBeVisible();
});
