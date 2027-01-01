(function ($) {
	'use strict';

	$(function () {
		$('#scwoo-verify-sync-btn').on('click', function () {
			var $btn = $(this);
			var $fb = $('#scwoo-sync-feedback');
			$fb.removeClass('scwoo-ok scwoo-err').text(scwooAdminData.i18nChecking);
			$btn.prop('disabled', true);

			$.post(scwooAdminData.ajaxUrl, {
				action: 'scwoo_verify_and_sync',
				nonce: scwooAdminData.nonce,
				client_key: $.trim($('#scwoo_client_key').val() || '')
			})
				.done(function (res) {
					if (res && res.success && res.data) {
						$fb.addClass('scwoo-ok').text(res.data.message);
						setTimeout(function () {
							window.location.reload();
						}, 900);
					} else {
						var msg = res && res.data && res.data.message ? res.data.message : scwooAdminData.i18nError;
						$fb.addClass('scwoo-err').text(msg);
					}
				})
				.fail(function () {
					$fb.addClass('scwoo-err').text(scwooAdminData.i18nError);
				})
				.always(function () {
					$btn.prop('disabled', false);
				});
		});

		// Admin Order Metabox: Ship via SelloCloud
		$(document).on('click', '.scwoo-ship-order-btn', function () {
			var $btn = $(this);
			var $box = $btn.closest('.scwoo-metabox-body');
			var $fb = $box.find('.scwoo-metabox-feedback');
			var orderId = $btn.data('order-id');
			var pickupPin = $box.find('.scwoo-ship-warehouse-select').val() || '';

			$fb.removeClass('scwoo-ok scwoo-err').text(scwooAdminData.i18nShipping);
			$btn.prop('disabled', true);

			$.post(scwooAdminData.ajaxUrl, {
				action: 'scwoo_admin_ship_order',
				nonce: scwooAdminData.nonce,
				order_id: orderId,
				pickup_pincode: pickupPin
			})
				.done(function (res) {
					if (res && res.success && res.data) {
						$fb.addClass('scwoo-ok').text(res.data.message);
						setTimeout(function () {
							window.location.reload();
						}, 900);
					} else {
						var msg = res && res.data && res.data.message ? res.data.message : scwooAdminData.i18nError;
						$fb.addClass('scwoo-err').text(msg);
						$btn.prop('disabled', false);
					}
				})
				.fail(function () {
					$fb.addClass('scwoo-err').text(scwooAdminData.i18nError);
					$btn.prop('disabled', false);
				});
		});

		// Admin Order Metabox: Cancel Shipment
		$(document).on('click', '.scwoo-cancel-shipment-btn', function () {
			if (!window.confirm(scwooAdminData.i18nConfirmCancel)) {
				return;
			}
			var $btn = $(this);
			var $box = $btn.closest('.scwoo-metabox-body');
			var $fb = $box.find('.scwoo-metabox-feedback');

			$fb.removeClass('scwoo-ok scwoo-err').text(scwooAdminData.i18nCancelling);
			$btn.prop('disabled', true);

			$.post(scwooAdminData.ajaxUrl, {
				action: 'scwoo_admin_cancel_shipment',
				nonce: scwooAdminData.nonce,
				order_id: $btn.data('order-id'),
				awb: $btn.data('awb') || ''
			})
				.done(function (res) {
					if (res && res.success && res.data) {
						$fb.addClass('scwoo-ok').text(res.data.message);
						setTimeout(function () {
							window.location.reload();
						}, 900);
					} else {
						var msg = res && res.data && res.data.message ? res.data.message : scwooAdminData.i18nError;
						$fb.addClass('scwoo-err').text(msg);
						$btn.prop('disabled', false);
					}
				})
				.fail(function () {
					$fb.addClass('scwoo-err').text(scwooAdminData.i18nError);
					$btn.prop('disabled', false);
				});
		});
	});
})(jQuery);
