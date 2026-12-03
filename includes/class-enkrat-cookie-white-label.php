<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * White label: плагин под названием агентства, без брендинга студии ENKRAT в админке.
 *
 * Включается на вкладке «Продвинутое» или константой в wp-config.php:
 *
 *     define('ENKRAT_COOKIE_WHITE_LABEL', true);
 *     define('ENKRAT_COOKIE_WHITE_LABEL', [
 *         'name'       => 'Cookie Consent',
 *         'author'     => 'Studio',
 *         'author_uri' => 'https://studio.example/',
 *     ]);
 *
 * Настройку в админке видит любой администратор сайта и может её выключить.
 * Константа главнее настройки и прячет её: клиент агентства даже с правами
 * администратора не узнает о white label и не отключит его.
 *
 * То же можно вернуть из фильтра enkrat_cookie_white_label. Технические имена - папка,
 * cookie, атрибуты data-enkrat-*, JS API - не меняются: от них зависят сохранённые
 * согласия посетителей и код темы.
 */
final class Enkrat_Cookie_White_Label
{
    public const DEFAULT_NAME = 'Enkrat Cookie';

    private Enkrat_Cookie_Settings $settings;

    /** @var array<string, string>|false|null null - ещё не прочитано, false - выключено. */
    private $config = null;

    private bool $locked = false;

    public function __construct(Enkrat_Cookie_Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Подключает хуки списка плагинов и обновлений.
     */
    public function register(): void
    {
        // Включён ли white label, проверяется в обработчиках, а не здесь: фильтр
        // enkrat_cookie_white_label из темы на plugins_loaded ещё не подключён.
        add_filter('all_plugins', [$this, 'plugin_data']);
        // Каталог WordPress.org запрещает плагинам менять сведения об обновлениях,
        // поэтому в его сборке окно «Подробнее» и значок на странице обновлений
        // остаются как есть. Да и править там нечего: сведения отдаёт сам каталог,
        // а фильтр plugins_api срабатывает до запроса к нему.
    }

    /**
     * Включён ли white label.
     */
    public function enabled(): bool
    {
        return false !== $this->config();
    }

    /**
     * White label задан в коде - константой или фильтром. Тогда настройки
     * на вкладке «Продвинутое» нет: её правка всё равно ничего бы не изменила.
     */
    public function locked(): bool
    {
        $this->config();

        return $this->locked;
    }

    /**
     * Название плагина для меню, заголовка страницы и уведомлений.
     */
    public function name(): string
    {
        $config = $this->config();
        if (false === $config) {
            return self::DEFAULT_NAME;
        }

        return '' !== $config['name'] ? $config['name'] : __('Cookie Consent', 'enkrat-cookie');
    }

    /**
     * Название, автор и ссылки в списке плагинов.
     *
     * @param array $plugins Заголовки установленных плагинов.
     * @return array
     */
    public function plugin_data(array $plugins): array
    {
        $file = plugin_basename(ENKRAT_COOKIE_FILE);
        $config = $this->config();
        if (!isset($plugins[$file]) || false === $config) {
            return $plugins;
        }

        $plugins[$file] = array_merge($plugins[$file], [
            'Name' => $this->name(),
            'Title' => $this->name(),
            'Author' => $config['author'],
            'AuthorName' => $config['author'],
            'AuthorURI' => $config['author_uri'],
            'PluginURI' => $config['author_uri'],
        ]);
        if ('' !== $config['description']) {
            $plugins[$file]['Description'] = $config['description'];
        }

        return $plugins;
    }


    /**
     * @return array<string, string>|false
     */
    private function config()
    {
        if (null !== $this->config) {
            return $this->config;
        }

        if (defined('ENKRAT_COOKIE_WHITE_LABEL')) {
            $value = ENKRAT_COOKIE_WHITE_LABEL;
            $this->locked = true;
        } else {
            $saved = (array) $this->settings->get('white_label');
            $value = !empty($saved['enabled']) ? $saved : false;
        }

        /**
         * White label без правки wp-config.php, например из mu-плагина агентства.
         *
         * @param bool|array $value false - выключен, true - нейтральное название,
         *                          массив - name, author, author_uri, description.
         */
        $filtered = apply_filters('enkrat_cookie_white_label', $value);
        // Фильтр, который возвращает значение без изменений, настройку не перекрывает.
        $this->locked = $this->locked || $filtered !== $value;
        $value = $filtered;
        if (true === $value) {
            $value = [];
        }
        if (!is_array($value)) {
            return $this->config = false;
        }

        // Название по умолчанию переводится в name(): переводы до init не загружаются.
        return $this->config = [
            'name' => trim(wp_strip_all_tags((string) ($value['name'] ?? ''))),
            'author' => trim(wp_strip_all_tags((string) ($value['author'] ?? ''))),
            'author_uri' => esc_url_raw((string) ($value['author_uri'] ?? '')),
            'description' => trim(wp_strip_all_tags((string) ($value['description'] ?? ''))),
        ];
    }

}
