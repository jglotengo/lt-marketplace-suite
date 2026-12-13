/* global jQuery, LTMS99Envios */
(function ($) {
    'use strict';

    const $root = $('#ltms-99envios-connection');
    if (!$root.length || typeof LTMS99Envios === 'undefined') {
        return;
    }

    function showResult(message, isError) {
        $root.find('[data-ltms-99envios-result]')
            .text(message || LTMS99Envios.i18n.genericError)
            .css({
                padding: '10px 12px',
                borderRadius: '6px',
                color: isError ? '#991b1b' : '#166534',
                background: isError ? '#fef2f2' : '#f0fdf4',
                border: '1px solid ' + (isError ? '#fecaca' : '#bbf7d0')
            })
            .show();
    }

    $root.find('[data-ltms-99envios-action]').on('click', function () {
        const $button = $(this);
        const action = $button.data('ltms-99envios-action');

        if (action === 'disconnect' && !window.confirm(LTMS99Envios.i18n.confirmDisconnect)) {
            return;
        }

        const $buttons = $root.find('[data-ltms-99envios-action]');
        const buttonLabel = $button.text();
        $buttons.prop('disabled', true);
        $button.text(LTMS99Envios.i18n.working);

        $.ajax({
            url: LTMS99Envios.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'ltms_99envios_' + action,
                nonce: LTMS99Envios.nonce
            }
        }).done(function (response) {
            if (!response.success) {
                showResult(response.data && response.data.message, true);
                return;
            }
            showResult(response.data && response.data.message, false);
            window.setTimeout(function () {
                window.location.reload();
            }, 500);
        }).fail(function () {
            showResult(LTMS99Envios.i18n.genericError, true);
        }).always(function () {
            $buttons.prop('disabled', false);
            $button.text(buttonLabel);
        });
    });
})(jQuery);
