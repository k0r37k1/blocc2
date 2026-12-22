import { test, expect } from '@playwright/test';

const POST = '/blog/willkommen';

test('Kommentar: senden, freigeben, antworten, ändern, löschen', async ({ page, browser, baseURL }, info) => {
	const text = `Hallo aus ${info.project.name} ${Date.now()}`;
	const visitor = await (await browser.newContext({ storageState: { cookies: [], origins: [] }, baseURL })).newPage();
	const problems = [];
	visitor.on('pageerror', (error) => problems.push(error.message));
	visitor.on('console', (message) => message.type() === 'error' && !message.text().includes('403') && problems.push(message.text()));

	await visitor.goto(POST);
	await visitor.getByLabel('Name', { exact: true }).fill('Kim');
	await visitor.getByLabel('E-Mail (optional)').fill('kim@example.org');
	await visitor.getByLabel('Website (optional)').fill('example.org');
	await visitor.getByLabel('Kommentar', { exact: true }).fill(text);
	await visitor.getByRole('button', { name: 'Senden' }).click();
	await expect(visitor.getByRole('status')).toHaveText('Danke! Dein Kommentar erscheint nach Freigabe.');
	await visitor.reload();
	await expect(visitor.getByText(text)).toHaveCount(0);

	await page.goto('/admin/modules/comments');
	const row = () => page.getByRole('listitem').filter({ hasText: text });
	await expect(row().getByRole('link', { name: 'kim@example.org' })).toBeVisible();
	await row().getByRole('button', { name: /Freigeben/ }).click();
	await expect(page.getByText('Gespeichert.')).toBeVisible();
	await row().getByText('Antworten an Kim').click();
	await row().getByLabel('Deine Antwort').fill(`Antwort auf ${text}`);
	await row().getByRole('button', { name: 'Antworten' }).click();

	await visitor.reload();
	const comment = visitor.locator('.comment-list > li').filter({ hasText: text });
	await expect(comment.getByText('Autor', { exact: true })).toBeVisible();
	await expect(comment.getByRole('link', { name: 'Kim' })).toHaveAttribute('href', 'https://example.org');
	await expect(visitor.getByText('kim@example.org')).toHaveCount(0);
	await expect(comment.getByRole('button', { name: 'Bearbeiten' })).toHaveCount(1); // nicht an der Antwort des Autors
	await comment.getByRole('button', { name: 'Antworten' }).click();
	await expect(visitor.getByText('Antwort an Kim')).toBeVisible();
	await visitor.getByRole('button', { name: 'Abbrechen' }).click();

	await comment.getByRole('button', { name: 'Bearbeiten' }).click();
	await expect(visitor.getByLabel('Kommentar', { exact: true })).toHaveValue(text);
	await visitor.getByLabel('Kommentar', { exact: true }).fill(`${text} (geändert)`);
	const keys = await visitor.evaluate(() => { const old = localStorage.getItem('comments'); localStorage.setItem('comments', '{}'); return old; });
	await visitor.getByRole('button', { name: 'Speichern' }).click();
	await expect(visitor.getByRole('status')).toHaveText(/nur eine Stunde lang/);
	await visitor.evaluate((old) => localStorage.setItem('comments', old), keys);
	await visitor.getByRole('button', { name: 'Speichern' }).click();
	await expect(visitor.getByText('erscheint nach Freigabe').last()).toBeVisible();
	await page.goto('/admin/modules/comments');
	await page.getByRole('listitem').filter({ hasText: `${text} (geändert)` }).getByRole('button', { name: /Freigeben/ }).click();

	await visitor.reload();
	visitor.once('dialog', (dialog) => dialog.accept());
	await visitor.locator('.comment-list > li').filter({ hasText: text }).getByRole('button', { name: 'Löschen' }).click();
	await expect(visitor.getByText('Kommentar gelöscht').first()).toBeVisible();
	await expect(visitor.getByText(`${text} (geändert)`)).toHaveCount(0);
	expect(problems).toEqual([]);
});

test('ohne Skript führt das Formular zurück zum Beitrag', async ({ browser, baseURL }) => {
	const page = await (await browser.newContext({ javaScriptEnabled: false, storageState: { cookies: [], origins: [] }, baseURL })).newPage();
	await page.goto(POST);
	await expect(page.locator('#kommentar-gesendet')).toBeHidden();
	await page.getByLabel('Name', { exact: true }).fill('Robin');
	await page.getByLabel('Kommentar', { exact: true }).fill('Ganz ohne Skript');
	// Feld für Bots füllen: Der Weg ist derselbe, aber es zählt nicht gegen die Begrenzung pro Anschluss.
	await page.locator('[name=fax]').evaluate((field) => { field.value = 'x'; });
	await page.getByRole('button', { name: 'Senden' }).click();
	await expect(page).toHaveURL(/#kommentar-gesendet$/);
	await expect(page.locator('#kommentar-gesendet')).toBeVisible();
});

test('Formulare von fremden Websites werden abgelehnt', async ({ request }) => {
	const answer = await request.post('/comments', { form: { slug: 'willkommen', name: 'x', text: 'von woanders' }, headers: { 'Sec-Fetch-Site': 'cross-site' } });
	expect(answer.status()).toBe(405);
});
