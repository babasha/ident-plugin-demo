(function($) {
    'use strict';

    $(document).ready(function() {
        var $form = $('#ident-booking-form');
        var $message = $form.find('.ident-form-message');
        var $submitBtn = $form.find('.ident-submit-btn');

        $form.on('submit', function(e) {
            e.preventDefault();

            // Валидация
            var name = $form.find('[name="client_name"]').val().trim();
            var phone = $form.find('[name="client_phone"]').val().trim();

            if (!name || !phone) {
                showMessage('Пожалуйста, заполните имя и телефон', 'error');
                return;
            }

            // Форматирование телефона
            phone = phone.replace(/[^\d+]/g, '');
            if (phone.length < 10) {
                showMessage('Введите корректный номер телефона', 'error');
                return;
            }

            // Отправка
            $submitBtn.addClass('loading').prop('disabled', true);
            $message.removeClass('success error').hide();

            $.ajax({
                url: identAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'ident_submit_ticket',
                    nonce: $form.find('[name="ident_nonce"]').val(),
                    client_name: name,
                    client_phone: phone,
                    client_email: $form.find('[name="client_email"]').val(),
                    service: $form.find('[name="service"]').val(),
                    preferred_date: $form.find('[name="preferred_date"]').val(),
                    preferred_time: $form.find('[name="preferred_time"]').val(),
                    message: $form.find('[name="message"]').val()
                },
                success: function(response) {
                    if (response.success) {
                        showMessage(response.data.message, 'success');
                        $form[0].reset();
                    } else {
                        showMessage(response.data.message || 'Произошла ошибка', 'error');
                    }
                },
                error: function() {
                    showMessage('Ошибка соединения. Попробуйте позже.', 'error');
                },
                complete: function() {
                    $submitBtn.removeClass('loading').prop('disabled', false);
                }
            });
        });

        function showMessage(text, type) {
            $message.text(text).removeClass('success error').addClass(type).show();

            // Скрыть через 5 секунд
            setTimeout(function() {
                $message.fadeOut();
            }, 5000);
        }

        // Маска телефона (простая)
        $form.find('[name="client_phone"]').on('input', function() {
            var val = $(this).val().replace(/\D/g, '');
            if (val.length > 0) {
                if (val[0] === '7' || val[0] === '8') {
                    val = '+7' + val.substring(1);
                } else if (val[0] !== '+') {
                    val = '+7' + val;
                }
            }
            $(this).val(val);
        });
    });
})(jQuery);
