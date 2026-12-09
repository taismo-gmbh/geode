/**
 * GEODE bulk edit (Titles & meta > Bulk edit): character counters, a marker on changed rows and saving
 * single fields via admin-ajax. Data comes from data attributes of the table. No dependencies.
 */
(function () {
	var table = document.querySelector('.geode-bulk');
	if (!table) { return; }
	var autoLabel = table.getAttribute('data-auto') || '';
	function original(field) {
		var hidden = field.parentNode.querySelector('input[type="hidden"]');
		return hidden ? hidden : null;
	}
	function norm(text) { return text.replace(/\r\n|\r/g, '\n').trim(); }
	function markRow(row) {
		var dirty = Array.prototype.some.call(row.querySelectorAll('.geode-count'), function (f) {
			var o = original(f);
			return o && norm(f.value) !== norm(o.value);
		});
		row.style.background = dirty ? '#fcf9e8' : '';
	}
	Array.prototype.forEach.call(table.querySelectorAll('.geode-count'), function (field) {
		var cell = field.parentNode;
		var counter = cell.querySelector('.geode-counter');
		var button = cell.querySelector('.geode-save-field');
		var status = cell.querySelector('.geode-save-status');
		var max = parseInt(field.getAttribute('data-max'), 10) || 0;
		var row = field.closest('tr');
		function update() {
			var value = field.value.trim();
			var auto = value === '';
			var length = (auto ? field.getAttribute('placeholder') || '' : value).length;
			counter.textContent = length + ' / ' + max + (auto ? ' (' + autoLabel + ')' : '');
			counter.style.color = length > max ? '#b32d2e' : (auto ? '#8c8f94' : '#50575e');
			var o = original(field);
			var changed = o && norm(field.value) !== norm(o.value);
			if (button) { button.disabled = !changed; }
			if (row) { markRow(row); }
		}
		function save() {
			if (!button || button.disabled) { return; }
			var body = new URLSearchParams();
			body.append('action', table.getAttribute('data-action'));
			body.append('_ajax_nonce', table.getAttribute('data-nonce'));
			body.append('post_id', field.getAttribute('data-post'));
			body.append('column', field.getAttribute('data-column'));
			body.append('value', field.value);
			button.disabled = true;
			status.textContent = '…';
			status.style.color = '';
			fetch(table.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: body })
				.then(function (response) { return response.json(); })
				.then(function (result) {
					if (!result || !result.success) { throw new Error(result && result.data && result.data.message ? result.data.message : ''); }
					field.value = result.data.value;
					var o = original(field);
					if (o) { o.value = result.data.value; }
					status.textContent = '✓ ' + table.getAttribute('data-l-saved');
					status.style.color = '#008a20';
					update();
				})
				.catch(function (error) {
					status.textContent = table.getAttribute('data-l-error') + (error && error.message ? ': ' + error.message : '');
					status.style.color = '#b32d2e';
					update();
				});
		}
		field.addEventListener('input', function () { status && (status.textContent = ''); update(); });
		field.addEventListener('keydown', function (event) {
			var single = field.tagName === 'INPUT';
			if (event.key === 'Enter' && (single || event.ctrlKey || event.metaKey)) {
				event.preventDefault();
				save();
			}
		});
		if (button) { button.addEventListener('click', save); }
		update();
	});
})();
