<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Настройки плагина: значения по умолчанию, чтение и санитизация.
 *
 * Все настройки лежат в одной опции-массиве, форма в админке отправляет её целиком.
 *
 * Тексты баннера, которые владелец не менял, хранятся пустыми и подставляются
 * из перевода в момент вывода. Так баннер говорит на языке сайта (и на каждом
 * языке мультиязычного сайта), а смена локали не оставляет старый текст в базе.
 */
final class Enkrat_Cookie_Settings
{
    public const OPTION = 'enkrat_cookie_settings';

    /**
     * Откуда плагин: enkrat - с enkrat.com, wporg - из каталога WordPress.org.
     * Значение подставляет сборка редакции (enkrat-updates/bin/editions.mjs).
     */
    public const EDITION = 'wporg';

    /** Необязательные категории. Категория necessary включена всегда и не настраивается. */
    public const OPTIONAL_CATEGORIES = ['analytics', 'marketing', 'external'];

    public const ALL_CATEGORIES = ['necessary', 'analytics', 'marketing', 'external'];

    /** Однострочные тексты баннера. */
    public const TEXT_KEYS = ['title', 'policy_label', 'cookie_label', 'consent_label', 'btn_accept', 'btn_reject', 'btn_settings', 'btn_save', 'btn_ok', 'modal_title', 'link_label', 'embed_button', 'fab_text'];

    /** Многострочные тексты без разметки. */
    public const TEXTAREA_KEYS = ['modal_intro', 'embed_text'];

    /** Тексты, в которых разрешены ссылки и выделение. */
    public const HTML_KEYS = ['message', 'notice_message'];

    public const ALLOWED_MESSAGE_TAGS = [
        'a' => ['href' => true, 'target' => true, 'rel' => true],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        'br' => [],
    ];

    private ?array $cache = null;
    private ?array $geo = null;
    private ?array $text_defaults = null;
    private ?array $site_text_defaults = null;

    /**
     * Значения по умолчанию.
     *
     * Без вызовов перевода: настройки читаются на plugins_loaded, а переводы
     * до init грузить нельзя. Тексты по умолчанию отдаёт text_defaults().
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        $category = ['title' => '', 'description' => '', 'services' => ''];

        return array_fill_keys(array_merge(self::TEXT_KEYS, self::TEXTAREA_KEYS, self::HTML_KEYS), '') + [
            'enabled' => true,
            'mode' => 'consent',
            'geo_law' => true,
            'geo_rules' => [],
            'geo_other' => 'off',
            'lifetime' => 180,
            'revision' => 1,
            'log' => true,
            'log_retention' => 1095,

            'policy_page' => 0,
            'cookie_page' => 0,
            'consent_page' => 0,

            'layout' => 'bottom-left',
            'theme' => 'light',
            'accent' => '#18181b',
            'radius' => 'md',
            'font' => 'system',
            'buttons' => 'equal',
            'show_icon' => true,
            'scroll_lock' => false,
            'fab' => true,
            'fab_style' => 'icon',
            'fab_position' => 'left',
            'builder_fab' => true,

            'categories' => [
                'necessary' => $category,
                'analytics' => ['enabled' => true] + $category,
                'marketing' => ['enabled' => true] + $category,
                'external' => ['enabled' => false] + $category,
            ],

            'autoblock' => true,
            'embeds' => false,
            'services' => array_fill_keys(Enkrat_Cookie_Services::ids(), true),
            'custom_rules' => '',
            'exclusions' => '',
            'custom_cookies' => '',
            'consent_mode' => true,

            'ym_id' => '',
            'ym_webvisor' => false,
            'ym_clickmap' => true,
            'ym_track_links' => true,
            'ym_accurate_bounce' => true,
            'ga_id' => '',
            'gtm_id' => '',
            'gtm_category' => 'marketing',
            'vk_id' => '',

            'white_label' => ['enabled' => false, 'name' => '', 'author' => '', 'author_uri' => '', 'description' => ''],
            // Каталог WordPress.org разрешает отправку только с согласия владельца сайта
            // (правило 7), поэтому в его сборке статистика выключена, пока её не включат.
            'stats' => 'enkrat' === self::EDITION,
        ];
    }

    /**
     * Все настройки с подставленными значениями по умолчанию.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if (null === $this->cache) {
            $stored = get_option(self::OPTION, []);
            $this->cache = array_replace_recursive($this->defaults(), is_array($stored) ? $stored : []);
        }

        return $this->cache;
    }

    /**
     * Одно значение настройки.
     *
     * @param string $key     Ключ верхнего уровня.
     * @param mixed  $default Значение, если ключа нет.
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        return $this->all()[$key] ?? $default;
    }

    /**
     * Сбрасывает кеш после сохранения опции.
     */
    public function flush(): void
    {
        $this->cache = null;
        $this->geo = null;
    }

    /**
     * Текст баннера: заданный владельцем или перевод текста по умолчанию.
     *
     * @param string $key Ключ из TEXT_KEYS, TEXTAREA_KEYS или HTML_KEYS.
     */
    public function text(string $key): string
    {
        $value = (string) $this->get($key, '');

        return '' !== $value ? $value : (string) ($this->text_defaults()[$key] ?? '');
    }

    /**
     * Название или описание категории с подстановкой перевода по умолчанию.
     *
     * @param string $id    Ключ категории.
     * @param string $field title или description.
     */
    public function category_text(string $id, string $field): string
    {
        $value = (string) ($this->get('categories')[$id][$field] ?? '');

        return '' !== $value ? $value : (string) ($this->text_defaults()['categories'][$id][$field] ?? '');
    }

    /**
     * Тексты по умолчанию на языке текущего запроса.
     *
     * @return array<string, mixed>
     */
    public function text_defaults(): array
    {
        return $this->text_defaults ??= $this->build_text_defaults();
    }

    /**
     * Тексты по умолчанию на языке сайта, а не профиля администратора: форма
     * настроек показывает то, что увидят посетители, и по ним же санитизация
     * узнаёт, что текст не меняли.
     *
     * @return array<string, mixed>
     */
    public function site_text_defaults(): array
    {
        if (null === $this->site_text_defaults) {
            $switched = switch_to_locale(get_locale());
            $this->site_text_defaults = $this->build_text_defaults();
            if ($switched) {
                restore_previous_locale();
            }
        }

        return $this->site_text_defaults;
    }

    private function build_text_defaults(): array
    {
        return [
            'title' => __('We use cookies', 'enkrat-cookie'),
            'message' => __('Necessary cookies keep the site running. We only load analytics and advertising with your consent, and you can change your choice at any time.', 'enkrat-cookie'),
            'notice_message' => __('We use cookies to make the site work properly and web analytics to make it more convenient.', 'enkrat-cookie'),
            'policy_label' => __('Privacy Policy', 'enkrat-cookie'),
            'cookie_label' => __('Cookie Policy', 'enkrat-cookie'),
            'consent_label' => __('Consent to personal data processing', 'enkrat-cookie'),
            'btn_accept' => __('Accept all', 'enkrat-cookie'),
            'btn_reject' => __('Necessary only', 'enkrat-cookie'),
            'btn_settings' => __('Customize', 'enkrat-cookie'),
            'btn_save' => __('Save my choice', 'enkrat-cookie'),
            'btn_ok' => __('Got it', 'enkrat-cookie'),
            'modal_title' => __('Cookie settings', 'enkrat-cookie'),
            'modal_intro' => __('Choose which cookies and services to allow. You can change your decision at any time.', 'enkrat-cookie'),
            'link_label' => __('Cookie settings', 'enkrat-cookie'),
            'embed_text' => __('This content is loaded from a third-party service. When it loads, the service receives your IP address.', 'enkrat-cookie'),
            'embed_button' => __('Allow external services', 'enkrat-cookie'),
            'fab_text' => __('Cookie consent', 'enkrat-cookie'),
            'categories' => [
                'necessary' => [
                    'title' => __('Necessary', 'enkrat-cookie'),
                    'description' => __('Keep the site running: navigation, form submission, security and remembering your choice. They cannot be switched off.', 'enkrat-cookie'),
                ],
                'analytics' => [
                    'title' => __('Analytics', 'enkrat-cookie'),
                    'description' => __('Show how visitors use the site: which pages they open and where they run into difficulties. This helps us make the site better.', 'enkrat-cookie'),
                ],
                'marketing' => [
                    'title' => __('Advertising', 'enkrat-cookie'),
                    'description' => __('Help show ads that may interest you and measure their effectiveness, including on other websites.', 'enkrat-cookie'),
                ],
                'external' => [
                    'title' => __('External services', 'enkrat-cookie'),
                    'description' => __('Videos, maps and other content from third-party websites. When it loads, your IP address is sent to the service.', 'enkrat-cookie'),
                ],
            ],
        ];
    }

    /**
     * Включённые необязательные категории в порядке вывода.
     *
     * @return string[]
     */
    public function enabled_categories(): array
    {
        $categories = $this->get('categories');

        return array_values(array_filter(
            self::OPTIONAL_CATEGORIES,
            static fn(string $id): bool => !empty($categories[$id]['enabled'])
        ));
    }

    /**
     * Нужен ли режим согласия с блокировкой хотя бы части посетителей.
     *
     * С правилами по странам сервер не знает, откуда посетитель: страну определяет
     * браузер. Поэтому страница готовится к самому строгому режиму, а браузер
     * у посетителя из страны без блокировки сразу запускает всё заблокированное.
     */
    public function is_consent_mode(): bool
    {
        return in_array('consent', $this->modes(), true);
    }

    /**
     * Режимы, которые встречаются у посетителей, от строгого к мягкому:
     * consent, notice, off. Без правил по странам режим один.
     *
     * @return string[]
     */
    public function modes(): array
    {
        $mode = (string) $this->get('mode');

        return 'geo' === $mode ? Enkrat_Cookie_Geo::modes(...$this->geo_args()) : [$mode];
    }

    /**
     * Правила по странам для браузера или null, если режим у всех посетителей один.
     *
     * @return array<string, mixed>|null
     */
    public function geo(): ?array
    {
        if (count($this->modes()) < 2) {
            return null;
        }

        return $this->geo ??= Enkrat_Cookie_Geo::client(...$this->geo_args());
    }

    /**
     * Правила по странам из настроек: учитывать ли закон, исключения и режим остальных стран.
     *
     * @return array{0: bool, 1: array<string, string>, 2: string}
     */
    public function geo_args(): array
    {
        return [(bool) $this->get('geo_law'), (array) $this->get('geo_rules'), (string) $this->get('geo_other')];
    }

    /**
     * URL политики обработки ПДн. При 0 берётся страница политики из настроек WordPress.
     */
    public function policy_url(): string
    {
        $page = (int) $this->get('policy_page');
        $url = $page > 0 ? get_permalink($page) : get_privacy_policy_url();

        return is_string($url) ? $url : '';
    }

    /**
     * URL политики cookie или пустая строка, если страница не выбрана.
     */
    public function cookie_policy_url(): string
    {
        return $this->page_url((int) $this->get('cookie_page'));
    }

    /**
     * URL текста согласия на обработку ПДн или пустая строка, если страница не выбрана.
     *
     * В России с 01.09.2025 согласие оформляется отдельно от других документов
     * (ст. 9 152-ФЗ в редакции 156-ФЗ): ссылки только на политику для него мало.
     */
    public function consent_url(): string
    {
        return $this->page_url((int) $this->get('consent_page'));
    }

    private function page_url(int $page): string
    {
        $url = $page > 0 ? get_permalink($page) : '';

        return is_string($url) ? $url : '';
    }

    /**
     * Акцентные цвета для светлой и тёмной темы с читаемым цветом текста на них.
     *
     * Цвет задаёт владелец сайта, и он может не подходить одной из тем: почти чёрная
     * кнопка пропадёт на тёмной карточке, почти белая - на светлой. Такие цвета
     * подменяются нейтральными, а цвет текста выбирается по контрасту.
     *
     * @return array{accent: string, accent_fg: string, accent_dark: string, accent_dark_fg: string}
     */
    public function palette(): array
    {
        $accent = sanitize_hex_color((string) $this->get('accent')) ?: '#18181b';
        $light_bg = '#ffffff';
        $dark_bg = '#18181b';

        $light = $this->contrast($accent, $light_bg) >= 1.6 ? $accent : '#18181b';
        $dark = $this->contrast($accent, $dark_bg) >= 2.2 ? $accent : '#fafafa';

        return [
            'accent' => $light,
            'accent_fg' => $this->readable_on($light),
            'accent_dark' => $dark,
            'accent_dark_fg' => $this->readable_on($dark),
        ];
    }

    private function readable_on(string $background): string
    {
        return $this->contrast('#ffffff', $background) >= $this->contrast('#18181b', $background) ? '#ffffff' : '#18181b';
    }

    private function contrast(string $first, string $second): float
    {
        $a = $this->luminance($first);
        $b = $this->luminance($second);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (3 === strlen($hex)) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $channels = array_map(static function (string $pair): float {
            $value = hexdec($pair) / 255;
            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 0, 6), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    /**
     * Санитизация данных формы настроек.
     *
     * WordPress при первом сохранении вызывает колбэк дважды (update_option → add_option),
     * второй раз - с уже очищенным результатом первого. Поэтому функция идемпотентна:
     * ревизия берётся как максимум из пришедшей и сохранённой, а флаг сброса не сохраняется.
     *
     * @param mixed $input Сырые данные формы.
     * @return array<string, mixed>
     */
    public function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        $old = $this->all();
        $defaults = $this->defaults();
        $out = [];

        $out['enabled'] = !empty($input['enabled']);
        $out['mode'] = $this->choice($input['mode'] ?? '', ['consent', 'notice', 'geo'], $defaults['mode']);
        $out['geo_law'] = !empty($input['geo_law']);
        $out['geo_rules'] = Enkrat_Cookie_Geo::sanitize_rules($input['geo_rules'] ?? []);
        $out['geo_other'] = $this->choice($input['geo_other'] ?? '', Enkrat_Cookie_Geo::MODES, $defaults['geo_other']);
        $out['lifetime'] = $this->int_range($input['lifetime'] ?? 0, 1, 730, $defaults['lifetime']);
        $out['log'] = !empty($input['log']);
        $out['log_retention'] = $this->int_range($input['log_retention'] ?? 0, 30, 3650, $defaults['log_retention']);

        $revision = max((int) $this->scalar($input['revision'] ?? 0), (int) $old['revision'], 1);
        $out['revision'] = !empty($input['reset_consent']) ? $revision + 1 : $revision;

        // Текст, совпадающий с переводом по умолчанию, не сохраняется: иначе он
        // застынет на текущем языке и перестанет переводиться.
        $texts = $this->site_text_defaults();

        foreach (self::TEXT_KEYS as $key) {
            $out[$key] = $this->custom_text(sanitize_text_field($input[$key] ?? ''), $texts[$key]);
        }

        foreach (self::TEXTAREA_KEYS as $key) {
            $out[$key] = $this->custom_text(sanitize_textarea_field($input[$key] ?? ''), $texts[$key]);
        }

        foreach (self::HTML_KEYS as $key) {
            $out[$key] = $this->custom_text(
                trim(wp_kses($this->scalar($input[$key] ?? ''), self::ALLOWED_MESSAGE_TAGS)),
                trim(wp_kses($texts[$key], self::ALLOWED_MESSAGE_TAGS))
            );
        }

        $out['policy_page'] = absint($this->scalar($input['policy_page'] ?? 0));
        $out['cookie_page'] = absint($this->scalar($input['cookie_page'] ?? 0));
        $out['consent_page'] = absint($this->scalar($input['consent_page'] ?? 0));

        $out['layout'] = $this->choice($input['layout'] ?? '', ['bottom-left', 'bottom-right', 'bar'], $defaults['layout']);
        $out['theme'] = $this->choice($input['theme'] ?? '', ['light', 'dark', 'auto'], $defaults['theme']);
        $out['accent'] = sanitize_hex_color($this->scalar($input['accent'] ?? '')) ?: $defaults['accent'];
        $out['radius'] = $this->choice($input['radius'] ?? '', ['none', 'sm', 'md', 'lg'], $defaults['radius']);
        $out['font'] = $this->choice($input['font'] ?? '', ['system', 'inherit'], $defaults['font']);
        $out['buttons'] = $this->choice($input['buttons'] ?? '', ['equal', 'accent'], $defaults['buttons']);
        $out['show_icon'] = !empty($input['show_icon']);
        $out['scroll_lock'] = !empty($input['scroll_lock']);
        $out['fab'] = !empty($input['fab']);
        $out['fab_style'] = $this->choice($input['fab_style'] ?? '', ['icon', 'tab'], $defaults['fab_style']);
        $out['fab_position'] = $this->choice($input['fab_position'] ?? '', ['left', 'right'], $defaults['fab_position']);
        $out['builder_fab'] = !empty($input['builder_fab']);
        $out['categories'] = [];
        foreach (self::ALL_CATEGORIES as $id) {
            $raw = is_array($input['categories'][$id] ?? null) ? $input['categories'][$id] : [];

            $out['categories'][$id] = [
                'title' => $this->custom_text(sanitize_text_field($raw['title'] ?? ''), $texts['categories'][$id]['title']),
                'description' => $this->custom_text(sanitize_textarea_field($raw['description'] ?? ''), $texts['categories'][$id]['description']),
                'services' => sanitize_text_field($raw['services'] ?? ''),
            ];

            if ('necessary' !== $id) {
                $out['categories'][$id]['enabled'] = !empty($raw['enabled']);
            }
        }

        $out['autoblock'] = !empty($input['autoblock']);
        $out['embeds'] = !empty($input['embeds']);

        // Заглушки на видео и картах ведут к согласию на категорию external,
        // без неё посетитель не смог бы их разблокировать.
        if ($out['embeds']) {
            $out['categories']['external']['enabled'] = true;
        }

        $out['services'] = [];
        foreach (Enkrat_Cookie_Services::ids() as $id) {
            $out['services'][$id] = !empty($input['services'][$id]);
        }

        $out['custom_rules'] = $this->sanitize_rules($this->scalar($input['custom_rules'] ?? ''));
        $out['exclusions'] = $this->sanitize_lines($this->scalar($input['exclusions'] ?? ''));
        $out['custom_cookies'] = $this->sanitize_cookies($this->scalar($input['custom_cookies'] ?? ''));
        $out['consent_mode'] = !empty($input['consent_mode']);

        $out['ym_id'] = substr(preg_replace('/\D/', '', $this->scalar($input['ym_id'] ?? '')), 0, 12);
        $out['ym_webvisor'] = !empty($input['ym_webvisor']);
        $out['ym_clickmap'] = !empty($input['ym_clickmap']);
        $out['ym_track_links'] = !empty($input['ym_track_links']);
        $out['ym_accurate_bounce'] = !empty($input['ym_accurate_bounce']);
        $out['ga_id'] = $this->tag_id($input['ga_id'] ?? '', '/^G-[A-Z0-9]{4,16}$/');
        $out['gtm_id'] = $this->tag_id($input['gtm_id'] ?? '', '/^GTM-[A-Z0-9]{4,12}$/');
        $out['gtm_category'] = $this->choice($input['gtm_category'] ?? '', ['analytics', 'marketing'], $defaults['gtm_category']);
        $out['vk_id'] = substr(preg_replace('/\D/', '', $this->scalar($input['vk_id'] ?? '')), 0, 12);

        // Счётчик в выключенной категории не запустился бы никогда: посетителю
        // негде дать на него согласие. Поэтому категория включается вместе со счётчиком.
        $analytics = '' !== $out['ym_id'] || '' !== $out['ga_id'];
        $marketing = '' !== $out['vk_id'];


        if ($analytics) {
            $out['categories']['analytics']['enabled'] = true;
        }
        if ($marketing) {
            $out['categories']['marketing']['enabled'] = true;
        }
        if ('' !== $out['gtm_id']) {
            $out['categories'][$out['gtm_category']]['enabled'] = true;
        }

        // Когда white label задан в коде, его полей в форме нет, и сохранённое
        // в админке остаётся как было - на случай, если константу уберут.
        $white_label = $input['white_label'] ?? null;
        $out['white_label'] = is_array($white_label) ? [
            'enabled' => !empty($white_label['enabled']),
            'name' => sanitize_text_field($white_label['name'] ?? ''),
            'author' => sanitize_text_field($white_label['author'] ?? ''),
            'author_uri' => esc_url_raw(trim($this->scalar($white_label['author_uri'] ?? ''))),
            'description' => sanitize_text_field($white_label['description'] ?? ''),
        ] : $old['white_label'];
        $out['stats'] = !empty($input['stats']);

        $this->flush();

        return $out;
    }

    /**
     * Свои правила блокировки в виде [шаблон, категория].
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function custom_rules(): array
    {
        $rules = [];

        foreach (preg_split('/\r\n|\r|\n/', (string) $this->get('custom_rules')) as $line) {
            [$pattern, $category] = array_map('trim', explode('|', $line, 2) + [1 => 'analytics']);
            if ('' !== $pattern) {
                $rules[] = [$pattern, $category];
            }
        }

        return $rules;
    }

    /**
     * Строки-исключения, скрипты с которыми никогда не блокируются.
     *
     * @return string[]
     */
    public function exclusions(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $this->get('exclusions')))));
    }

    private function sanitize_rules(string $raw): string
    {
        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            [$pattern, $category] = array_map('trim', explode('|', $line, 2) + [1 => '']);
            $pattern = sanitize_text_field($pattern);
            if ('' === $pattern) {
                continue;
            }
            $category = $this->choice($category, self::OPTIONAL_CATEGORIES, 'analytics');
            $lines[] = $pattern . ' | ' . $category;
        }

        return implode("\n", array_unique($lines));
    }

    /**
     * Свои cookie владельца сайта в виде [имя, категория, срок, назначение].
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function custom_cookies(): array
    {
        $cookies = [];

        foreach (preg_split('/\r\n|\r|\n/', (string) $this->get('custom_cookies')) as $line) {
            $parts = array_map('trim', explode('|', $line, 4)) + ['', 'necessary', '', ''];
            if ('' !== $parts[0]) {
                $cookies[] = $parts;
            }
        }

        return $cookies;
    }

    /**
     * Строки «имя | категория | срок | назначение». Имя - символы, допустимые
     * в имени cookie, и * в конце для префикса; неизвестная категория - необходимые.
     */
    private function sanitize_cookies(string $raw): string
    {
        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            [$name, $category, $lifetime, $purpose] = array_map('trim', explode('|', $line, 4)) + ['', '', '', ''];
            $name = (string) preg_replace('/[^A-Za-z0-9_.\-*]/', '', $name);
            if ('' === $name) {
                continue;
            }
            $lines[$name] = implode(' | ', [
                $name,
                $this->choice($category, self::ALL_CATEGORIES, 'necessary'),
                sanitize_text_field($lifetime),
                sanitize_text_field($purpose),
            ]);
        }

        return implode("\n", $lines);
    }

    private function sanitize_lines(string $raw): string
    {
        $lines = array_filter(array_map('sanitize_text_field', preg_split('/\r\n|\r|\n/', $raw)));

        return implode("\n", array_unique($lines));
    }

    private function custom_text(string $value, string $default): string
    {
        return $value === $default ? '' : $value;
    }

    /**
     * Поле формы строкой. Массив на месте строки присылает только подделанный запрос:
     * он считается пустым значением, а не роняет санитизацию ошибкой типа.
     *
     * @param mixed $value Сырое значение поля.
     */
    private function scalar($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function choice($value, array $allowed, string $fallback): string
    {
        $value = is_string($value) ? $value : '';

        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    private function int_range($value, int $min, int $max, int $fallback): int
    {
        $value = (int) $this->scalar($value);

        return $value >= $min && $value <= $max ? $value : $fallback;
    }

    private function tag_id($value, string $pattern): string
    {
        $value = strtoupper(trim($this->scalar($value)));

        return preg_match($pattern, $value) ? $value : '';
    }
}
