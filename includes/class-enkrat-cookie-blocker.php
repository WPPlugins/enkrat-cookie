<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Серверная блокировка: переписывает HTML страницы так, чтобы известные трекеры
 * не загружались до согласия.
 *
 * Скрипт получает type="text/plain" (браузер его не исполняет), а src переносится
 * в data-enkrat-src. Оставленный src браузер скачал бы даже у неисполняемого скрипта,
 * и IP посетителя ушёл бы третьему лицу до согласия.
 *
 * Переписывание не зависит от выбора посетителя - одинаковый HTML для всех, - поэтому
 * совместимо с полностраничным кешем. Решение «запускать или нет» принимает браузер.
 */
final class Enkrat_Cookie_Blocker
{
    public const DETECTED_OPTION = 'enkrat_cookie_detected';

    /**
     * Сколько дней сервис числится найденным после последней встречи на странице.
     * Срок с запасом: страницу из полностраничного кеша PHP не собирает, и время
     * последней встречи не обновляется, пока кеш не пересоберётся.
     */
    public const DETECTED_DAYS = 90;

    private const JS_TYPES = [
        '',
        'module',
        'text/javascript',
        'application/javascript',
        'application/x-javascript',
        'text/x-javascript',
        'text/ecmascript',
        'application/ecmascript',
        'text/jscript',
    ];

    private const LINK_HINTS = ['preload', 'prefetch', 'modulepreload', 'preconnect', 'dns-prefetch'];

    private Enkrat_Cookie_Settings $settings;
    private Enkrat_Cookie_Rules $rules;
    private Enkrat_Cookie_Placeholder $placeholder;
    private Enkrat_Cookie_Builders $builders;

    /** @var array<string, true> Сервисы, найденные на текущей странице. */
    private array $found = [];

    /** @var array<string, string>|null Карта handle → категория, собирается один раз за запрос. */
    private ?array $handles = null;

    public function __construct(Enkrat_Cookie_Settings $settings, Enkrat_Cookie_Rules $rules, Enkrat_Cookie_Placeholder $placeholder, Enkrat_Cookie_Builders $builders)
    {
        $this->settings = $settings;
        $this->rules = $rules;
        $this->placeholder = $placeholder;
        $this->builders = $builders;
    }

    /**
     * Подключает хуки блокировки. В режиме уведомления блокировка не работает.
     */
    public function register(): void
    {
        if (!$this->settings->is_consent_mode()) {
            return;
        }

        add_filter('script_loader_tag', [$this, 'gate_enqueued_script'], 20, 2);

        if ($this->rules->has_rules()) {
            // Последним приоритетом: к этому моменту все редиректы уже отработали.
            add_action('template_redirect', [$this, 'start_buffer'], PHP_INT_MAX);
        }
    }

    /**
     * Подключает переписывание страницы к буферу шаблона WordPress.
     *
     * Буфер шаблона (с WordPress 6.9) WordPress открывает и закрывает сам, плагин
     * только фильтрует готовый HTML. Фильтр должен быть добавлен до подключения
     * шаблона: WordPress открывает буфер, лишь когда у фильтра есть обработчики.
     */
    public function start_buffer(): void
    {
        if ($this->should_skip()) {
            return;
        }

        // Фильтр буфера работает внутри колбэка буфера вывода, где нельзя открыть
        // свой буфер, а заглушка печатает стили через него. Собираем её заранее.
        if ([] !== $this->rules->frame_rules()) {
            $this->placeholder->template();
        }

        if (function_exists('wp_finalize_template_enhancement_output_buffer')) {
            add_filter('wp_template_enhancement_output_buffer', [$this, 'process_page']);
            return;
        }

    }

    /**
     * Переписывает HTML страницы из буфера шаблона.
     *
     * @param string $html HTML страницы.
     * @return string Переписанный HTML.
     */
    public function process_page(string $html): string
    {
        if (false === strpos($html, '<') || !$this->rules->might_match($html)) {
            return $html;
        }

        $result = $this->process($html);
        $this->remember_found();

        return $result;
    }


    /**
     * Переписывает фрагмент HTML.
     *
     * @param string      $html     HTML-фрагмент или страница целиком.
     * @param string|null $category Если задана - блокируются все скрипты фрагмента с этой категорией
     *                              (для своего кода из настроек), иначе только известные трекеры.
     * @return string
     */
    public function process(string $html, ?string $category = null): string
    {
        if (!class_exists('WP_HTML_Tag_Processor') || (false === stripos($html, '<script') && false === stripos($html, '<iframe') && false === stripos($html, '<img') && false === stripos($html, '<link'))) {
            return $html;
        }

        $processor = new WP_HTML_Tag_Processor($html);

        while ($processor->next_tag()) {
            switch ($processor->get_tag()) {
                case 'SCRIPT':
                    $this->handle_script($processor, $category);
                    break;
                case 'IFRAME':
                    $this->handle_frame($processor, $category);
                    break;
                case 'IMG':
                    $this->handle_pixel($processor, $category);
                    break;
                case 'LINK':
                    $this->handle_link($processor, $category);
                    break;
            }
        }

        return $processor->get_updated_html();
    }

    /**
     * Блокирует весь фрагмент HTML под одну категорию. Используется для счётчиков
     * и своего кода, которые плагин выводит сам.
     *
     * @param string $html     HTML со скриптами.
     * @param string $category Категория согласия.
     */
    public function gate(string $html, string $category): string
    {
        return $this->process($html, $category);
    }

    /**
     * Атрибуты заблокированного тега script - то же, что делает с готовым тегом
     * handle_script(), для счётчиков, которые печатаются через wp_print_script_tag().
     *
     * @param array<string, string|bool> $attributes Атрибуты тега.
     * @param string                     $category   Категория согласия.
     * @return array<string, string|bool>
     */
    public function gate_attributes(array $attributes, string $category): array
    {
        if (isset($attributes['src'])) {
            $attributes['data-enkrat-src'] = $attributes['src'];
            unset($attributes['src']);
        }

        return ['type' => 'text/plain', 'data-enkrat-category' => $category] + $attributes;
    }

    /**
     * Блокирует скрипты, подключённые через wp_enqueue_script, по карте handle → категория.
     *
     * Пример в теме:
     *     add_filter('enkrat_cookie_handles', fn($map) => $map + ['my-analytics' => 'analytics']);
     *
     * @param string $tag    HTML тега скрипта.
     * @param string $handle Имя зарегистрированного скрипта.
     */
    public function gate_enqueued_script(string $tag, string $handle): string
    {
        // Фильтр вызывается для каждого скрипта страницы, а карта за запрос не меняется.
        $this->handles ??= (array) apply_filters('enkrat_cookie_handles', []);
        $category = $this->handles[$handle] ?? null;

        // В редакторе конструктора заблокированное не запустится: баннера там нет.
        if (!is_string($category) || !in_array($category, $this->settings->enabled_categories(), true) || $this->builders->active()) {
            return $tag;
        }

        return $this->process($tag, $category);
    }

    private function handle_script(WP_HTML_Tag_Processor $p, ?string $forced): void
    {
        if ($this->is_skipped($p) || !$this->is_javascript($p->get_attribute('type'))) {
            return;
        }

        $src = $p->get_attribute('src');
        $src = is_string($src) ? $src : '';

        if (null !== $forced) {
            $category = $forced;
        } else {
            $rule = '' !== $src ? $this->rules->match($src) : $this->match_inline($p);
            if (null === $rule) {
                return;
            }
            [, $category, $service] = $rule;
            $this->found[$service] = true;
        }

        // Исходный type (например, module) нужен при активации, иначе модуль
        // исполнится как классический скрипт и упадёт на import.
        $type = $p->get_attribute('type');
        if (is_string($type) && '' !== trim($type)) {
            $p->set_attribute('data-enkrat-type', $type);
        }

        $p->set_attribute('type', 'text/plain');
        $p->set_attribute('data-enkrat-category', $category);

        if ('' !== $src) {
            $p->set_attribute('data-enkrat-src', $src);
            $p->remove_attribute('src');
        }
    }

    private function handle_frame(WP_HTML_Tag_Processor $p, ?string $forced): void
    {
        if ($this->is_skipped($p)) {
            return;
        }

        // Ленивые загрузчики держат адрес в data-src и сами переносят его в src,
        // поэтому проверяются все три атрибута.
        foreach (['src', 'data-src', 'data-lazy-src'] as $attribute) {
            $url = $p->get_attribute($attribute);
            if (!is_string($url) || '' === $url) {
                continue;
            }

            if (null !== $forced) {
                $this->neutralize($p, $url, $forced);
                return;
            }

            $rule = $this->rules->match_frame($url);
            if (null !== $rule) {
                $this->neutralize($p, $url, $rule[1]);
                $p->set_attribute('srcdoc', $this->placeholder->html($rule[2]));
                $this->found[$rule[2]] = true;
                return;
            }

            // Служебные iframe трекеров (noscript-версия GTM) - без заглушки, они невидимы.
            $rule = $this->rules->match($url);
            if (null !== $rule) {
                $this->neutralize($p, $url, $rule[1]);
                $this->found[$rule[2]] = true;
                return;
            }
        }
    }

    private function handle_pixel(WP_HTML_Tag_Processor $p, ?string $forced): void
    {
        if ($this->is_skipped($p)) {
            return;
        }

        $src = $p->get_attribute('src');
        if (!is_string($src) || '' === $src) {
            return;
        }

        if (null !== $forced) {
            $this->neutralize($p, $src, $forced);
            return;
        }

        $rule = $this->rules->match($src);
        if (null !== $rule) {
            $this->neutralize($p, $src, $rule[1]);
            $this->found[$rule[2]] = true;
        }
    }

    /**
     * preconnect и dns-prefetch открывают соединение с сервером трекера, preload
     * скачивает сам скрипт - и то и другое передаёт IP до согласия. После согласия
     * подсказки не восстанавливаются: это оптимизация, скрипт загрузится и без неё.
     */
    private function handle_link(WP_HTML_Tag_Processor $p, ?string $forced): void
    {
        $rel = $p->get_attribute('rel');
        $href = $p->get_attribute('href');
        if (!is_string($rel) || !is_string($href) || '' === $href) {
            return;
        }

        $hints = array_intersect(preg_split('/\s+/', strtolower(trim($rel))), self::LINK_HINTS);
        if ([] === $hints) {
            return;
        }

        $is_connection_hint = [] !== array_intersect($hints, ['preconnect', 'dns-prefetch']);
        $rule = $is_connection_hint ? $this->rules->match_host($href) : $this->rules->match($href);

        if (null !== $forced || null !== $rule) {
            $p->set_attribute('data-enkrat-href', $href);
            $p->remove_attribute('href');
        }
    }

    private function neutralize(WP_HTML_Tag_Processor $p, string $url, string $category): void
    {
        $p->set_attribute('data-enkrat-src', $url);
        $p->set_attribute('data-enkrat-category', $category);

        foreach (['src', 'data-src', 'data-lazy-src'] as $attribute) {
            $p->remove_attribute($attribute);
        }
    }

    /**
     * Правило для инлайнового скрипта по его коду.
     *
     * Текст скрипта процессор отдаёт только с WordPress 6.5. На 6.3 и 6.4 инлайновые
     * коды трекеров из темы не распознаются: внешние скрипты по-прежнему блокируются
     * по адресу, а счётчики из настроек плагина запускаются после согласия как обычно.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function match_inline(WP_HTML_Tag_Processor $p): ?array
    {
        if (!method_exists($p, 'get_modifiable_text')) {
            return null;
        }

        return $this->rules->match_code($p->get_modifiable_text());
    }

    /**
     * Уже обработанные теги, теги плагина и явно исключённые разработчиком.
     */
    private function is_skipped(WP_HTML_Tag_Processor $p): bool
    {
        if (null !== $p->get_attribute('data-enkrat-category') || null !== $p->get_attribute('data-enkrat-skip')) {
            return true;
        }

        $id = $p->get_attribute('id');

        return is_string($id) && 0 === strpos($id, 'enkrat-cookie');
    }

    /**
     * @param string|bool|null $type Значение атрибута type: null - атрибута нет, true - без значения.
     */
    private function is_javascript($type): bool
    {
        if (!is_string($type)) {
            return true;
        }

        $type = strtolower(trim(explode(';', $type)[0]));

        return in_array($type, self::JS_TYPES, true);
    }

    private function should_skip(): bool
    {
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_robots() || is_trackback() || is_embed() || is_customize_preview()) {
            return true;
        }

        if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('WP_CLI') && WP_CLI) || wp_is_json_request()) {
            return true;
        }

        // Редакторы конструкторов страниц работают внутри фронтенда; их собственные
        // скрипты блокировать нельзя, а видео и карты на холсте должны быть видны.
        if ($this->builders->active()) {
            return true;
        }

        /**
         * Позволяет отключить переписывание HTML для отдельных запросов.
         *
         * @param bool $skip true - не переписывать страницу.
         */
        return (bool) apply_filters('enkrat_cookie_skip_blocking', false);
    }

    /**
     * Запоминает найденные на странице сервисы - владелец видит их в админке.
     *
     * Пишет в базу, только когда сервис найден впервые или сведения старше суток,
     * чтобы не обновлять опцию на каждом просмотре страницы.
     */
    private function remember_found(): void
    {
        if ([] === $this->found) {
            return;
        }

        // detected() отбрасывает устаревшие записи, поэтому при сохранении они уходят и из базы.
        $detected = self::detected();
        $now = time();
        $changed = false;

        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        // Адрес приходит от посетителя и попадает в опцию: длина ограничена.
        $path = mb_substr((string) strtok($uri, '?#'), 0, 255);

        foreach (array_keys($this->found) as $service) {
            if (!isset($detected[$service]['time']) || $detected[$service]['time'] < $now - DAY_IN_SECONDS) {
                $detected[$service] = ['time' => $now, 'path' => $path];
                $changed = true;
            }
        }

        // Опция маленькая и читается на каждой странице с трекером: из автозагрузки
        // она достаётся без отдельного запроса к базе.
        if ($changed) {
            update_option(self::DETECTED_OPTION, $detected, true);
        }

        $this->found = [];
    }

    /**
     * Сервисы, найденные на страницах сайта: id => ['time' => когда, 'path' => где].
     *
     * Только встреченные за последние DETECTED_DAYS дней: иначе сервис, код которого
     * однажды был на сайте и давно удалён, навсегда остался бы в таблице cookie.
     *
     * @return array<string, array{time: int, path: string}>
     */
    public static function detected(): array
    {
        $detected = get_option(self::DETECTED_OPTION, []);
        if (!is_array($detected)) {
            return [];
        }

        $since = time() - self::DETECTED_DAYS * DAY_IN_SECONDS;
        $fresh = [];
        foreach ($detected as $service => $info) {
            $time = is_array($info) ? (int) ($info['time'] ?? 0) : 0;
            if ($time >= $since) {
                $fresh[(string) $service] = ['time' => $time, 'path' => (string) ($info['path'] ?? '/')];
            }
        }

        return $fresh;
    }

    /**
     * Убирает сервис из найденных. Если его код на сайте остался, блокировщик
     * найдёт его снова при следующем просмотре страницы.
     *
     * @param string $service Идентификатор сервиса.
     */
    public static function forget(string $service): void
    {
        $detected = get_option(self::DETECTED_OPTION, []);
        if (!is_array($detected) || !isset($detected[$service])) {
            return;
        }

        unset($detected[$service]);
        update_option(self::DETECTED_OPTION, $detected, true);
    }
}
