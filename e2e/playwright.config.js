import { defineConfig, devices } from '@playwright/test';

const ci = !!process.env.CI;
const port = 8099;
// Lokal das installierte Chrome, auf GitHub das Chromium von Playwright.
const browser = ci ? {} : { channel: 'chrome' };
const storageState = '.auth/admin.json';

export default defineConfig({
	testDir: './tests',
	fullyParallel: true,
	forbidOnly: ci,
	retries: ci ? 1 : 0,
	globalTimeout: 10 * 60 * 1000,
	reporter: ci ? [['github'], ['html', { open: 'never' }]] : [['list'], ['html', { open: 'never' }]],
	use: {
		baseURL: `http://localhost:${port}`,
		locale: 'de-DE',
		trace: 'on-first-retry',
		// Überblendungen aus, sonst misst axe Kontraste mitten in der Animation.
		contextOptions: { reducedMotion: 'reduce' },
	},
	projects: [
		// Ohne Wiederholung: Den ersten Login gibt es pro Testblog nur einmal.
		{ name: 'anmelden', testMatch: /.*\.setup\.js/, retries: 0, use: { ...devices['Desktop Chrome'], ...browser } },
		{ name: 'desktop', dependencies: ['anmelden'], use: { ...devices['Desktop Chrome'], ...browser, storageState } },
		{ name: 'handy', dependencies: ['anmelden'], use: { ...devices['Pixel 7'], ...browser, storageState } },
		// Zuletzt und nur einmal: Das neue Passwort beendet die Sitzung, die alle anderen Tests benutzen.
		{ name: 'passwort', testMatch: /.*\.zuletzt\.js/, dependencies: ['desktop', 'handy'], retries: 0, use: { ...devices['Desktop Chrome'], ...browser } },
	],
	webServer: {
		command: './server.sh',
		url: `http://localhost:${port}/admin/login`,
		env: { PORT: String(port), PHP_CLI_SERVER_WORKERS: '4' },
		reuseExistingServer: false, // jeder Lauf beginnt mit einem frischen Blog
	},
});
