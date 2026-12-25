/* SmartDeal admin: conditional fields, audience builder, Jalali date picker, previews. */
(function ($) {
	'use strict';
	var A = window.SmartDealAdmin;
	var $root = $('.sd');
	if (!A || !$root.length) { return; }

	var FA = '۰۱۲۳۴۵۶۷۸۹';
	function fa(s) { return String(s).replace(/\d/g, function (d) { return FA[d]; }); }
	function en(s) { return String(s).replace(/[۰-۹]/g, function (d) { return FA.indexOf(d); }).replace(/[٠-٩]/g, function (d) { return '٠١٢٣٤٥٦٧٨٩'.indexOf(d); }); }
	function el(tag, cls, text) { var n = document.createElement(tag); if (cls) { n.className = cls; } if (text !== undefined) { n.textContent = text; } return n; }

	/* ---------- conditional visibility ---------- */
	function value(form, name) {
		if (name === '_mode' || name === '_code') { // Coupon mode as the server will read it.
			var kind = value(form, 'kind'), mode = kind === 'public' ? 'shared' : (kind === 'bulk' ? 'unique' : value(form, 'c[coupon][mode]'));
			return name === '_mode' ? mode : (mode === 'none' ? '0' : '1');
		}
		var f = form.querySelectorAll('[name="' + name + '"]'), i;
		for (i = 0; i < f.length; i++) {
			if (f[i].type === 'radio') { if (f[i].checked) { return f[i].value; } }
			else if (f[i].type === 'checkbox') { return f[i].checked ? f[i].value : ''; }
			else { return f[i].value; }
		}
		return '';
	}
	function sync(form) {
		form.querySelectorAll('[data-if]').forEach(function (n) {
			n.hidden = !n.dataset.if.split(';').every(function (rule) {
				var at = rule.lastIndexOf('=');
				return rule.slice(at + 1).split('|').indexOf(value(form, rule.slice(0, at))) > -1;
			});
		});
		// Two inputs share one name (percent / money): only the visible one is posted.
		form.querySelectorAll('[data-amount]').forEach(function (n) { n.disabled = !!n.closest('.sd-field[hidden]'); });
	}
	$root.find('form').each(function () {
		var form = this;
		if (!form.querySelector('[data-if]')) { return; }
		sync(form);
		form.addEventListener('change', function () { sync(form); });
	});

	/* ---------- small things ---------- */
	$root.on('submit', 'form[data-confirm]', function (e) { if (!window.confirm(this.dataset.confirm)) { e.preventDefault(); } });
	document.addEventListener('click', function (e) {
		document.querySelectorAll('.sd-more[open]').forEach(function (d) { if (!d.contains(e.target)) { d.open = false; } });
	});
	function group(n) { return n.replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
	function money(input) {
		var raw = en(input.value).replace(/[^\d.]/g, '');
		if (raw !== '') { var p = raw.split('.'); input.value = group(p[0]) + (p.length > 1 ? '.' + p[1] : ''); }
	}
	$root.find('[data-money]').each(function () { money(this); });
	$root.on('input', '[data-money]', function () { if (this.selectionStart === this.value.length) { money(this); } });
	$root.on('blur', '[data-money]', function () { money(this); });
	$root.on('click', '[data-perms]', function () {
		var view = this.dataset.perms === 'view', read = ['reports', 'orders', 'export', 'bills'];
		$root.find('[data-perm]').each(function () { this.checked = !view || read.indexOf(this.dataset.perm) > -1; });
	});
	$root.on('click', '[data-add-tier]', function () {
		var $rows = $(this).prev('.sd-tierrows'), $new = $rows.children().last().clone();
		$new.find('input').val(''); $new.find('small').remove(); $rows.append($new); $new.find('input:visible').first().trigger('focus');
		prizes();
	});
	/* Lucky wheel rows: a blank prize has no value; chances are shown as a share of all. */
	function prizes() {
		var $r = $root.find('[data-prize]'), sum = 0;
		function w(row) { return parseFloat(en($(row).find('[name="wh_weight[]"]').val() || '').replace(/[^\d.]/g, '')) || 0; }
		$r.each(function () { sum += w(this); });
		$r.each(function () {
			$(this).find('[name="wh_value[]"]').css('visibility', $(this).find('select').val() === 'none' ? 'hidden' : '');
			$(this).find('.sd-odds').text((sum ? Math.round(w(this) / sum * 1000) / 10 : 0).toLocaleString('fa-IR') + '٪');
		});
	}
	prizes();
	$root.on('input change', '[data-prize]', prizes);
	$root.on('click', '.sd-tier .sd-x', function () {
		var $t = $(this).closest('.sd-tier');
		if ($t.siblings().length) { $t.remove(); } else { $t.find('input').val(''); }
		prizes();
	});
	$root.on('change', '[data-occasion]', function () {
		if (this.value) { $(this.form).find('[name="' + this.dataset.occasion + '"]').val(this.value).trigger('change'); }
	});
	$root.on('click', '[data-media]', function () {
		var $in = $(this).prev('input'), frame = window.wp.media({ title: 'انتخاب تصویر', library: { type: 'image' }, multiple: false });
		frame.on('select', function () { $in.val(frame.state().get('selection').first().toJSON().url).trigger('input'); });
		frame.open();
	});

	/* ---------- product / term search ---------- */
	function pick($s) {
		$s.selectWoo({
			dir: 'rtl', width: '100%', placeholder: $s.data('placeholder') || 'جستجو…', minimumInputLength: 1,
			language: { noResults: function () { return 'چیزی پیدا نشد'; }, searching: function () { return 'در حال جستجو…'; }, inputTooShort: function () { return 'نام را بنویسید'; }, errorLoading: function () { return 'جستجو انجام نشد'; } },
			ajax: { url: A.ajax, dataType: 'json', delay: 250, data: function (p) { return { action: 'smartdeal_search', nonce: A.nonce, source: $s.data('source'), q: p.term }; }, processResults: function (d) { return d; } }
		});
	}
	$root.find('.sd-pick').each(function () { pick($(this)); });

	/* ---------- date picker ---------- */
	function div(a, b) { return Math.floor(a / b); }
	function j2g(jy, jm, jd) {
		jy += 1595;
		var days = -355668 + 365 * jy + div(jy, 33) * 8 + div(jy % 33 + 3, 4) + jd + (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186);
		var gy = 400 * div(days, 146097); days %= 146097;
		if (days > 36524) { days--; gy += 100 * div(days, 36524); days %= 36524; if (days >= 365) { days++; } }
		gy += 4 * div(days, 1461); days %= 1461;
		if (days > 365) { gy += div(days - 1, 365); days = (days - 1) % 365; }
		return new Date(Date.UTC(gy, 0, days + 1));
	}
	function first(y, m) { return A.jalali ? j2g(y, m, 1) : new Date(Date.UTC(y, m - 1, 1)); }
	function length(y, m) { return Math.round((first(m === 12 ? y + 1 : y, m === 12 ? 1 : m + 1) - first(y, m)) / 864e5); }
	var dp = null;
	function closeDp() { if (dp) { dp.remove(); dp = null; } }
	function openDp(input) {
		closeDp();
		var m = en(input.value).match(/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})$/), sel = m ? [+m[1], +m[2], +m[3]] : null;
		var y = sel ? sel[0] : A.today[0], mo = sel ? Math.min(12, Math.max(1, sel[1])) : A.today[1];
		dp = el('div', 'sd-dp');
		dp.setAttribute('role', 'dialog'); dp.setAttribute('aria-label', 'انتخاب تاریخ');
		dp.addEventListener('mousedown', function (e) { e.preventDefault(); });
		function draw() {
			dp.textContent = '';
			var h = el('header'), prev = el('button', '', '›'), next = el('button', '', '‹'), grid = el('div'), i, d;
			prev.type = next.type = 'button'; prev.setAttribute('aria-label', 'ماه قبل'); next.setAttribute('aria-label', 'ماه بعد');
			prev.onclick = function () { mo--; if (!mo) { mo = 12; y--; } draw(); };
			next.onclick = function () { mo++; if (mo > 12) { mo = 1; y++; } draw(); };
			h.append(prev, el('span', '', (A.jalali ? A.months[mo - 1] : fa(mo)) + ' ' + fa(y)), next);
			['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'].forEach(function (w) { grid.append(el('span', '', w)); });
			for (i = (first(y, mo).getUTCDay() + 1) % 7; i > 0; i--) { grid.append(el('span')); }
			for (d = 1; d <= length(y, mo); d++) {
				(function (day) {
					var b = el('button', '', fa(day)); b.type = 'button';
					if (A.today[0] === y && A.today[1] === mo && A.today[2] === day) { b.classList.add('is-today'); }
					if (sel && sel[0] === y && sel[1] === mo && sel[2] === day) { b.classList.add('is-on'); }
					b.onclick = function () { input.value = y + '/' + ('0' + mo).slice(-2) + '/' + ('0' + day).slice(-2); closeDp(); $(input).trigger('change'); };
					grid.append(b);
				}(d));
			}
			dp.append(h, grid);
		}
		draw();
		document.body.append(dp);
		var r = input.getBoundingClientRect(), below = r.bottom + dp.offsetHeight + 8 < innerHeight;
		dp.style.top = (scrollY + (below ? r.bottom + 4 : Math.max(8, r.top - dp.offsetHeight - 4))) + 'px';
		dp.style.left = Math.max(8, Math.min(innerWidth - dp.offsetWidth - 8, r.right - dp.offsetWidth)) + 'px';
	}
	$root.on('focus click', '.sd-datepick', function () { if (!dp) { openDp(this); } });
	$root.on('blur', '.sd-datepick', closeDp);
	$root.on('keydown', '.sd-datepick', function (e) { if (e.key === 'Escape') { closeDp(); } });

	/* ---------- audience builder ---------- */
	function builder(box) {
		var hidden = box.querySelector('input'), groups;
		try { groups = JSON.parse(hidden.value) || []; } catch (e) { groups = []; }
		function save() {
			hidden.value = JSON.stringify(groups.map(function (g) { return g.map(function (r) { return { f: r.f, op: r.op, v: r.v, v2: r.v2 }; }); }));
			box.dispatchEvent(new CustomEvent('sd:audience', { bubbles: true }));
		}
		function options(select, pairs, value) { pairs.forEach(function (p) { var o = el('option', '', p[1]); o.value = p[0]; o.selected = String(p[0]) === String(value); select.append(o); }); return select; }
		function fresh(f) { var t = A.fields[f].type; return { f: f, op: Object.keys(A.ops[t])[0], v: t === 'choice' || t === 'terms' ? [] : '', v2: '' }; }
		function input(row, key, type, label) {
			var i = el('input'); i.type = 'text'; i.dir = type === 'text' ? 'auto' : 'ltr'; i.value = row[key] || ''; i.setAttribute('aria-label', label);
			if (type === 'dates') { i.className = 'sd-datepick'; i.autocomplete = 'off'; } else if (type !== 'text') { i.inputMode = 'numeric'; }
			if (type === 'money') { i.dataset.money = 1; money(i); }
			$(i).on('input change', function () { row[key] = en(i.value).replace(type === 'money' ? /,/g : /^$/, ''); save(); });
			return i;
		}
		function values(row) {
			var def = A.fields[row.f], w = el('div', 'sd-vals');
			if (def.type === 'choice') {
				var c = el('div', 'sd-checks'); c.style.margin = 0;
				if (!def.options.length) { c.append(el('span', 'sd-hint', 'گروهی ساخته نشده است.')); }
				def.options.forEach(function (o) {
					var l = el('label'), i = el('input'); i.type = 'checkbox'; i.checked = (row.v || []).map(String).indexOf(String(o[0])) > -1;
					i.onchange = function () { row.v = (row.v || []).map(String).filter(function (x) { return x !== String(o[0]); }); if (i.checked) { row.v.push(String(o[0])); } save(); };
					l.append(i, el('span', '', o[1])); c.append(l);
				});
				// Long option sets (provinces) use a compact multi-select instead.
				if (def.options.length > 12) {
					var s = options(el('select'), def.options, null); s.multiple = true; s.setAttribute('aria-label', def.label);
					Array.prototype.forEach.call(s.options, function (o) { o.selected = (row.v || []).map(String).indexOf(o.value) > -1; });
					w.append(s);
					setTimeout(function () { $(s).selectWoo({ dir: 'rtl', width: '100%', placeholder: 'انتخاب…' }).on('change', function () { row.v = $(s).val() || []; save(); }); });
				} else { w.append(c); }
			} else if (def.type === 'terms') {
				var t = el('select'); t.multiple = true; t.dataset.source = def.source; t.setAttribute('aria-label', def.label);
				(row.v || []).forEach(function (id) { var o = el('option', '', (row.labels || {})[id] || '#' + id); o.value = id; o.selected = true; t.append(o); });
				w.append(t);
				setTimeout(function () { pick($(t)); $(t).on('change', function () { row.v = ($(t).val() || []).map(Number); row.labels = {}; $(t).find('option:selected').each(function () { row.labels[this.value] = this.textContent; }); save(); }); });
			} else {
				w.append(input(row, 'v', def.type, def.type === 'dates' ? 'از تاریخ' : def.label));
				if (row.op === 'between') { w.append(el('em', '', 'تا'), input(row, 'v2', def.type, def.type === 'dates' ? 'تا تاریخ' : 'تا')); }
				else if (def.type === 'money') { w.append(el('em', '', A.currency)); }
				else if (def.type === 'days') { w.append(el('em', '', 'روز')); }
			}
			return w;
		}
		function draw() {
			box.querySelectorAll(':scope > :not(input)').forEach(function (n) { n.remove(); });
			groups.forEach(function (g, gi) {
				if (gi) { box.append(el('div', 'sd-or', 'یا')); }
				var card = el('div', 'sd-group');
				g.forEach(function (row, ri) {
					if (ri) { card.append(el('div', 'sd-and', 'و')); }
					var line = el('div', 'sd-cond'), f = el('select'), by = {};
					f.setAttribute('aria-label', 'شرط');
					Object.keys(A.fields).forEach(function (k) { var n = A.fields[k].group; if (!by[n]) { by[n] = el('optgroup'); by[n].label = n; f.append(by[n]); } options(by[n], [[k, A.fields[k].label]], row.f); });
					f.onchange = function () { g[ri] = fresh(f.value); draw(); save(); };
					var ops = A.ops[A.fields[row.f].type], o = options(el('select'), Object.keys(ops).map(function (k) { return [k, ops[k]]; }), row.op);
					o.setAttribute('aria-label', 'مقایسه'); o.onchange = function () { row.op = o.value; draw(); save(); };
					var x = el('button', 'sd-x', '×'); x.type = 'button'; x.setAttribute('aria-label', 'حذف شرط');
					x.onclick = function () { g.splice(ri, 1); if (!g.length) { groups.splice(gi, 1); } draw(); save(); };
					line.append(f, o, values(row), x); card.append(line);
				});
				var add = el('button', 'sd-btn is-small', 'شرط دیگر (و)'); add.type = 'button';
				add.onclick = function () { g.push(fresh('orders')); draw(); save(); };
				card.append(add); box.append(card);
			});
			var or = el('button', 'sd-btn is-small', groups.length ? 'شرط‌های جایگزین (یا)' : 'افزودن شرط'); or.type = 'button';
			or.onclick = function () { groups.push([fresh('spent')]); draw(); save(); };
			box.append(or);
		}
		draw();
	}
	document.querySelectorAll('.sd-builder').forEach(builder);

	/* ---------- live audience count ---------- */
	function counter(scope, read) {
		var out = scope.querySelector('[data-count]'), detail = scope.querySelector('[data-count-detail]'), rows = scope.querySelector('[data-rows]'), timer, seq = 0;
		if (!out) { return; }
		function run() {
			var n = ++seq, data = read(); data.action = 'smartdeal_audience'; data.nonce = A.nonce; data.preview = rows ? 1 : '';
			$.post(A.ajax, data).done(function (r) {
				if (n !== seq || !r.success) { return; }
				out.textContent = r.data.text; detail.textContent = r.data.detail;
				if (rows) { rows.textContent = ''; r.data.rows.forEach(function (c) { var tr = el('tr'); c.forEach(function (x) { tr.append(el('td', '', x)); }); rows.append(tr); }); }
			}).fail(function () { if (n === seq) { out.textContent = '؟'; detail.textContent = 'شمارش انجام نشد.'; } });
		}
		function later() { clearTimeout(timer); timer = setTimeout(run, 450); }
		scope.addEventListener('sd:audience', later); scope.addEventListener('change', later);
		run();
	}
	document.querySelectorAll('[data-campaign]').forEach(function (form) {
		counter(form, function () {
			return { id: form.dataset.campaign, kind: value(form, 'kind'), mode: value(form, 'c[audience][mode]'), groups: value(form, 'c[audience][groups]'), days_before: en(value(form, 'c[trig][days_before]')), cooldown: en(value(form, 'c[trig][cooldown]')), lists: $(form).find('[name="c[audience][lists][]"]:checked').map(function () { return this.value; }).get() };
		});
		var shield = form.querySelector('[data-shield]'), st, sn = 0;
		if (shield) { // Tells which goods this discount would sell at a loss, while typing.
			var ask = function () {
				var n = ++sn;
				$.post(A.ajax, { action: 'smartdeal_shield', nonce: A.nonce, form: $(form).serialize() }).done(function (r) { if (n === sn && r.success) { shield.textContent = r.data; shield.hidden = !r.data; } });
			};
			var soon = function (e) { if (e && e.target.name && !/^(kind|c\[(coupon|rules)\])/.test(e.target.name)) { return; } clearTimeout(st); st = setTimeout(ask, 700); };
			form.addEventListener('input', soon); form.addEventListener('change', soon); $(form).on('change', '.sd-pick', function () { soon(); });
			ask();
		}
		var label = form.querySelector('[data-count-label]');
		var name = function () { label.textContent = { birthday: 'تولدهای این چند روز', segment: 'مشمول در اولین اجرا' }[value(form, 'kind')] || 'مخاطبان فعلی'; };
		name(); form.addEventListener('change', name);
		form.addEventListener('submit', function (e) {
			var b = e.submitter;
			if (b && b.value === 'activate' && value(form, 'kind') === 'once' && !value(form, 'c[schedule][send_at]') && !window.confirm('بلافاصله برای ' + form.querySelector('[data-count]').textContent + ' ارسال می‌شود. فعال شود؟')) { e.preventDefault(); }
		});
	});
	document.querySelectorAll('[data-explore]').forEach(function (s) {
		counter(s, function () { var g = s.querySelector('[name=groups]').value; s.querySelector('[data-groups]').value = g; return { mode: 'conditions', groups: g }; });
	});

	/* ---------- messages ---------- */
	$root.on('click', '[data-var]', function () {
		var t = $(this).closest('div').parent().find('textarea')[0], at = t.selectionStart;
		t.setRangeText(this.dataset.var, at, t.selectionEnd, 'end'); t.focus(); $(t).trigger('input');
	});
	$root.find('[data-sms]').each(function () {
		var t = this, $c = $(t).closest('.sd-compose'), form = t.form;
		function show() {
			var s = Object.assign({}, A.sample), type = value(form, 'c[coupon][type]'), a = form.querySelector('[data-amount]:not([disabled])');
			if (type === 'percent' && a) { s.discount_amount = fa(a.value) + '٪'; } else if (/^(fixed|credit)/.test(type) && a) { s.discount_amount = fa(a.value) + ' ' + A.currency; }
			if (value(form, 'kind') !== 'cart') { s.cart_link = ''; }
			var text = t.value.replace(/\{(\w+)\}/g, function (m, k) { return k in s ? s[k] : m; }).trim(), n = text.length;
			var uni = /[^\x00-\x7F]/.test(text), one = uni ? 70 : 160, many = uni ? 67 : 153;
			$c.find('[data-preview]').text(text || '…');
			$c.find('[data-parts]').text(n ? 'حدود ' + fa(n) + ' نویسه، ' + fa(n <= one ? 1 : Math.ceil(n / many)) + ' پیامک برای هر نفر' : '');
		}
		$(form).on('input change', show); show();
	});
	$root.on('click', '[data-test] button', function () {
		var $b = $(this), $t = $b.closest('[data-test]'), $s = $t.find('[role=status]');
		$b.prop('disabled', true); $s.text('در حال ارسال…');
		$.post(A.ajax, { action: 'smartdeal_test', nonce: A.nonce, channel: $t.data('test'), to: $t.find('input').val(), id: $b.closest('form').data('campaign') })
			.done(function (r) { $s.text(r.data && r.data.message); }).fail(function () { $s.text('ارتباط با سایت برقرار نشد.'); }).always(function () { $b.prop('disabled', false); });
	});

	/* ---------- gift cards ---------- */
	$root.on('change', '[data-occ]', function () { // A known occasion brings its words, unless the shop wrote its own.
		var v = this.value, all = $(this).closest('[data-words]').find('option').map(function () { return { n: this.value, t: this.getAttribute('data-text') }; }).get();
		var $t = $(this).closest('[data-words]').find('[data-occ-text]'), hit = all.filter(function (o) { return o.n === v; })[0];
		if (hit && (!$t.val() || all.some(function (o) { return o.t === $t.val(); }))) { $t.val(hit.t).trigger('change'); }
	});
	$root.on('change', '[data-pick],[data-pick-all]', function () {
		if (this.hasAttribute('data-pick-all')) { $root.find('[data-pick]').prop('checked', this.checked); }
		var ids = $root.find('[data-pick]:checked').map(function () { return this.value; }).get();
		$root.find('[data-pick-ids]').val(ids.join(',')); $root.find('[data-pick-go]').prop('disabled', !ids.length).text(ids.length ? 'چاپ ' + fa(ids.length) + ' کارت' : 'چاپ کارت انتخاب‌شده‌ها');
	});
	$root.find('form[data-print]').each(function () {
		var f = this, t;
		$(f).on('change', function () { clearTimeout(t); t = setTimeout(function () { HTMLFormElement.prototype.submit.call(f); }, 300); });
		HTMLFormElement.prototype.submit.call(f);
	});

	/* ---------- popup preview ---------- */
	$root.find('[data-popview]').each(function () {
		var v = this, form = $(v).closest('form')[0], k = 'a';
		function get(f) { return (k === 'b' && value(form, 'p[b][' + f + ']')) || value(form, 'p[a][' + f + ']'); }
		function show() {
			var img = v.querySelector('img'), src = get('image');
			img.hidden = !src; if (src) { img.src = src; }
			v.querySelector('b').textContent = get('title'); v.querySelector('p').textContent = get('text'); v.querySelector('span').textContent = get('button');
			v.style.setProperty('--c', get('color') || '#8f1748');
		}
		$(form).on('focusin', '[data-variant]', function () { k = this.dataset.variant; show(); });
		$(form).on('input change', show); show();
	});
}(jQuery));
