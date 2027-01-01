(function ($) {
	'use strict';

	$(function () {
		var pinCache = {};
		var warmedPins = {};

		function prewarmPincode(pincode) {
			if (!window.scwooFrontendData || !scwooFrontendData.ajaxUrl || !/^[0-9]{6}$/.test(pincode) || warmedPins[pincode]) {
				return null;
			}
			warmedPins[pincode] = true;
			return $.post(scwooFrontendData.ajaxUrl, {
				action: 'scwoo_prewarm_rate',
				nonce: scwooFrontendData.pincodeNonce,
				pincode: pincode
			});
		}

		// Classic Checkout payment switch & immediate background prewarm on 6-digit pincode input (Classic + Block Checkout + Cart).
		if (window.scwooFrontendData) {
			$('form.checkout').on('change', 'input[name="payment_method"]', function () {
				$('body').trigger('update_checkout');
			});

			var postcodeSelector = 'input[name="billing_postcode"], input[name="shipping_postcode"], input[name="calc_shipping_postcode"], input#shipping-postcode, input#billing-postcode, .wc-block-components-address-form input[id$="-postcode"]';
			var lastPrewarmed = '';
			$(document).on('input', postcodeSelector, function () {
				var $el = $(this);
				var val = $.trim($el.val());
				if (/^[0-9]{6}$/.test(val) && val !== lastPrewarmed) {
					lastPrewarmed = val;
					var req = prewarmPincode(val);
					if ($el.closest('form.checkout').length) {
						if (req && typeof req.always === 'function') {
							req.always(function () {
								$('body').trigger('update_checkout');
							});
						} else {
							$('body').trigger('update_checkout');
						}
					}
				}
			});
		}

		// Product Page / Shortcode Pincode & EDD checker with instant client cache.
		$(document).on('click', '.scwoo-pincode-btn', function () {
			var $box = $(this).closest('.scwoo-pincode-box');
			var $input = $box.find('.scwoo-pincode-field');
			var $result = $box.find('.scwoo-pincode-result');
			var pincode = $.trim($input.val());
			var productId = $box.data('product-id') || 0;
			var cacheKey = productId + ':' + pincode;

			$result.removeClass('scwoo-ok scwoo-err');

			if (!/^[0-9]{6}$/.test(pincode)) {
				$result.addClass('scwoo-err').text(scwooFrontendData.i18nInvalidPin);
				return;
			}

			var cached = pinCache[cacheKey];
			if (!cached && window.sessionStorage) {
				try {
					var raw = sessionStorage.getItem('scwoo_pin_' + cacheKey);
					if (raw) {
						cached = JSON.parse(raw);
					}
				} catch (e) {}
			}
			if (cached && cached.edd && cached.details) {
				$result
					.addClass('scwoo-ok')
					.html('<strong>' + $('<div>').text(cached.edd).html() + '</strong><br />' + $('<div>').text(cached.details).html());
				return;
			}

			$result.text(scwooFrontendData.i18nChecking);

			$.post(scwooFrontendData.ajaxUrl, {
				action: 'scwoo_check_pincode',
				nonce: scwooFrontendData.pincodeNonce,
				pincode: pincode,
				product_id: productId
			})
				.done(function (res) {
					if (res && res.success && res.data) {
						pinCache[cacheKey] = res.data;
						if (window.sessionStorage) {
							try {
								sessionStorage.setItem('scwoo_pin_' + cacheKey, JSON.stringify(res.data));
							} catch (e) {}
						}
						$result
							.addClass('scwoo-ok')
							.html('<strong>' + $('<div>').text(res.data.edd).html() + '</strong><br />' + $('<div>').text(res.data.details).html());
					} else {
						var msg = res && res.data && res.data.message ? res.data.message : scwooFrontendData.i18nError;
						$result.addClass('scwoo-err').text(msg);
					}
				})
				.fail(function () {
					$result.addClass('scwoo-err').text(scwooFrontendData.i18nError);
				});
		});

		$(document).on('keypress', '.scwoo-pincode-field', function (e) {
			if (13 === e.which) {
				e.preventDefault();
				$(this).closest('.scwoo-pincode-box').find('.scwoo-pincode-btn').trigger('click');
			}
		});
	});
})(jQuery);
