<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cookie сайта: таблица для страницы политики cookie и поиск cookie, которых плагин не знает.
 *
 * Таблица собирается сама из того, что действительно работает на сайте: счётчиков
 * из настроек, сервисов, найденных на страницах при автоблокировке, и cookie,
 * которые владелец сайта добавил вручную. Поэтому её не нужно переписывать
 * после каждого нового счётчика.
 *
 * Поиск не сканирует сайт роботом: скрипт страницы настроек читает имена cookie
 * из браузера администратора. Сервер cookie не читает и не хранит, поэтому cookie
 * входа WordPress (они HttpOnly, скриптам не видны) в список попасть не могут.
 */
final class Enkrat_Cookie_Cookies
{
    /**
     * Префиксы cookie самого WordPress: посетителям сайта они не ставятся. Префикс
     * wordpress без подчёркивания отсекает и старые wordpressuser_ и wordpresspass_.
     */
    public const WP_PREFIXES = ['wordpress', 'wp-settings-', 'wp_lang', 'wp-postpass_'];

    /**
     * First-party cookie известных сервисов: имя => срок хранения. Срок записан кодом
     * (30min, 24h, 90d, 13mo, 2y, session) и переводится в текст при выводе.
     * Сроки - по документации сервисов, а где её нет (VK, Calltouch, Roistat, UET, X,
     * Pinterest, Seznam) - по их текущему коду (октябрь 2026). Roistat срок визита
     * берёт из настроек проекта, здесь его значение по умолчанию.
     */
    private const CATALOG = [
        'yandex_metrika' => ['_ym_uid' => '1y', '_ym_d' => '1y', '_ym_isad' => '20h', '_ym_visorc*' => '30min', '_ym_metrika_enabled' => '60min', '_ym_hostIndex' => '1d'],
        'google_analytics' => ['_ga' => '2y', '_ga_*' => '2y', '_gid' => '24h', '_gat_*' => '1min'],
        'google_ads' => ['_gcl_au' => '90d', '_gcl_aw' => '90d', '_gcl_gs' => '90d', '_gcl_dc' => '90d', '_gac_*' => '90d'],
        'meta_pixel' => ['_fbp' => '90d', '_fbc' => '90d'],
        'tiktok_pixel' => ['_ttp' => '13mo', 'ttcsid' => '13mo', 'ttcsid_*' => '13mo', '_tt_enable_cookie' => '13mo'],
        'microsoft_ads' => ['_uetsid' => '1d', '_uetvid' => '13mo', '_uetmsclkid' => '90d'],
        'linkedin_insight' => ['li_fat_id' => '30d', 'li_giant' => '7d', 'li_adsId' => '180d'],
        'pinterest_tag' => ['_pin_unauth' => '1y', '_epik' => '1y', '_derived_epik' => '1y'],
        'x_pixel' => ['_twclid' => '13mo', '_twpid' => '13mo'],
        'seznam_sklik' => ['sid' => '30d', 'udid' => '30d', 'sznaiid' => '30d'],
        'vk_ads' => ['tmr_lvid' => '333d', 'tmr_lvidTS' => '333d', 'tmr_detect' => '1d', 'domain_sid' => '7d'],
        'hotjar' => ['_hjSessionUser_*' => '1y', '_hjSession_*' => '30min', '_hjTLDTest' => 'session'],
        'clarity' => ['_clck' => '1y', '_clsk' => '1d'],
        'calltouch' => ['_ct' => '5y', '_ct_client_global_id' => '5y', '_ct_session_id' => 'session', '_ct_site_id' => 'session', 'cted' => 'session'],
        'roistat' => ['roistat_visit' => '7d', 'roistat_first_visit' => '10y', 'roistat_marker' => '7d'],
    ];

    /** Назначение cookie по виду сервиса: формулировки общие, чтобы таблица читалась одинаково. */
    private const PURPOSES = [
        'yandex_metrika' => 'analytics',
        'google_analytics' => 'analytics',
        'google_ads' => 'advertising',
        'meta_pixel' => 'advertising',
        'tiktok_pixel' => 'advertising',
        'microsoft_ads' => 'advertising',
        'linkedin_insight' => 'advertising',
        'pinterest_tag' => 'advertising',
        'x_pixel' => 'advertising',
        'seznam_sklik' => 'advertising',
        'vk_ads' => 'advertising',
        'hotjar' => 'recording',
        'clarity' => 'recording',
        'calltouch' => 'calls',
        'roistat' => 'calls',
    ];

    private Enkrat_Cookie_Settings $settings;

    public function __construct(Enkrat_Cookie_Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Подключает шорткод [enkrat_cookie_table].
     */
    public function register(): void
    {
        add_shortcode('enkrat_cookie_table', [$this, 'shortcode']);
    }

    /**
     * Шорткод [enkrat_cookie_table]: таблица cookie по категориям для страницы политики.
     *
     * Стилей у таблицы нет намеренно: она наследует оформление таблиц темы.
     */
    public function shortcode(): string
    {
        $html = '';

        foreach ($this->table() as $category => $rows) {
            $body = '';
            foreach ($rows as [$name, $service, $purpose, $lifetime]) {
                $body .= sprintf(
                    '<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    esc_html($name),
                    esc_html($service),
                    esc_html($purpose),
                    esc_html($lifetime)
                );
            }

            $html .= sprintf(
                '<section class="enkrat-cookie-table__section"><h3 class="enkrat-cookie-table__title">%s</h3><p class="enkrat-cookie-table__description">%s</p>'
                . '<table class="enkrat-cookie-table__table"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>%s</tbody></table></section>',
                esc_html($this->settings->category_text($category, 'title')),
                esc_html($this->settings->category_text($category, 'description')),
                esc_html__('Cookie', 'enkrat-cookie'),
                esc_html__('Service', 'enkrat-cookie'),
                esc_html__('Purpose', 'enkrat-cookie'),
                esc_html__('Lifetime', 'enkrat-cookie'),
                $body
            );
        }

        // Safari урезает cookie из скриптов до 7 дней, Chrome - до 400: срок в таблице - верхняя граница.
        $html .= '<p class="enkrat-cookie-table__note">' . esc_html__('Lifetimes are maximums: the browser may delete a cookie earlier.', 'enkrat-cookie') . '</p>';

        return '<div class="enkrat-cookie-table">' . $html . '</div>';
    }

    /**
     * Строки таблицы по категориям: [имя, сервис, назначение, срок].
     *
     * @return array<string, array<int, array{0: string, 1: string, 2: string, 3: string}>>
     */
    public function table(): array
    {
        $rows = [];

        // Своя cookie плагина: без неё выбор посетителя не запомнить.
        $rows['necessary'][Enkrat_Cookie_Frontend::COOKIE] = [
            Enkrat_Cookie_Frontend::COOKIE,
            __('This website', 'enkrat-cookie'),
            __('Remembers the visitor’s cookie choice', 'enkrat-cookie'),
            $this->lifetime((int) $this->settings->get('lifetime') . 'd'),
        ];

        $services = Enkrat_Cookie_Services::all();
        foreach ($this->services_in_use() as $id) {
            $category = (string) ($services[$id]['category'] ?? 'analytics');
            foreach (self::CATALOG[$id] ?? [] as $name => $lifetime) {
                $rows[$category][$name] = [$name, Enkrat_Cookie_Services::name($id), $this->purpose($id), $this->lifetime($lifetime)];
            }
        }

        foreach ($this->settings->custom_cookies() as [$name, $category, $lifetime, $purpose]) {
            $rows[$category][$name] = [$name, __('This website', 'enkrat-cookie'), $purpose, $lifetime];
        }

        // Порядок категорий как в окне настроек баннера, внутри - по имени cookie.
        $table = [];
        foreach (Enkrat_Cookie_Settings::ALL_CATEGORIES as $category) {
            if (!empty($rows[$category])) {
                ksort($rows[$category], SORT_NATURAL | SORT_FLAG_CASE);
                $table[$category] = array_values($rows[$category]);
            }
        }

        return $table;
    }

    /**
     * Шаблоны всех cookie, которые плагин уже знает: шаблон => кто её ставит.
     * Звёздочка в конце шаблона означает любое продолжение имени.
     *
     * @return array<string, string>
     */
    public function known_patterns(): array
    {
        $known = [Enkrat_Cookie_Frontend::COOKIE => __('This website', 'enkrat-cookie')];

        // Имена из каталога узнаются только у сервисов, которые есть на сайте: у Seznam,
        // например, cookie называется sid, а так же может называться сессия самого сайта.
        $in_use = array_flip($this->services_in_use());
        foreach (Enkrat_Cookie_Services::all() as $id => $service) {
            $catalog = isset($in_use[$id]) ? array_keys(self::CATALOG[$id] ?? []) : [];
            foreach (array_merge($catalog, $service['cookies']) as $pattern) {
                $known[$pattern] = Enkrat_Cookie_Services::name($id);
            }
        }
        foreach ($this->settings->custom_cookies() as [$name]) {
            $known[$name] = __('Your list', 'enkrat-cookie');
        }

        return $known;
    }

    /**
     * Сервисы, которые работают на сайте: счётчики из настроек и найденные на страницах.
     *
     * @return string[]
     */
    private function services_in_use(): array
    {
        $ids = array_keys(Enkrat_Cookie_Blocker::detected());

        $integrations = ['ym_id' => 'yandex_metrika', 'ga_id' => 'google_analytics', 'vk_id' => 'vk_ads'];
        foreach ($integrations as $key => $id) {
            if ('' !== (string) $this->settings->get($key)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique(array_map('strval', $ids)));
    }

    private function purpose(string $service): string
    {
        $purposes = [
            'analytics' => __('Web analytics: how visitors use the site', 'enkrat-cookie'),
            'advertising' => __('Advertising: measuring ads and showing relevant ads', 'enkrat-cookie'),
            'recording' => __('Session recordings and heatmaps', 'enkrat-cookie'),
            'calls' => __('Call tracking and marketing analytics', 'enkrat-cookie'),
        ];

        return $purposes[self::PURPOSES[$service] ?? 'analytics'];
    }

    /**
     * Срок хранения текстом: 30min - «30 минут», 2y - «2 года», session - «до закрытия браузера».
     */
    private function lifetime(string $spec): string
    {
        if ('session' === $spec) {
            return __('Until the browser is closed', 'enkrat-cookie');
        }
        if (1 !== preg_match('/^(\d+)(min|h|d|mo|y)$/', $spec, $match)) {
            return $spec;
        }

        $count = (int) $match[1];
        switch ($match[2]) {
            case 'min':
                /* translators: %d: number of minutes. */
                return sprintf(_n('%d minute', '%d minutes', $count, 'enkrat-cookie'), $count);
            case 'h':
                /* translators: %d: number of hours. */
                return sprintf(_n('%d hour', '%d hours', $count, 'enkrat-cookie'), $count);
            case 'd':
                /* translators: %d: number of days. */
                return sprintf(_n('%d day', '%d days', $count, 'enkrat-cookie'), $count);
            case 'mo':
                /* translators: %d: number of months. */
                return sprintf(_n('%d month', '%d months', $count, 'enkrat-cookie'), $count);
            default:
                /* translators: %d: number of years. */
                return sprintf(_n('%d year', '%d years', $count, 'enkrat-cookie'), $count);
        }
    }
}
