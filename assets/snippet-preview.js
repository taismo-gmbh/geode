/**
 * GEODE search result preview in the post meta box: fills template variables and counts characters
 * while the SEO title and meta description are typed. Data comes from the data-geode attribute.
 */
(function () {
	var box = document.getElementById('geode-snippet');
	if (!box) { return; }
	var data = {};
	try { data = JSON.parse(box.getAttribute('data-geode') || '{}'); } catch (e) { return; }
	var vars = data.vars || {};
	var fields = data.fields || {};
	var sep = data.sep || '';
	function quote(s) { return s.replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&'); }
	function tidy(text) {
		text = text.replace(/\s+/g, ' ').trim();
		if (!sep) { return text; }
		var q = quote(sep);
		text = text.replace(new RegExp('(?:\\s*' + q + '\\s*){2,}', 'g'), ' ' + sep + ' ');
		return text.replace(new RegExp('^\\s*' + q + '\\s*|\\s*' + q + '\\s*$', 'g'), '').trim();
	}
	// %customfield(name)%: value from data.fields, empty for unknown, blocked or invalid fields (as on the website).
	function fill(text) {
		return tidy(text.replace(/%customfield\(([A-Za-z0-9_-]{1,100})\)%|%customfield\([^()%\r\n]{0,200}\)%|%([a-z_]+)%/g, function (match, field, name) {
			if (field) { return Object.prototype.hasOwnProperty.call(fields, field) ? String(fields[field]) : ''; }
			if (!name) { return ''; }
			return Object.prototype.hasOwnProperty.call(vars, name) ? String(vars[name]) : match;
		}));
	}
	function bind(fieldId, outSelector, countSelector, auto, max) {
		var field = document.getElementById(fieldId);
		var out = box.querySelector(outSelector);
		var count = box.querySelector(countSelector);
		if (!field || !out || !count) { return; }
		function update() {
			var value = field.value.trim() ? fill(field.value) : auto;
			out.textContent = value;
			count.textContent = value.length;
			count.style.color = value.length > max ? '#b32d2e' : '';
		}
		field.addEventListener('input', update);
		update();
	}
	bind('geode-field-_geode_title', '.geode-snippet-title', '.geode-count-title', data.autoTitle || '', 60);
	bind('geode-field-_geode_description', '.geode-snippet-desc', '.geode-count-desc', data.autoDesc || '', 155);
})();
