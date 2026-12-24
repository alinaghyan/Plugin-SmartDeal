/* Organization panel: dialogs, money fields, and the live sum of a division. The server checks everything again. */
(function () {
	'use strict';
	var FA = '۰۱۲۳۴۵۶۷۸۹', all = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
	function en(s) { return String(s).replace(/[۰-۹]/g, function (d) { return FA.indexOf(d); }).replace(/[٠-٩]/g, function (d) { return '٠١٢٣٤٥٦٧٨٩'.indexOf(d); }); }
	function fa(n) { return String(n).replace(/\d/g, function (d) { return FA[d]; }); }
	function num(s) { return parseInt(en(s).replace(/\D/g, ''), 10) || 0; }
	function group(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '٬'); }

	all('[data-money]').forEach(function (i) {
		var f = function () { var v = en(i.value).replace(/\D/g, ''); i.value = v === '' ? '' : fa(group(String(parseInt(v, 10)))); };
		i.addEventListener('input', function () { if (i.selectionStart === i.value.length) { f(); } });
		i.addEventListener('blur', f);
		f();
	});
	document.addEventListener('submit', function (e) { if (e.target.dataset.sure && !window.confirm(e.target.dataset.sure)) { e.preventDefault(); } });
	document.addEventListener('click', function (e) {
		var o = e.target.closest('[data-open]'), d;
		if (o && (d = document.getElementById(o.dataset.open))) { d.showModal(); var i = d.querySelector('input:not([type=hidden])'); if (i) { i.focus(); } }
		if (e.target.closest('[data-close]')) { e.target.closest('dialog').close(); }
		if (e.target.tagName === 'DIALOG') { e.target.close(); }
		if (e.target.closest('[data-print]')) { window.print(); }
	});
	all('[data-submit]').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });
	document.addEventListener('submit', function (e) { // One click, one request.
		var f = e.target;
		if (f.method === 'post' && !e.defaultPrevented) {
			if (f.dataset.sent && !f.querySelector('[name=what],[value=sample]')) { e.preventDefault(); return; }
			f.dataset.sent = '1';
		}
	});
	window.addEventListener('pageshow', function () { all('form').forEach(function (f) { delete f.dataset.sent; }); });

	all('form[data-one]').forEach(function (f) {
		f.addEventListener('submit', function () { f.elements.plan.value = JSON.stringify({ to: 'some', mobiles: [f.dataset.one], mode: 'each', amount: num(f.elements.amount.value) }); }, true);
	});
	all('form[data-caps]').forEach(function (f) {
		f.addEventListener('submit', function () {
			var o = {};
			all('[data-cap]', f).forEach(function (i) { if (i.value !== i.defaultValue || i.dataset.was !== undefined) { o[i.dataset.cap] = i.value === '' ? '' : num(i.value); } });
			f.elements.caps.value = JSON.stringify(o);
		}, true);
	});

	var g = document.querySelector('form.give');
	if (!g) { return; }
	var pool = parseFloat(g.dataset.pool) || 0, unit = g.dataset.unit, rows = all('[data-row]', g), find = g.querySelector('[data-find]'), dept = g.querySelector('[data-dept]:is(select)'), master = g.querySelector('[data-all]');
	var put = function (k, t) { g.querySelector('[data-' + k + ']').textContent = t; }, price = function (n) { return fa(group(n)) + ' ' + unit; };
	function mode() { return g.querySelector('[name=mode]:checked').value; }
	function seen() { return rows.filter(function (r) { return !r.hidden; }); }
	function picked() { return rows.filter(function (r) { return r.querySelector('[type=checkbox]').checked; }); }
	function plan() {
		var m = mode(), p = { mode: m, to: 'some', mobiles: [], custom: {} };
		if (m === 'custom') {
			rows.forEach(function (r) { var v = num(r.querySelector('.cell').value); if (v) { p.custom[r.dataset.row] = v; } });
			p.to = 'all';
		} else {
			p.amount = num(g.elements.amount.value);
			p.mobiles = picked().map(function (r) { return r.dataset.row; });
		}
		return p;
	}
	function draw() {
		var m = mode(), p = plan(), custom = m === 'custom', n, each = 0, sum;
		g.querySelector('[data-same]').hidden = custom;
		all('[data-custom]', g).forEach(function (c) { c.hidden = !custom; });
		all('[type=checkbox]', g.querySelector('.give__list')).forEach(function (c) { c.closest('td,th').hidden = custom; });
		if (custom) {
			var v = Object.keys(p.custom).map(function (k) { return p.custom[k]; });
			n = v.length; sum = v.reduce(function (a, b) { return a + b; }, 0);
		} else {
			n = p.mobiles.length;
			each = m === 'split' ? (n ? Math.floor(p.amount / n) : 0) : p.amount;
			sum = each * n;
		}
		g.querySelector('.field > span').textContent = m === 'split' ? 'مبلغ کل' : 'مبلغ هر نفر';
		put('n', fa(n) + ' نفر'); put('each', custom ? 'متفاوت' : price(each)); put('sum', price(sum)); put('rest', sum > pool ? '—' : price(pool - sum));
		put('warn', sum > pool ? price(sum - pool) + ' کم دارید؛ اول اعتبار سازمان را زیاد کنید.' : '');
		var go = g.querySelector('[data-go]');
		go.disabled = !sum || sum > pool;
		go.textContent = sum && sum <= pool ? 'تقسیم ' + price(sum) : 'تقسیم اعتبار';
		var s = seen();
		master.checked = s.length > 0 && s.every(function (r) { return r.querySelector('[type=checkbox]').checked; });
	}
	function filter() {
		var q = en(find.value).trim(), d = dept ? dept.value : '';
		rows.forEach(function (r) { r.hidden = (q && en(r.dataset.key).indexOf(q) < 0) || (d && r.dataset.dept !== d); });
	}
	find.addEventListener('input', function () { filter(); draw(); });
	if (dept) {
		dept.addEventListener('change', function () { // Choosing a department picks exactly its people.
			filter();
			rows.forEach(function (r) { r.querySelector('[type=checkbox]').checked = !dept.value || r.dataset.dept === dept.value; });
			draw();
		});
	}
	master.addEventListener('change', function () { seen().forEach(function (r) { r.querySelector('[type=checkbox]').checked = master.checked; }); draw(); });
	find.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
	g.addEventListener('input', draw);
	g.addEventListener('change', draw);
	g.addEventListener('submit', function () { g.elements.plan.value = JSON.stringify(plan()); }, true);
	draw();
}());
