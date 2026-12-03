<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Точка сборки плагина: создаёт компоненты и подключает их хуки.
 */
final class Enkrat_Cookie
{
    private static ?self $instance = null;

    /** @var array<string, array<string, bool>>|null */
    private static ?array $allowed_html = null;

    private Enkrat_Cookie_Settings $settings;
    private Enkrat_Cookie_Rules $rules;
    private Enkrat_Cookie_Blocker $blocker;
    private Enkrat_Cookie_Frontend $frontend;
    private Enkrat_Cookie_Log $log;
    private Enkrat_Cookie_Cookies $cookies;
    private Enkrat_Cookie_White_Label $white_label;
    private Enkrat_Cookie_Stats $stats;
    private Enkrat_Cookie_Admin $admin;

    /**
     * Единственный экземпляр плагина.
     */
    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $this->settings = new Enkrat_Cookie_Settings();
        $this->rules = new Enkrat_Cookie_Rules($this->settings);
        $placeholder = new Enkrat_Cookie_Placeholder($this->settings);
        $builders = new Enkrat_Cookie_Builders();
        $this->blocker = new Enkrat_Cookie_Blocker($this->settings, $this->rules, $placeholder, $builders);
        $this->frontend = new Enkrat_Cookie_Frontend($this->settings, $this->rules, $this->blocker, $placeholder, $builders);
        $this->log = new Enkrat_Cookie_Log($this->settings);
        $this->cookies = new Enkrat_Cookie_Cookies($this->settings);
        $this->white_label = new Enkrat_Cookie_White_Label($this->settings);
        $this->stats = new Enkrat_Cookie_Stats($this->settings, ENKRAT_COOKIE_VERSION);
        $this->admin = new Enkrat_Cookie_Admin($this->settings, $this->log, $this->cookies, $this->white_label, $this->stats);
    }

    /**
     * Суффикс файлов ресурсов: минифицированные сборки, исходники - при SCRIPT_DEBUG.
     */
    public static function asset_suffix(): string
    {
        return defined('SCRIPT_DEBUG') && SCRIPT_DEBUG ? '' : '.min';
    }

    /**
     * Разметка для wp_kses() при выводе HTML, собранного плагином: страница
     * настроек и шаблонные функции. Теги записи дополнены полями форм и SVG-значками,
     * которых в wp_kses_allowed_html('post') нет.
     *
     * @return array<string, array<string, bool>>
     */
    public static function allowed_html(): array
    {
        if (null !== self::$allowed_html) {
            return self::$allowed_html;
        }

        $common = array_fill_keys([
            'class', 'id', 'title', 'role', 'hidden', 'tabindex', 'data-*',
            'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden', 'aria-controls',
            'aria-selected', 'aria-expanded', 'aria-current', 'aria-live', 'aria-pressed', 'aria-checked', 'aria-disabled',
        ], true);
        $svg = ['fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'transform'];

        $tags = [
            'a' => ['href', 'target', 'rel', 'download'],
            'button' => ['type', 'name', 'value', 'disabled', 'form'],
            'input' => ['type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'min', 'max', 'step', 'maxlength', 'minlength', 'pattern', 'inputmode', 'autocomplete', 'spellcheck', 'size', 'list', 'multiple'],
            'select' => ['name', 'disabled', 'required', 'multiple', 'size'],
            'option' => ['value', 'selected', 'disabled', 'label'],
            'optgroup' => ['label', 'disabled'],
            'textarea' => ['name', 'rows', 'cols', 'placeholder', 'disabled', 'readonly', 'required', 'spellcheck', 'maxlength', 'wrap', 'autocomplete'],
            'label' => ['for'],
            'fieldset' => ['disabled', 'name'],
            'legend' => [],
            'details' => ['open', 'name'],
            'summary' => [],
            'template' => [],
            'form' => ['action', 'method', 'enctype', 'target', 'novalidate', 'autocomplete'],
            'img' => ['src', 'alt', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes'],
            'svg' => array_merge($svg, ['xmlns', 'viewbox', 'width', 'height', 'focusable', 'preserveaspectratio']),
            'g' => $svg,
            'path' => array_merge($svg, ['d', 'fill-rule', 'clip-rule']),
            'circle' => array_merge($svg, ['cx', 'cy', 'r']),
            'ellipse' => array_merge($svg, ['cx', 'cy', 'rx', 'ry']),
            'rect' => array_merge($svg, ['x', 'y', 'width', 'height', 'rx', 'ry']),
            'line' => array_merge($svg, ['x1', 'y1', 'x2', 'y2']),
            'polyline' => array_merge($svg, ['points']),
            'polygon' => array_merge($svg, ['points']),
            'table' => [],
            'thead' => [],
            'tbody' => [],
            'tr' => [],
            'th' => ['scope', 'colspan', 'rowspan'],
            'td' => ['colspan', 'rowspan'],
        ];
        foreach (['div', 'span', 'p', 'ul', 'ol', 'li', 'code', 'strong', 'em', 'small', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'section', 'aside', 'nav', 'header', 'footer'] as $tag) {
            $tags[$tag] = [];
        }

        $allowed = wp_kses_allowed_html('post');
        foreach ($tags as $tag => $attributes) {
            $allowed[$tag] = array_merge($allowed[$tag] ?? [], $common, array_fill_keys($attributes, true));
        }

        return self::$allowed_html = $allowed;
    }


    /**
     * Подключает хуки всех компонентов.
     */
    public function boot(): void
    {
        // Переводы в комплекте с плагином есть только в редакции enkrat. С WordPress 6.7
        // вызов только регистрирует путь, а файл загружается при первом обращении
        // к строке. Без него WordPress не найдёт переводы в папке плагина. Каталог
        // WordPress.org раздаёт переводы языковыми пакетами translate.wordpress.org,
        // и проверка каталога (26.10.2026) потребовала убрать из плагина свои.

        $this->log->register();
        $this->frontend->register();
        $this->cookies->register();
        $this->stats->register();

        if ($this->settings->get('enabled')) {
            $this->blocker->register();
        }

        if (is_admin()) {
            $this->white_label->register();
            $this->admin->register();
        }

        add_action('update_option_' . Enkrat_Cookie_Settings::OPTION, function (): void {
            $this->settings->flush();
            $this->rules->flush();
        });

        // WP Consent API: плагины, которые его поддерживают (WooCommerce, Site Kit и др.),
        // узнают, что согласие собирается заранее, а не по умолчанию считается данным.
        add_filter('wp_consent_api_registered_' . plugin_basename(ENKRAT_COOKIE_FILE), '__return_true');
        if ($this->settings->get('enabled') && $this->settings->is_consent_mode()) {
            add_filter('wp_get_consent_type', static fn(): string => 'optin');
        }
    }

    /**
     * Настройки плагина.
     */
    public function settings(): Enkrat_Cookie_Settings
    {
        return $this->settings;
    }

    /**
     * Статистика установок.
     */
    public function stats(): Enkrat_Cookie_Stats
    {
        return $this->stats;
    }

    /**
     * Компонент фронтенда.
     */
    public function frontend(): Enkrat_Cookie_Frontend
    {
        return $this->frontend;
    }
}
