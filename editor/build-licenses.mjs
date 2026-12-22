// Sammelt die Lizenzen der Teile, die in public/assets gebündelt sind (MIT/ISC verlangen den Hinweis bei der Weitergabe).
import { existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';

// Bauwerkzeuge und Teile ohne eigene Lizenzdatei im Paket.
const SKIP = ['esbuild', '@esbuild', '@alpinejs', '.bin', '.package-lock.json'];
const mit = readFileSync('../LICENSE', 'utf8').split('\n').slice(4).join('\n');
const texts = new Map([
	['Copyright (c) 2019-2025 Caleb Porzio and contributors\n\n' + mit, ['Alpine.js']],
	['Copyright (c) 2019-2024 The Bootstrap Authors\n\n' + mit, ['Bootstrap Icons (Markenzeichen)']],
	['Copyright (c) Tailwind Labs, Inc.\n\n' + mit, ['Tailwind CSS']],
]);
const packages = readdirSync('node_modules').filter((name) => !SKIP.includes(name))
	.flatMap((name) => name.startsWith('@') ? readdirSync(`node_modules/${name}`).map((sub) => `${name}/${sub}`) : [name]);
for (const name of packages) {
	const file = `node_modules/${name}/LICENSE`;
	if (!existsSync(file)) { throw new Error(`Keine Lizenzdatei: ${name}`); }
	const text = readFileSync(file, 'utf8').trim() + '\n';
	texts.set(text, [...(texts.get(text) ?? []), name]);
}
writeFileSync('../LICENSE-THIRD-PARTY.txt', 'Mitgelieferte Software in public/assets. Die PHP-Pakete in vendor/ bringen ihre Lizenzen selbst mit.\n\n'
	+ [...texts].map(([text, names]) => `${'='.repeat(72)}\n${names.join(', ')}\n${'='.repeat(72)}\n\n${text}`).join('\n'));
