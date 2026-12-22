// Kommentare: Absenden ohne Neuladen, Antworten und eine Stunde lang den eigenen Kommentar ändern. Ohne Skript lässt sich weiterhin kommentieren.
(function () {
	var root = document.getElementById('comments');
	var form = root.querySelector('form');
	var field = form.elements;
	var status = form.querySelector('[data-status]');
	var mode = form.querySelector('[data-mode]');
	var person = form.querySelector('[data-person]');
	var button = form.querySelector('[type=submit]');

	// Schlüssel zu den eigenen Kommentaren, nur in diesem Browser: { id: [token, Ablaufzeit] }
	function own(change) {
		var all = {};
		try {
			all = JSON.parse(localStorage.getItem('comments')) || {};
			Object.keys(all).forEach(function (id) { if (all[id][1] < Date.now()) { delete all[id]; } });
			if (change) { change(all); }
			localStorage.setItem('comments', JSON.stringify(all));
		} catch (e) { /* ohne Speicher: kein Bearbeiten */ }
		return all;
	}

	// Ist die Stunde um, während die Seite offen ist, bleibt der Schlüssel leer, und der Server erklärt, warum es nicht mehr geht.
	function token(id) { return (own()[id] || [''])[0]; }

	function say(text, failed) {
		status.textContent = text;
		status.className = failed ? 'error' : 'font-semibold';
	}

	function write(action, id, label, text) {
		field.do.value = action === 'edit' ? 'edit' : '';
		field.id.value = action === 'edit' ? id : '';
		field.parent.value = action === 'reply' ? id : '';
		field.text.value = text;
		mode.hidden = label === '';
		mode.firstElementChild.textContent = label;
		person.hidden = action === 'edit'; // verborgene Pflichtfelder würden das Absenden blockieren
		person.querySelectorAll('input').forEach(function (input) { input.disabled = person.hidden; });
		button.textContent = action === 'edit' ? 'Speichern' : 'Senden';
		say('');
	}

	function send(data) {
		data.set('json', '1');
		button.disabled = true;
		fetch(form.getAttribute('action'), { method: 'POST', body: data }).then(function (response) {
			return response.json().then(function (answer) {
				if (!response.ok) { return say(answer.message, true); }
				if (answer.token) {
					own(function (all) { all[answer.id] = [answer.token, Date.now() + root.dataset.seconds * 1000]; });
				}
				if (answer.visible) {
					location.hash = answer.id ? 'comment-' + answer.id : 'comments';
					return location.reload();
				}
				if (data.get('do') === 'edit') {
					document.getElementById('comment-' + data.get('id')).remove(); // wartet wieder auf Freigabe
				}
				write('', '', '', '');
				say(answer.message);
			});
		}).catch(function () {
			say('Das hat nicht geklappt. Dein Text ist noch da, bitte versuche es noch einmal.', true);
		}).then(function () { button.disabled = false; });
	}

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		var data = new FormData(form);
		if (field.do.value === 'edit') { data.set('token', token(field.id.value)); }
		send(data);
	});

	root.addEventListener('click', function (event) {
		var action = event.target.closest('[data-do]');
		if (!action) { return; }
		if (action.dataset.do === 'cancel') { write('', '', '', ''); field.text.focus(); return; }
		var comment = action.closest('[data-comment]');
		var id = comment.dataset.comment;
		if (action.dataset.do === 'delete') {
			if (!confirm('Diesen Kommentar löschen?')) { return; }
			var data = new FormData();
			data.set('slug', field.slug.value);
			data.set('do', 'delete');
			data.set('id', id);
			data.set('token', token(id));
			send(data);
			return;
		}
		if (action.dataset.do === 'reply') {
			write('reply', id, 'Antwort an ' + comment.querySelector('[data-name]').textContent, field.do.value === 'edit' ? '' : field.text.value);
		} else {
			write('edit', id, 'Kommentar bearbeiten', comment.querySelector('[data-text]').textContent);
		}
		field.text.focus();
	});

	Object.keys(own()).forEach(function (id) {
		var comment = document.getElementById('comment-' + id);
		if (!comment) { return; }
		comment.querySelectorAll('[data-do=edit], [data-do=delete]').forEach(function (b) {
			if (b.closest('[data-comment]') === comment) { b.hidden = false; } // nicht die Knöpfe der Antworten darunter
		});
	});
})();
