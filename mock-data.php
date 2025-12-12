<?php
/**
 * IDENT Mock Data - тестовые данные для демонстрации
 * Запустить: WP Admin → IDENT → нажать "Загрузить тестовые данные"
 *
 * @copyright 2024 Egor. All Rights Reserved.
 * @license Proprietary - see LICENSE file
 */

if (!defined('ABSPATH')) exit;

class IDENT_Mock_Data {

    public static function install() {
        global $wpdb;

        $tables = [
            'doctors'   => $wpdb->prefix . 'ident_doctors',
            'branches'  => $wpdb->prefix . 'ident_branches',
            'intervals' => $wpdb->prefix . 'ident_intervals',
        ];

        // Очищаем старые данные
        $wpdb->query("TRUNCATE TABLE {$tables['doctors']}");
        $wpdb->query("TRUNCATE TABLE {$tables['branches']}");
        $wpdb->query("TRUNCATE TABLE {$tables['intervals']}");

        // Филиалы
        $branches = [
            ['ident_id' => 1, 'name' => 'Клиника на Ленина', 'address' => 'ул. Ленина, 15', 'phone' => '+7 (999) 111-11-11'],
            ['ident_id' => 2, 'name' => 'Клиника на Пушкина', 'address' => 'ул. Пушкина, 42', 'phone' => '+7 (999) 222-22-22'],
        ];

        foreach ($branches as $b) {
            $wpdb->insert($tables['branches'], $b);
        }

        // Врачи
        $doctors = [
            [
                'ident_id' => 1,
                'name' => 'Иванов Александр Петрович',
                'specialty' => 'Стоматолог-терапевт',
                'branch_id' => 1,
                'photo_url' => ''
            ],
            [
                'ident_id' => 2,
                'name' => 'Петрова Елена Сергеевна',
                'specialty' => 'Стоматолог-ортопед',
                'branch_id' => 1,
                'photo_url' => ''
            ],
            [
                'ident_id' => 3,
                'name' => 'Сидоров Михаил Игоревич',
                'specialty' => 'Хирург-имплантолог',
                'branch_id' => 1,
                'photo_url' => ''
            ],
            [
                'ident_id' => 4,
                'name' => 'Козлова Анна Владимировна',
                'specialty' => 'Ортодонт',
                'branch_id' => 2,
                'photo_url' => ''
            ],
            [
                'ident_id' => 5,
                'name' => 'Новиков Дмитрий Андреевич',
                'specialty' => 'Детский стоматолог',
                'branch_id' => 2,
                'photo_url' => ''
            ],
        ];

        foreach ($doctors as $d) {
            $wpdb->insert($tables['doctors'], $d);
        }

        // Генерируем слоты на 14 дней вперёд
        $start_date = new DateTime('tomorrow');
        $end_date = new DateTime('+14 days');

        $time_slots = ['09:00', '09:30', '10:00', '10:30', '11:00', '11:30',
                       '12:00', '14:00', '14:30', '15:00', '15:30', '16:00',
                       '16:30', '17:00', '17:30', '18:00', '18:30', '19:00'];

        $interval = new DateInterval('P1D');
        $period = new DatePeriod($start_date, $interval, $end_date);

        foreach ($period as $date) {
            // Пропускаем воскресенье
            if ($date->format('N') == 7) continue;

            foreach ($doctors as $doctor) {
                // Случайно выбираем 8-12 слотов на день для каждого врача
                $day_slots = $time_slots;
                shuffle($day_slots);
                $selected_slots = array_slice($day_slots, 0, rand(8, 12));
                sort($selected_slots);

                foreach ($selected_slots as $time) {
                    // 20% слотов помечаем как занятые
                    $is_busy = rand(1, 100) <= 20 ? 1 : 0;

                    $wpdb->insert($tables['intervals'], [
                        'doctor_id' => $doctor['ident_id'],
                        'branch_id' => $doctor['branch_id'],
                        'start_datetime' => $date->format('Y-m-d') . ' ' . $time . ':00',
                        'length_minutes' => 30,
                        'is_busy' => $is_busy
                    ]);
                }
            }
        }

        return [
            'branches' => count($branches),
            'doctors' => count($doctors),
            'slots' => $wpdb->get_var("SELECT COUNT(*) FROM {$tables['intervals']}")
        ];
    }
}
