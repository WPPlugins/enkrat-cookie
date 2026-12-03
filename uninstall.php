<?php
/**
 * Удаление плагина: опции, журнал согласий и cron на каждом сайте сети.
 *
 * Журнал удаляется вместе с плагином: без плагина он никому не нужен, а хранить
 * записи дольше заявленного в политике срока нельзя. Если журнал нужен как
 * доказательство, выгрузите его в CSV до удаления.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// При удалении код плагина не загружается: для последнего события статистики
// классы подключаются здесь.
require_once __DIR__ . '/includes/class-enkrat-cookie-services.php';
require_once __DIR__ . '/includes/class-enkrat-cookie-settings.php';
require_once __DIR__ . '/includes/class-enkrat-cookie-stats.php';

$enkrat_cookie_version = (string) get_file_data(__DIR__ . '/enkrat-cookie.php', ['Version' => 'Version'])['Version'];

$enkrat_cookie_cleanup = static function () use ($enkrat_cookie_version): void {
    global $wpdb;

    // До удаления опций: событие берёт из них ID установки и согласие на отправку.
    (new Enkrat_Cookie_Stats(new Enkrat_Cookie_Settings(), $enkrat_cookie_version))->send('delete');

    delete_option('enkrat_cookie_settings');
    delete_option(Enkrat_Cookie_Stats::OPTION);
    delete_option('enkrat_cookie_detected');
    delete_option('enkrat_cookie_seen');
    delete_option('enkrat_cookie_db_version');
    wp_clear_scheduled_hook('enkrat_cookie_cleanup');

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Dropping the plugin's own consent log table on uninstall.
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'enkrat_cookie_log'));
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $enkrat_cookie_site) {
        switch_to_blog($enkrat_cookie_site);
        $enkrat_cookie_cleanup();
        restore_current_blog();
    }
} else {
    $enkrat_cookie_cleanup();
}
