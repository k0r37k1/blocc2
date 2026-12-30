// Hell/Dunkel-Wahl des Lesers. Läuft im <head> vor dem ersten Zeichnen, damit nichts aufblitzt.
// Ohne gespeicherte Wahl gilt die Vorgabe aus den Einstellungen (data-theme am <html>) oder das Gerät.
(function () {
	var root = document.documentElement;
	var KEY = 'theme';

	// Skriptfehler an das eigene Blog melden (Dashboard > Sicherheit): nur Text und Codestelle, höchstens drei je Seite, nichts von Browser-Erweiterungen.
	var reports = 0;
	function report(message, file, line) {
		if (!navigator.sendBeacon || String(file).indexOf(location.origin + '/') !== 0 || reports++ >= 3) { return; }
		navigator.sendBeacon('/fehler', new URLSearchParams({ message: message, file: file, line: line || 0, page: location.pathname }));
	}
	window.addEventListener('error', function (event) { if (event.message) { report(event.message, event.filename, event.lineno); } });
	window.addEventListener('unhandledrejection', function (event) {
		var place = /(https?:\/\/[^\s)]+?):(\d+):\d+/.exec((event.reason && event.reason.stack) || '');
		if (place) { report(String(event.reason), place[1], place[2]); }
	});

	function stored() {
		try { return localStorage.getItem(KEY); } catch (e) { return null; }
	}

	function apply(choice) {
		if (choice === 'light' || choice === 'dark') {
			root.setAttribute('data-theme', choice);
		} else if (choice === 'system') {
			root.removeAttribute('data-theme');
		}
	}

	apply(stored());
	root.classList.add('js');
	// Eingeklappte Seitenleisten (Admin und Blog): ebenfalls vor dem ersten Zeichnen, sonst springt das Layout bei jedem Seitenwechsel.
	try {
		if (localStorage.getItem('admin-rail') === '1') { root.classList.add('rail'); }
		if (localStorage.getItem('side-off') === '1') { root.classList.add('side-off'); }
	} catch (e) { /* ohne Speicher: ausgeklappt */ }

	document.addEventListener('DOMContentLoaded', function () {
		var toggle = document.querySelector('[data-theme-toggle]');
		if (!toggle) { return; }
		var ORDER = ['light', 'dark', 'system'];
		var NAMES = { light: 'Hell', dark: 'Dunkel', system: 'System' };
		function current() { return root.getAttribute('data-theme') || 'system'; }
		function next() { return ORDER[(ORDER.indexOf(current()) + 1) % ORDER.length]; }
		function mark() {
			toggle.querySelectorAll('[data-theme-icon]').forEach(function (icon) {
				icon.hidden = icon.getAttribute('data-theme-icon') !== current();
			});
			var label = 'Farbschema: ' + NAMES[current()] + '. Wechseln zu ' + NAMES[next()];
			toggle.setAttribute('aria-label', label);
			toggle.title = label;
		}
		// Wechsel mit Übergang: Kreis wächst aus dem Knopf. Ohne Browser-Unterstützung oder bei „weniger Bewegung“ sofort.
		function change(choice, button, event) {
			function run() {
				apply(choice);
				try { localStorage.setItem(KEY, choice); } catch (e) { /* privater Modus: Wahl gilt nur bis zum Neuladen */ }
				mark();
			}
			if (!document.startViewTransition || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
				run();
				return;
			}
			var box = button.getBoundingClientRect();
			var x = event.detail > 0 ? event.clientX : box.left + box.width / 2;
			var y = event.detail > 0 ? event.clientY : box.top + box.height / 2;
			root.style.setProperty('--vt-x', x + 'px');
			root.style.setProperty('--vt-y', y + 'px');
			root.style.setProperty('--vt-r', Math.hypot(Math.max(x, innerWidth - x), Math.max(y, innerHeight - y)) + 'px');
			root.classList.add('theme-switching');
			document.startViewTransition(run).finished.finally(function () { root.classList.remove('theme-switching'); });
		}
		toggle.hidden = false;
		toggle.addEventListener('click', function (event) { change(next(), toggle, event); });
		mark();
	});
})();
