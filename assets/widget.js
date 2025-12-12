/**
 * IDENT Booking Widget JavaScript
 * @copyright 2024 Egor. All Rights Reserved.
 * @license Proprietary - see LICENSE file
 */
(function($) {
    'use strict';

    var selectedDoctor = null;
    var selectedSlot = null;

    $(document).ready(function() {
        var $widget = $('#ident-widget');
        if (!$widget.length) return;

        // Выбор врача
        $widget.on('click', '.ident-doctor', function() {
            var $this = $(this);
            selectedDoctor = {
                id: $this.data('id'),
                name: $this.find('.ident-doctor-name').text(),
                specialty: $this.find('.ident-doctor-spec').text()
            };

            $('.ident-doctor').removeClass('selected');
            $this.addClass('selected');

            // Показываем шаг 2
            goToStep(2);
            loadSlots(selectedDoctor.id);
        });

        // Выбор слота
        $widget.on('click', '.ident-slot', function() {
            var $this = $(this);
            selectedSlot = {
                id: $this.data('id'),
                time: $this.data('time'),
                date: $this.closest('.ident-date-group').find('.ident-date-title').text()
            };

            $('.ident-slot').removeClass('selected');
            $this.addClass('selected');

            // Показываем шаг 3
            goToStep(3);
            $('#ident-slot-id').val(selectedSlot.id);
            $('#ident-slot-selected').html(
                '<strong>Врач:</strong> ' + selectedDoctor.name + '<br>' +
                '<strong>Дата:</strong> ' + selectedSlot.date + '<br>' +
                '<strong>Время:</strong> ' + selectedSlot.time
            );
        });

        // Кнопка назад
        $widget.on('click', '.ident-back', function() {
            goToStep($(this).data('to'));
        });

        // Отправка формы
        $('#ident-form').on('submit', function(e) {
            e.preventDefault();
            var $form = $(this);
            var $btn = $form.find('.ident-btn');

            $btn.prop('disabled', true).text('Отправка...');

            $.ajax({
                url: identAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'ident_book_slot',
                    nonce: $form.find('[name="ident_nonce"]').val(),
                    slot_id: $('#ident-slot-id').val(),
                    client_name: $form.find('[name="client_name"]').val(),
                    client_phone: $form.find('[name="client_phone"]').val(),
                    client_email: $form.find('[name="client_email"]').val()
                },
                success: function(response) {
                    if (response.success) {
                        goToStep(4);
                        var apt = response.data.appointment;
                        $('#ident-result').html(
                            '<strong>Врач:</strong> ' + apt.doctor + '<br>' +
                            '<strong>Дата:</strong> ' + apt.date + '<br>' +
                            '<strong>Время:</strong> ' + apt.time
                        );
                    } else {
                        alert(response.data.message || 'Ошибка');
                    }
                },
                error: function() {
                    alert('Ошибка соединения');
                },
                complete: function() {
                    $btn.prop('disabled', false).text('Записаться');
                }
            });
        });

        // Новая запись
        $widget.on('click', '.ident-restart', function() {
            selectedDoctor = null;
            selectedSlot = null;
            $('.ident-doctor, .ident-slot').removeClass('selected');
            $('#ident-form')[0].reset();
            goToStep(1);
        });
    });

    function goToStep(step) {
        $('.ident-step').removeClass('active');
        $('.ident-step[data-step="' + step + '"]').addClass('active');
    }

    function loadSlots(doctorId) {
        var $container = $('#ident-slots');
        $container.html('<div class="ident-loading">Загрузка расписания...</div>');

        $('#ident-doctor-selected').html(
            '<strong>Врач:</strong> ' + selectedDoctor.name +
            (selectedDoctor.specialty ? ' (' + selectedDoctor.specialty + ')' : '')
        );

        $.ajax({
            url: identAjax.ajaxurl,
            type: 'POST',
            data: {
                action: 'ident_get_slots',
                doctor_id: doctorId
            },
            success: function(response) {
                if (response.success && response.data.dates.length > 0) {
                    var html = '';
                    response.data.dates.forEach(function(day) {
                        html += '<div class="ident-date-group">';
                        html += '<div class="ident-date-title">' + day.date_formatted + '</div>';
                        html += '<div class="ident-time-slots">';
                        day.slots.forEach(function(slot) {
                            html += '<div class="ident-slot" data-id="' + slot.id + '" data-time="' + slot.time + '">' + slot.time + '</div>';
                        });
                        html += '</div></div>';
                    });
                    $container.html(html);
                } else {
                    $container.html('<div class="ident-no-slots">Нет доступных слотов на ближайшие 14 дней</div>');
                }
            },
            error: function() {
                $container.html('<div class="ident-notice">Ошибка загрузки расписания</div>');
            }
        });
    }

})(jQuery);
