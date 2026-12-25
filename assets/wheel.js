/* SmartDeal lucky wheel. The server chooses the prize; this only turns to it. No dependencies. */
(function () {
	'use strict';
	var cfg = window.SmartDealWheel;
	if (!cfg) { return; }
	var NS = 'http://www.w3.org/2000/svg', calm = window.matchMedia && matchMedia('(prefers-reduced-motion:reduce)').matches;
	var COLORS = ['#8f1748', '#fbeef3', '#c2476f', '#fff7e6', '#5f1033', '#f6d9e3'], INK = ['#fff', '#3a0a20', '#fff', '#3a0a20', '#fff', '#3a0a20'];

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text) { n.textContent = text; }
		return n;
	}
	function svg(tag, at, parent) {
		var n = document.createElementNS(NS, tag);
		Object.keys(at).forEach(function (k) { n.setAttribute(k, at[k]); });
		if (parent) { parent.appendChild(n); }
		return n;
	}
	function state() { return fetch(cfg.ajax + '?action=smartdeal_wheel', { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }

	/* Slices start at the top and go clockwise. */
	function draw(labels) {
		var n = labels.length, step = 360 / n, s = svg('svg', { viewBox: '-104 -104 208 208', 'aria-hidden': 'true', 'class': 'sdw__svg' }), g = svg('g', {}, s);
		labels.forEach(function (text, i) {
			var a = (i * step - 90) * Math.PI / 180, b = ((i + 1) * step - 90) * Math.PI / 180, c = i % COLORS.length;
			if (i === n - 1 && c === 0) { c = 2; } // The last slice touches the first one.
			svg('path', { d: 'M0 0L' + 100 * Math.cos(a) + ' ' + 100 * Math.sin(a) + 'A100 100 0 ' + (step > 180 ? 1 : 0) + ' 1 ' + 100 * Math.cos(b) + ' ' + 100 * Math.sin(b) + 'Z', fill: COLORS[c] }, g);
			var words = text.split(' '), lines = [''], max = n > 8 ? 12 : 11;
			words.forEach(function (w) {
				var last = lines.length - 1;
				if (lines[last] && (lines[last] + ' ' + w).length > max && lines.length < 2) { lines.push(w); } else { lines[last] = (lines[last] + ' ' + w).trim(); }
			});
			var long = Math.max.apply(null, lines.map(function (l) { return l.length; })), size = Math.min(n > 8 ? 8 : 10.5, 118 / Math.max(long, 1));
			var t = svg('text', { transform: 'rotate(' + ((i + 0.5) * step - 90) + ') translate(62 0)', fill: INK[c], 'font-size': size, 'font-weight': 700, 'text-anchor': 'middle', direction: 'rtl' }, g);
			lines.forEach(function (l, k) { svg('tspan', { x: 0, y: (k - (lines.length - 1) / 2) * size * 1.25 + size * 0.35 }, t).textContent = l; });
		});
		svg('circle', { r: 100, fill: 'none', stroke: '#5f1033', 'stroke-width': 4 }, s);
		svg('circle', { r: 15, fill: '#fff', stroke: '#5f1033', 'stroke-width': 4 }, s);
		return { root: s, turn: g };
	}

	function build(area) {
		area.textContent = '';
		area.appendChild(el('p', 'sdw__hint', 'چند لحظه…'));
		state().then(function (r) {
			if (!r.success) { throw 0; }
			var d = r.data, w = draw(d.prizes), at = 0, busy = false;
			area.textContent = '';
			area.appendChild(el('h2', 'sdw__title', d.title));
			var disc = el('div', 'sdw__disc'); disc.appendChild(w.root); disc.appendChild(el('span', 'sdw__pin'));
			var live = el('div', 'sdw__live'), hint = el('p', 'sdw__hint'), act = el('div', 'sdw__act');
			live.setAttribute('role', 'status');
			area.appendChild(disc); area.appendChild(live); area.appendChild(hint); area.appendChild(act);

			function buttons() {
				hint.textContent = d.hint; act.textContent = '';
				if (d.login) { var a = el('a', 'sdw__btn', 'ورود یا ثبت‌نام'); a.href = d.login; act.appendChild(a); return; }
				if (d.turns > 0 || d.cost) {
					var b = el('button', 'sdw__btn', d.turns > 0 ? 'بچرخان' : d.costText);
					b.type = 'button';
					b.addEventListener('click', function () { go(b); });
					act.appendChild(b);
				}
			}
			function show(p) {
				live.textContent = '';
				live.appendChild(el('strong', 'sdw__won', p.type === 'none' ? 'این بار نشد' : p.label));
				live.appendChild(el('p', 'sdw__text', p.text));
				if (p.code) {
					var row = el('div', 'sdw__code'), copy = el('button', 'sdw__copy', 'کپی');
					copy.type = 'button';
					row.appendChild(el('b', '', p.code)); row.appendChild(copy); live.appendChild(row);
					copy.addEventListener('click', function () { if (navigator.clipboard) { navigator.clipboard.writeText(p.code).then(function () { copy.textContent = 'کپی شد'; }); } });
					if (p.expiry) { live.appendChild(el('p', 'sdw__hint', 'اعتبار تا ' + p.expiry)); }
				}
			}
			function go(b) {
				if (busy) { return; }
				busy = true; b.disabled = true; live.textContent = '';
				var body = new FormData();
				body.append('action', 'smartdeal_spin'); body.append('nonce', d.nonce);
				if (d.turns < 1) { body.append('pay', 1); }
				fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (x) { return x.json(); }).then(function (x) {
					if (!x.success) { live.appendChild(el('p', 'sdw__err', typeof x.data === 'string' ? x.data : 'انجام نشد.')); return null; }
					var p = x.data, step = 360 / d.prizes.length, stop = 360 - (p.index + 0.5) * step + (Math.random() - 0.5) * step * 0.6;
					at += (calm ? 0 : 1800) + ((stop - at % 360) + 360) % 360;
					w.turn.style.transition = calm ? 'none' : 'transform 4.5s cubic-bezier(.12,.7,.12,1)';
					w.turn.style.transform = 'rotate(' + at + 'deg)';
					return new Promise(function (ok) { setTimeout(function () { d = p.state; show(p); ok(); }, calm ? 0 : 4600); });
				}).catch(function () {
					live.appendChild(el('p', 'sdw__err', 'ارتباط قطع شد. صفحه را تازه کنید؛ اگر جایزه ثبت شده باشد در حسابتان هست.'));
				}).then(function () { busy = false; buttons(); });
			}
			buttons();
		}).catch(function () {
			area.textContent = '';
			area.appendChild(el('p', 'sdw__hint', 'گردونه الان باز نیست.'));
		});
	}

	function modal() {
		if (document.querySelector('dialog.sdw')) { return; }
		var dlg = el('dialog', 'sdw'), area = el('div', 'sdw__area'), x = el('button', 'sdw__x', '×');
		x.type = 'button'; x.setAttribute('aria-label', 'بستن');
		dlg.setAttribute('aria-label', cfg.label);
		dlg.appendChild(x); dlg.appendChild(area); document.body.appendChild(dlg);
		x.addEventListener('click', function () { dlg.close(); });
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { dlg.close(); } });
		dlg.addEventListener('close', function () { dlg.remove(); });
		build(area);
		dlg.showModal();
	}

	document.querySelectorAll('[data-smartdeal-wheel]').forEach(function (n) { n.classList.add('sdw__area'); build(n); });
	document.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-smartdeal-wheel-open]')) { e.preventDefault(); modal(); } });
	if (cfg.float && !document.querySelector('[data-smartdeal-wheel]')) {
		var f = el('button', 'sdw-float is-' + cfg.float, cfg.label);
		f.type = 'button'; f.setAttribute('data-smartdeal-wheel-open', '');
		document.body.appendChild(f);
	}
	if (+cfg.open) { modal(); }
}());
