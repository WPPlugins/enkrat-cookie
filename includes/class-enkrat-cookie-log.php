<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Журнал согласий.
 *
 * Обязанность доказать получение согласия лежит на операторе (ст. 9 152-ФЗ), поэтому
 * каждое решение посетителя записывается: когда, какие категории, на какой редакции
 * настроек и на какой странице.
 *
 * IP, User-Agent и идентификатор посетителя НЕ сохраняются: это самостоятельные
 * персональные данные, и для их хранения нужны отдельное основание и срок.
 * По той же причине из адреса страницы отрезается query string - в нём бывают
 * email, телефоны и UTM-метки конкретного человека.
 */
final class Enkrat_Cookie_Log
{
    /** Версия 3: схема та же, удаляется список cookie, который до 1.2.7 собирал сервер. */
    public const DB_VERSION = '3';
    public const DB_OPTION = 'enkrat_cookie_db_version';
    public const CRON_HOOK = 'enkrat_cookie_cleanup';
    public const ACTIONS = ['accept_all', 'reject_all', 'custom', 'notice'];

    /** Решений с одного IP в минуту. Живой посетитель делает одно-два. */
    private const RATE_LIMIT = 10;

    private Enkrat_Cookie_Settings $settings;

    public function __construct(Enkrat_Cookie_Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Полное имя таблицы журнала.
     */
    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'enkrat_cookie_log';
    }

    /**
     * Активация плагина: таблица и ежедневная очистка.
     */
    public static function activate(): void
    {
        self::install_table();

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }

        // В версии 1.0 список найденных сервисов не автозагружался и стоил
        // отдельного запроса к базе на каждой странице с трекером. Функция есть
        // только с WordPress 6.4, на 6.3 этот запрос остаётся.
        if (function_exists('wp_set_option_autoload') && false !== get_option(Enkrat_Cookie_Blocker::DETECTED_OPTION)) {
            wp_set_option_autoload(Enkrat_Cookie_Blocker::DETECTED_OPTION, true);
        }

        // До 1.2.7 сервер запоминал имена cookie из запросов к админке. Теперь список
        // строится в браузере, а сохранённые имена больше не нужны.
        delete_option('enkrat_cookie_seen');
    }

    /**
     * Деактивация плагина: снимает cron, данные журнала сохраняются.
     */
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /**
     * Создаёт или обновляет таблицу журнала.
     */
    public static function install_table(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table();
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            action VARCHAR(16) NOT NULL DEFAULT '',
            categories VARCHAR(255) NOT NULL DEFAULT '',
            revision INT UNSIGNED NOT NULL DEFAULT 0,
            page_url VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) {$charset};");

        // Автозагрузка: версия сверяется на каждой странице админки.
        update_option(self::DB_OPTION, self::DB_VERSION, true);
    }

    /**
     * Подключает REST-маршрут, очистку и экспорт.
     */
    public function register(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action(self::CRON_HOOK, [$this, 'cleanup']);
        add_action('admin_post_enkrat_cookie_export', [$this, 'export_csv']);
        add_action('admin_init', [$this, 'maybe_upgrade']);
    }

    /**
     * Создаёт таблицу, если плагин обновили без повторной активации.
     */
    public function maybe_upgrade(): void
    {
        if (get_option(self::DB_OPTION) !== self::DB_VERSION) {
            self::activate();
        }
    }

    /**
     * Регистрирует POST /wp-json/enkrat-cookie/v1/consent.
     */
    public function register_routes(): void
    {
        register_rest_route('enkrat-cookie/v1', '/consent', [
            'methods' => 'POST',
            'callback' => [$this, 'handle'],
            // Посетитель не авторизован, а страница может отдаваться из полностраничного
            // кеша, поэтому nonce здесь неприменим. Защита - строгая валидация и лимит частоты.
            'permission_callback' => '__return_true',
            'args' => [
                'action' => [
                    'type' => 'string',
                    'enum' => self::ACTIONS,
                    'required' => true,
                ],
                'categories' => [
                    'type' => 'object',
                    'default' => [],
                ],
                'rev' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'default' => 0,
                ],
                'url' => [
                    'type' => 'string',
                    'maxLength' => 2048,
                    'default' => '',
                ],
            ],
        ]);
    }

    /**
     * Записывает решение посетителя.
     *
     * @param WP_REST_Request $request Запрос с полями action, categories, rev, url.
     */
    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        if (!$this->settings->get('enabled') || !$this->settings->get('log')) {
            return new WP_REST_Response(null, 204);
        }

        if (!$this->rate_limit_ok()) {
            return new WP_REST_Response(['error' => 'rate_limited'], 429);
        }

        // Тип и диапазон полей уже проверены схемой маршрута.
        $action = (string) $request['action'];

        // Категории сверяются с серверным списком: браузеру доверять нельзя.
        $categories = [];
        $raw = is_array($request['categories']) ? $request['categories'] : [];
        foreach ($this->settings->enabled_categories() as $id) {
            $categories[$id] = !empty($raw[$id]);
        }

        // Редакции из будущего не бывает: такое значение прислал не баннер.
        $revision = min((int) $request['rev'], (int) $this->settings->get('revision'));

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own consent log table, there is no WordPress API for it.
        $wpdb->insert(
            self::table(),
            [
                'created_at' => current_time('mysql', true),
                'action' => $action,
                'categories' => (string) wp_json_encode($categories),
                'revision' => $revision,
                'page_url' => $this->clean_url((string) $request['url']),
            ],
            ['%s', '%s', '%s', '%d', '%s']
        );

        return new WP_REST_Response(['ok' => true], 201);
    }

    /**
     * Удаляет записи старше срока хранения из настроек.
     */
    public function cleanup(): void
    {
        global $wpdb;

        $days = (int) $this->settings->get('log_retention');
        if ($days <= 0) {
            return;
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own consent log table; a log is not cached.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', self::table(), $cutoff));
    }

    /**
     * Количество решений по типам за последние дни.
     *
     * @param int $days Период в днях.
     * @return array<string, int> action => количество, плюс ключ total.
     */
    public function stats(int $days = 30): array
    {
        global $wpdb;

        $since = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own consent log table; a log is not cached.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT action, COUNT(*) AS total FROM %i WHERE created_at >= %s GROUP BY action', self::table(), $since), ARRAY_A);

        $stats = array_fill_keys(self::ACTIONS, 0);
        foreach ((array) $rows as $row) {
            $stats[$row['action']] = (int) $row['total'];
        }
        $stats['total'] = array_sum($stats);

        return $stats;
    }

    /**
     * Последние записи журнала.
     *
     * @param int $limit Количество записей.
     * @return array<int, array<string, string>>
     */
    public function latest(int $limit = 20): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own consent log table; a log is not cached.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::table(), $limit), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Выгрузка журнала в CSV (admin-post.php?action=enkrat_cookie_export).
     */
    public function export_csv(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to export the consent log.', 'enkrat-cookie'), 403);
        }
        check_admin_referer('enkrat_cookie_export');

        global $wpdb;
        $table = self::table();

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="enkrat-cookie-log-' . gmdate('Y-m-d') . '.csv"');

        // BOM нужен Excel, иначе кириллица и UTF-8 откроются кракозябрами.
        echo "\xEF\xBB\xBF";

        // Поток ответа, а не файл: PHP закроет его сам при завершении запроса.
        $out = fopen('php://output', 'w');
        // Экранирующий символ задан явно (пустой - кавычки удваиваются, как в RFC 4180):
        // без него PHP 8.4 пишет предупреждение об устаревании прямо в скачиваемый файл.
        fputcsv($out, ['id', 'created_at_utc', 'action', 'categories', 'revision', 'page_url'], ';', '"', '');

        $last_id = 0;
        do {
            // Пачками, чтобы большой журнал не съел память.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own consent log table; a log is not cached.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT 2000', $table, $last_id), ARRAY_A);
            foreach ((array) $rows as $row) {
                fputcsv($out, [$row['id'], $row['created_at'], $row['action'], $row['categories'], $row['revision'], $row['page_url']], ';', '"', '');
                $last_id = (int) $row['id'];
            }
        } while (!empty($rows));

        exit;
    }

    /**
     * Ограничение частоты по хешу IP. Сам IP не сохраняется, транзиент живёт минуту.
     */
    private function rate_limit_ok(): bool
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        if ('' === $ip) {
            return true;
        }

        $key = 'enkrat_cookie_rl_' . wp_hash($ip, 'nonce');
        $count = (int) get_transient($key);

        if ($count >= self::RATE_LIMIT) {
            return false;
        }

        set_transient($key, $count + 1, MINUTE_IN_SECONDS);

        return true;
    }

    /**
     * Оставляет от адреса только схему, хост и путь, и только для своего сайта.
     */
    private function clean_url(string $url): string
    {
        $parts = wp_parse_url($url);
        $home = wp_parse_url(home_url());

        if (!is_array($parts) || empty($parts['host']) || $parts['host'] !== ($home['host'] ?? '')) {
            return '';
        }

        // Порт - часть адреса сайта: без него запись с сайта на нестандартном порту вела бы не туда.
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $clean = ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . $port . ($parts['path'] ?? '/');

        return substr(esc_url_raw($clean), 0, 255);
    }
}
