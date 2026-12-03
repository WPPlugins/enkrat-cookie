<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Статистика установок для разработчика: сколько сайтов используют плагин и какие версии.
 *
 * Раз в сутки, а также при активации, деактивации и удалении плагин отправляет на
 * enkrat.com адрес сайта, случайный ID установки, версии плагина и WordPress и событие.
 * Больше ничего: ни почты, ни пользователей, ни посетителей, ни журнала, ни настроек.
 *
 * Владелец сайта выключает отправку на вкладке «Продвинутое», агентство - константой
 * ENKRAT_COOKIE_NO_STATS сразу для всех сайтов клиентов.
 */
final class Enkrat_Cookie_Stats
{
    public const OPTION = 'enkrat_cookie_stats';
    public const EVENTS = ['ping', 'activate', 'deactivate', 'delete'];

    private const ENDPOINT = 'https://enkrat.com/updates/stats/ping.php';
    private const PLUGIN = 'enkrat-cookie';

    private Enkrat_Cookie_Settings $settings;
    private string $version;

    public function __construct(Enkrat_Cookie_Settings $settings, string $version)
    {
        $this->settings = $settings;
        $this->version = $version;
    }

    /**
     * Ежедневная отправка.
     */
    public function register(): void
    {
        // Ежедневная задача журнала уже есть у каждой установки. Своё расписание
        // пришлось бы заводить и при обновлении плагина, а хук активации тогда не срабатывает.
        add_action(Enkrat_Cookie_Log::CRON_HOOK, [$this, 'ping']);
    }

    public function ping(): void
    {
        $this->send('ping');
    }

    /**
     * Выключена ли отправка константой: тогда переключателя в админке нет.
     */
    public static function locked(): bool
    {
        return defined('ENKRAT_COOKIE_NO_STATS') && ENKRAT_COOKIE_NO_STATS;
    }

    /**
     * Отправляется ли статистика с этого сайта.
     */
    public function enabled(): bool
    {
        $enabled = !self::locked() && (bool) $this->settings->get('stats') && !$this->is_local(home_url());

        /**
         * Включает или выключает отправку статистики установок из кода.
         *
         * @param bool $enabled Отправлять ли статистику.
         */
        return (bool) apply_filters('enkrat_cookie_send_stats', $enabled);
    }

    /**
     * Отправляет событие установки.
     *
     * Запрос блокирующий, но короткий: неблокирующий HTTPS-запрос к чужому серверу
     * обрывается раньше, чем успевает уйти, а при деактивации и удалении второго шанса нет.
     *
     * @param string $event Одно из EVENTS.
     */
    public function send(string $event): void
    {
        if (!in_array($event, self::EVENTS, true) || !$this->enabled()) {
            return;
        }

        $url = home_url();

        wp_remote_post(defined('ENKRAT_STATS_URL') ? (string) ENKRAT_STATS_URL : self::ENDPOINT, [
            'timeout' => 3,
            'redirection' => 0,
            // Как у модуля обновлений: по умолчанию WordPress дописывает в User-Agent адрес
            // сайта, а он и так в теле запроса.
            'user-agent' => 'WordPress/' . get_bloginfo('version'),
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode([
                'plugin' => self::PLUGIN,
                'id' => $this->install_id($url),
                'url' => $url,
                'event' => $event,
                'version' => $this->version,
                'wp' => get_bloginfo('version'),
            ]),
        ]);
    }

    /**
     * Случайный ID установки. Привязан к адресу сайта: копия сайта на другом домене
     * (стейджинг, переезд) считается отдельной установкой, а не той же самой.
     */
    private function install_id(string $url): string
    {
        $stored = get_option(self::OPTION);
        if (is_array($stored) && ($stored['url'] ?? '') === $url && is_string($stored['id'] ?? null)) {
            return $stored['id'];
        }

        $id = wp_generate_uuid4();
        update_option(self::OPTION, ['id' => $id, 'url' => $url], false);

        return $id;
    }

    /**
     * Локальные копии и сайты разработки - не установки, они только засоряли бы статистику.
     */
    private function is_local(string $url): bool
    {
        if (in_array(wp_get_environment_type(), ['local', 'development'], true)) {
            return true;
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

        return '' === $host
            || 'localhost' === $host
            || false !== filter_var($host, FILTER_VALIDATE_IP)
            || 1 === preg_match('/\.(test|local|localhost|invalid|example)$/', $host);
    }
}
