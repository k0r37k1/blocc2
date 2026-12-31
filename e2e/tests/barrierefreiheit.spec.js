import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@playwright/test';

const BLOG = ['/', '/blog/willkommen', '/blog/code-und-tabelle', '/ueber', '/archiv', '/suche?q=code', '/tag/php', '/kategorie/technik', '/gibt-es-nicht'];
const ADMIN = [
	'', '/new', '/edit/willkommen', '/delete/willkommen', '/taxonomy', '/pages', '/pages/new', '/pages/edit/ueber', '/media',
	'/settings', '/profile', '/code', '/modules', '/modules/comments', '/security', '/setup', '/export', '/mail', '/password', '/identity', '/totp',
].map((path) => '/admin' + path);
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

async function check(page, path) {
	// Skriptfehler und von der CSP blockierte Dateien stehen nur in der Konsole. Die 404-Seite meldet dort sich selbst, und die Seite „Sicherheit“ fragt absichtlich nach gesperrten Dateien.
	const problems = [];
	page.on('pageerror', (error) => problems.push(error.message));
	page.on('console', (message) => message.type() === 'error' && path !== '/gibt-es-nicht' && !message.location().url.endsWith('/probe.txt') && problems.push(message.text()));
	const response = await page.goto(path);
	expect(response.status(), path).toBe(path === '/gibt-es-nicht' ? 404 : 200);
	const { violations } = await new AxeBuilder({ page }).withTags(WCAG).analyze();
	// Kurzfassung statt des ganzen axe-Objekts, damit die Fehlermeldung lesbar bleibt.
	expect(violations.map((v) => `${v.id}: ${v.help} → ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
	expect(problems, 'Fehler in der Browser-Konsole').toEqual([]);
}

for (const colorScheme of ['light', 'dark']) {
	test.describe(colorScheme === 'light' ? 'Hell' : 'Dunkel', () => {
		test.use({ colorScheme });
		for (const path of [...BLOG, ...ADMIN]) {
			test(path, async ({ page }) => check(page, path));
		}
		test.describe('abgemeldet', () => {
			test.use({ storageState: { cookies: [], origins: [] } });
			for (const path of ['/admin/login', '/admin/forgot', '/admin/reset']) {
				test(path, async ({ page }) => check(page, path));
			}
		});
	});
}
