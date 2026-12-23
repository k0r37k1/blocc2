// Editor für den Admin: ersetzt <textarea data-editor="markdown|css|javascript"> durch CodeMirror 6.
// Ohne dieses Skript (oder bei einem Fehler) bleibt das Textfeld einfach ein Textfeld.
import { EditorSelection, EditorState } from '@codemirror/state';
import { EditorView, drawSelection, highlightActiveLine, highlightActiveLineGutter, keymap, lineNumbers } from '@codemirror/view';
import { defaultKeymap, history, historyKeymap, indentLess, indentMore } from '@codemirror/commands';
import { closeBrackets, closeBracketsKeymap } from '@codemirror/autocomplete';
import { markdown } from '@codemirror/lang-markdown';
import { css } from '@codemirror/lang-css';
import { javascript } from '@codemirror/lang-javascript';
import { HighlightStyle, bracketMatching, indentOnInput, syntaxHighlighting } from '@codemirror/language';
import { tags } from '@lezer/highlight';

// Farben kommen aus CSS-Variablen (themes/classic/src/theme.css), damit Hell und Dunkel stimmen.
// Den Rahmen trägt der umgebende Block (Werkzeugleiste + Fläche), nicht die Fläche selbst.
const theme = (writing) => EditorView.theme({
	'&': { color: 'var(--editor-fg)' },
	'&.cm-focused': { outline: 'none' },
	'.cm-scroller': writing ? { minHeight: 'max(30rem, 55vh)', overflow: 'visible' } : { minHeight: '18rem', maxHeight: '70vh', overflow: 'auto' },
	'.cm-content': {
		fontFamily: writing ? 'var(--font-serif)' : 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
		fontSize: writing ? '1.0625rem' : '0.875rem',
		lineHeight: writing ? '1.8' : '1.7',
		padding: writing ? '1.25rem 1.5rem 2rem' : '0.75rem',
		caretColor: 'var(--editor-fg)',
	},
	'.cm-line': { padding: '0' },
	'.cm-gutters': { backgroundColor: 'transparent', color: 'var(--editor-muted)', border: 'none' },
	'.cm-activeLine, .cm-activeLineGutter': { backgroundColor: 'color-mix(in srgb, var(--editor-fg) 5%, transparent)' },
	'&.cm-focused .cm-matchingBracket': { backgroundColor: 'var(--editor-selection)', outline: '1px solid var(--editor-muted)' },
	'&.cm-focused .cm-cursor, .cm-cursor': { borderLeftColor: 'var(--editor-fg)' },
	'&.cm-focused > .cm-scroller > .cm-selectionLayer .cm-selectionBackground, .cm-selectionBackground': {
		background: 'var(--editor-selection)',
	},
});

const highlight = HighlightStyle.define([
	{ tag: tags.heading1, fontWeight: 'bold', fontSize: '1.45em', color: 'var(--editor-heading)' },
	{ tag: tags.heading2, fontWeight: 'bold', fontSize: '1.3em', color: 'var(--editor-heading)' },
	{ tag: tags.heading3, fontWeight: 'bold', fontSize: '1.15em', color: 'var(--editor-heading)' },
	{ tag: tags.heading, fontWeight: 'bold', color: 'var(--editor-heading)' },
	{ tag: tags.strong, fontWeight: 'bold' },
	{ tag: tags.emphasis, fontStyle: 'italic' },
	{ tag: tags.strikethrough, textDecoration: 'line-through' },
	{ tag: [tags.link, tags.url], color: 'var(--editor-link)' },
	{ tag: tags.monospace, fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace', fontSize: '0.9em', color: 'var(--editor-code)', backgroundColor: 'color-mix(in srgb, var(--editor-fg) 9%, transparent)', borderRadius: '3px' },
	{ tag: tags.quote, fontStyle: 'italic', color: 'var(--editor-muted)' },
	{ tag: [tags.processingInstruction, tags.contentSeparator, tags.meta], color: 'var(--editor-muted)' },
	// Code (CSS/JavaScript): dieselben vier Farben, keine neue Palette.
	{ tag: [tags.keyword, tags.operatorKeyword, tags.modifier, tags.atom, tags.bool], color: 'var(--editor-heading)', fontWeight: 'bold' },
	{ tag: [tags.string, tags.regexp, tags.special(tags.string)], color: 'var(--editor-code)' },
	{ tag: [tags.number, tags.unit, tags.color], color: 'var(--editor-link)' },
	{ tag: [tags.propertyName, tags.definition(tags.variableName), tags.className, tags.tagName], color: 'var(--editor-link)' },
	{ tag: [tags.comment, tags.lineComment, tags.blockComment], fontStyle: 'italic', color: 'var(--editor-muted)' },
]);

const LANGUAGES = {
	markdown: { support: () => markdown(), label: 'Text (Markdown)' },
	css: { support: () => css(), label: 'CSS' },
	javascript: { support: () => javascript(), label: 'JavaScript' },
};

/** Markierung um die Auswahl legen (**fett**, *kursiv*); ohne Auswahl entsteht ein Paar mit dem Cursor dazwischen. */
const wrap = (mark) => (view) => {
	view.dispatch(
		view.state.changeByRange((range) => {
			const text = view.state.sliceDoc(range.from, range.to);
			return {
				changes: { from: range.from, to: range.to, insert: mark + text + mark },
				range: EditorSelection.range(range.from + mark.length, range.to + mark.length),
			};
		}),
	);
	return true;
};

/** Auswahl als Linktext, die Adresse ist danach markiert und kann direkt überschrieben werden. */
const link = (view) => {
	view.dispatch(
		view.state.changeByRange((range) => {
			const text = view.state.sliceDoc(range.from, range.to);
			const url = 'https://';
			const start = range.from + text.length + 3;
			return {
				changes: { from: range.from, to: range.to, insert: `[${text}](${url})` },
				range: EditorSelection.range(start, start + url.length),
			};
		}),
	);
	return true;
};

/** Zeilenpräfix (Überschrift, Liste, Zitat) vor jede Zeile der Auswahl setzen. */
const prefix = (mark) => (view) => {
	const lines = new Set();
	for (const range of view.state.selection.ranges) {
		for (let pos = range.from; pos <= range.to; ) {
			const line = view.state.doc.lineAt(pos);
			lines.add(line.from);
			pos = line.to + 1;
		}
	}
	view.dispatch({ changes: [...lines].map((from) => ({ from, insert: mark })) });
	return true;
};

/** Bild einfügen: Beschreibung ist danach markiert und wird einfach überschrieben (Alternativtext!). */
const image = (src) => (view) => {
	const from = view.state.selection.main.to; // hinter die Auswahl, nichts überschreiben
	const alt = 'Beschreibung';
	view.dispatch({ changes: { from, insert: `![${alt}](${src})` }, selection: EditorSelection.range(from + 2, from + 2 + alt.length) });
	view.focus();
};

// Eigene Symbole in einheitlicher Strichstärke (24er Raster, 1.75 Strich, runde Enden).
const ICONS = {
	bold: '<path d="M7 5h6a3.5 3.5 0 0 1 0 7H7zM7 12h7.5a3.5 3.5 0 0 1 0 7H7z"/>',
	italic: '<path d="M10 5h8M6 19h8M14 5l-4 14"/>',
	heading: '<path d="M4 5v14M12 5v14M4 12h8M16 10.5a2 2 0 1 1 3.5 1.3L16 17h4"/>',
	link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
	list: '<path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>',
	quote: '<path d="M7 7h4v5a4 4 0 0 1-4 4M15 7h4v5a4 4 0 0 1-4 4"/>',
	code: '<path d="M8 8l-4 4 4 4M16 8l4 4-4 4"/>',
	image: '<path d="M4 5h16v14H4zM4 16l5-5 4 4 3-3 4 4M15.5 9.5h.01"/>',
};
const icon = (name, size = 'size-5') =>
	`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="${size}">${ICONS[name]}</svg>`;

const TOOL = 'inline-flex size-10 items-center justify-center rounded text-zinc-700 hover:bg-zinc-200 focus-visible:outline-2 focus-visible:outline-offset-[-2px] disabled:opacity-35 disabled:hover:bg-transparent dark:text-night-200 dark:hover:bg-night-700';
const TAB = 'rounded px-2.5 py-1.5 text-sm font-semibold text-zinc-700 hover:bg-zinc-200 focus-visible:outline-2 focus-visible:outline-offset-[-2px] aria-pressed:bg-zinc-200 aria-pressed:text-zinc-900 dark:text-night-200 dark:hover:bg-night-700 dark:aria-pressed:bg-night-700 dark:aria-pressed:text-night-100';

function el(tag, attrs = {}, text = '') {
	const node = document.createElement(tag);
	for (const [key, value] of Object.entries(attrs)) node.setAttribute(key, value);
	node.textContent = text;
	return node;
}

/** Block aus klebender Werkzeugleiste, Schreibfläche und Vorschau; ein Rahmen, ein Fokusring. */
function shell(view, textarea, media) {
	const box = el('div', { class: 'mt-1 rounded-lg border-[0.5px] border-zinc-500 bg-white focus-within:outline-3 focus-within:outline-accent dark:border-night-500 dark:bg-night-900' });
	const bar = el('div', { role: 'group', 'aria-label': 'Formatierung', class: 'sticky top-0 z-10 flex flex-wrap items-center gap-x-0.5 gap-y-1 rounded-t-lg border-b border-zinc-300 bg-zinc-50 px-2 py-1 dark:border-night-700 dark:bg-night-800' });
	const tools = [];
	const gap = () => bar.append(el('span', { class: 'mx-1.5 h-5 w-px bg-zinc-300 dark:bg-night-700', 'aria-hidden': 'true' }));
	const add = (name, label, run) => {
		const button = el('button', { type: 'button', class: TOOL, title: label, 'aria-label': label });
		button.insertAdjacentHTML('beforeend', icon(name));
		button.addEventListener('click', () => { run(view); view.focus(); });
		bar.append(button);
		tools.push(button);
	};
	add('bold', 'Fett (Strg+B)', wrap('**'));
	add('italic', 'Kursiv (Strg+I)', wrap('*'));
	gap();
	add('heading', 'Zwischenüberschrift', prefix('## '));
	add('list', 'Aufzählung', prefix('- '));
	add('quote', 'Zitat', prefix('> '));
	add('code', 'Code im Text', wrap('`'));
	gap();
	add('link', 'Link (Strg+K)', link);

	if (media.length > 0) {
		const holder = el('label', { class: 'relative inline-flex items-center' });
		holder.insertAdjacentHTML('beforeend', `<span class="pointer-events-none absolute left-2 text-zinc-700 dark:text-night-200">${icon('image')}</span>`);
		const select = el('select', { 'aria-label': 'Bild einfügen', class: 'h-10 w-[6.5rem] cursor-pointer rounded border-transparent bg-transparent py-0 pr-6 pl-9 text-sm font-semibold text-zinc-700 hover:bg-zinc-200 focus-visible:outline-2 focus-visible:outline-offset-[-2px] disabled:opacity-35 dark:text-night-200 dark:hover:bg-night-700' });
		select.append(el('option', { value: '' }, 'Bild …'));
		for (const item of media) select.append(el('option', { value: item.src }, item.name));
		select.addEventListener('change', () => {
			if (select.value) image(select.value)(view);
			select.value = '';
		});
		holder.append(select);
		bar.append(holder);
		tools.push(select);
	}

	const modes = el('div', { role: 'group', 'aria-label': 'Ansicht', class: 'ml-auto flex gap-0.5' });
	const write = el('button', { type: 'button', class: TAB, 'aria-pressed': 'true' }, 'Schreiben');
	const preview = el('button', { type: 'button', class: TAB, 'aria-pressed': 'false' }, 'Vorschau');
	modes.append(write, preview);
	bar.append(modes);

	const panel = el('div', { class: 'entry min-h-[30rem] px-6 py-6', role: 'region', 'aria-label': 'Vorschau', hidden: '' });
	const state = el('div', { class: 'sr-only', 'aria-live': 'polite', 'data-preview-state': '' }); // sagt nur den Zustand an, nicht den ganzen Beitrag
	const show = async (on) => {
		write.setAttribute('aria-pressed', String(!on));
		preview.setAttribute('aria-pressed', String(on));
		view.dom.hidden = on;
		panel.hidden = !on;
		for (const control of tools) control.disabled = on;
		state.textContent = on ? 'Vorschau lädt' : '';
		if (!on) return view.focus();
		panel.textContent = 'Lädt …';
		try {
			const body = new URLSearchParams({ csrf: textarea.form.elements.csrf.value, body: view.state.doc.toString() });
			const response = await fetch(textarea.dataset.preview, { method: 'POST', body, credentials: 'same-origin' });
			if (!response.ok || response.redirected) throw new Error(String(response.status));
			panel.innerHTML = await response.text();
			state.textContent = panel.hidden ? '' : 'Vorschau geladen';
		} catch {
			state.textContent = '';
			panel.replaceChildren(el('p', { role: 'alert' }, 'Die Vorschau konnte nicht geladen werden. Vielleicht ist die Sitzung abgelaufen. Der Text ist unverändert.'));
		}
	};
	write.addEventListener('click', () => show(false));
	preview.addEventListener('click', () => show(true));

	box.append(bar, view.dom, panel, state);
	return box;
}

// Entwurf im Browser: Der Text liegt (verzögert) auch in localStorage und wird nach einem Absturz, versehentlichem Schließen
// oder einer abgelaufenen Sitzung angeboten. Weg darf die Kopie erst, wenn der Server denselben Text gespeichert hat.
const DRAFT = 'blocc2:entwurf:';
const PENDING = 'blocc2:abgeschickt'; // welche Kopie zuletzt abgeschickt wurde; ein neuer Beitrag hat danach eine andere Adresse

function keepLocalDraft(view, textarea) {
	const key = DRAFT + textarea.dataset.draft;
	const read = (from = key) => { try { return JSON.parse(localStorage.getItem(from) || 'null'); } catch { return null; } };
	const write = (value, to = key) => { try { value === null ? localStorage.removeItem(to) : localStorage.setItem(to, JSON.stringify(value)); } catch { /* Speicher voll oder gesperrt: dann eben ohne */ } };
	const keep = () => write({ body: view.state.doc.toString(), time: Date.now() });

	try {
		const pending = sessionStorage.getItem(PENDING);
		const arrived = new URLSearchParams(location.search).get('saved') === '1';
		if (pending && arrived && read(pending)?.body.trim() === view.state.doc.toString().trim()) {
			write(null, pending);
			sessionStorage.removeItem(PENDING);
		}
	} catch { /* ohne Speicher gibt es auch keine Kopie */ }

	const saved = read();
	if (typeof saved?.body === 'string' && saved.body !== view.state.doc.toString()) {
		const note = document.createElement('div');
		note.setAttribute('role', 'status');
		note.className = 'notice notice-ok mb-3 flex-wrap';
		const when = new Date(saved.time).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' });
		note.innerHTML = '<div class="min-w-0 flex-1"></div>';
		note.firstChild.textContent = `Im Browser liegt ein nicht gespeicherter Entwurf von ${when}.`;
		const restore = document.createElement('button');
		restore.type = 'button';
		restore.className = 'btn btn-secondary';
		restore.textContent = 'Wiederherstellen';
		restore.addEventListener('click', () => {
			view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: saved.body } });
			note.remove();
		});
		const drop = document.createElement('button');
		drop.type = 'button';
		drop.className = 'link';
		drop.textContent = 'Verwerfen';
		drop.addEventListener('click', () => { write(null); note.remove(); });
		note.append(restore, drop);
		textarea.before(note);
	}

	let timer;
	textarea.addEventListener('input', () => {
		clearTimeout(timer);
		timer = setTimeout(keep, 600);
	});
	textarea.form?.addEventListener('submit', () => {
		clearTimeout(timer);
		keep();
		try { sessionStorage.setItem(PENDING, key); } catch { /* siehe oben */ }
	});
}

function enhance(textarea) {
	const language = LANGUAGES[textarea.dataset.editor];
	const nonce = document.querySelector('meta[name="csp-nonce"]')?.content;
	const label = document.querySelector(`label[for="${textarea.id}"]`);
	if (label && !label.id) label.id = `${textarea.id}-label`;

	const view = new EditorView({
		doc: textarea.value,
		extensions: [
			history(),
			drawSelection(),
			EditorView.lineWrapping,
			language.support(),
			// Nur für Code (CSS/JS): Zeilennummern, Klammerpaare, Einrücken. Markdown bleibt ruhig.
			...(textarea.dataset.editor === 'markdown' ? [] : [lineNumbers(), highlightActiveLine(), highlightActiveLineGutter(), bracketMatching(), closeBrackets(), indentOnInput()]),
			syntaxHighlighting(highlight),
			theme(textarea.dataset.editor === 'markdown'),
			// Tab bleibt absichtlich unbelegt: Die Tastatur darf nie im Editor gefangen sein (WCAG 2.1.2).
			keymap.of([
				...(textarea.dataset.editor === 'markdown'
					? [{ key: 'Mod-b', run: wrap('**') }, { key: 'Mod-i', run: wrap('*') }, { key: 'Mod-k', run: link }]
					: [...closeBracketsKeymap, { key: 'Mod-]', run: indentMore }, { key: 'Mod-[', run: indentLess }]),
				...defaultKeymap,
				...historyKeymap,
			]),
			EditorView.contentAttributes.of(label ? { 'aria-labelledby': label.id } : { 'aria-label': language.label }),
			...(nonce ? [EditorView.cspNonce.of(nonce)] : []),
			EditorState.tabSize.of(2),
			// Das versteckte Textfeld meldet Änderungen weiter (Formulare merken sich so, dass etwas ungespeichert ist).
			EditorView.updateListener.of((update) => update.docChanged && textarea.dispatchEvent(new Event('input', { bubbles: true }))),
		],
	});

	textarea.hidden = true;
	if (textarea.dataset.editor === 'markdown' && textarea.dataset.preview) {
		const box = shell(view, textarea, JSON.parse(textarea.dataset.media || '[]'));
		textarea.after(box);
	} else {
		view.dom.className += ' mt-1 rounded-lg border-[0.5px] border-zinc-500 bg-white focus-within:outline-3 focus-within:outline-accent dark:border-night-500 dark:bg-night-900';
		textarea.after(view.dom);
	}
	label?.addEventListener('click', () => view.focus());
	if (textarea.dataset.editor === 'markdown') keepLocalDraft(view, textarea);
	// Der Wert wandert erst beim Absenden zurück (so rät es auch die CodeMirror-Anleitung): billiger als bei jedem Tastendruck.
	textarea.form?.addEventListener('submit', () => {
		textarea.value = view.state.doc.toString();
	});
}

document.querySelectorAll('textarea[data-editor]').forEach((textarea) => textarea.dataset.editor in LANGUAGES && enhance(textarea));
