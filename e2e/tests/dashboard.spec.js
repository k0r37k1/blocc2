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
