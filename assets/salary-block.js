/* «کسر از حقوق» for the WooCommerce block checkout. */
(function () {
	'use strict';
	var reg = window.wc && window.wc.wcBlocksRegistry, el = window.wp && window.wp.element;
	if (!reg || !el) { return; }
	var s = window.wc.wcSettings.getSetting('smartdeal_salary_data', {}), h = el.createElement;
	function fa(n) { return String(n).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }
	function money(minor, cur) {
		var n = Math.round(minor / Math.pow(10, cur.minorUnit));
		return fa(String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '٬')) + ' ' + (cur.symbol || '').trim();
	}
	function Fields(p) {
		var st = el.useState(1), n = st[0], tk = el.useState(false), cd = el.useState(''), ms = el.useState(''), bz = el.useState(false);
		var on = p.eventRegistration.onPaymentSetup;
		el.useEffect(function () {
			return on(function () {
				if (s.sign !== 'off' && !tk[0]) { return { type: 'error', message: 'برای کسر از حقوق، تیک پذیرش رضایت‌نامه را بزنید.' }; }
				if (s.sign === 'sms' && !cd[0].trim()) { return { type: 'error', message: 'کد تأیید پیامکی را وارد کنید.' }; }
				return { type: 'success', meta: { paymentMethodData: { smartdeal_parts: String(n), smartdeal_sign_ok: tk[0] ? '1' : '', smartdeal_sign_code: cd[0] } } };
			});
		}, [on, n, tk[0], cd[0]]);
		function send() {
			var b = new FormData(); b.append('action', 'smartdeal_salary_code'); b.append('nonce', s.nonce);
			bz[1](true);
			fetch(s.ajax, { method: 'POST', credentials: 'same-origin', body: b }).then(function (r) { return r.json(); }).then(function (r) { ms[1](r.data && r.data.message || ''); }).catch(function () { ms[1]('ارتباط برقرار نشد؛ دوباره امتحان کنید.'); }).then(function () { bz[1](false); });
		}
		var sign = s.sign === 'off' ? null : h('div', { className: 'smartdeal-signbox' },
			h('details', { className: 'smartdeal-sign' }, h('summary', null, 'متن رضایت‌نامه'), h('p', null, s.words)),
			h('label', { className: 'smartdeal-tick' }, h('input', { type: 'checkbox', checked: tk[0], onChange: function (e) { tk[1](e.target.checked); } }), ' ', h('span', null, 'رضایت‌نامه را خواندم و می‌پذیرم')),
			s.sign === 'sms' ? h('div', { className: 'smartdeal-code-row' }, h('label', { htmlFor: 'sd-sign' }, 'کد تأیید پیامکی'), h('input', { id: 'sd-sign', type: 'text', dir: 'ltr', inputMode: 'numeric', autoComplete: 'one-time-code', maxLength: 5, value: cd[0], onChange: function (e) { cd[1](e.target.value); } }), h('button', { type: 'button', className: 'button wp-element-button', disabled: bz[0], onClick: send }, 'ارسال کد')) : null,
			h('p', { className: 'smartdeal-sign-msg', role: 'status' }, ms[0]));
		var opts = [];
		for (var i = 1; i <= (s.parts || 1); i++) {
			opts.push(h('option', { key: i, value: i }, i === 1 ? 'یک‌جا' : fa(i) + ' قسط ماهی حدود ' + money(p.billing.cartTotal.value / i, p.billing.currency)));
		}
		return h('div', { dir: 'rtl' }, h('p', null, s.text), s.parts > 1 ? h('label', null, 'تعداد قسط ', h('select', { value: n, onChange: function (e) { st[1](parseInt(e.target.value, 10)); } }, opts)) : null, sign);
	}
	var label = h('span', null, s.title);
	reg.registerPaymentMethod({
		name: 'smartdeal_salary', label: label, ariaLabel: s.title || 'کسر از حقوق',
		content: h(Fields), edit: h('p', null, s.text), canMakePayment: function () { return true; },
		supports: { features: s.supports || ['products'] }
	});
}());
