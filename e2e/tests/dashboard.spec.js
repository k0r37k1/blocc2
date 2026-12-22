import { test, expect } from '@playwright/test';

test('Beitrag schreiben, veröffentlichen, löschen', async ({ page }, info) => {
	const title = `Neu vom ${info.project.name} ${info.retry}`;
	await page.goto('/admin/new');
	await page.getByLabel('Titel').fill(title);
	// Der Editor ersetzt das Textfeld; getippt wird dort, wo auch ein Mensch tippt.
	await page.locator('.cm-content').click();
	await page.keyboard.type('Hallo **Welt**');
	await page.getByRole('button', { name: 'Speichern' }).click();
	await expect(page.getByRole('status')).toContainText('Gespeichert');

	await page.getByRole('link', { name: 'Beitrag ansehen' }).click();
	await expect(page.getByRole('heading', { name: title, level: 1 })).toBeVisible();
	await expect(page.getByRole('main').locator('strong', { hasText: 'Welt' })).toBeVisible();
	const post = page.url();

	await page.goto(post.replace('/blog/', '/admin/delete/'));
	await page.getByRole('button', { name: /löschen/i }).click();
	await expect(page).toHaveURL(/\/admin(\?|$)/);
	expect((await page.request.get(post)).status()).toBe(404);
});

test('ohne Anmeldung kein Dashboard', async ({ browser, baseURL }) => {
	const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
	const page = await context.newPage();
	await page.goto('/admin/settings');
	await expect(page).toHaveURL('/admin/login');
	await context.close();
});

test('nach abgelaufener Sitzung ist der Text noch da und verschwindet erst nach dem Speichern', async ({ page, context }, info) => {
	const text = `Langer Text ${info.project.name}`;
	const title = `Gerettet ${info.project.name} ${info.repeatEachIndex} ${info.retry}`;
	await page.goto('/admin/new');
	await page.getByLabel('Titel').fill(title);
	await page.locator('.cm-content').click();
	await page.keyboard.type(text);
	const cookies = await context.cookies();
	await context.clearCookies(); // wie nach 30 Minuten ohne Klick
	await page.getByRole('button', { name: 'Speichern' }).click();
	await expect(page.getByRole('alert')).toContainText('nichts gespeichert');

	await context.addCookies(cookies);
	await page.goto('/admin/new');
	await page.getByRole('button', { name: 'Wiederherstellen' }).click();
	await expect(page.locator('.cm-content')).toContainText(text);
	await page.getByLabel('Titel').fill(title);
	await page.getByRole('button', { name: 'Speichern' }).click();
	await expect(page.getByRole('status')).toContainText('Gespeichert');
	await expect(page.locator('.cm-content')).toBeVisible(); // erst mit dem Editor wird die Kopie aufgeräumt
	const slug = page.url().match(/edit\/([a-z0-9-]+)/)[1];

	await page.goto('/admin/new');
	await expect(page.locator('.cm-content')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Wiederherstellen' })).toHaveCount(0);

	await page.goto(`/admin/delete/${slug}`);
	await page.getByRole('button', { name: 'Endgültig löschen' }).click();
	await expect(page.getByRole('status')).toContainText('Beitrag gelöscht');
});

test('ein ungültiger URL-Slug fällt schon im Browser auf', async ({ page }) => {
	for (const path of ['/admin/new', '/admin/pages/new']) {
		await page.goto(path);
		const slug = page.getByLabel('URL-Slug');
		await slug.fill('Nicht erlaubt!');
		expect(await slug.evaluate((field) => field.validity.patternMismatch)).toBe(true);
		await slug.fill('ist-erlaubt-2');
		expect(await slug.evaluate((field) => field.validity.patternMismatch)).toBe(false);
	}
});
