import { test, expect } from '@playwright/test';

/** Auf dem Handy steckt die Navigation hinter dem Menüknopf. */
async function openMenu(page, isMobile) {
	if (isMobile) {
		await page.getByRole('button', { name: 'Menü öffnen' }).click();
	}
	const nav = page.getByRole('navigation', { name: 'Hauptnavigation' });
	await expect(nav).toBeVisible();
	return nav;
}

test('Menü führt zum Archiv und von dort zum Beitrag', async ({ page, isMobile }) => {
	await page.goto('/');
	const nav = await openMenu(page, isMobile);
	await nav.getByRole('link', { name: 'Archiv' }).click();
	await expect(page).toHaveURL('/archiv');
	await page.getByRole('main').getByRole('link', { name: 'Code und Tabelle' }).click();
	await expect(page.getByRole('heading', { name: 'Code und Tabelle', level: 1 })).toBeVisible();
});

test('Menü auf dem Handy schließt mit Escape', async ({ page, isMobile }) => {
	test.skip(!isMobile, 'nur auf dem Handy eingeklappt');
	await page.goto('/');
	const nav = await openMenu(page, isMobile);
	await page.keyboard.press('Escape');
	await expect(nav).toBeHidden();
});

test('Farbschema bleibt nach dem Neuladen', async ({ page, isMobile }) => {
	await page.goto('/');
	await openMenu(page, isMobile);
	const toggle = page.getByRole('button', { name: /^Farbschema/ });
	await toggle.click();
	await toggle.click();
	await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
	await page.reload();
	await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
});

test('Suche findet den Beitrag', async ({ page, isMobile }) => {
	await page.goto('/');
	await openMenu(page, isMobile);
	await page.getByRole('searchbox', { name: 'Suche' }).fill('Tabelle');
	await page.keyboard.press('Enter');
	await expect(page).toHaveURL(/\/suche\?q=Tabelle/);
	await expect(page.getByRole('main').getByRole('link', { name: 'Code und Tabelle' })).toBeVisible();
});

test('ein Modul wirkt im Blog und steht im Dashboard', async ({ page, isMobile }) => {
	await page.goto('/');
	await expect(page.getByText('Gebaut mit Blocc 2.')).toBeVisible();
	await page.goto('/admin');
	if (isMobile) {
		await page.getByRole('button', { name: 'Menü öffnen' }).click();
	}
	await page.getByRole('link', { name: 'Module', exact: true }).click();
	await expect(page.getByRole('row', { name: 'Beispiel Aktiv' })).toBeVisible();
	await expect(page.getByRole('row', { name: /Kaputt Fehler/ })).toBeVisible();
	await expect(page.getByRole('row', { name: 'Pause Inaktiv' })).toBeVisible();
	await page.request.get('/gibt-es-nicht'); // jede Blogseite ruft die Fußzeile auf, diese kommt nie aus dem Cache
	await page.reload();
	await expect(page.getByRole('row', { name: /Stolpert Aktiv Fehler .*Absicht/ })).toBeVisible();
	await expect(page.getByRole('row', { name: 'Comments Aktiv', exact: true })).toBeVisible();
	await page.goto('/admin/modules/comments');
	await expect(page.getByRole('heading', { name: 'Kommentare', exact: true })).toBeVisible();
});

for (const colorScheme of ['light', 'dark']) {
	test(`Code ist lesbar, auch Kommentare und Diff-Zeilen: ${colorScheme}`, async ({ page }) => {
		await page.emulateMedia({ colorScheme, reducedMotion: 'reduce' });
		await page.goto('/blog/code-und-tabelle');
		const contrasts = await page.locator('pre.phiki span').evaluateAll((spans) => {
			const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
			const rgba = (color) => { canvas.clearRect(0, 0, 1, 1); canvas.fillStyle = color; canvas.fillRect(0, 0, 1, 1); return [...canvas.getImageData(0, 0, 1, 1).data]; };
			const luminance = (color) => rgba(color).slice(0, 3).map((v) => v / 255).map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
			const ground = (node) => { const color = getComputedStyle(node).backgroundColor; return rgba(color)[3] > 0 ? color : ground(node.parentElement); };
			return spans.filter((span) => !span.children.length && span.textContent.trim()).map((span) => {
				const [a, b] = [luminance(getComputedStyle(span).color), luminance(ground(span))];
				return { text: span.textContent, contrast: (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05) };
			});
		});
		expect(contrasts.length).toBeGreaterThan(10);
		expect(contrasts.filter(({ contrast }) => contrast < 4.5)).toEqual([]);
	});
}

for (const path of ['/', '/blog/code-und-tabelle', '/blog/lange-woerter', '/archiv', '/admin', '/admin/new', '/admin/settings', '/admin/setup', '/admin/taxonomy', '/admin/modules/comments']) {
	test(`nichts ragt seitlich heraus: ${path}`, async ({ page }) => {
		await page.goto(path);
		await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(0);
	});
}
