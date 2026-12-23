import { test, expect } from '@playwright/test';

// 1 × 1 Pixel, reicht für Vorschau und Server.
const png = { name: 'ich.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64') };

test('Profilbild: sofort zu sehen, verwerfen, speichern, entfernen', async ({ page }, info) => {
	test.skip(info.project.name !== 'desktop', 'ein Profil für alle: nicht zweimal zugleich ändern');
	await page.goto('/admin/profile');
	const group = page.getByRole('group', { name: 'Profilbild' });
	const image = group.locator('img');
	await expect(image).toBeHidden();

	await group.locator('input[type=file]').setInputFiles(png);
	await expect(image).toBeVisible();
	await expect(group).toContainText('Ausgewählt: ich.png');
	await group.getByRole('button', { name: 'Auswahl verwerfen' }).click();
	await expect(image).toBeHidden();
	await expect(group.locator('input[type=file]')).toHaveValue('');

	await group.locator('input[type=file]').setInputFiles({ ...png, buffer: Buffer.from('kein Bild') });
	await expect(group).toContainText('lässt sich nicht lesen');
	await group.locator('input[type=file]').setInputFiles({ name: 'a.pdf', mimeType: 'application/pdf', buffer: Buffer.from('x') });
	await expect(group).toContainText('kein unterstütztes Bild');
	await group.locator('input[type=file]').setInputFiles({ ...png, buffer: Buffer.alloc(10_000_001) });
	await expect(group).toContainText('zu groß');

	await group.locator('input[type=file]').setInputFiles({ ...png, name: 'alt.png' });
	await group.locator('input[type=file]').setInputFiles(png); // zweite Wahl ersetzt die erste
	await expect(group).toContainText('Ausgewählt: ich.png');
	await page.getByRole('button', { name: 'Speichern' }).click();
	await expect(page.getByRole('status')).toContainText('Profil gespeichert');
	await expect(image).toHaveAttribute('src', /\/uploads\/ich-/);

	await group.getByRole('button', { name: 'Entfernen' }).click();
	await expect(image).toBeHidden();
	await group.getByRole('button', { name: 'Doch behalten' }).click();
	await expect(image).toBeVisible();
	await group.getByRole('button', { name: 'Entfernen' }).click();
	await expect(page.getByText('Ungespeicherte Änderungen')).toBeVisible();
	await page.getByRole('button', { name: 'Speichern' }).click();
	await expect(page.getByRole('status')).toContainText('Profil gespeichert');
	await expect(image).toBeHidden();
});

test('ein abgelegtes Bild wird wie ein ausgewähltes behandelt', async ({ page }) => {
	await page.goto('/admin/profile');
	const group = page.getByRole('group', { name: 'Profilbild' });
	const data = await page.evaluateHandle((base64) => {
		const transfer = new DataTransfer();
		transfer.items.add(new File([Uint8Array.from(atob(base64), (c) => c.charCodeAt(0))], 'abgelegt.png', { type: 'image/png' }));
		return transfer;
	}, png.buffer.toString('base64'));
	await group.dispatchEvent('drop', { dataTransfer: data });
	await expect(group).toContainText('Ausgewählt: abgelegt.png');
	await expect(page.getByText('Ungespeicherte Änderungen')).toBeVisible();
	expect(await group.locator('input[type=file]').evaluate((input) => input.files.length)).toBe(1);
});

test('ein abgelegtes Bild ohne bekannten Typ prüft erst der Server', async ({ page }) => {
	await page.goto('/admin/profile');
	const group = page.getByRole('group', { name: 'Profilbild' });
	const data = await page.evaluateHandle((base64) => {
		const transfer = new DataTransfer();
		transfer.items.add(new File([Uint8Array.from(atob(base64), (c) => c.charCodeAt(0))], 'ohne-endung'));
		return transfer;
	}, png.buffer.toString('base64'));
	await group.dispatchEvent('drop', { dataTransfer: data });
	await expect(group).toContainText('Ausgewählt: ohne-endung');
});

test('die Logo-Auswahl bleibt auf schmalen Handys im Kasten', async ({ page }) => {
	for (const width of [320, 360, 412]) {
		await page.setViewportSize({ width, height: 800 });
		await page.goto('/admin/settings');
		const group = page.getByRole('group', { name: /Logo/ }).first();
		await group.locator('input[type=file]').setInputFiles(png);
		await expect(group.getByRole('button', { name: 'Auswahl verwerfen' })).toBeVisible();
		expect(await group.evaluate((el) => el.scrollWidth - el.clientWidth), `${width} px`).toBeLessThanOrEqual(0);
	}
});

test('ohne JavaScript zeigt das Dateifeld selbst, was gewählt ist', async ({ browser, baseURL }) => {
	const page = await (await browser.newContext({ javaScriptEnabled: false, baseURL })).newPage();
	for (const path of ['/admin/profile', '/admin/media', '/admin/setup']) {
		await page.goto(path);
		expect((await page.locator('input[type=file]').first().boundingBox()).width, path).toBeGreaterThan(100);
	}
	await page.context().close();
});

test('Setup zeigt den Namen der gewählten ZIP-Datei und lehnt andere ab', async ({ page }) => {
	await page.goto('/admin/setup');
	const field = page.getByLabel('Backup wiederherstellen');
	await field.setInputFiles({ name: 'sicherung.zip', mimeType: 'application/zip', buffer: Buffer.from('x') });
	await expect(page.getByText('sicherung.zip')).toBeVisible();
	await field.setInputFiles({ name: 'foto.png', mimeType: 'image/png', buffer: Buffer.from('x') });
	await expect(page.getByText('Das ist keine ZIP-Datei.')).toBeVisible();
	await expect(field).toHaveValue('');
});

test('der Titel steht auf jeder Seite des Dashboards an derselben Stelle', async ({ page }) => {
	const left = [];
	for (const path of ['/admin', '/admin/media', '/admin/taxonomy', '/admin/profile', '/admin/settings', '/admin/setup']) {
		await page.goto(path);
		left.push((await page.locator('h1').boundingBox()).x);
	}
	expect(new Set(left).size).toBe(1);
});

test('Kategorien: Umbenennen und Entfernen blitzen beim Laden nicht auf', async ({ page }) => {
	await page.route('**/alpine.js*', (route) => route.abort()); // der Moment, bevor das Skript läuft
	await page.goto('/admin/taxonomy');
	await expect(page.locator('h1')).toBeVisible();
	await expect(page.locator('form[action="/admin/taxonomy/rename"]').filter({ visible: true })).toHaveCount(0);
});

test('Medien: die Auswahl lädt das Bild gleich hoch', async ({ page }, info) => {
	const name = `medien-${info.project.name}`;
	await page.goto('/admin/media');
	await page.getByLabel('Bild hochladen').setInputFiles({ ...png, name: `${name}.png` });
	await expect(page.getByRole('status')).toContainText('Bild hochgeladen');
	await expect(page.getByRole('listitem').filter({ hasText: name })).toBeVisible();
});
