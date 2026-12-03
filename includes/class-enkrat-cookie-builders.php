<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Редакторы конструкторов страниц: Bricks, Elementor, Divi, Oxygen, Breakdance и другие.
 *
 * Конструктор показывает страницу внутри своего редактора, и для плагина это обычный
 * просмотр сайта. Без этого класса баннер всплывал бы поверх холста, блокировка
 * прятала бы видео и карты, а счётчики считали бы правки визитами. У Bricks, Oxygen
 * и Breakdance сайт загружают два окна - интерфейс редактора и холст внутри него, -
 * и кнопка настроек появлялась в обоих.
 */
final class Enkrat_Cookie_Builders
{
    /** Интерфейс редактора: плагин ничего не выводит. */
    public const EDITOR = 'editor';

    /** Страница внутри редактора: без баннера, блокировки и счётчиков. */
    public const CANVAS = 'canvas';

    /**
     * Параметры адреса холста; null - достаточно самого параметра. Проверяются
     * раньше параметров редактора: холст Bricks, Oxygen и Breakdance несёт оба.
     */
    private const CANVAS_PARAMS = [
        'brickspreview' => null,                 // Bricks
        'oxygen_iframe' => null,                 // Oxygen
        'breakdance_iframe' => null,             // Breakdance
        'brizy-edit-iframe' => null,             // Brizy
        'elementor-preview' => null,             // Elementor
        // Окна Divi по адресу не различить: лишнюю кнопку уберёт скрипт баннера.
        'et_fb' => null,                         // Divi
        'fl_builder' => null,                    // Beaver Builder: редактор и страница в одном окне
        'builder_id' => null,                    // Avada
        'vc_editable' => null,                   // WPBakery
        'vcv-editable' => null,                  // Visual Composer
        'tve' => null,                           // Thrive Architect
        'zionbuilder-preview' => null,           // Zion Builder
        'siteorigin_panels_live_editor' => null, // SiteOrigin Page Builder
    ];

    private const EDITOR_PARAMS = [
        'bricks' => 'run',
        'ct_builder' => null,     // Oxygen Classic
        'oxygen' => 'builder',    // Oxygen 6
        'breakdance' => 'builder',
        'brizy-edit' => null,
        'fb-edit' => null,        // Avada Live
    ];

    private ?string $context = null;

    /**
     * Где открыта страница: EDITOR, CANVAS или пустая строка - обычный просмотр.
     *
     * Учитывается только у тех, кто может редактировать записи: посетитель,
     * дописавший параметр конструктора в адрес, не обойдёт так блокировку.
     */
    public function context(): string
    {
        return $this->context ??= $this->detect();
    }

    /**
     * Открыта ли страница в редакторе конструктора - в интерфейсе или на холсте.
     */
    public function active(): bool
    {
        return '' !== $this->context();
    }

    public function is_canvas(): bool
    {
        return self::CANVAS === $this->context();
    }

    private function detect(): string
    {
        $context = '';

        if (is_user_logged_in() && current_user_can('edit_posts')) {
            if (is_customize_preview() || $this->has_param(self::CANVAS_PARAMS)) {
                $context = self::CANVAS;
            } elseif ($this->has_param(self::EDITOR_PARAMS)) {
                $context = self::EDITOR;
            }
        }

        /**
         * Позволяет распознать конструктор, которого плагин не знает.
         *
         * Пример: add_filter('enkrat_cookie_builder_context', fn($context) => isset($_GET['my-builder']) ? 'canvas' : $context);
         *
         * @param string $context 'editor' - интерфейс редактора, 'canvas' - страница
         *                        внутри редактора, '' - обычный просмотр.
         */
        $context = (string) apply_filters('enkrat_cookie_builder_context', $context);

        return in_array($context, [self::EDITOR, self::CANVAS], true) ? $context : '';
    }

    /**
     * Есть ли в адресе параметр редактора конструктора.
     *
     * Адрес редактора собирает сам конструктор, поэтому подписать его своим nonce
     * плагин не может. Проверка ничего не сохраняет и не выводит значение параметра:
     * оно только сравнивается с константой, и только у вошедшего пользователя
     * с правом редактировать записи (см. detect()).
     *
     * @param array<string, string|null> $params Параметр => ожидаемое значение.
     */
    private function has_param(array $params): bool
    {
        foreach ($params as $name => $value) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of a page builder's own URL parameter, only compared with a constant. The builder creates this URL, so the plugin cannot add a nonce to it; detect() already requires a logged-in user with edit_posts.
            if (isset($_GET[$name]) && (null === $value || $value === $_GET[$name])) {
                return true;
            }
        }

        return false;
    }
}
