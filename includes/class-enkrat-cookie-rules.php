<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Активные правила блокировки, собранные из реестра сервисов и настроек.
 *
 * Одни и те же правила использует серверный блокировщик (переписывает HTML)
 * и клиентский guard (перехватывает динамически вставленные скрипты),
 * поэтому они собираются в одном месте.
 */
final class Enkrat_Cookie_Rules
{
    private Enkrat_Cookie_Settings $settings;
    private ?array $built = null;

    public function __construct(Enkrat_Cookie_Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Правила для скриптов, пикселей и preconnect: [шаблон, категория, id сервиса].
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    public function script_rules(): array
    {
        return $this->build()['scripts'];
    }

    /**
     * Регулярные выражения для инлайнового кода: [regex, категория, id сервиса].
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    public function code_rules(): array
    {
        return $this->build()['code'];
    }

    /**
     * Правила для встраиваемого контента: [шаблон, категория, id сервиса].
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    public function frame_rules(): array
    {
        return $this->build()['frames'];
    }

    /**
     * Есть ли хоть одно правило - иначе буфер вывода запускать незачем.
     */
    public function has_rules(): bool
    {
        $built = $this->build();

        return [] !== $built['scripts'] || [] !== $built['frames'];
    }

    /**
     * Быстрая проверка: может ли на странице быть хоть один блокируемый тег.
     *
     * Поиск подстроки по всему HTML в разы дешевле разбора каждого тега, а на
     * большинстве страниц сайта трекеров, вставленных в обход плагина, нет.
     * Проверка консервативная: ложное «да» только запускает полный разбор.
     *
     * @param string $html HTML страницы.
     */
    public function might_match(string $html): bool
    {
        foreach ($this->build()['needles'] as $needle) {
            if (false !== strpos($html, $needle)) {
                return true;
            }
        }

        foreach ($this->code_rules() as $rule) {
            if (preg_match($rule[0], $html)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ищет правило, под которое попадает адрес или фрагмент кода.
     *
     * @param string $haystack Адрес скрипта или инлайновый код.
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function match(string $haystack): ?array
    {
        if ('' === $haystack || $this->is_excluded($haystack)) {
            return null;
        }

        foreach ($this->script_rules() as $rule) {
            if (false !== strpos($haystack, $rule[0])) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * То же, что match(), плюс сигнатуры инлайнового кода.
     *
     * @param string $code Содержимое инлайнового скрипта.
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function match_code(string $code): ?array
    {
        $rule = $this->match($code);
        if (null !== $rule || '' === $code || $this->is_excluded($code)) {
            return $rule;
        }

        foreach ($this->code_rules() as $code_rule) {
            if (preg_match($code_rule[0], $code)) {
                return $code_rule;
            }
        }

        return null;
    }

    /**
     * Правило для адреса iframe со встраиваемым контентом.
     *
     * @param string $url Адрес iframe.
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function match_frame(string $url): ?array
    {
        if ('' === $url || $this->is_excluded($url)) {
            return null;
        }

        foreach ($this->frame_rules() as $rule) {
            if (false !== strpos($url, $rule[0])) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Правило по хосту - для preconnect и dns-prefetch, где в адресе нет пути.
     *
     * @param string $url Адрес из link href.
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function match_host(string $url): ?array
    {
        $host = wp_parse_url(0 === strpos($url, '//') ? 'https:' . $url : $url, PHP_URL_HOST);
        if (!is_string($host) || '' === $host) {
            return null;
        }

        foreach ($this->script_rules() as $rule) {
            $rule_host = strtok($rule[0], '/?');
            if (false === $rule_host || false === strpos($rule_host, '.')) {
                continue;
            }
            $subdomain = '.' . $rule_host;
            if ($host === $rule_host || substr($host, -strlen($subdomain)) === $subdomain) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Попадает ли строка под исключения из настроек.
     *
     * @param string $haystack Адрес или код.
     */
    public function is_excluded(string $haystack): bool
    {
        foreach ($this->settings->exclusions() as $exclusion) {
            if (false !== strpos($haystack, $exclusion)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Шаблоны first-party cookie по категориям - для удаления при отзыве согласия.
     *
     * @return array<string, string[]>
     */
    public function cookies_by_category(): array
    {
        $cookies = [];

        foreach (Enkrat_Cookie_Services::all() as $id => $service) {
            if ([] === $service['cookies']) {
                continue;
            }
            $category = $this->category_of($id, $service['category']);
            $cookies[$category] = array_values(array_unique(array_merge($cookies[$category] ?? [], $service['cookies'])));
        }

        // Свои cookie владельца удаляются при отзыве так же, как cookie известных сервисов.
        foreach ($this->settings->custom_cookies() as [$name, $category]) {
            if ('necessary' !== $category) {
                $cookies[$category] = array_values(array_unique(array_merge($cookies[$category] ?? [], [$name])));
            }
        }

        return $cookies;
    }

    /**
     * Сбрасывает собранные правила (после изменения настроек).
     */
    public function flush(): void
    {
        $this->built = null;
    }

    /**
     * Категория сервиса с учётом настроек: категорию GTM выбирает владелец сайта,
     * потому что контейнер может грузить и аналитику, и рекламу.
     */
    private function category_of(string $id, string $default): string
    {
        return 'google_tag_manager' === $id ? (string) $this->settings->get('gtm_category') : $default;
    }

    private function build(): array
    {
        if (null !== $this->built) {
            return $this->built;
        }

        $built = ['scripts' => [], 'code' => [], 'frames' => [], 'needles' => []];

        if (!$this->settings->is_consent_mode()) {
            return $this->built = $built;
        }

        $enabled_categories = $this->settings->enabled_categories();
        $toggles = (array) $this->settings->get('services');
        $autoblock = (bool) $this->settings->get('autoblock');
        $embeds = (bool) $this->settings->get('embeds');

        foreach (Enkrat_Cookie_Services::all() as $id => $service) {
            $is_embed = 'external' === $service['category'];
            if (empty($toggles[$id]) || ($is_embed ? !$embeds : !$autoblock)) {
                continue;
            }

            // Правило на отключённую категорию заблокировало бы сервис навсегда:
            // посетителю негде дать на него согласие.
            $category = $this->category_of($id, $service['category']);
            if (!in_array($category, $enabled_categories, true)) {
                continue;
            }

            foreach ($service['urls'] as $pattern) {
                $built['scripts'][] = [$pattern, $category, $id];
            }
            foreach ($service['code'] as $regex) {
                $built['code'][] = [$regex, $category, $id];
            }
            foreach ($service['frames'] as $pattern) {
                $built['frames'][] = [$pattern, $category, $id];
            }
        }

        if ($autoblock) {
            $custom = [];
            foreach ($this->settings->custom_rules() as [$pattern, $category]) {
                if (in_array($category, $enabled_categories, true)) {
                    $custom[] = [$pattern, $category, 'custom'];
                }
            }
            // Свои правила проверяются первыми: владелец сайта точнее знает, что у него стоит.
            $built['scripts'] = array_merge($custom, $built['scripts']);
        }

        // Для предварительной проверки адрес сокращается до хоста: preconnect
        // и dns-prefetch ссылаются на сервер трекера без пути к скрипту.
        foreach (array_merge($built['scripts'], $built['frames']) as [$pattern]) {
            $host = strtok($pattern, '/?');
            $built['needles'][] = false !== $host && false !== strpos($host, '.') ? $host : $pattern;
        }
        $built['needles'] = array_values(array_unique($built['needles']));

        return $this->built = $built;
    }
}
