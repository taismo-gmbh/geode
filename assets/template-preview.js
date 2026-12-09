/**
 * GEODE preview under every title/description template on the "Titles & meta" page. Builds one
 * preview box per template pair and keeps it in sync with the inputs. Data comes from data-geode.
 */
(function () {
	var holder = document.getElementById('geode-template-preview');
	if (!holder) { return; }
	var data = {};
	try { data = JSON.parse(holder.getAttribute('data-geode') || '{}'); } catch (e) { return; }
	var labels = data.labels || {};
	function input(key) { return key ? document.querySelector('[name="geode_settings[' + key + ']"]:not([type="hidden"])') : null; }
	var sepField = input('separator');
	function sep() { return sepField ? sepField.value : '-'; }
	function quote(s) { return s.replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&'); }
	function tidy(text) {
		text = text.replace(/\s+/g, ' ').trim();
		var q = quote(sep());
		text = text.replace(new RegExp('(?:\\s*' + q + '\\s*){2,}', 'g'), ' ' + sep() + ' ');
		return text.replace(new RegExp('^\\s*' + q + '\\s*|\\s*' + q + '\\s*$', 'g'), '').trim();
	}
	// %customfield(name)%: value of the example entry (ctx.fields), empty elsewhere and for blocked or invalid fields.
	function fill(text, vars, fields) {
		return tidy(text.replace(/%customfield\(([A-Za-z0-9_-]{1,100})\)%|%customfield\([^()%\r\n]{0,200}\)%|%([a-z_]+)%/g, function (match, field, name) {
			if (field) { return fields && Object.prototype.hasOwnProperty.call(fields, field) ? String(fields[field]) : ''; }
			if (!name) { return ''; }
			if (name === 'sep') { return sep(); }
			if (Object.prototype.hasOwnProperty.call(vars, name)) { return String(vars[name]); }
			if (Object.prototype.hasOwnProperty.call(data.vars || {}, name)) { return String(data.vars[name]); }
			return '';
		}));
	}
	function el(tag, style, text) {
		var node = document.createElement(tag);
		if (style) { node.setAttribute('style', style); }
		if (text) { node.textContent = text; }
		return node;
	}
	(data.contexts || []).forEach(function (ctx) {
		var titleField = input(ctx.title);
		if (!titleField) { return; }
		var descField = input(ctx.desc);
		var noindexField = input(ctx.noindex);
		var anchor = (descField || titleField).closest('td');
		if (!anchor) { return; }
		var box = el('div', 'border:1px solid #dcdcde;background:#fff;padding:10px 12px;margin:10px 0 0;max-width:640px');
		var head = el('div', 'font-size:12px;color:#50575e;margin-bottom:4px', labels.preview + ' · ' + labels.example + ': ' + ctx.example);
		var flag = el('strong', 'color:#b32d2e;margin-left:6px', labels.noindex);
		head.appendChild(flag);
		var url = el('div', 'color:#202124;font-size:13px;word-break:break-all', ctx.url || '');
		var title = el('div', 'color:#1a0dab;font-size:18px;line-height:1.3;margin:2px 0');
		var desc = el('div', 'color:#4d5156;font-size:13px;line-height:1.5');
		var counts = el('div', 'font-size:11px;color:#50575e;margin-top:6px');
		box.appendChild(head); box.appendChild(url); box.appendChild(title);
		if (ctx.desc) { box.appendChild(desc); }
		box.appendChild(counts);
		anchor.appendChild(box);
		function count(label, length, max) {
			var span = el('span', length > max ? 'color:#b32d2e' : '', label + ': ' + length + ' / ' + max);
			return span;
		}
		function update() {
			var vars = ctx.vars || {};
			var t = fill(titleField.value.trim() || ctx.defaultTitle || '', vars, ctx.fields) || String(vars.title || '');
			title.textContent = t;
			counts.textContent = '';
			counts.appendChild(count(labels.title, t.length, 60));
			if (ctx.desc) {
				var d = descField && descField.value.trim() ? fill(descField.value, vars, ctx.fields) : (ctx.autoDesc || '');
				desc.textContent = d || labels.nodesc;
				desc.style.fontStyle = d ? '' : 'italic';
				counts.appendChild(document.createTextNode(' · '));
				counts.appendChild(count(labels.desc, d.length, 155));
			}
			flag.hidden = !(ctx.alwaysNoindex || (noindexField && noindexField.checked));
		}
		[titleField, descField, noindexField, sepField].forEach(function (field) {
			if (field) { field.addEventListener('input', update); field.addEventListener('change', update); }
		});
		update();
	});
})();
