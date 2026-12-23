/* SmartDeal storefront: popups, guest cart contact, payment-method refresh. No dependencies. */
(function () {
	'use strict';
	var cfg = window.SmartDealFront;
	if (!cfg) { return; }

	function post(action, data) {
		var body = new FormData();
		body.append('action', 'smartdeal_' + action);
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
	}
	function store(kind, key, value) { // Storage can be blocked; popups then just lose their memory.
		try {
			if (value === undefined) { return JSON.parse(window[kind].getItem(key)); }
			window[kind].setItem(key, JSON.stringify(value));
		} catch (e) { return null; }
	}
	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text) { n.textContent = text; }
		return n;
	}
	function fa(s) { return String(s).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }

	/* ---------- checkout helpers ---------- */
	if (cfg.capture) {
		var sent = '';
		document.addEventListener('change', function (e) {
			if (!/phone|email|first_name|last_name/.test((e.target.name || '') + (e.target.id || ''))) { return; }
			var pick = function (a, b) { var i = document.querySelector('[name="' + a + '"],#' + b + ',#shipping-' + b.split('-')[1]); return i ? i.value : ''; };
			var d = { mobile: pick('billing_phone', 'billing-phone'), email: pick('billing_email', 'email'), first_name: pick('billing_first_name', 'billing-first_name'), last_name: pick('billing_last_name', 'billing-last_name'), nonce: cfg.nonce };
			var sig = JSON.stringify(d);
			if ((d.mobile.length > 9 || d.email.indexOf('@') > 0) && sig !== sent) { sent = sig; post('contact', d).catch(function () {}); }
		});
	}
	if (cfg.refresh && window.jQuery) {
		window.jQuery(document.body).on('change', 'input[name="payment_method"]', function () { window.jQuery(document.body).trigger('update_checkout'); });
	}

	if (cfg.sign) {
		document.addEventListener('click', function (e) {
			var b = e.target.closest('[data-smartdeal-sign]');
			if (!b) { return; }
			var out = b.closest('.payment_box').querySelector('.smartdeal-sign-msg');
			b.disabled = true;
			post('salary_code', { nonce: cfg.sign, order: b.getAttribute('data-smartdeal-sign') }).then(function (r) { out.textContent = r.data && r.data.message || ''; }).catch(function () { out.textContent = 'ارتباط برقرار نشد؛ دوباره امتحان کنید.'; }).then(function () { b.disabled = false; });
		});
	}
	if (cfg.wallet) {
		document.addEventListener('change', function (e) {
			if (!e.target.matches('[data-smartdeal-wallet]')) { return; }
			var box = e.target, on = box.checked, blocks = window.wc && window.wc.blocksCheckout;
			box.disabled = true;
			var done = function () { box.disabled = false; };
			var failed = function () { box.checked = !on; done(); };
			if (blocks && blocks.extensionCartUpdate && document.querySelector('.wp-block-woocommerce-checkout,.wp-block-woocommerce-cart')) {
				blocks.extensionCartUpdate({ namespace: 'smartdeal', data: { wallet: on ? 1 : 0 } }).then(done, failed);
				return;
			}
			post('wallet', { on: on ? 1 : '', nonce: cfg.wallet }).then(function (r) {
				if (!r.success) { throw new Error(); }
				done();
				if (window.jQuery) { window.jQuery(document.body).trigger(document.querySelector('form.checkout') ? 'update_checkout' : 'wc_update_cart'); } else { location.reload(); }
			}).catch(failed);
		});
	}

	/* ---------- popups ---------- */
	if (!cfg.popups) { return; }
	var shown = false;

	function allowed(p) {
		var small = window.matchMedia('(max-width: 782px)').matches;
		if ((p.device === 'mobile' && !small) || (p.device === 'desktop' && small)) { return false; }
		var m = store('localStorage', 'sdp' + p.id) || { n: 0, t: 0 };
		if (m.done) { return false; }
		if (p.freq.per !== 'always') {
			if (p.freq.max && m.n >= p.freq.max) { return false; }
			if (p.freq.per === 'session' && store('sessionStorage', 'sdp' + p.id)) { return false; }
			if (p.freq.per === 'days' && Date.now() - m.t < p.freq.days * 864e5) { return false; }
		}
		return true;
	}
	function arm(p) {
		var go = function () { if (!shown && allowed(p)) { shown = true; show(p); } };
		var v = p.trigger.value;
		if (p.trigger.type === 'scroll') {
			var onScroll = function () {
				var h = document.documentElement;
				if (h.scrollTop / Math.max(1, h.scrollHeight - h.clientHeight) * 100 >= v) { window.removeEventListener('scroll', onScroll); go(); }
			};
			window.addEventListener('scroll', onScroll, { passive: true });
			onScroll();
		} else if (p.trigger.type === 'exit') {
			// Mouse leaving towards the tabs; on touch screens, a fast scroll back up.
			document.addEventListener('mouseout', function (e) { if (!e.relatedTarget && e.clientY <= 0) { go(); } });
			var y = window.scrollY, t = Date.now();
			window.addEventListener('scroll', function () {
				var now = Date.now();
				if (now - t > 120) {
					if (window.matchMedia('(pointer: coarse)').matches && y - window.scrollY > 300 && (y - window.scrollY) / (now - t) > 1.5) { go(); }
					y = window.scrollY; t = now;
				}
			}, { passive: true });
		} else {
			setTimeout(go, v * 1000);
		}
	}
	function show(p) {
		var modal = p.layout === 'modal', back = document.activeElement, timer;
		var root = el('div', 'sdp'), box = el('div', 'sdp__box'), body = el('div', 'sdp__body');
		root.dataset.layout = p.layout;
		root.style.setProperty('--sdp', p.color);
		box.setAttribute('role', modal ? 'dialog' : 'region');
		if (modal) { box.setAttribute('aria-modal', 'true'); }
		box.setAttribute('aria-label', p.title || 'پیشنهاد ویژه');
		box.tabIndex = -1;
		if (p.image) { var img = el('img', 'sdp__img'); img.src = p.image; img.alt = ''; box.appendChild(img); }
		var x = el('button', 'sdp__close', '×');
		x.type = 'button'; x.setAttribute('aria-label', 'بستن');
		if (p.title) { body.appendChild(el('h2', 'sdp__title', p.title)); }
		if (p.text) { body.appendChild(el('p', 'sdp__text', p.text)); }
		if (p.left) {
			var time = el('p', 'sdp__time'), end = Date.now() + p.left * 1000;
			var tick = function () {
				var s = Math.max(0, Math.round((end - Date.now()) / 1000)), d = Math.floor(s / 86400);
				var pad = function (n) { return ('0' + n).slice(-2); };
				time.textContent = 'زمان باقی‌مانده: ' + (d ? fa(d) + ' روز و ' : '') + fa(pad(Math.floor(s % 86400 / 3600)) + ':' + pad(Math.floor(s % 3600 / 60)) + ':' + pad(s % 60));
			};
			tick(); timer = setInterval(tick, 1000); body.appendChild(time);
		}
		var area = el('div'); body.appendChild(area);
		action(p, area);
		box.appendChild(body); box.appendChild(x); root.appendChild(box); document.body.appendChild(root);

		function close() {
			clearInterval(timer); root.remove(); document.removeEventListener('keydown', keys);
			if (modal && back && back.focus) { back.focus(); }
		}
		function keys(e) {
			if (e.key === 'Escape') { close(); }
			if (e.key === 'Tab' && modal) {
				var f = box.querySelectorAll('button,a[href],input:not([tabindex="-1"])'), a = f[0], z = f[f.length - 1];
				if (e.shiftKey && (document.activeElement === a || document.activeElement === box)) { e.preventDefault(); z.focus(); }
				else if (!e.shiftKey && document.activeElement === z) { e.preventDefault(); a.focus(); }
			}
		}
		x.addEventListener('click', close);
		root.addEventListener('mousedown', function (e) { if (e.target === root && modal) { close(); } });
		document.addEventListener('keydown', keys);
		if (modal) { box.focus({ preventScroll: true }); }

		var m = store('localStorage', 'sdp' + p.id) || { n: 0 };
		m.n += 1; m.t = Date.now();
		store('localStorage', 'sdp' + p.id, m);
		store('sessionStorage', 'sdp' + p.id, 1);
		var seen = new FormData(); seen.append('action', 'smartdeal_view'); seen.append('id', p.id); seen.append('v', p.v);
		if (navigator.sendBeacon && !p.code) { navigator.sendBeacon(cfg.ajax, seen); }
	}
	function codeRow(area, code) {
		var row = el('div', 'sdp__code'), copy = el('button', 'sdp__copy', 'کپی');
		copy.type = 'button';
		row.appendChild(el('b', '', code)); row.appendChild(copy); area.appendChild(row);
		copy.addEventListener('click', function () { if (navigator.clipboard) { navigator.clipboard.writeText(code).then(function () { copy.textContent = 'کپی شد'; }); } });
	}
	function action(p, area) {
		if (p.code) { // Personal code of a signed-in customer.
			codeRow(area, p.code);
			var go = el('a', 'sdp__btn', p.button); go.href = p.link; area.appendChild(go);
			return;
		}
		if (!p.claim && p.form === 'none') {
			if (p.link && p.button) { var a = el('a', 'sdp__btn', p.button); a.href = p.link; area.appendChild(a); }
			return;
		}
		var form = el('form'), input, agree, hp = el('input', 'sdp__hp'), err = el('p', 'sdp__err');
		form.noValidate = true;
		if (p.form !== 'none') {
			input = el('input', 'sdp__input');
			input.type = p.form === 'mobile' ? 'tel' : 'email';
			input.dir = 'ltr';
			input.autocomplete = p.form === 'mobile' ? 'tel' : 'email';
			input.placeholder = p.form === 'mobile' ? '09123456789' : 'you@example.com';
			input.setAttribute('aria-label', p.form === 'mobile' ? 'شماره موبایل' : 'ایمیل');
			form.appendChild(input);
			if (p.consent) {
				var l = el('label', 'sdp__consent'); agree = el('input'); agree.type = 'checkbox';
				l.appendChild(agree); l.appendChild(el('span', '', p.consent)); form.appendChild(l);
			}
		}
		hp.name = 'website'; hp.tabIndex = -1; hp.autocomplete = 'off'; hp.setAttribute('aria-hidden', 'true'); form.appendChild(hp);
		var b = el('button', 'sdp__btn', p.button || 'دریافت کد تخفیف'); b.type = 'submit'; form.appendChild(b);
		err.setAttribute('role', 'alert'); form.appendChild(err);
		form.addEventListener('submit', function (e) {
			e.preventDefault(); b.disabled = true; err.textContent = '';
			post('claim', { id: p.id, contact: input ? input.value : '', consent: agree && agree.checked ? 1 : '', website: hp.value }).then(function (r) {
				if (!r.success) { throw new Error(r.data && r.data.message); }
				var m = store('localStorage', 'sdp' + p.id) || { n: 1, t: Date.now() }; m.done = 1; store('localStorage', 'sdp' + p.id, m);
				done(p, area, r.data);
			}).catch(function (x) { b.disabled = false; err.textContent = (x && x.message && /[\u0600-\u06FF]/.test(x.message)) ? x.message : 'ارتباط برقرار نشد؛ دوباره امتحان کنید.'; });
		});
		area.appendChild(form);
	}
	function done(p, area, d) {
		area.textContent = '';
		area.setAttribute('role', 'status');
		if (d.code) {
			codeRow(area, d.code);
			if (d.expiry) { area.appendChild(el('p', 'sdp__time', 'اعتبار تا ' + d.expiry)); }
		}
		if (d.message) { area.appendChild(el('p', 'sdp__text', d.message)); }
		if (p.link) { var a = el('a', 'sdp__btn', 'مشاهدهٔ محصولات'); a.href = p.link; area.appendChild(a); }
	}

	function start() {
		var c = cfg.popups, q = new URLSearchParams({ action: 'smartdeal_popup', type: c.type, id: c.id, cats: c.cats, path: location.pathname + location.search });
		fetch(cfg.ajax + '?' + q, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
			if (r.success) { r.data.filter(allowed).forEach(arm); }
		}).catch(function () {});
	}
	if (document.readyState === 'complete') { start(); } else { window.addEventListener('load', start); }
}());
