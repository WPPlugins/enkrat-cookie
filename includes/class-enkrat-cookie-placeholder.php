<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Заглушка для заблокированного встраиваемого контента (видео, карты).
 *
 * Заглушка выводится через атрибут srcdoc самого iframe: это отдельный документ
 * размером ровно с исходный блок, поэтому вёрстка сайта не сдвигается, а стили
 * темы и заглушки не влияют друг на друга. Документ srcdoc наследует origin
 * страницы, поэтому кнопка внутри может вызвать window.parent.EnkratCookie.
 */
final class Enkrat_Cookie_Placeholder
{
    public const TOKEN = '{{service}}';

    /** Класс темы на <html> заглушки: d - тёмная, a - по системе. У светлой класса нет. */
    private const THEME_CLASSES = ['dark' => 'd', 'auto' => 'a'];

    private Enkrat_Cookie_Settings $settings;
    private ?string $template = null;

    public function __construct(Enkrat_Cookie_Settings $settings)
    {
        $this->settings = $settings;
    }

    /**
     * HTML-документ заглушки с маркером TOKEN на месте названия сервиса.
     */
    public function template(): string
    {
        return $this->template ??= $this->build();
    }

    /**
     * Готовая заглушка для конкретного сервиса.
     *
     * @param string $service_id Идентификатор сервиса из реестра.
     */
    public function html(string $service_id): string
    {
        return str_replace(self::TOKEN, esc_html(Enkrat_Cookie_Services::name($service_id)), $this->template());
    }

    private function build(): string
    {
        $palette = $this->settings->palette();
        $theme = (string) $this->settings->get('theme');

        // Всё, что зависит от настроек, уходит в атрибуты <html>: тема - классом,
        // акцентные цвета - переменными CSS. Сами стили от настроек не зависят.
        $colors = sprintf(
            '--a:%s;--af:%s;--d:%s;--df:%s',
            $palette['accent'],
            $palette['accent_fg'],
            $palette['accent_dark'],
            $palette['accent_dark_fg']
        );

        $icon = '<svg class="i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="m10 9.5 4.5 2.5-4.5 2.5z"/></svg>';

        $class = isset(self::THEME_CLASSES[$theme]) ? ' class="' . esc_attr(self::THEME_CLASSES[$theme]) . '"' : '';

        return '<!doctype html><html lang="' . esc_attr(get_bloginfo('language')) . '"' . $class
            . ' style="' . esc_attr($colors) . '">'
            . '<head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . $this->style_tag() . '</head><body><main>' . $icon
            . '<strong>' . self::TOKEN . '</strong>'
            . '<p>' . esc_html($this->settings->text('embed_text')) . '</p>'
            . '<button type="button" onclick="try{parent.EnkratCookie.acceptCategory(\'external\')}catch(e){}">'
            . esc_html($this->settings->text('embed_button')) . '</button>'
            . '</main></body></html>';
    }

    /**
     * Стили для документа заглушки.
     *
     * Очередь стилей страницы в документ srcdoc не попадает, поэтому стили заводятся
     * отдельным дескриптором без файла и печатаются через WP_Styles прямо в документ.
     * Печать идёт в буфер вывода, а внутри колбэка буфера ob_start() вызывать нельзя:
     * блокировщик собирает заглушку заранее, до того как откроется буфер страницы.
     *
     * Стили - постоянная строка без данных из настроек: цвета и тему документ
     * получает через переменные --a, --af, --d, --df и класс на <html> (см. build()).
     */
    private function style_tag(): string
    {
        $handle = 'enkrat-cookie-placeholder';
        if (!wp_style_is($handle, 'registered')) {
            wp_register_style($handle, false, [], ENKRAT_COOKIE_VERSION);
            wp_add_inline_style(
                $handle,
                'html,body{height:100%;margin:0}'
                . 'body{display:flex;align-items:center;justify-content:center;box-sizing:border-box;padding:16px;overflow:auto;'
                . 'font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;text-align:center;'
                . 'background:#f4f4f5;color:#52525b}'
                . 'main{max-width:380px}'
                . '.i{display:block;width:28px;height:28px;margin:0 auto 10px;color:#a1a1aa}'
                . 'strong{display:block;margin:0 0 4px;font-size:15px;font-weight:600;color:#18181b}'
                . 'p{margin:0 0 14px}'
                . 'button{font:inherit;font-weight:600;padding:10px 16px;border:0;border-radius:9px;cursor:pointer;'
                . 'background:var(--a);color:var(--af)}'
                . 'button:hover{opacity:.9}button:focus-visible{outline:2px solid var(--a);outline-offset:2px}'
                . '.d body{background:#27272a;color:#d4d4d8}.d strong{color:#fafafa}.d .i{color:#71717a}'
                . '.d button{background:var(--d);color:var(--df)}.d button:focus-visible{outline-color:var(--d)}'
                . '@media (prefers-color-scheme:dark){'
                . '.a body{background:#27272a;color:#d4d4d8}.a strong{color:#fafafa}.a .i{color:#71717a}'
                . '.a button{background:var(--d);color:var(--df)}.a button:focus-visible{outline-color:var(--d)}'
                . '}'
            );
        }

        ob_start();
        wp_styles()->print_inline_style($handle);

        return (string) ob_get_clean();
    }
}
