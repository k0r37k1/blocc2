import { test, expect } from '@playwright/test';

test('Sicherheit: Skriptfehler eines Besuchers erscheint und lässt sich erledigen', async ({ page, browser, baseURL }, info) => {
	const text = `Absicht ${info.project.name} ${Date.now()}`;
	const visitor = await (await browser.newContext({ storageState: { cookies: [], origins: [] }, baseURL })).newPage();
	await visitor.goto('/');
	const sent = visitor.waitForResponse((response) => response.url().endsWith('/fehler'));
	await visitor.evaluate((message) => window.dispatchEvent(new ErrorEvent('error', { message, filename: `${location.origin}/assets/${message.replaceAll(' ', '-')}.js`, lineno: 7 })), text);
	expect((await sent).status()).toBe(204);

	await page.goto('/admin/security');
	await expect(page.getByRole('heading', { name: 'Sicherheit', level: 1 })).toBeVisible();
	const entry = page.getByRole('listitem').filter({ hasText: text });
	await expect(entry).toContainText('im Browser eines Besuchers');
	await entry.getByRole('button', { name: /Erledigt/ }).click();
	await expect(page.getByText('Erledigt.', { exact: true })).toBeVisible();
	await expect(page.getByRole('listitem').filter({ hasText: text }).getByRole('button')).toHaveCount(0);
});

test('Sicherheit: Ordner sind von außen nicht abrufbar', async ({ page }) => {
	await page.goto('/admin/security');
	await expect(page.getByText('Nicht abrufbar')).toBeVisible();
	for (const path of ['/storage/zugangsdaten.txt', '/content/settings.json', '/config/site.php', '/.env']) {
		expect((await page.request.get(path)).status(), path).toBe(404);
	}
	expect((await page.request.get('/?x=../../config/local.php')).status()).toBe(400);
});

test('Backup gibt es nur mit Passwort', async ({ page }) => {
	await page.goto('/admin/setup');
	await page.getByRole('link', { name: 'ZIP herunterladen' }).click();
	await page.getByLabel('Aktuelles Passwort').fill('falsch');
	await page.getByRole('button', { name: 'ZIP herunterladen' }).click();
	await expect(page.getByRole('alert')).toContainText('Das hat nicht geklappt');
});

test('Ein frisches Paket hat keine auffälligen Dateien', async ({ page }) => {
	test.skip(!process.env.PAKET, 'nur mit dem fertigen Paket: die unterschriebene Liste entsteht in bin/release');
	await page.goto('/admin/security');
	await expect(page.getByText('Unverändert', { exact: true })).toBeVisible();
});

test('Einstellungen, Custom Code und Mails lassen sich mit Passwort speichern', async ({ page }) => {
	for (const [path, label] of [['/admin/settings', 'Aktuelles Passwort'], ['/admin/code', 'Aktuelles Passwort'], ['/admin/security', 'Passwort für diese Änderung']]) {
		await page.goto(path);
		await page.getByLabel(label).fill('nur-fuer-das-testblog');
		await page.getByRole('button', { name: 'Speichern' }).click();
		await expect(page.getByRole('main').getByRole('status').first(), path).toBeVisible();
		await expect(page, path).toHaveURL(/saved=1/);
	}
});

test('ein offener Ordner fällt auf, auch wenn ein anderer Abruf scheitert', async ({ page }) => {
	await page.route('**/content/probe.txt', (route) => route.fulfill({ status: 503 }));
	await page.route('**/storage/probe.txt', (route) => route.fulfill({ body: 'Diese Datei darf im Browser nicht zu sehen sein.' }));
	await page.goto('/admin/security');
	await expect(page.locator('[x-data="reach"]')).toContainText('storage');
	await expect(page.getByText('Nicht abrufbar')).toBeHidden();
});
