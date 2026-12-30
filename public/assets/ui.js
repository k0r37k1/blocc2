// Schwebender Dashboard-Knopf im Blog: Die Seiten kommen aus dem Cache und kennen keine Anmeldung. Der Admin hinterlässt deshalb
// nur einen Merker im Browser. Er öffnet nichts; ist die Sitzung abgelaufen, führt der Knopf zur Anmeldung.
(function () {
	try {
		var admin = document.body.dataset.admin;
		if (admin === '1') { localStorage.setItem('admin', '1'); }
		if (admin === '0') { localStorage.removeItem('admin'); }
		var button = document.querySelector('[data-dashboard]');
		if (button) { button.hidden = localStorage.getItem('admin') !== '1'; }
	} catch (e) { /* ohne Speicher: kein Knopf */ }
})();

// Kleine Alpine-Bausteine (CSP-Build: nur benannte Komponenten, keine Ausdrücke im Markup). Ohne Skript bleibt alles lesbar und bedienbar.
document.addEventListener('alpine:init', function () {
	// Ansage für Vorleseprogramme (WCAG 4.1.3): eine Stelle für die ganze Seite, sie muss vor dem Text schon da sein.
	var announcer = document.createElement('div');
	announcer.className = 'sr-only';
	announcer.setAttribute('aria-live', 'polite');
	announcer.setAttribute('data-announce', '');
	document.body.appendChild(announcer);

	// Kopieren mit Ansage; mark(true) zeigt das Häkchen, mark(false) nimmt es nach kurzer Zeit weg.
	var silence;
	function copyText(text, mark) {
		function say(message, done) {
			announcer.textContent = message;
			mark(done);
			clearTimeout(silence); // sonst löscht die vorige Ansage diese hier zu früh
			silence = setTimeout(function () { announcer.textContent = ''; }, 1800);
			setTimeout(function () { mark(false); }, 1800);
		}
		// Ohne HTTPS gibt es navigator.clipboard nicht; auch das landet im catch.
		Promise.resolve().then(function () { return navigator.clipboard.writeText(text); }).then(
			function () { say('Kopiert', true); },
			function () { say('Kopieren hat nicht geklappt', false); }
		);
	}

	// Menü: ab der Breite in data-min (Standard 40rem, Tailwind sm) immer offen, darunter hinter einem Knopf.
	Alpine.data('menu', function () {
		return {
			open: false,
			wide: true,
			init: function () {
				var query = window.matchMedia('(min-width: ' + (this.$el.dataset.min || '40rem') + ')');
				var self = this;
				this.wide = query.matches;
				query.addEventListener('change', function (event) {
					self.wide = event.matches;
					if (event.matches) { self.open = false; }
				});
			},
			toggle: function () { this.open = !this.open; },
			close: function () {
				if (!this.open) { return; }
				this.open = false;
				this.$root.querySelector('[aria-expanded]').focus(); // sonst bliebe der Fokus im unsichtbaren Menü
			},
			get shown() { return this.open || this.wide; },
			get label() { return this.open ? 'Menü schließen' : 'Menü öffnen'; }
		};
	});

	// Leiste ein- und ausklappen: Klasse am <html> (theme.js setzt sie vor dem ersten Zeichnen), Wahl bleibt gespeichert.
	function collapsible(flag, key, labels, after) {
		var root = document.documentElement;
		return {
			open: true,
			init: function () { this.set(!root.classList.contains(flag)); },
			set: function (open) {
				this.open = open;
				root.classList.toggle(flag, !open);
				if (after) { after(open); }
			},
			toggle: function () {
				this.set(!this.open);
				try { localStorage.setItem(key, this.open ? '0' : '1'); } catch (e) { /* gilt dann nur für diese Seite */ }
			},
			get label() { return this.open ? labels[0] : labels[1]; }
		};
	}

	// Admin-Seitenleiste auf Icon-Breite einklappen; die Wahl bleibt im Browser gespeichert (theme.js setzt sie beim Laden).
	Alpine.data('rail', function () {
		return collapsible('rail', 'admin-rail', ['Seitenleiste einklappen', 'Seitenleiste ausklappen'], function (open) {
			document.querySelectorAll('.admin-side .nav-item').forEach(function (item) { item.title = open ? '' : item.textContent.trim(); });
		});
	});

	// Seitenleiste im Blog: ganz ausblenden, die Seite rückt dann zusammen.
	Alpine.data('aside', function () {
		return collapsible('side-off', 'side-off', ['Seitenleiste ausblenden', 'Seitenleiste einblenden']);
	});

	// Nach oben: erscheint, sobald eine Bildschirmhöhe gescrollt ist. Das Springen macht der Link selbst.
	Alpine.data('totop', function () {
		return {
			shown: false,
			init: function () {
				var self = this;
				var update = function () { self.shown = window.scrollY > window.innerHeight; };
				window.addEventListener('scroll', update, { passive: true });
				update();
			},
			get state() { return this.shown ? 'on' : ''; }
		};
	});

	// Hinweis, den man wegklicken kann.
	Alpine.data('flash', function () {
		return {
			visible: true,
			hide: function () { this.visible = false; }
		};
	});

	// Sind Dateien außerhalb von public/ abrufbar? Der Browser fragt wie jeder Besucher; der Server selbst darf das bei vielen Hostern nicht.
	Alpine.data('reach', function () {
		return {
			result: '',
			found: '',
			init: function () {
				var self = this;
				var text = this.$el.dataset.text;
				Promise.all(this.$el.dataset.paths.split('|').map(function (path) {
					return fetch(path, { cache: 'no-store' }).then(function (response) {
						if (response.status >= 500) { throw new Error('Serverfehler'); }
						return response.text();
					}).then(function (body) { return body.indexOf(text) >= 0 ? path.split('/')[1] : ''; }, function () { return null; });
				})).then(function (folders) { // null = keine Antwort; ein offener Ordner geht trotzdem vor
					self.found = folders.filter(Boolean).join(', ');
					self.result = self.found ? 'exposed' : (folders.indexOf(null) >= 0 ? 'unknown' : 'safe');
				});
			},
			get waiting() { return this.result === ''; },
			get safe() { return this.result === 'safe'; },
			get unknown() { return this.result === 'unknown'; },
			get exposed() { return this.result === 'exposed'; }
		};
	});

	// Text in die Zwischenablage (data-text am Knopf), danach kurz „Kopiert“.
	Alpine.data('copy', function () {
		return {
			done: false,
			run: function () {
				var self = this;
				copyText(this.$el.dataset.text, function (done) { self.done = done; });
			}
		};
	});

	// Bild ablegen: Die Datei landet im Dateifeld, danach läuft alles wie bei der Auswahl.
	function dropzone(component) {
		component.over = false;
		component.dragging = function () { this.over = true; };
		component.leave = function (event) { this.over = this.$root.contains(event.relatedTarget); };
		component.drop = function (event) {
			this.over = false;
			if (!event.dataTransfer.files.length) { return; }
			var one = new DataTransfer(); // das Feld nimmt nur eine Datei
			one.items.add(event.dataTransfer.files[0]);
			this.$refs.file.files = one.files;
			this.$refs.file.dispatchEvent(new Event('change', { bubbles: true }));
		};
		return component;
	}

	// Dieselben Grenzen wie auf dem Server (Models/Media), nur sofort. Der Server prüft trotzdem.
	function rejected(input) {
		var file = input.files[0];
		// Ohne bekannte Endung ist der Typ leer: Dann entscheidet der Server am Inhalt.
		if (file.type && input.accept.split(',').indexOf(file.type) < 0) { return 'Das ist kein unterstütztes Bild (JPEG, PNG, GIF oder WebP).'; }
		return file.size > 10000000 ? 'Das Bild ist zu groß (höchstens 10 MB).' : '';
	}

	// Bildauswahl mit Vorschau. Geändert wird erst mit dem Speichern, das sagt auch der Text darunter.
	Alpine.data('image', function () {
		return dropzone({
			saved: '',
			preview: '',
			name: '',
			removed: false,
			problem: '',
			init: function () { this.saved = this.$el.dataset.src || ''; },
			get shown() { return this.preview || (this.removed ? null : this.saved) || null; },
			get filled() { return this.shown !== null; },
			get empty() { return !this.filled; },
			get kept() { return !this.removed; },
			get removable() { return !this.name && !this.removed; },
			get undoable() { return this.name !== '' || this.removed; },
			get undoLabel() { return this.removed ? 'Doch behalten' : 'Auswahl verwerfen'; },
			get label() { return this.filled ? 'Bild ändern' : 'Bild auswählen'; },
			get status() {
				if (this.problem) { return this.problem; }
				if (this.name) { return 'Ausgewählt: ' + this.name + '. Wird mit „Speichern“ übernommen.'; }
				return this.removed ? 'Wird mit „Speichern“ entfernt.' : '';
			},
			pick: function () {
				var self = this;
				var file = this.$refs.file.files[0];
				this.reset();
				if (!file) { return; }
				var problem = rejected(this.$refs.file);
				if (problem) {
					this.undo();
					this.problem = problem;
					return;
				}
				this.name = file.name;
				var reader = new FileReader(); // data: statt blob:, das erlaubt die Content-Security-Policy
				reader.onload = function () { if (self.$refs.file.files[0] === file) { self.preview = reader.result; } };
				reader.readAsDataURL(file);
			},
			reset: function () {
				this.name = this.preview = this.problem = '';
				this.removed = false;
			},
			undo: function () {
				this.reset();
				this.$refs.file.value = '';
				this.$refs.file.focus(); // der Knopf verschwindet, der Fokus soll es nicht
			},
			remove: function () {
				this.removed = true;
				this.$root.dispatchEvent(new Event('input', { bubbles: true })); // „Ungespeicherte Änderungen“
			},
			broken: function () {
				if (!this.preview) { return; }
				this.undo();
				this.problem = 'Das Bild lässt sich nicht lesen.';
			}
		});
	});

	// Medien: Das Formular hat nur dieses eine Feld, der Upload startet deshalb mit der Auswahl.
	Alpine.data('uploader', function () {
		return dropzone({
			busy: false,
			problem: '',
			get label() { return this.busy ? 'Wird hochgeladen …' : 'Bild hochladen'; },
			get status() { return this.busy ? 'Bild wird hochgeladen' : this.problem; },
			send: function (event) {
				if (this.busy || !event.target.files[0]) { return; }
				this.problem = rejected(event.target);
				if (this.problem) {
					event.target.value = '';
					return;
				}
				this.busy = true;
				event.target.form.submit();
			}
		});
	});

	// ZIP für Backup und Update: Dateiname neben dem Knopf, andere Dateien fallen gleich auf. Geprüft wird das Paket auf dem Server.
	Alpine.data('zip', function () {
		return dropzone({
			status: 'oder ZIP hierher ziehen',
			pick: function () {
				var file = this.$refs.file.files[0];
				this.status = file ? file.name : 'oder ZIP hierher ziehen';
				if (file && !/\.zip$/i.test(file.name)) {
					this.$refs.file.value = '';
					this.status = 'Das ist keine ZIP-Datei.';
				}
			}
		});
	});

	// Passwort-Feld: Klartext auf Wunsch anzeigen.
	Alpine.data('reveal', function () {
		return {
			shown: false,
			toggle: function () { this.shown = !this.shown; },
			get type() { return this.shown ? 'text' : 'password'; },
			get label() { return this.shown ? 'Passwort verbergen' : 'Passwort anzeigen'; }
		};
	});

	// Tag-Vorschläge: Klick hängt den Tag ans Feld (einmalig, ohne Groß-/Kleinschreibung zu unterscheiden).
	Alpine.data('tags', function () {
		return {
			add: function (event) {
				var tag = event.currentTarget.dataset.tag;
				var field = this.$refs.field;
				var list = field.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean);
				if (list.some(function (t) { return t.toLowerCase() === tag.toLowerCase(); })) return;
				list.push(tag);
				field.value = list.join(', ');
				field.dispatchEvent(new Event('input', { bubbles: true }));
				field.focus();
			}
		};
	});

	// Zeile mit Umbenennen / Entfernen: ansehen, bearbeiten oder Entfernen bestätigen (nie beides zugleich offen).
	Alpine.data('rename', function () {
		return {
			mode: 'view',
			get viewing() { return this.mode === 'view'; },
			get editing() { return this.mode === 'edit'; },
			get asking() { return this.mode === 'ask'; },
			opener: null,
			edit: function (event) { this.opener = event.currentTarget; this.mode = 'edit'; this.$nextTick(() => this.$refs.name.select()); },
			ask: function (event) { this.opener = event.currentTarget; this.mode = 'ask'; this.$nextTick(() => this.$refs.question.focus()); },
			back: function () {
				if (this.viewing) { return; }
				this.mode = 'view';
				this.$nextTick(() => this.opener.focus());
			}
		};
	});

	// Passwort ändern: Regeln live prüfen, Speichern erst bei erfüllten Regeln. Der Server prüft trotzdem alles noch einmal.
	Alpine.data('password', function () {
		return {
			current: '',
			next: '',
			again: '',
			get missing() { return Math.max(0, 12 - this.next.length); },
			get longEnough() { return this.next.length >= 12; },
			get matches() { return this.next !== '' && this.next === this.again; },
			get blocked() { return this.current === '' || !this.longEnough || !this.matches; },
			get status() {
				if (!this.longEnough) { return this.next === '' ? '' : 'Noch ' + this.missing + ' Zeichen bis zum Minimum.'; }
				if (this.again === '') { return 'Länge passt. Jetzt wiederholen.'; }
				return this.matches ? 'Alles passt.' : 'Die beiden neuen Passwörter sind noch verschieden.';
			}
		};
	});

	// Lesefortschritt: Balken am oberen Rand, Breite per scaleX (läuft ohne Layout-Berechnung).
	Alpine.data('progress', function () {
		return {
			ratio: 0,
			init: function () {
				var self = this;
				var update = function () {
					var room = document.documentElement.scrollHeight - window.innerHeight;
					self.ratio = room > 0 ? Math.min(1, Math.max(0, window.scrollY / room)) : 0;
				};
				window.addEventListener('scroll', update, { passive: true });
				window.addEventListener('resize', update, { passive: true });
				update();
			},
			get started() { return this.ratio > 0.005; },
			get bar() { return 'transform:scaleX(' + this.ratio.toFixed(4) + ')'; }
		};
	});

	// Formular merkt sich Änderungen und warnt vor dem Verlassen der Seite.
	Alpine.data('dirty', function () {
		return {
			changed: false,
			sending: false,
			init: function () {
				var self = this;
				var form = this.$el;
				var seen = Date.now();
				var mark = function () {
					self.changed = true;
					// Tippen zählt als Aktivität: Sonst endet die Sitzung nach 30 Minuten ohne Klick mitten im Schreiben (WCAG 2.2.1).
					if (Date.now() - seen > 5 * 60 * 1000) {
						seen = Date.now();
						fetch('/admin/modules', { credentials: 'same-origin' }).catch(function () { /* offline: der nächste Versuch folgt */ });
					}
				};
				this.changed = form.hasAttribute('data-unsaved'); // abgelehnte Eingabe: steht im Formular, ist aber nicht gespeichert
				form.addEventListener('input', mark);
				form.addEventListener('change', mark);
				form.addEventListener('submit', function () { self.sending = true; });
				window.addEventListener('beforeunload', function (event) {
					if (self.changed && !self.sending) { event.preventDefault(); }
				});
			}
		};
	});

	// Kopieren-Knopf an jedem Codeblock im Beitrag (ohne Skript bleibt der Block, wie er ist).
	var icon = document.querySelector('svg.icon use'); // die Adresse samt ?v= steht nur im HTML
	var sprite = icon ? icon.getAttribute('href').split('#')[0] : '/assets/icons.svg';
	document.querySelectorAll('.entry pre').forEach(function (pre) {
		var wrap = document.createElement('div');
		wrap.className = 'code-wrap';
		pre.parentNode.insertBefore(wrap, pre);
		wrap.appendChild(pre);
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'code-copy';
		button.innerHTML = '<svg class="icon size-4" aria-hidden="true" focusable="false"><use href="' + sprite + '#copy"></use></svg><span class="sr-only">Code kopieren</span>';
		button.addEventListener('click', function () {
			copyText(pre.textContent || '', function (done) { button.classList.toggle('done', done); });
		});
		wrap.appendChild(button);
	});
});
