<?php
/**
 * Plugin Name: IDENT Integration
 * Description: Полная интеграция с МИС IDENT - онлайн-запись с отображением свободных слотов из календаря
 * Version: 2.0
 * Author: Egor
 * Text Domain: ident-integration
 * License: Proprietary
 * License URI: https://github.com/YOUR_USERNAME/ident-integration/blob/main/LICENSE
 *
 * @copyright 2024 Egor. All Rights Reserved.
 *
 * PROPRIETARY SOFTWARE - NOT FOR REDISTRIBUTION
 * This code is protected by copyright law. Unauthorized copying, modification,
 * distribution, or commercial use is strictly prohibited without written permission.
 *
 * ============================================================================
 * АРХИТЕКТУРА ИНТЕГРАЦИИ
 * ============================================================================
 *
 * Плагин реализует двухстороннюю интеграцию с системой IDENT (dent-it.ru):
 *
 * 1. IDENT → WordPress (PostTimeTable):
 *    - IDENT периодически отправляет данные о врачах, филиалах и слотах
 *    - WordPress сохраняет их локально для быстрого отображения
 *
 * 2. WordPress → IDENT (GetTickets):
 *    - IDENT запрашивает записи, созданные на сайте
 *    - WordPress возвращает список новых записей для импорта в CRM
 *
 * ============================================================================
 * REST API ЭНДПОИНТЫ
 * ============================================================================
 *
 * POST /wp-json/ident/v1/PostTimeTable
 *   - Авторизация: заголовок IDENT-Integration-Key
 *   - Тело: JSON с массивами doctors, branches, intervals
 *   - Ответ: { success: true, message: "..." }
 *
 * GET /wp-json/ident/v1/GetTickets?from=...&to=...
 *   - Авторизация: заголовок IDENT-Integration-Key
 *   - Параметры: from, to (даты в ISO 8601)
 *   - Ответ: { tickets: [...] }
 *
 * ============================================================================
 * ТАБЛИЦЫ БАЗЫ ДАННЫХ
 * ============================================================================
 *
 * wp_ident_doctors   - Врачи (синхронизируются из IDENT)
 * wp_ident_branches  - Филиалы клиники
 * wp_ident_intervals - Слоты времени (расписание)
 * wp_ident_tickets   - Записи пациентов (создаются на сайте)
 *
 * ============================================================================
 * ИСПОЛЬЗОВАНИЕ
 * ============================================================================
 *
 * Шорткод: [ident_booking]
 * - Размещается на любой странице WordPress
 * - Показывает пошаговую форму записи к врачу
 *
 * Настройки: WP Admin → IDENT → Настройки
 * - API Key для авторизации запросов от IDENT
 *
 * Тестирование: WP Admin → IDENT → "Загрузить тестовые данные"
 * - Создаёт 5 врачей и 14 дней слотов для демонстрации
 *
 * @see README.md для полной документации
 */

if (!defined('ABSPATH')) exit;

class IDENT_Integration {

    private static $instance = null;
    private $tables = [];

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        global $wpdb;
        $this->tables = [
            'doctors'   => $wpdb->prefix . 'ident_doctors',
            'branches'  => $wpdb->prefix . 'ident_branches',
            'intervals' => $wpdb->prefix . 'ident_intervals',
            'tickets'   => $wpdb->prefix . 'ident_tickets'
        ];

        register_activation_hook(__FILE__, [$this, 'activate']);
        add_action('rest_api_init', [$this, 'register_api_routes']);
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);

        // AJAX handlers
        add_action('wp_ajax_ident_get_slots', [$this, 'ajax_get_slots']);
        add_action('wp_ajax_nopriv_ident_get_slots', [$this, 'ajax_get_slots']);
        add_action('wp_ajax_ident_book_slot', [$this, 'ajax_book_slot']);
        add_action('wp_ajax_nopriv_ident_book_slot', [$this, 'ajax_book_slot']);
        add_action('wp_ajax_ident_load_mock', [$this, 'ajax_load_mock']);

        add_shortcode('ident_booking', [$this, 'booking_widget_shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
    }

    /**
     * Создание таблиц при активации
     */
    public function activate() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        $sql_doctors = "CREATE TABLE IF NOT EXISTS {$this->tables['doctors']} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ident_id INT NOT NULL,
            name VARCHAR(255) NOT NULL,
            specialty VARCHAR(255),
            branch_id INT,
            photo_url VARCHAR(500),
            is_active TINYINT(1) DEFAULT 1,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY ident_id (ident_id)
        ) $charset;";

        $sql_branches = "CREATE TABLE IF NOT EXISTS {$this->tables['branches']} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ident_id INT NOT NULL,
            name VARCHAR(255) NOT NULL,
            address VARCHAR(500),
            phone VARCHAR(50),
            is_active TINYINT(1) DEFAULT 1,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY ident_id (ident_id)
        ) $charset;";

        $sql_intervals = "CREATE TABLE IF NOT EXISTS {$this->tables['intervals']} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            doctor_id INT NOT NULL,
            branch_id INT NOT NULL,
            start_datetime DATETIME NOT NULL,
            length_minutes INT NOT NULL DEFAULT 30,
            is_busy TINYINT(1) DEFAULT 0,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY doctor_id (doctor_id),
            KEY start_datetime (start_datetime),
            KEY is_busy (is_busy)
        ) $charset;";

        $sql_tickets = "CREATE TABLE IF NOT EXISTS {$this->tables['tickets']} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            date_time DATETIME NOT NULL,
            client_phone VARCHAR(50) NOT NULL,
            client_email VARCHAR(100),
            client_name VARCHAR(255) NOT NULL,
            doctor_id INT,
            branch_id INT,
            slot_datetime DATETIME,
            service VARCHAR(255),
            message TEXT,
            form_name VARCHAR(100) DEFAULT 'Онлайн-запись',
            is_synced TINYINT(1) DEFAULT 0,
            synced_at DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY is_synced (is_synced)
        ) $charset;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql_doctors);
        dbDelta($sql_branches);
        dbDelta($sql_intervals);
        dbDelta($sql_tickets);

        if (!get_option('ident_api_key')) {
            update_option('ident_api_key', wp_generate_password(32, false));
        }
    }

    /**
     * REST API endpoints
     */
    public function register_api_routes() {
        // IDENT отправляет расписание
        register_rest_route('ident/v1', '/PostTimeTable', [
            'methods'  => 'POST',
            'callback' => [$this, 'api_post_timetable'],
            'permission_callback' => [$this, 'check_api_key']
        ]);

        // IDENT забирает заявки
        register_rest_route('ident/v1', '/GetTickets', [
            'methods'  => 'GET',
            'callback' => [$this, 'api_get_tickets'],
            'permission_callback' => [$this, 'check_api_key']
        ]);

        register_rest_route('ident/v1', '/ping', [
            'methods'  => 'GET',
            'callback' => function() { return ['status' => 'ok', 'time' => current_time('c')]; },
            'permission_callback' => [$this, 'check_api_key']
        ]);
    }

    /**
     * Проверка API-ключа для авторизации запросов от IDENT
     *
     * Ключ передаётся в заголовке IDENT-Integration-Key или параметре api_key.
     * Генерируется автоматически при активации плагина.
     *
     * @param WP_REST_Request $request Объект запроса
     * @return bool|WP_Error true при успехе, WP_Error при ошибке авторизации
     */
    public function check_api_key($request) {
        $api_key = get_option('ident_api_key');
        $provided = $request->get_header('IDENT-Integration-Key') ?: $request->get_param('api_key');
        return ($api_key && $provided === $api_key) ? true : new WP_Error('unauthorized', 'Invalid API key', ['status' => 401]);
    }

    /**
     * API: Получение расписания от IDENT (PostTimeTable)
     *
     * IDENT периодически вызывает этот endpoint для синхронизации данных.
     * Обновляются три сущности: филиалы, врачи, временные слоты.
     *
     * Формат входных данных (JSON):
     * {
     *   "Branches": [{ "Id": 1, "Name": "...", "Address": "...", "Phone": "..." }],
     *   "Doctors": [{ "Id": 1, "Name": "...", "Specialty": "...", "BranchId": 1, "PhotoUrl": "..." }],
     *   "Intervals": [{ "DoctorId": 1, "BranchId": 1, "StartDateTime": "2024-12-15T09:00:00", "LengthInMinutes": 30, "IsBusy": false }]
     * }
     *
     * @param WP_REST_Request $request Объект запроса с JSON-телом
     * @return WP_REST_Response Результат операции
     */
    public function api_post_timetable($request) {
        global $wpdb;
        $body = $request->get_json_params();

        // Филиалы
        if (!empty($body['Branches'])) {
            foreach ($body['Branches'] as $b) {
                $wpdb->replace($this->tables['branches'], [
                    'ident_id' => $b['Id'],
                    'name' => $b['Name'],
                    'address' => $b['Address'] ?? '',
                    'phone' => $b['Phone'] ?? ''
                ]);
            }
        }

        // Врачи
        if (!empty($body['Doctors'])) {
            foreach ($body['Doctors'] as $d) {
                $wpdb->replace($this->tables['doctors'], [
                    'ident_id' => $d['Id'],
                    'name' => $d['Name'],
                    'specialty' => $d['Specialty'] ?? '',
                    'branch_id' => $d['BranchId'] ?? null,
                    'photo_url' => $d['PhotoUrl'] ?? ''
                ]);
            }
        }

        // Слоты
        if (!empty($body['Intervals'])) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$this->tables['intervals']} WHERE start_datetime >= %s",
                current_time('mysql')
            ));

            foreach ($body['Intervals'] as $i) {
                $wpdb->insert($this->tables['intervals'], [
                    'doctor_id' => $i['DoctorId'],
                    'branch_id' => $i['BranchId'],
                    'start_datetime' => date('Y-m-d H:i:s', strtotime($i['StartDateTime'])),
                    'length_minutes' => $i['LengthInMinutes'] ?? 30,
                    'is_busy' => $i['IsBusy'] ? 1 : 0
                ]);
            }
        }

        return new WP_REST_Response(['success' => true], 200);
    }

    /**
     * API: Отдача заявок для IDENT (GetTickets)
     *
     * IDENT вызывает этот endpoint для получения записей, созданных на сайте.
     * После отдачи записи помечаются как синхронизированные (is_synced = 1).
     *
     * Формат ответа (JSON):
     * [
     *   {
     *     "Id": 123,
     *     "DateAndTime": "2024-12-10T15:30:00+03:00",
     *     "ClientPhone": "+79991234567",
     *     "ClientEmail": "client@mail.ru",
     *     "ClientFullName": "Иванов Иван",
     *     "FormName": "Онлайн-запись",
     *     "DoctorId": 1,
     *     "BranchId": 1,
     *     "SlotDateTime": "2024-12-15T10:00:00+03:00"
     *   }
     * ]
     *
     * @param WP_REST_Request $request Объект запроса
     * @return WP_REST_Response Массив записей
     */
    public function api_get_tickets($request) {
        global $wpdb;

        $results = $wpdb->get_results("SELECT * FROM {$this->tables['tickets']} WHERE is_synced = 0 ORDER BY date_time DESC LIMIT 100");

        $tickets = [];
        foreach ($results as $row) {
            $tickets[] = [
                'Id' => (int)$row->id,
                'DateAndTime' => date('c', strtotime($row->date_time)),
                'ClientPhone' => $row->client_phone,
                'ClientEmail' => $row->client_email ?: '',
                'ClientFullName' => $row->client_name,
                'FormName' => $row->form_name,
                'DoctorId' => (int)$row->doctor_id,
                'BranchId' => (int)$row->branch_id,
                'SlotDateTime' => $row->slot_datetime ? date('c', strtotime($row->slot_datetime)) : null
            ];

            $wpdb->update($this->tables['tickets'], ['is_synced' => 1, 'synced_at' => current_time('mysql')], ['id' => $row->id]);
        }

        return new WP_REST_Response($tickets, 200);
    }

    /**
     * AJAX: Получение свободных слотов для врача
     *
     * Вызывается из виджета записи при выборе врача.
     * Возвращает слоты на 14 дней вперёд, сгруппированные по датам.
     *
     * POST-параметры:
     *   - doctor_id: ID врача в системе IDENT
     *
     * Ответ JSON:
     * {
     *   "success": true,
     *   "data": {
     *     "dates": [
     *       {
     *         "date": "2024-12-15",
     *         "date_formatted": "15 декабря, воскресенье",
     *         "slots": [{ "id": 123, "time": "09:00" }, ...]
     *       }
     *     ]
     *   }
     * }
     */
    public function ajax_get_slots() {
        global $wpdb;

        $doctor_id = intval($_POST['doctor_id'] ?? 0);
        $date_from = current_time('Y-m-d');
        $date_to = date('Y-m-d', strtotime('+14 days'));

        $where = "i.is_busy = 0 AND i.start_datetime >= '$date_from 00:00:00' AND i.start_datetime <= '$date_to 23:59:59'";
        if ($doctor_id) {
            $where .= " AND i.doctor_id = $doctor_id";
        }

        $slots = $wpdb->get_results("
            SELECT i.*, d.name as doctor_name, d.specialty, b.name as branch_name
            FROM {$this->tables['intervals']} i
            LEFT JOIN {$this->tables['doctors']} d ON i.doctor_id = d.ident_id
            LEFT JOIN {$this->tables['branches']} b ON i.branch_id = b.ident_id
            WHERE $where
            ORDER BY i.start_datetime
        ");

        // Группируем по датам
        $grouped = [];
        foreach ($slots as $slot) {
            $day = date('Y-m-d', strtotime($slot->start_datetime));
            if (!isset($grouped[$day])) {
                $grouped[$day] = [
                    'date' => $day,
                    'date_formatted' => date_i18n('j F, l', strtotime($day)),
                    'slots' => []
                ];
            }
            $grouped[$day]['slots'][] = [
                'id' => (int)$slot->id,
                'time' => date('H:i', strtotime($slot->start_datetime)),
                'datetime' => $slot->start_datetime,
                'doctor_id' => (int)$slot->doctor_id,
                'doctor_name' => $slot->doctor_name,
                'specialty' => $slot->specialty,
                'branch_name' => $slot->branch_name,
                'duration' => (int)$slot->length_minutes
            ];
        }

        wp_send_json_success(['dates' => array_values($grouped)]);
    }

    /**
     * AJAX: Бронирование слота пациентом
     *
     * Создаёт запись в таблице tickets и помечает слот как занятый.
     * Отправляет email-уведомление администратору.
     * Запись будет синхронизирована в IDENT при следующем вызове GetTickets.
     *
     * POST-параметры:
     *   - nonce: WordPress nonce для безопасности
     *   - slot_id: ID временного слота
     *   - client_name: Имя пациента
     *   - client_phone: Телефон пациента
     *   - client_email: Email пациента (опционально)
     *
     * Ответ JSON при успехе:
     * {
     *   "success": true,
     *   "data": {
     *     "message": "Вы успешно записаны!",
     *     "appointment": { "date": "15 декабря 2024", "time": "10:00", "doctor": "Иванов А.П." }
     *   }
     * }
     */
    public function ajax_book_slot() {
        check_ajax_referer('ident_booking_nonce', 'nonce');
        global $wpdb;

        $slot_id = intval($_POST['slot_id'] ?? 0);
        $name = sanitize_text_field($_POST['client_name'] ?? '');
        $phone = sanitize_text_field($_POST['client_phone'] ?? '');
        $email = sanitize_email($_POST['client_email'] ?? '');

        if (!$slot_id || !$name || !$phone) {
            wp_send_json_error(['message' => 'Заполните все поля']);
        }

        $slot = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->tables['intervals']} WHERE id = %d AND is_busy = 0",
            $slot_id
        ));

        if (!$slot) {
            wp_send_json_error(['message' => 'Это время уже занято']);
        }

        // Создаём заявку
        $wpdb->insert($this->tables['tickets'], [
            'date_time' => current_time('mysql'),
            'client_name' => $name,
            'client_phone' => $phone,
            'client_email' => $email,
            'doctor_id' => $slot->doctor_id,
            'branch_id' => $slot->branch_id,
            'slot_datetime' => $slot->start_datetime,
            'form_name' => 'Онлайн-запись'
        ]);

        // Помечаем слот занятым
        $wpdb->update($this->tables['intervals'], ['is_busy' => 1], ['id' => $slot_id]);

        // Уведомление
        $doctor = $wpdb->get_row($wpdb->prepare("SELECT name FROM {$this->tables['doctors']} WHERE ident_id = %d", $slot->doctor_id));
        wp_mail(
            get_option('ident_admin_email', get_option('admin_email')),
            'Новая запись: ' . $name,
            "Пациент: $name\nТелефон: $phone\nВрач: " . ($doctor->name ?? '-') . "\nВремя: " . date('d.m.Y H:i', strtotime($slot->start_datetime))
        );

        wp_send_json_success([
            'message' => 'Вы успешно записаны!',
            'appointment' => [
                'date' => date_i18n('j F Y', strtotime($slot->start_datetime)),
                'time' => date('H:i', strtotime($slot->start_datetime)),
                'doctor' => $doctor->name ?? ''
            ]
        ]);
    }

    /**
     * Шорткод виджета
     */
    public function booking_widget_shortcode($atts) {
        global $wpdb;

        $atts = shortcode_atts(['title' => 'Онлайн-запись'], $atts);
        $doctors = $wpdb->get_results("SELECT * FROM {$this->tables['doctors']} WHERE is_active = 1 ORDER BY name");

        ob_start();
        ?>
        <div class="ident-widget" id="ident-widget">
            <h3 class="ident-widget-title"><?php echo esc_html($atts['title']); ?></h3>

            <!-- Шаг 1: Врач -->
            <div class="ident-step active" data-step="1">
                <div class="ident-step-header"><span class="ident-step-num">1</span> Выберите врача</div>
                <div class="ident-doctors" id="ident-doctors">
                    <?php if (empty($doctors)): ?>
                        <div class="ident-notice">Расписание загружается из IDENT. Настройте выгрузку в программе.</div>
                    <?php else: ?>
                        <?php foreach ($doctors as $doc): ?>
                        <div class="ident-doctor" data-id="<?php echo $doc->ident_id; ?>">
                            <div class="ident-doctor-avatar"><?php echo $doc->photo_url ? '<img src="'.esc_url($doc->photo_url).'">' : '&#128104;&#8205;&#9877;'; ?></div>
                            <div class="ident-doctor-info">
                                <div class="ident-doctor-name"><?php echo esc_html($doc->name); ?></div>
                                <div class="ident-doctor-spec"><?php echo esc_html($doc->specialty); ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Шаг 2: Время -->
            <div class="ident-step" data-step="2">
                <div class="ident-step-header">
                    <span class="ident-step-num">2</span> Выберите время
                    <button class="ident-back" data-to="1">&larr; Назад</button>
                </div>
                <div class="ident-doctor-selected" id="ident-doctor-selected"></div>
                <div class="ident-slots" id="ident-slots"><div class="ident-loading">Загрузка...</div></div>
            </div>

            <!-- Шаг 3: Контакты -->
            <div class="ident-step" data-step="3">
                <div class="ident-step-header">
                    <span class="ident-step-num">3</span> Ваши данные
                    <button class="ident-back" data-to="2">&larr; Назад</button>
                </div>
                <div class="ident-slot-selected" id="ident-slot-selected"></div>
                <form id="ident-form">
                    <?php wp_nonce_field('ident_booking_nonce', 'ident_nonce'); ?>
                    <input type="hidden" name="slot_id" id="ident-slot-id">
                    <input type="text" name="client_name" placeholder="Ваше имя *" required>
                    <input type="tel" name="client_phone" placeholder="Телефон *" required>
                    <input type="email" name="client_email" placeholder="Email">
                    <button type="submit" class="ident-btn">Записаться</button>
                </form>
            </div>

            <!-- Шаг 4: Успех -->
            <div class="ident-step" data-step="4">
                <div class="ident-success">
                    <div class="ident-success-icon">&#10003;</div>
                    <h4>Вы записаны!</h4>
                    <div id="ident-result"></div>
                    <p>Мы свяжемся для подтверждения</p>
                    <button class="ident-btn ident-restart">Новая запись</button>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    public function enqueue_scripts() {
        wp_enqueue_style('ident-widget', plugin_dir_url(__FILE__) . 'assets/widget.css', [], '2.0');
        wp_enqueue_script('ident-widget', plugin_dir_url(__FILE__) . 'assets/widget.js', ['jquery'], '2.0', true);
        wp_localize_script('ident-widget', 'identAjax', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('ident_booking_nonce')
        ]);
    }

    public function add_admin_menu() {
        add_menu_page('IDENT', 'IDENT', 'manage_options', 'ident', [$this, 'admin_page'], 'dashicons-calendar-alt', 30);
        add_submenu_page('ident', 'Заявки', 'Заявки', 'manage_options', 'ident-tickets', [$this, 'tickets_page']);
        add_submenu_page('ident', 'Расписание', 'Расписание', 'manage_options', 'ident-schedule', [$this, 'schedule_page']);
        add_submenu_page('ident', 'Настройки', 'Настройки', 'manage_options', 'ident-settings', [$this, 'settings_page']);
    }

    public function register_settings() {
        register_setting('ident_settings', 'ident_api_key');
        register_setting('ident_settings', 'ident_admin_email');
    }

    public function admin_page() {
        global $wpdb;
        $api_url = home_url('/wp-json/ident/v1/');
        $api_key = get_option('ident_api_key');
        $stats = [
            'tickets' => $wpdb->get_var("SELECT COUNT(*) FROM {$this->tables['tickets']}"),
            'unsynced' => $wpdb->get_var("SELECT COUNT(*) FROM {$this->tables['tickets']} WHERE is_synced = 0"),
            'doctors' => $wpdb->get_var("SELECT COUNT(*) FROM {$this->tables['doctors']}"),
            'slots' => $wpdb->get_var("SELECT COUNT(*) FROM {$this->tables['intervals']} WHERE start_datetime >= NOW() AND is_busy = 0")
        ];
        ?>
        <div class="wrap">
            <h1>IDENT Интеграция v2.0</h1>
            <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:15px;margin:20px 0;">
                <div style="background:#fff;padding:20px;border-radius:8px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.1)">
                    <div style="font-size:32px;font-weight:bold;color:#0073aa"><?php echo $stats['tickets']; ?></div>
                    <div style="color:#666">Заявок</div>
                </div>
                <div style="background:#fff;padding:20px;border-radius:8px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.1)">
                    <div style="font-size:32px;font-weight:bold;color:#dc3232"><?php echo $stats['unsynced']; ?></div>
                    <div style="color:#666">Не синхр.</div>
                </div>
                <div style="background:#fff;padding:20px;border-radius:8px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.1)">
                    <div style="font-size:32px;font-weight:bold;color:#46b450"><?php echo $stats['doctors']; ?></div>
                    <div style="color:#666">Врачей</div>
                </div>
                <div style="background:#fff;padding:20px;border-radius:8px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.1)">
                    <div style="font-size:32px;font-weight:bold;color:#00a0d2"><?php echo $stats['slots']; ?></div>
                    <div style="color:#666">Свободных слотов</div>
                </div>
            </div>

            <div style="background:#fff;padding:20px;border-radius:8px;margin:20px 0;box-shadow:0 1px 3px rgba(0,0,0,.1)">
                <h2>Настройки для программы IDENT</h2>
                <table class="form-table">
                    <tr><th>URL получения заявок:</th><td><code><?php echo $api_url; ?>GetTickets</code></td></tr>
                    <tr><th>URL отправки расписания:</th><td><code><?php echo $api_url; ?>PostTimeTable</code></td></tr>
                    <tr><th>Ключ API:</th><td><code><?php echo $api_key; ?></code></td></tr>
                    <tr><th>Header:</th><td><code>IDENT-Integration-Key: <?php echo $api_key; ?></code></td></tr>
                </table>
            </div>

            <div style="background:#fff;padding:20px;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.1)">
                <h2>Виджет онлайн-записи</h2>
                <p>Шорткод для вставки на страницу:</p>
                <code style="display:block;background:#f5f5f5;padding:15px;border-radius:4px">[ident_booking title="Записаться на приём"]</code>
            </div>

            <div style="background:#fff3cd;padding:20px;border-radius:8px;margin:20px 0;box-shadow:0 1px 3px rgba(0,0,0,.1);border-left:4px solid #ffc107">
                <h2 style="margin-top:0">Тестовый режим (Mock)</h2>
                <p>Нет доступа к IDENT? Загрузите тестовые данные для демонстрации виджета:</p>
                <button id="ident-load-mock" class="button button-primary" style="margin-top:10px">
                    Загрузить тестовые данные (5 врачей, 14 дней расписания)
                </button>
                <span id="ident-mock-result" style="margin-left:15px"></span>
                <script>
                jQuery(function($){
                    $('#ident-load-mock').on('click', function(){
                        var $btn = $(this);
                        $btn.prop('disabled', true).text('Загрузка...');
                        $.post(ajaxurl, {action: 'ident_load_mock', _wpnonce: '<?php echo wp_create_nonce("ident_mock"); ?>'}, function(r){
                            if(r.success){
                                $('#ident-mock-result').html('<span style="color:green">✓ ' + r.data.message + '</span>');
                                setTimeout(function(){ location.reload(); }, 1500);
                            } else {
                                $('#ident-mock-result').html('<span style="color:red">Ошибка</span>');
                            }
                            $btn.prop('disabled', false).text('Загрузить тестовые данные');
                        });
                    });
                });
                </script>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX: Загрузка тестовых данных
     */
    public function ajax_load_mock() {
        check_ajax_referer('ident_mock', '_wpnonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Нет прав']);
        }

        require_once plugin_dir_path(__FILE__) . 'mock-data.php';
        $result = IDENT_Mock_Data::install();

        wp_send_json_success([
            'message' => "Загружено: {$result['doctors']} врачей, {$result['slots']} слотов",
            'data' => $result
        ]);
    }

    public function tickets_page() {
        global $wpdb;
        $tickets = $wpdb->get_results("
            SELECT t.*, d.name as doctor_name
            FROM {$this->tables['tickets']} t
            LEFT JOIN {$this->tables['doctors']} d ON t.doctor_id = d.ident_id
            ORDER BY t.created_at DESC LIMIT 50
        ");
        ?>
        <div class="wrap">
            <h1>Заявки</h1>
            <table class="wp-list-table widefat striped">
                <thead><tr><th>ID</th><th>Дата</th><th>Пациент</th><th>Телефон</th><th>Врач</th><th>Время приёма</th><th>Статус</th></tr></thead>
                <tbody>
                <?php foreach ($tickets as $t): ?>
                <tr>
                    <td><?php echo $t->id; ?></td>
                    <td><?php echo date('d.m.Y H:i', strtotime($t->created_at)); ?></td>
                    <td><strong><?php echo esc_html($t->client_name); ?></strong></td>
                    <td><?php echo esc_html($t->client_phone); ?></td>
                    <td><?php echo esc_html($t->doctor_name ?: '-'); ?></td>
                    <td><?php echo $t->slot_datetime ? date('d.m.Y H:i', strtotime($t->slot_datetime)) : '-'; ?></td>
                    <td><?php echo $t->is_synced ? '<span style="color:green">&#10003;</span>' : '<span style="color:orange">&#9679;</span>'; ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function schedule_page() {
        global $wpdb;
        $doctors = $wpdb->get_results("SELECT * FROM {$this->tables['doctors']} ORDER BY name");
        $slots = $wpdb->get_results("
            SELECT i.*, d.name as doctor_name
            FROM {$this->tables['intervals']} i
            LEFT JOIN {$this->tables['doctors']} d ON i.doctor_id = d.ident_id
            WHERE i.start_datetime >= NOW()
            ORDER BY i.start_datetime LIMIT 100
        ");
        ?>
        <div class="wrap">
            <h1>Расписание</h1>
            <p>Врачей: <strong><?php echo count($doctors); ?></strong> | Слотов: <strong><?php echo count($slots); ?></strong></p>
            <?php if (empty($slots)): ?>
            <div class="notice notice-warning"><p>Расписание не загружено. Настройте выгрузку в IDENT → Настройки → Интеграции.</p></div>
            <?php else: ?>
            <table class="wp-list-table widefat striped">
                <thead><tr><th>Врач</th><th>Дата</th><th>Время</th><th>Статус</th></tr></thead>
                <tbody>
                <?php foreach ($slots as $s): ?>
                <tr>
                    <td><?php echo esc_html($s->doctor_name); ?></td>
                    <td><?php echo date('d.m.Y', strtotime($s->start_datetime)); ?></td>
                    <td><?php echo date('H:i', strtotime($s->start_datetime)); ?></td>
                    <td><?php echo $s->is_busy ? '<span style="color:red">Занято</span>' : '<span style="color:green">Свободно</span>'; ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
        <?php
    }

    public function settings_page() {
        ?>
        <div class="wrap">
            <h1>Настройки</h1>
            <form method="post" action="options.php">
                <?php settings_fields('ident_settings'); ?>
                <table class="form-table">
                    <tr><th>API Ключ</th><td><input type="text" name="ident_api_key" value="<?php echo esc_attr(get_option('ident_api_key')); ?>" class="regular-text"></td></tr>
                    <tr><th>Email уведомлений</th><td><input type="email" name="ident_admin_email" value="<?php echo esc_attr(get_option('ident_admin_email', get_option('admin_email'))); ?>" class="regular-text"></td></tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}

IDENT_Integration::get_instance();
