import { test, expect } from '@playwright/test';

test('Menü gibt mit Escape den Fokus an den Knopf zurück', async ({ page, isMobile }) => {
	test.skip(!isMobile, 'nur auf dem Handy eingeklappt');
	for (const path of ['/', '/admin']) {
		await page.goto(path);
		await page.getByRole('button', { name: 'Menü öffnen' }).click();
		await page.keyboard.press('Tab');
		await page.keyboard.press('Escape');
		await expect(page.getByRole('button', { name: 'Menü öffnen' })).toBeFocused();
	}
});

test('Umbenennen und Entfernen behalten den Fokus', async ({ page }) => {
	await page.goto('/admin/taxonomy');
	const row = page.getByRole('listitem').filter({ has: page.getByRole('button', { name: 'Umbenennen: Technik' }) }).first();
	const rename = row.getByRole('button', { name: /^Umbenennen/ });
	const remove = row.getByRole('button', { name: 'Entfernen: Technik' });
	await rename.press('Enter');
	await expect(page.getByLabel('Neuer Name für Technik').first()).toBeFocused();
	await page.keyboard.press('Escape');
	await expect(rename).toBeFocused();
	await remove.press('Enter');
	await expect(page.getByText(/^„Technik“ bei/).first()).toBeFocused();
	await page.keyboard.press('Escape');
	await expect(remove).toBeFocused();
});

test('Kopieren wird angesagt, auch wenn es scheitert', async ({ page }) => {
	await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', { value: { writeText: (text) => (window.fail ? Promise.reject(new Error('nein')) : Promise.resolve(text)) } }));
	await page.goto('/blog/code-und-tabelle');
	const said = page.locator('[data-announce]');
	await page.getByRole('button', { name: 'Link kopieren' }).click();
	await expect(said).toHaveText('Kopiert');
	await expect(said).toHaveText('');
	await page.getByRole('button', { name: 'Code kopieren' }).first().click();
	await expect(said).toHaveText('Kopiert');
	await page.evaluate(() => { window.fail = true; });
	await page.getByRole('button', { name: 'Code kopieren' }).first().click();
	await expect(said).toHaveText('Kopieren hat nicht geklappt');
});

test('eine neue Ansage wird nicht von der vorigen gelöscht', async ({ page }) => {
	await page.clock.install();
	await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', { value: { writeText: () => Promise.resolve() } }));
	await page.goto('/blog/code-und-tabelle');
	const said = page.locator('[data-announce]');
	await page.getByRole('button', { name: 'Link kopieren' }).click();
	await expect(said).toHaveText('Kopiert');
	await page.clock.runFor(1700);
	await page.getByRole('button', { name: 'Code kopieren' }).first().click();
	await page.clock.runFor(300);
	await expect(said).toHaveText('Kopiert');
	await expect(page.getByRole('button', { name: 'Link kopieren' })).toBeVisible(); // das Häkchen des ersten Knopfs ist trotzdem weg
	await page.clock.runFor(1800);
	await expect(said).toHaveText('');
});

test('die fertige Vorschau wird angesagt', async ({ page }) => {
	await page.goto('/admin/new');
	await page.getByRole('button', { name: 'Vorschau' }).click();
	await expect(page.locator('[data-preview-state]')).toHaveText('Vorschau geladen');
});

test('wer schreibt, bleibt angemeldet', async ({ page }) => {
	await page.clock.install();
	await page.goto('/admin/profile');
	const pings = [];
	page.on('request', (request) => request.resourceType() === 'fetch' && pings.push(request.url()));
	const field = page.locator('main form textarea').first();
	await field.pressSequentially('ab');
	expect(pings).toHaveLength(0);
	await page.clock.fastForward('06:00');
	await field.pressSequentially('cd');
	await expect.poll(() => pings.length).toBe(1);
});

test('Formatierung ist eine Gruppe, die Vorschau liest nicht alles vor', async ({ page }) => {
	await page.goto('/admin/new');
	await expect(page.getByRole('group', { name: 'Formatierung' })).toBeVisible();
	await expect(page.getByRole('region', { name: 'Vorschau', includeHidden: true })).not.toHaveAttribute('aria-live');
	await page.route('**/admin/preview', (route) => route.abort());
	await page.getByRole('button', { name: 'Vorschau' }).click();
	await expect(page.getByRole('alert')).toContainText('konnte nicht geladen werden');
});

test('gedruckt wird dunkel auf hell, ohne Navigation', async ({ page }) => {
	await page.addInitScript(() => localStorage.setItem('theme', 'dark'));
	await page.goto('/blog/code-und-tabelle');
	await page.emulateMedia({ media: 'print' });
	const [text, paper] = await page.evaluate(() => [getComputedStyle(document.querySelector('.entry p')).color, getComputedStyle(document.body).backgroundColor].map((c) => {
		const context = document.createElement('canvas').getContext('2d');
		context.fillStyle = c;
		context.fillRect(0, 0, 1, 1);
		return context.getImageData(0, 0, 1, 1).data[0];
	}));
	expect(text).toBeLessThan(100);
	expect(paper).toBeGreaterThan(200);
	expect(await page.locator('.entry td').first().evaluate((cell) => getComputedStyle(cell).overflowWrap)).toBe('anywhere'); // Papier scrollt nicht
	await expect(page.locator('#site-nav')).toBeHidden();
	await expect(page.locator('#sidebar')).toBeHidden();
});

test('auf dem Handy sind alle Aktionen der Beitragsliste zu sehen', async ({ page, isMobile }) => {
	test.skip(!isMobile);
	await page.setViewportSize({ width: 360, height: 800 });
	await page.goto('/admin');
	await expect.poll(() => page.locator('.data-table').evaluate((table) => table.offsetWidth - table.parentElement.clientWidth)).toBeLessThanOrEqual(0);
});
