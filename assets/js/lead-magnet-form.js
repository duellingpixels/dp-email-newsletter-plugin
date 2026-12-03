(function ($) {
    'use strict';

    function handle($form) {
        $form.on('submit', function (e) {
            e.preventDefault();

            var $btn = $form.find('.dpemail-lm-submit');
            var $msg = $form.find('.dpemail-lm-messages');
            $msg.removeClass('error success').empty();

            var email = $form.find('input[name="email"]').val();
            if (!email) {
                $msg.addClass('error').text(dpemailLeadMagnet.strings.required_field);
                return;
            }

            $btn.prop('disabled', true);

            var formData = new FormData($form[0]);
            formData.append('action', 'dpemail_lead_magnet_form');
            formData.append('nonce', dpemailLeadMagnet.nonce);

            $.ajax({
                url: dpemailLeadMagnet.ajax_url,
                type: 'POST',
                data: formData,
                processData: false,
                contentType: false
            }).done(function (response) {
                if (response && response.success) {
                    $msg.addClass('success').text(response.data.message);
                    $form[0].reset();
                } else {
                    $btn.prop('disabled', false);
                    var m = (response && response.data && response.data.message) || dpemailLeadMagnet.strings.error_message;
                    $msg.addClass('error').text(m);
                }
            }).fail(function () {
                $btn.prop('disabled', false);
                $msg.addClass('error').text(dpemailLeadMagnet.strings.error_message);
            });
        });
    }

    $(function () {
        $('.dpemail-lead-magnet-form').each(function () { handle($(this)); });
    });
})(jQuery);
