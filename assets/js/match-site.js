/* "Match my site" on WooCommerce → Settings → Subscriptions: fills in what the theme gave, once.
   Nothing is saved until the person saves the settings. */
(function () {
	'use strict';
	var data = window.ashbsbMatch;
	var button = document.getElementById('ashbsb-match');
	if (!data || !button) {
		return;
	}
	button.addEventListener('click', function () {
		Object.keys(data.values).forEach(function (id) {
			var field = document.getElementById(id);
			if (field) {
				field.value = data.values[id];
				// WooCommerce's colour swatch and its unsaved-changes warning listen for this.
				field.dispatchEvent(new Event('change', { bubbles: true }));
			}
		});
		document.getElementById('ashbsb-match-note').textContent = data.notice;
	});
})();
