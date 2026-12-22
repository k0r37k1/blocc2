// Baut public/assets/icons.svg aus Lucide (ISC-Lizenz). Neue Icons: Namen unten ergänzen, `bin/build-editor` ausführen.
import { readFileSync, writeFileSync } from 'node:fs';

const NAMES = [
	'archive', 'arrow-left', 'arrow-right', 'check', 'circle-alert', 'circle-check', 'clock', 'code-xml', 'copy',
	'download', 'external-link', 'eye', 'globe', 'eye-off', 'file-pen', 'file-text', 'files', 'folder', 'hash', 'image', 'key-round', 'link',
	'list', 'log-out', 'menu', 'message-square', 'monitor', 'moon', 'pencil', 'plus', 'puzzle', 'save', 'search', 'settings', 'sun', 'tag', 'trash-2',
	'triangle-alert', 'upload', 'user', 'wrench', 'x', 'panel-left', 'panel-right', 'arrow-up',
];

const inner = (name) => readFileSync(`node_modules/lucide-static/icons/${name}.svg`, 'utf8')
	.replace(/<!--[\s\S]*?-->/g, '')
	.replace(/^[\s\S]*?<svg[^>]*>/, '')
	.replace(/<\/svg>[\s\S]*$/, '')
	.replace(/\s+/g, ' ')
	.trim();

// Markenzeichen (Bootstrap Icons, MIT-Lizenz), liegen in brand-icons/. Gefüllt statt Linie, Raster 16.
const BRANDS = ['github', 'linkedin', 'twitter-x', 'youtube', 'instagram', 'discord'];
const brand = (name) => {
	const svg = readFileSync(`brand-icons/${name}.svg`, 'utf8');
	const paths = [...svg.matchAll(/<path[^>]*\sd="([^"]+)"[^>]*>/g)].map((m) => m[0].replace(/\sfill-rule/, ' fill-rule'));
	return `<symbol id="${name}" viewBox="0 0 16 16">${paths.map((p) => p.replace('<path', '<path fill="currentColor" stroke="none"')).join('')}</symbol>`;
};

const symbols = NAMES.map((name) => `<symbol id="${name}" viewBox="0 0 24 24">${inner(name)}</symbol>`).join('\n') + '\n' + BRANDS.map(brand).join('\n');
writeFileSync('../public/assets/icons.svg', `<svg xmlns="http://www.w3.org/2000/svg">\n${symbols}\n</svg>\n`);
console.log(`icons.svg: ${NAMES.length} Icons`);
