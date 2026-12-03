<?php
/**
 * Plugin Name:       Enkrat Cookie
 * Plugin URI:        https://enkrat.com/ek-cookie/
 * Description:       Cookie consent banner for GDPR and Russian 152-FZ: granular consent by category and blocking of analytics, ads and embeds until consent.
 * Version:           1.2.7
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            ENKRAT
 * Author URI:        https://enkrat.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       enkrat-cookie
 * Domain Path:       /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('ENKRAT_COOKIE_VERSION', '1.2.7');
define('ENKRAT_COOKIE_FILE', __FILE__);
define('ENKRAT_COOKIE_DIR', plugin_dir_path(__FILE__));
define('ENKRAT_COOKIE_URL', plugin_dir_url(__FILE__));

require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-services.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-geo.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-settings.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-rules.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-placeholder.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-builders.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-blocker.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-frontend.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-log.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-cookies.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-stats.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-white-label.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie-admin.php';
require_once ENKRAT_COOKIE_DIR . 'includes/class-enkrat-cookie.php';


register_activation_hook(__FILE__, ['Enkrat_Cookie_Log', 'activate']);
register_deactivation_hook(__FILE__, ['Enkrat_Cookie_Log', 'deactivate']);
register_activation_hook(__FILE__, static function (): void {
    Enkrat_Cookie::instance()->stats()->send('activate');
});
register_deactivation_hook(__FILE__, static function (): void {
    Enkrat_Cookie::instance()->stats()->send('deactivate');
});

add_action('plugins_loaded', static function (): void {
    Enkrat_Cookie::instance()->boot();
});

/**
 * Выводит ссылку «Настройки cookie» для шаблонов темы.
 *
 * Ссылка нужна, чтобы посетитель мог изменить или отозвать согласие:
 * без неё отзыв возможен только через очистку cookie в браузере.
 *
 * @param string $label Текст ссылки. Пустая строка - текст по умолчанию.
 * @param bool   $echo  true - вывести, false - вернуть строкой.
 * @return string HTML ссылки (пустая строка при выводе).
 */
function enkrat_cookie_settings_link(string $label = '', bool $echo = true): string
{
    $html = Enkrat_Cookie::instance()->frontend()->settings_link($label);

    if ($echo) {
        echo wp_kses($html, Enkrat_Cookie::allowed_html());
        return '';
    }

    return $html;
}

/**
 * Выводит кнопку «Настройки cookie» со значком, как у плавающей кнопки, для шаблонов темы.
 *
 * То же, что шорткод [enkrat_cookie_button]. На страницах с этой кнопкой
 * плавающая кнопка в углу не показывается.
 *
 * @param string $text Подпись рядом со значком. Пустая строка - только значок.
 * @param bool   $echo true - вывести, false - вернуть строкой.
 * @return string HTML кнопки (пустая строка при выводе).
 */
function enkrat_cookie_settings_button(string $text = '', bool $echo = true): string
{
    $html = Enkrat_Cookie::instance()->frontend()->settings_button($text);

    if ($echo) {
        echo wp_kses($html, Enkrat_Cookie::allowed_html());
        return '';
    }

    return $html;
}
