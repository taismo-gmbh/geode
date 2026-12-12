/**
 * GEODE admin pages: small behaviours driven by markup, so the pages print no inline script.
 * Every part looks for its elements and does nothing if they are missing. No dependencies
 * (the media library button uses wp.media, which WordPress loads on GEODE pages).
 */
(function () {
	'use strict';

	/* Buttons next to "media" fields open the media library and write the chosen file's URL into the field. */
	document.addEventListener('click', function (event) {
		var button = event.target.closest('.geode-media-button');
		if (!button || !window.wp || !wp.media) { return; }
		event.preventDefault();
		var field = document.getElementById(button.getAttribute('data-target'));
		if (!field) { return; }
		var frame = wp.media({ title: button.getAttribute('data-title'), library: { type: 'image' }, multiple: false });
		frame.on('select', function () {
			var file = frame.state().get('selection').first().toJSON();
			field.value = file.url;
			field.dispatchEvent(new Event('input', { bubbles: true }));
			var preview = document.getElementById(button.getAttribute('data-target') + '-preview');
			if (preview) { preview.src = file.url; preview.hidden = false; }
		});
		frame.open();
	});

	/* Confirmation before a form is sent or a button is used: data-geode-confirm="Question?". */
	document.addEventListener('submit', function (event) {
		var form = event.target;
		var question = form && form.getAttribute ? form.getAttribute('data-geode-confirm') : null;
		if (question && !window.confirm(question)) { event.preventDefault(); }
	}, true);
	document.addEventListener('click', function (event) {
		var trigger = event.target.closest('button[data-geode-confirm], input[data-geode-confirm], a[data-geode-confirm]');
		if (trigger && !window.confirm(trigger.getAttribute('data-geode-confirm'))) { event.preventDefault(); }
	}, true);

	/* Copy buttons: data-geode-copy="id of the element whose text is copied", data-geode-copied="label after copying". */
	document.addEventListener('click', function (event) {
		var button = event.target.closest('[data-geode-copy]');
		if (!button) { return; }
		var source = document.getElementById(button.getAttribute('data-geode-copy'));
		if (!source) { return; }
		var label = button.textContent;
		var done = function () {
			button.textContent = button.getAttribute('data-geode-copied') || label;
			setTimeout(function () { button.textContent = label; }, 1500);
		};
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(source.textContent).then(done);
			return;
		}
		var range = document.createRange();
		range.selectNodeContents(source);
		var selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange(range);
		try {
			if (document.execCommand('copy')) { done(); }
		} catch (e) { /* the text stays selected for copying by hand */ }
	});

	/* Forms that continue a batch job by themselves: data-geode-autosubmit="400" (milliseconds). */
	Array.prototype.forEach.call(document.querySelectorAll('form[data-geode-autosubmit]'), function (form) {
		var delay = parseInt(form.getAttribute('data-geode-autosubmit'), 10) || 0;
		setTimeout(function () { form.submit(); }, delay);
	});

	/* Rows that belong to one value of a select: container data-geode-switch="select id", rows data-geode-show="value". */
	Array.prototype.forEach.call(document.querySelectorAll('[data-geode-switch]'), function (container) {
		var select = document.getElementById(container.getAttribute('data-geode-switch'));
		if (!select) { return; }
		function update() {
			Array.prototype.forEach.call(container.querySelectorAll('tr[data-geode-show]'), function (row) {
				row.hidden = row.getAttribute('data-geode-show') !== select.value;
			});
		}
		select.addEventListener('change', update);
		update();
	});

	/* robots.txt page: buttons that set several AI crawler switches at once (data-geode-bots="slug,slug",
	   data-geode-bots-value="block|allow", selects data-geode-bot="slug"). Nothing is saved before the form is sent. */
	document.addEventListener('click', function (event) {
		var button = event.target.closest('[data-geode-bots]');
		if (!button) { return; }
		event.preventDefault();
		var value = button.getAttribute('data-geode-bots-value');
		button.getAttribute('data-geode-bots').split(',').forEach(function (slug) {
			var select = document.querySelector('select[data-geode-bot="' + slug + '"]');
			if (select && !select.disabled) { select.value = value; }
		});
	});

	/* robots.txt editor: backup of a replaced robots.txt file. */
	(function () {
		var area = document.getElementById('geode-robots');
		if (!area) { return; }
		/* Backup of a replaced robots.txt file (option geode_robots_backup): load it into the editor. */
		var backup = document.getElementById('geode-robots-backup');
		Array.prototype.forEach.call(document.querySelectorAll('.geode-robots-restore'), function (button) {
			button.addEventListener('click', function () {
				if (backup) {
					area.value = backup.value;
					area.focus();
				}
			});
		});
	})();

	/* Add and remove buttons of the repeatable blocks (structured data: persons, additional nodes). */
	(function () {
		var counter = 0;
		document.addEventListener('click', function (event) {
			var add = event.target.closest('[data-geode-add]');
			if (add) {
				event.preventDefault();
				var template = document.getElementById(add.getAttribute('data-geode-add'));
				var list = document.getElementById(add.getAttribute('data-geode-list'));
				if (template && list) {
					list.insertAdjacentHTML('beforeend', template.innerHTML.replace(/__i__/g, 'n' + Date.now() + (counter++)));
				}
				return;
			}
			var remove = event.target.closest('.geode-remove');
			if (remove) {
				event.preventDefault();
				var box = remove.closest('.geode-repeat');
				if (box) { box.parentNode.removeChild(box); }
			}
		});
	})();

	/* Link check (redirects, 404 tab): runs in steps via admin-ajax until all pages are done. */
	(function () {
		var button = document.getElementById('geode-linkcheck-start');
		var progress = document.getElementById('geode-linkcheck-progress');
		if (!button || !progress) { return; }
		function step(restart) {
			var body = new URLSearchParams();
			body.append('action', 'geode_linkcheck');
			body.append('_ajax_nonce', button.getAttribute('data-nonce'));
			if (restart) { body.append('restart', '1'); }
			fetch(button.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: body })
				.then(function (response) { return response.json(); })
				.then(function (result) {
					if (!result || !result.success) { throw new Error(); }
					var d = result.data;
					progress.textContent = button.getAttribute('data-l-progress').replace('%1$d', d.done).replace('%2$d', d.total).replace('%3$d', d.links);
					if (d.status === 'done') { window.location.reload(); } else { step(false); }
				})
				.catch(function () {
					progress.textContent = button.getAttribute('data-l-error');
					button.disabled = false;
				});
		}
		button.addEventListener('click', function () {
			button.disabled = true;
			progress.textContent = '…';
			step(true);
		});
	})();
})();
