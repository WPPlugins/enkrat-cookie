<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Страница настроек «Настройки → Enkrat Cookie».
 *
 * Все вкладки лежат в одной форме и сохраняются разом: так санитизации не нужно
 * гадать, какие флажки сняты, а какие просто находились на другой вкладке.
 *
 * Брендинг студии ENKRAT живёт только здесь: на странице настроек, в подвале
 * админки на этой странице и в строке плагина в списке плагинов. На сайт он
 * не попадает, а при white label убирается и отсюда.
 */
final class Enkrat_Cookie_Admin
{
    private const PAGE = 'enkrat-cookie';
    private const GROUP = 'enkrat_cookie';
    private const BRAND_URL = 'https://enkrat.com/';

    /**
     * Видеообзор на странице плагина. Ссылка, а не встроенный плеер: на странице плеер
     * YouTube загружается только по нажатию, а админка не делает запросов к Google.
     */
    private const VIDEO_URL = 'https://enkrat.com/ek-cookie/#video';

    /**
     * Способы поддержать разработку. Пустые не выводятся, без единого способа нет и вкладки.
     * Криптокошельки: подпись сети => адрес. Монеты с общим адресом - в одной строке,
     * чтобы не приходилось выбирать между одинаковыми адресами.
     */
    private const DONATE_CARD_URL = 'https://paylink.tbank.ru/01c2acc6-82a7-4acc-a84d-5dd3ddb7c4f7';
    private const DONATE_CRYPTO = [
        'USDT (TRC20), TRX' => 'THz4BNDhCXW2Q5qHVRxSDTUyYshCuaXdPg',
        'USDT (ERC20), ETH' => '0xc8612D51E9B086be8f286bf5886eC68C2Bfb8355',
        'BTC' => '18q5Fj6cnQVkvu8Vgo7PVMSwrySfJRWLTo',
        'TON (Gram)' => 'UQB3l9_pZwZ4d1590RqC02CK1nZhzPO5-wumBeVbRSj9nzQb',
        'SOL' => 'AioPTUp3pJVMqMr1ywD3EPEWmskgyVnFVdGQAy9vLrQM',
    ];

    private Enkrat_Cookie_Settings $settings;
    private Enkrat_Cookie_Log $log;
    private Enkrat_Cookie_Cookies $cookies;
    private Enkrat_Cookie_White_Label $white_label;
    private Enkrat_Cookie_Stats $stats;
    private string $hook = '';

    public function __construct(Enkrat_Cookie_Settings $settings, Enkrat_Cookie_Log $log, Enkrat_Cookie_Cookies $cookies, Enkrat_Cookie_White_Label $white_label, Enkrat_Cookie_Stats $stats)
    {
        $this->settings = $settings;
        $this->log = $log;
        $this->cookies = $cookies;
        $this->white_label = $white_label;
        $this->stats = $stats;
    }

    /**
     * Подключает хуки админки.
     */
    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_init', [$this, 'register_setting']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_notices', [$this, 'notices']);
        add_action('admin_post_enkrat_cookie_forget', [$this, 'forget_detected']);
        add_filter('plugin_action_links_' . plugin_basename(ENKRAT_COOKIE_FILE), [$this, 'action_links']);
        // Ссылка на услуги студии в списке плагинов - только в сборке с enkrat.com:
        // каталог WordPress.org просит не рекламировать услуги вне страницы плагина.
        add_filter('admin_footer_text', [$this, 'footer_text']);
    }

    /**
     * Пункт меню в разделе «Настройки».
     */
    public function menu(): void
    {
        $name = $this->white_label->name();
        $this->hook = (string) add_options_page($name, $name, 'manage_options', self::PAGE, [$this, 'render']);
    }

    /**
     * Регистрирует опцию в Settings API.
     */
    public function register_setting(): void
    {
        register_setting(self::GROUP, Enkrat_Cookie_Settings::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this->settings, 'sanitize'],
        ]);
    }

    /**
     * Стили и скрипт только на странице плагина.
     *
     * @param string $hook Суффикс текущей страницы админки.
     */
    public function assets(string $hook): void
    {
        if ($hook !== $this->hook) {
            return;
        }

        $suffix = Enkrat_Cookie::asset_suffix();
        wp_enqueue_style('enkrat-cookie-admin', ENKRAT_COOKIE_URL . 'assets/css/admin' . $suffix . '.css', [], ENKRAT_COOKIE_VERSION);
        wp_enqueue_script('enkrat-cookie-admin', ENKRAT_COOKIE_URL . 'assets/js/admin' . $suffix . '.js', [], ENKRAT_COOKIE_VERSION, ['in_footer' => true, 'strategy' => 'defer']);
    }

    /**
     * Ссылка «Настройки» в списке плагинов.
     *
     * @param array $links Ссылки под названием плагина.
     * @return array
     */
    public function action_links(array $links): array
    {
        array_unshift($links, sprintf('<a href="%s">%s</a>', esc_url($this->page_url()), esc_html__('Settings', 'enkrat-cookie')));

        return $links;
    }


    /**
     * Подпись разработчика в подвале админки - только на странице плагина.
     *
     * @param string $text Текст подвала.
     */
    public function footer_text($text): string
    {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== $this->hook || $this->white_label->enabled()) {
            return (string) $text;
        }

        return sprintf(
            /* translators: 1: plugin version, 2: studio name linked to its website. */
            esc_html__('Enkrat Cookie %1$s is developed by %2$s, a web development studio.', 'enkrat-cookie'),
            esc_html(ENKRAT_COOKIE_VERSION),
            sprintf('<a href="%s" target="_blank" rel="noopener">ENKRAT</a>', esc_url($this->brand_url('footer')))
        );
    }

    /**
     * Предупреждение об отсутствующей политике обработки ПДн.
     *
     * Показывается только на странице плагинов и на странице настроек, чтобы не мешать в остальной админке.
     */
    public function notices(): void
    {
        $screen = get_current_screen();
        if (!$screen || !in_array($screen->id, ['plugins', $this->hook], true)) {
            return;
        }

        if (!$this->settings->get('enabled') || '' !== $this->settings->policy_url()) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p><strong>%1$s:</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
            esc_html($this->white_label->name()),
            esc_html__('No privacy policy page is selected. Data protection laws require a published privacy policy, and the banner must link to it.', 'enkrat-cookie'),
            esc_url($this->page_url() . '#texts'),
            esc_html__('Choose a page', 'enkrat-cookie')
        );
    }

    /**
     * Выводит страницу настроек.
     */
    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $preview = Enkrat_Cookie_Frontend::preview_url();
        $branded = !$this->white_label->enabled();
        // Обзор снят на русском, и в нём бренд ENKRAT: при white label его некому показывать.
        $video = $branded && 0 === strpos(get_user_locale(), 'ru');
        ?>
        <div class="wrap enkrat-admin">
            <header class="enkrat-admin__header">
                <div class="enkrat-admin__brand">
                    <?php if ($branded) : ?>
                        <span class="enkrat-admin__logo">
                            <img src="<?php echo esc_url(ENKRAT_COOKIE_URL . 'assets/img/enkrat-mark.svg'); ?>" width="36" height="33" alt="">
                        </span>
                    <?php else : ?>
                        <span class="enkrat-admin__logo enkrat-admin__logo--plain">
                            <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5"/><path d="M8.5 8.5v.01M16 15.5v.01M12 12v.01M11 17v.01M7 14v.01"/></svg>
                        </span>
                    <?php endif; ?>
                    <div>
                        <h1 class="enkrat-admin__title"><?php echo esc_html($this->white_label->name()); ?></h1>
                        <p class="enkrat-admin__subtitle">
                            <?php esc_html_e('Cookie consent banner and consent log', 'enkrat-cookie'); ?>
                            <?php if ($branded) : ?>
                                <span class="enkrat-admin__by">
                                    <?php
                                    printf(
                                        /* translators: %s: studio name linked to its website. */
                                        esc_html__('by %s', 'enkrat-cookie'),
                                        sprintf('<a href="%s" target="_blank" rel="noopener">ENKRAT</a>', esc_url($this->brand_url('header')))
                                    );
                                    ?>
                                </span>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <div class="enkrat-admin__actions">
                    <?php if ($video) : ?>
                        <a class="button enkrat-admin__video" href="<?php echo esc_url(self::VIDEO_URL); ?>" target="_blank" rel="noopener">
                            <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.6v12.8a.8.8 0 0 0 1.2.7l10.2-6.4a.8.8 0 0 0 0-1.4L9.2 4.9A.8.8 0 0 0 8 5.6Z"/></svg>
                            <?php esc_html_e('Video review, 10 min', 'enkrat-cookie'); ?>
                        </a>
                    <?php endif; ?>
                    <a class="button enkrat-admin__preview" href="<?php echo esc_url($preview); ?>" target="_blank" rel="noopener"><?php esc_html_e('Preview on site', 'enkrat-cookie'); ?></a>
                </div>
            </header>
            <hr class="wp-header-end">

            <div class="enkrat-admin__layout<?php echo $branded ? '' : ' enkrat-admin__layout--single'; ?>">
                <div class="enkrat-admin__main">
                    <nav class="enkrat-admin__tabs" role="tablist" aria-label="<?php esc_attr_e('Settings sections', 'enkrat-cookie'); ?>">
                        <?php foreach ($this->tabs() as $tab => $label) : ?>
                            <a href="#<?php echo esc_attr($tab); ?>" class="enkrat-admin__tab<?php echo 'donate' === $tab ? ' enkrat-admin__tab--donate' : ''; ?>" role="tab" id="enkrat-tab-<?php echo esc_attr($tab); ?>" data-tab="<?php echo esc_attr($tab); ?>" aria-controls="enkrat-panel-<?php echo esc_attr($tab); ?>" aria-selected="false"><?php echo esc_html($label); ?></a>
                        <?php endforeach; ?>
                    </nav>

                    <form method="post" action="options.php" class="enkrat-admin__form">
                        <?php settings_fields(self::GROUP); ?>
                        <input type="hidden" name="<?php echo esc_attr($this->name('revision')); ?>" value="<?php echo esc_attr((string) $this->value('revision')); ?>">

                        <?php
                        $this->panel_general();
                        $this->panel_texts();
                        $this->panel_design();
                        $this->panel_categories();
                        $this->panel_blocking();
                        $this->panel_advanced();
                        ?>

                        <div class="enkrat-admin__savebar" data-savebar>
                            <?php submit_button(__('Save changes', 'enkrat-cookie'), 'primary', 'submit', false); ?>
                            <span class="enkrat-admin__savehint"><?php esc_html_e('If the site uses a caching plugin, clear the cache after saving.', 'enkrat-cookie'); ?></span>
                        </div>
                    </form>

                    <?php
                    $this->panel_log();
                    if ($this->donations()) {
                        $this->panel_donate();
                    }
                    ?>
                </div>

                <?php
                if ($branded) {
                    $this->promo();
                }
                ?>
            </div>
        </div>
        <?php
    }

    /**
     * Карточка студии ENKRAT в боковой колонке.
     */
    private function promo(): void
    {
        $services = [
            __('WordPress websites from scratch', 'enkrat-cookie'),
            __('Website maintenance and technical support', 'enkrat-cookie'),
            __('Improvements for existing sites', 'enkrat-cookie'),
            __('Analytics, cookie consent and privacy setup', 'enkrat-cookie'),
        ];
        ?>
        <aside class="enkrat-promo" aria-labelledby="enkrat-promo-title">
            <a class="enkrat-promo__logo" href="<?php echo esc_url($this->brand_url('sidebar-logo')); ?>" target="_blank" rel="noopener">
                <img src="<?php echo esc_url(ENKRAT_COOKIE_URL . 'assets/img/enkrat-wordmark.webp'); ?>" width="200" height="102" alt="ENKRAT" loading="lazy" decoding="async">
            </a>
            <h2 class="enkrat-promo__title" id="enkrat-promo-title"><?php esc_html_e('Need help with your website?', 'enkrat-cookie'); ?></h2>
            <p class="enkrat-promo__text"><?php esc_html_e('Enkrat Cookie is a free plugin by ENKRAT, a web development studio. We build and support websites and help businesses with analytics and data protection compliance.', 'enkrat-cookie'); ?></p>
            <ul class="enkrat-promo__list">
                <?php foreach ($services as $service) : ?>
                    <li class="enkrat-promo__item"><?php echo esc_html($service); ?></li>
                <?php endforeach; ?>
            </ul>
            <a class="enkrat-promo__button" href="<?php echo esc_url($this->brand_url('sidebar-cta')); ?>" target="_blank" rel="noopener"><?php esc_html_e('Discuss your project', 'enkrat-cookie'); ?></a>
            <p class="enkrat-promo__note"><?php esc_html_e('The plugin is free. If it saves you time, recommend it to colleagues.', 'enkrat-cookie'); ?></p>
        </aside>
        <?php
    }

    private function panel_general(): void
    {
        $this->panel_open('general');

        $this->card_open(__('Mode', 'enkrat-cookie'));
        $this->choices(['mode'], [
            'consent' => [
                'label' => __('Consent by category', 'enkrat-cookie'),
                'description' => __('Visitors choose what to allow. Analytics and advertising do not load until they allow them.', 'enkrat-cookie'),
                'badge' => __('Recommended', 'enkrat-cookie'),
            ],
            'notice' => [
                'label' => __('Notice only', 'enkrat-cookie'),
                'description' => __('The banner informs visitors about cookies and has a single “Got it” button. Nothing is blocked: suitable for sites without analytics and ads.', 'enkrat-cookie'),
            ],
            'geo' => [
                'label' => __('By country', 'enkrat-cookie'),
                'description' => __('Follows the law of the visitor’s country: consent where the law requires it (the EU, Russia and others), a notice where informing is enough, no banner where there is no such law. The rules can be changed.', 'enkrat-cookie'),
            ],
        ], 'wide');
        $this->card_close();

        $this->panel_geo();

        $this->card_open(__('Plugin', 'enkrat-cookie'));
        $this->toggle(['enabled'], __('Plugin enabled', 'enkrat-cookie'), __('When disabled, the plugin shows no banner, blocks nothing and does not output tracking codes.', 'enkrat-cookie'));
        $this->card_close();

        $this->card_open(__('Storing the choice', 'enkrat-cookie'));
        $this->number(['lifetime'], __('Choice lifetime, days', 'enkrat-cookie'), __('When it expires, the banner is shown to the visitor again. From 1 to 730 days.', 'enkrat-cookie'), 1, 730);
        $this->checkbox(
            ['reset_consent'],
            __('Ask all visitors for consent again', 'enkrat-cookie'),
            sprintf(
                /* translators: %d: current revision number of the consent settings. */
                __('Check this if you changed the policy, the categories or the list of services: choices saved by visitors will no longer be valid. Current revision: %d.', 'enkrat-cookie'),
                (int) $this->value('revision')
            ),
            false
        );
        $this->card_close();

        $this->card_open(__('Consent log', 'enkrat-cookie'), __('Proves that consent was obtained: the site owner must be able to demonstrate it (GDPR Art. 7(1)). IP address, browser and visitor ID are not stored.', 'enkrat-cookie'));
        $this->toggle(['log'], __('Keep a consent log', 'enkrat-cookie'));
        $this->number(['log_retention'], __('Keep records for, days', 'enkrat-cookie'), __('Old records are deleted automatically once a day. Use the same period as in your privacy policy.', 'enkrat-cookie'), 30, 3650);
        $this->card_close();

        $this->card_open(__('“Cookie settings” button or link', 'enkrat-cookie'),__('Visitors use it to change or withdraw consent. Add it to the footer or a menu in any of these ways:', 'enkrat-cookie'));
        $ways = [
            sprintf(
                /* translators: 1: shortcode, 2: the same shortcode with a caption. */
                esc_html__('a round button with a cookie icon, like the floating one: the %1$s shortcode, or %2$s with a caption;', 'enkrat-cookie'),
                '<code>[enkrat_cookie_button]</code>',
                '<code>[enkrat_cookie_button text="' . esc_html($this->settings->text('link_label')) . '"]</code>'
            ),
            /* translators: %s: shortcode. */
            sprintf(esc_html__('the %s shortcode in a widget or a Shortcode block;', 'enkrat-cookie'), '<code>[enkrat_cookie_settings]</code>'),
            /* translators: %s: link URL. */
            sprintf(esc_html__('a “Custom link” menu item with the URL %s;', 'enkrat-cookie'), '<code>#enkrat-cookie</code>'),
            sprintf(
                /* translators: 1: CSS class, 2: HTML attribute. */
                esc_html__('any button or text in a page builder with the %1$s class or the %2$s attribute;', 'enkrat-cookie'),
                '<code>enkrat-cookie-open</code>',
                '<code>data-enkrat-cookie="open"</code>'
            ),
            /* translators: %s: PHP code. */
            sprintf(esc_html__('in a theme template: %s.', 'enkrat-cookie'), '<code>&lt;?php enkrat_cookie_settings_button(); ?&gt;</code>, <code>&lt;?php enkrat_cookie_settings_link(); ?&gt;</code>'),
        ];
        echo '<ul class="enkrat-list">';
        foreach ($ways as $way) {
            echo '<li>' . wp_kses($way, ['code' => []]) . '</li>';
        }
        echo '</ul>';
        $this->text(['link_label'], __('Link text', 'enkrat-cookie'));
        $this->card_close();

        $this->panel_close();
    }

    /**
     * Правила по странам. Видны, когда выбран режим «По странам».
     *
     * Слои показаны в том порядке, в каком их понимает человек: что требует закон,
     * что делать со странами без закона и какие страны владелец настроил сам.
     * Названия стран подставляет скрипт страницы через Intl.DisplayNames: на языке
     * админки и без своего справочника на 250 стран.
     */
    private function panel_geo(): void
    {
        $modes = $this->mode_labels();
        $law = Enkrat_Cookie_Geo::law();
        $data = [
            'law' => $law,
            'groups' => [
                'EU' => ['label' => __('European Union', 'enkrat-cookie'), 'members' => Enkrat_Cookie_Geo::members('EU')],
                'EEA' => ['label' => __('European Economic Area', 'enkrat-cookie'), 'members' => Enkrat_Cookie_Geo::members('EEA')],
            ],
            'countries' => Enkrat_Cookie_Geo::countries(),
            // С этих стран начинается пример у каждого режима: их узнают сразу.
            'featured' => ['EU', 'GB', 'RU', 'BY', 'KZ', 'UZ', 'TR', 'BR', 'CN', 'US', 'JP', 'AU', 'MX', 'UA', 'IN', 'PK', 'IQ', 'AF', 'BO'],
            'modes' => $modes,
            'check' => Enkrat_Cookie_Geo::client(...$this->settings->geo_args()),
            'texts' => [
                /* translators: %d: number of countries not listed. */
                'more' => __('and %d more', 'enkrat-cookie'),
                /* translators: %s: banner mode. */
                'byLaw' => __('by law: %s', 'enkrat-cookie'),
                'noLaw' => __('no personal data law', 'enkrat-cookie'),
                'groups' => __('Groups of countries', 'enkrat-cookie'),
                'countries' => __('Countries', 'enkrat-cookie'),
                'choose' => __('— Choose a country —', 'enkrat-cookie'),
                /* translators: 1: time zone such as Europe/Berlin, 2: banner mode. */
                'check' => __('Your device time zone is %1$s. With the saved rules you get “%2$s”.', 'enkrat-cookie'),
            ],
        ];

        printf('<div class="enkrat-geo" data-show-if-mode="geo" data-geo="%s">', esc_attr((string) wp_json_encode($data)));
        $this->card_open(
            __('Rules by country', 'enkrat-cookie'),
            __('The country is determined by the time zone of the visitor’s device. There are no requests to third-party services, and page caching keeps working.', 'enkrat-cookie')
        );

        $this->toggle(
            ['geo_law'],
            __('Choose the mode by the law of the visitor’s country', 'enkrat-cookie'),
            __('The lists are compiled from the laws of every country as of October 2026 and are updated with the plugin. Laws that are adopted but not yet in force switch on by themselves on their effective date.', 'enkrat-cookie')
        );

        $notes = [
            'consent' => __('The law requires consent before analytics and advertising run.', 'enkrat-cookie'),
            'notice' => __('The law only requires informing the visitor.', 'enkrat-cookie'),
        ];
        echo '<ul class="enkrat-geo__law">';
        foreach ($notes as $mode => $note) {
            $this->geo_mode($mode, $note, count($law[$mode]), '<span class="enkrat-geo-mode__badge">' . esc_html($modes[$mode]) . '</span>', true);
        }

        // Страны без закона получают режим из настроек, а если закон не учитывается -
        // этот же режим достаётся всем странам.
        $other = sprintf(
            '<select id="enkrat-geo_other" name="%s" class="enkrat-input enkrat-geo-mode__select">%s</select>',
            esc_attr($this->name('geo_other')),
            $this->options($modes, (string) $this->value('geo_other'))
        );
        $this->geo_mode('off', '', count($law['off']), $other, false);
        echo '</ul>';

        printf('<h3 class="enkrat-geo__title">%s</h3>', esc_html__('Exceptions', 'enkrat-cookie'));
        echo '<p class="enkrat-field__help">' . esc_html__('Your own mode for individual countries. An exception overrides the law.', 'enkrat-cookie') . '</p>';
        echo '<div class="enkrat-geo__rules" data-geo-rules>';
        $index = 0;
        foreach ((array) $this->settings->get('geo_rules') as $country => $mode) {
            $this->geo_rule((string) $index++, (string) $country, (string) $mode, $modes);
        }
        echo '</div>';
        echo '<template data-geo-rule-template>';
        $this->geo_rule('__index__', '', 'notice', $modes);
        echo '</template>';
        printf('<button type="button" class="button enkrat-geo__add" data-geo-rule-add>%s</button>', esc_html__('+ Add a country', 'enkrat-cookie'));

        echo '<p class="enkrat-alert enkrat-alert--info enkrat-geo__check" data-geo-check hidden></p>';

        $links = '';
        foreach (['consent', 'notice'] as $mode) {
            $links .= sprintf(
                '<a class="button" href="%s" target="_blank" rel="noopener">%s</a>',
                esc_url(Enkrat_Cookie_Frontend::preview_url($mode)),
                esc_html($modes[$mode])
            );
        }
        $this->row(__('Preview on site', 'enkrat-cookie'), '<div class="enkrat-buttons">' . $links . '</div>', __('Shows the banner the way visitors from countries with this mode see it.', 'enkrat-cookie'));
        echo '<p class="enkrat-field__help">' . esc_html__('If the browser hides its time zone (Tor Browser, strict anti-fingerprinting settings), the strictest of the modes in use applies.', 'enkrat-cookie') . '</p>';

        $this->card_close();
        echo '</div>';
    }

    /**
     * Строка режима в блоке закона: что требует закон, сколько стран, примеры и полный список.
     *
     * @param string $mode     Режим, по нему скрипт находит страны.
     * @param string $note     Что требует закон.
     * @param int    $count    Число стран.
     * @param string $control  Значок режима или выбор режима, уже экранированный.
     * @param bool   $law_only Строка видна, только когда учитывается закон.
     */
    private function geo_mode(string $mode, string $note, int $count, string $control, bool $law_only): void
    {
        $count_html = sprintf(
            '<span class="enkrat-geo-mode__count" data-geo-law-only>%s</span>',
            esc_html(sprintf(
                /* translators: %d: number of countries. */
                _n('%d country', '%d countries', $count, 'enkrat-cookie'),
                $count
            ))
        );

        if ('off' === $mode) {
            // Подпись меняется вместе с переключателем закона, поэтому обе версии в разметке.
            $head = sprintf(
                '<label class="enkrat-geo-mode__name" for="enkrat-geo_other"><span data-geo-law-only>%s</span><span data-geo-all-only>%s</span></label>%s%s',
                esc_html__('Countries without a personal data law', 'enkrat-cookie'),
                esc_html__('All countries', 'enkrat-cookie'),
                $count_html,
                $control
            );
        } else {
            $head = $control . $count_html;
        }

        printf(
            '<li class="enkrat-geo-mode enkrat-geo-mode--%1$s"%2$s><div class="enkrat-geo-mode__head">%3$s</div>%4$s'
            . '<div class="enkrat-geo-mode__countries" data-geo-law-only><span data-geo-examples="%1$s"></span> <details class="enkrat-geo-mode__all"><summary>%5$s</summary><p class="enkrat-geo-mode__list" data-geo-all="%1$s"></p></details></div></li>',
            esc_attr($mode),
            $law_only ? ' data-geo-law-only' : '',
            wp_kses($head, Enkrat_Cookie::allowed_html()),
            '' !== $note ? '<p class="enkrat-geo-mode__note">' . esc_html($note) . '</p>' : '',
            esc_html__('Show all', 'enkrat-cookie')
        );
    }

    /**
     * Строка исключения: страна, её режим и подсказка, что требует закон.
     *
     * @param string $index   Номер строки в форме; в шаблоне - метка для скрипта.
     * @param string $country Код страны или группы, пустая строка - не выбрана.
     * @param string $mode    Режим.
     * @param array  $modes   Названия режимов.
     */
    private function geo_rule(string $index, string $country, string $mode, array $modes): void
    {
        $name = static fn(string $field): string => Enkrat_Cookie_Settings::OPTION . '[geo_rules][' . $index . '][' . $field . ']';

        // Полный список стран с названиями строит скрипт; без него в списке хотя бы
        // сохранённая страна, и форма её не потеряет.
        $country_option = '' !== $country
            ? sprintf('<option value="%1$s" selected>%1$s</option>', esc_attr($country))
            : '<option value=""></option>';

        printf(
            '<div class="enkrat-geo-rule" data-geo-rule>'
            . '<select class="enkrat-input enkrat-geo-rule__country" name="%1$s" aria-label="%2$s" data-geo-country>%3$s</select>'
            . '<select class="enkrat-input enkrat-geo-rule__mode" name="%4$s" aria-label="%5$s">%6$s</select>'
            . '<span class="enkrat-geo-rule__law" data-geo-rule-law data-geo-law-only></span>'
            . '<button type="button" class="enkrat-geo-rule__remove" data-geo-rule-remove aria-label="%7$s" title="%7$s">&times;</button>'
            . '</div>',
            esc_attr($name('country')),
            esc_attr__('Country', 'enkrat-cookie'),
            wp_kses($country_option, Enkrat_Cookie::allowed_html()),
            esc_attr($name('mode')),
            esc_attr__('Mode', 'enkrat-cookie'),
            wp_kses($this->options($modes, $mode), Enkrat_Cookie::allowed_html()),
            esc_attr__('Remove', 'enkrat-cookie')
        );
    }

    /**
     * Пункты select с отмеченным текущим значением.
     *
     * @param array<string, string> $options Значение => подпись.
     */
    private function options(array $options, string $current): string
    {
        $html = '';
        foreach ($options as $value => $text) {
            $html .= sprintf('<option value="%s"%s>%s</option>', esc_attr((string) $value), selected($current, (string) $value, false), esc_html($text));
        }

        return $html;
    }

    private function panel_texts(): void
    {
        $this->panel_open('texts');

        echo '<p class="enkrat-panel-intro">' . esc_html__('Texts you leave unchanged follow the site language and are translated automatically. An edited text is shown exactly as written.', 'enkrat-cookie') . '</p>';

        $this->card_open(__('Banner', 'enkrat-cookie'));
        $this->text(['title'], __('Title', 'enkrat-cookie'));
        $this->textarea(
            ['message'],
            __('Text in consent mode', 'enkrat-cookie'),
            sprintf(
                /* translators: %s: list of allowed HTML tags. */
                esc_html__('Allowed tags: %s. Do not write “by continuing to use the site you agree”: silence and inactivity are not consent.', 'enkrat-cookie'),
                '<code>&lt;a&gt;</code>, <code>&lt;strong&gt;</code>, <code>&lt;em&gt;</code>, <code>&lt;br&gt;</code>'
            ),
            3
        );
        $this->textarea(['notice_message'], __('Text in notice mode', 'enkrat-cookie'), '', 3);
        echo '<div class="enkrat-grid enkrat-grid--2">';
        $this->text(['btn_accept'], __('“Accept all” button', 'enkrat-cookie'));
        $this->text(['btn_reject'], __('Reject button', 'enkrat-cookie'));
        $this->text(['btn_settings'], __('Settings button', 'enkrat-cookie'));
        $this->text(['btn_ok'], __('Button in notice mode', 'enkrat-cookie'));
        echo '</div>';
        $this->card_close();

        $this->card_open(__('Documents', 'enkrat-cookie'), __('Links are shown under the banner text and in the settings window.', 'enkrat-cookie'));
        if ('' === $this->settings->policy_url()) {
            echo '<p class="enkrat-alert enkrat-alert--warning">' . esc_html__('Privacy policy page not found. Select it below or set it in Settings → Privacy.', 'enkrat-cookie') . '</p>';
        }
        echo '<div class="enkrat-grid enkrat-grid--2">';
        $this->page_select(['policy_page'], __('Privacy policy', 'enkrat-cookie'), __('— From Settings → Privacy —', 'enkrat-cookie'));
        $this->text(['policy_label'], __('Privacy policy link text', 'enkrat-cookie'));
        $this->page_select(['cookie_page'], __('Cookie policy', 'enkrat-cookie'), __('— Do not show —', 'enkrat-cookie'));
        $this->text(['cookie_label'], __('Cookie policy link text', 'enkrat-cookie'));
        $this->page_select(['consent_page'], __('Consent to personal data processing', 'enkrat-cookie'), __('— Do not show —', 'enkrat-cookie'));
        $this->text(['consent_label'], __('Consent link text', 'enkrat-cookie'));
        echo '</div>';
        echo '<p class="enkrat-field__help">' . esc_html__('For visitors from Russia: since 1 September 2025 consent to personal data processing must be a separate document, not part of the privacy policy (Art. 9 of Federal Law 152-FZ). Publish its text on a separate page and select it here.', 'enkrat-cookie') . '</p>';
        printf(
            '<p class="enkrat-field__help">%s</p>',
            sprintf(
                /* translators: %s: shortcode. */
                esc_html__('The %s shortcode on the cookie policy page shows a table of the site’s cookies with lifetimes. It updates itself, the list is on the Advanced tab.', 'enkrat-cookie'),
                '<code>[enkrat_cookie_table]</code>'
            )
        );
        $this->card_close();

        $this->card_open(__('Settings window', 'enkrat-cookie'));
        $this->text(['modal_title'], __('Title', 'enkrat-cookie'));
        $this->textarea(['modal_intro'], __('Intro', 'enkrat-cookie'), '', 2);
        $this->text(['btn_save'], __('Save button', 'enkrat-cookie'));
        $this->card_close();

        $this->card_open(__('Video and map placeholder', 'enkrat-cookie'), __('Shown instead of a blocked video or map when embedded content blocking is enabled.', 'enkrat-cookie'));
        $this->textarea(['embed_text'], __('Text', 'enkrat-cookie'), '', 2);
        $this->text(['embed_button'], __('Button', 'enkrat-cookie'));
        $this->card_close();

        $this->panel_close();
    }

    private function panel_design(): void
    {
        $this->panel_open('design');

        $this->card_open(__('Position', 'enkrat-cookie'));
        $this->choices(['layout'], [
            'bottom-left' => ['label' => __('Card on the left', 'enkrat-cookie'), 'preview' => $this->layout_preview('bottom-left')],
            'bottom-right' => ['label' => __('Card on the right', 'enkrat-cookie'), 'preview' => $this->layout_preview('bottom-right')],
            'bar' => ['label' => __('Bar at the bottom', 'enkrat-cookie'), 'preview' => $this->layout_preview('bar')],
        ], 'layout');
        $this->card_close();

        $this->card_open(__('Style', 'enkrat-cookie'));
        $this->choices(['theme'], [
            'light' => ['label' => __('Light', 'enkrat-cookie'), 'preview' => '<span class="enkrat-swatch enkrat-swatch--light"></span>'],
            'dark' => ['label' => __('Dark', 'enkrat-cookie'), 'preview' => '<span class="enkrat-swatch enkrat-swatch--dark"></span>'],
            'auto' => ['label' => __('Match the system', 'enkrat-cookie'), 'preview' => '<span class="enkrat-swatch enkrat-swatch--auto"></span>'],
        ], 'compact');

        $accent = (string) $this->value('accent');
        $this->row(
            __('Accent color', 'enkrat-cookie'),
            sprintf(
                '<div class="enkrat-color"><input type="color" value="%1$s" data-color-picker aria-label="%3$s"><input type="text" id="enkrat-accent" name="%2$s" value="%1$s" class="enkrat-color__hex" maxlength="7" pattern="#[0-9a-fA-F]{6}" data-color-hex></div>',
                esc_attr($accent),
                esc_attr($this->name('accent')),
                esc_attr__('Pick a color', 'enkrat-cookie')
            ),
            __('Color of buttons and switches. If the color is hard to read in the dark theme, the banner picks a contrasting one automatically.', 'enkrat-cookie'),
            'enkrat-accent'
        );

        echo '<div class="enkrat-grid enkrat-grid--3">';
        $this->select(['radius'], __('Corner radius', 'enkrat-cookie'), [
            'none' => __('None', 'enkrat-cookie'),
            'sm' => __('Small', 'enkrat-cookie'),
            'md' => __('Medium', 'enkrat-cookie'),
            'lg' => __('Large', 'enkrat-cookie'),
        ]);
        $this->select(['font'], __('Font', 'enkrat-cookie'), [
            'system' => __('System font', 'enkrat-cookie'),
            'inherit' => __('Same as the site', 'enkrat-cookie'),
        ]);
        $this->select(['buttons'], __('Buttons', 'enkrat-cookie'), [
            'equal' => __('Equal', 'enkrat-cookie'),
            'accent' => __('Highlight “Accept all”', 'enkrat-cookie'),
        ]);
        echo '</div>';
        echo '<p class="enkrat-field__help">' . esc_html__('Equal buttons are the safe choice: refusing is as easy as accepting, so consent is easier to defend as freely given (GDPR Art. 7).', 'enkrat-cookie') . '</p>';
        $this->toggle(['show_icon'], __('Cookie icon in the banner title', 'enkrat-cookie'));
        $this->card_close();

        $this->card_open(
            __('Floating button', 'enkrat-cookie'),
            sprintf(
                /* translators: %s: shortcode. */
                __('A small button at the bottom of the screen, shown after the visitor has made a choice: a round icon or a text tab. Visitors use it to change their decision. To move it into the footer, add the %s shortcode there: on pages with that button or a “Cookie settings” link, the floating one is not shown.', 'enkrat-cookie'),
                '[enkrat_cookie_button]'
            )
        );
        $this->toggle(['fab'], __('Show the floating button', 'enkrat-cookie'));
        $this->choices(['fab_style'], [
            'icon' => ['label' => __('Round button with an icon', 'enkrat-cookie'), 'preview' => $this->fab_preview('icon')],
            'tab' => ['label' => __('Text tab at the screen edge', 'enkrat-cookie'), 'preview' => $this->fab_preview('tab')],
        ], 'compact');
        $this->text(['fab_text'], __('Tab text', 'enkrat-cookie'));
        $this->select(['fab_position'], __('Position', 'enkrat-cookie'), [
            'left' => __('Bottom left', 'enkrat-cookie'),
            'right' => __('Bottom right', 'enkrat-cookie'),
        ]);
        $this->toggle(
            ['builder_fab'],
            __('Show it in page builder editors', 'enkrat-cookie'),
            __('Bricks, Elementor, Divi, Oxygen, Breakdance and other builders show the page inside their editor. There the plugin shows only this button, the way visitors see it after making a choice: without the banner, blocking and tracking codes.', 'enkrat-cookie')
        );
        $this->card_close();

        $this->panel_close();
    }

    private function panel_categories(): void
    {
        $this->panel_open('categories');

        echo '<p class="enkrat-panel-intro">' . esc_html__('Categories visitors see in the settings window. Enable only those your site actually uses.', 'enkrat-cookie') . '</p>';

        foreach (Enkrat_Cookie_Settings::ALL_CATEGORIES as $id) {
            $badge = 'necessary' === $id ? '<span class="enkrat-badge">' . esc_html__('Always on', 'enkrat-cookie') . '</span>' : '';
            $this->card_open(esc_html($this->category_label($id)) . ' ' . $badge);

            if ('necessary' !== $id) {
                $this->toggle(['categories', $id, 'enabled'], __('Show the category', 'enkrat-cookie'));
            }
            $this->text(['categories', $id, 'title'], __('Name', 'enkrat-cookie'));
            $this->textarea(['categories', $id, 'description'], __('Description', 'enkrat-cookie'), '', 2);
            $this->text(['categories', $id, 'services'], __('Services', 'enkrat-cookie'), __('Comma-separated, shown in the settings window. Tracking codes from the Blocking tab are added automatically.', 'enkrat-cookie'));

            $this->card_close();
        }

        $this->panel_close();
    }

    private function panel_blocking(): void
    {
        $this->panel_open('blocking');

        echo '<p class="enkrat-alert enkrat-alert--info" data-show-if-mode="notice">' . esc_html__('In “Notice only” mode nothing is blocked and tracking codes are output right away. You can switch the mode on the General tab.', 'enkrat-cookie') . '</p>';

        $this->card_open(__('Tracking codes', 'enkrat-cookie'), __('The plugin outputs the tracking code itself and runs it only after consent. If the code is already in your theme or another plugin, remove it there, otherwise visits are counted twice.', 'enkrat-cookie'));
        echo '<div class="enkrat-integration">';
        echo '<h3 class="enkrat-integration__title">' . esc_html(Enkrat_Cookie_Services::name('yandex_metrika')) . '</h3>';
        $this->text(['ym_id'], __('Counter ID', 'enkrat-cookie'), '', ['inputmode' => 'numeric', 'placeholder' => '12345678']);
        echo '<div class="enkrat-grid enkrat-grid--2">';
        $this->toggle(['ym_clickmap'], __('Click map', 'enkrat-cookie'));
        $this->toggle(['ym_track_links'], __('External links and downloads', 'enkrat-cookie'));
        $this->toggle(['ym_accurate_bounce'], __('Accurate bounce rate', 'enkrat-cookie'));
        $this->toggle(['ym_webvisor'], __('Session Replay (Webvisor)', 'enkrat-cookie'), __('Records visitor actions, including typing in form fields. Enable it deliberately and hide fields with personal data from recording.', 'enkrat-cookie'));
        echo '</div></div>';

        echo '<div class="enkrat-integration">';
        echo '<h3 class="enkrat-integration__title">Google Analytics 4</h3>';
        $this->text(['ga_id'], __('Measurement ID', 'enkrat-cookie'), '', ['placeholder' => 'G-XXXXXXXXXX']);
        echo '</div>';

        echo '<div class="enkrat-integration">';
        echo '<h3 class="enkrat-integration__title">Google Tag Manager</h3>';
        echo '<div class="enkrat-grid enkrat-grid--2">';
        $this->text(['gtm_id'], __('Container ID', 'enkrat-cookie'), '', ['placeholder' => 'GTM-XXXXXXX']);
        $this->select(['gtm_category'], __('Category', 'enkrat-cookie'), [
            'marketing' => $this->category_label('marketing'),
            'analytics' => $this->category_label('analytics'),
        ]);
        echo '</div>';
        echo '<p class="enkrat-field__help">' . esc_html__('The container runs as a whole, so choose the strictest category among the tags inside it.', 'enkrat-cookie') . '</p>';
        echo '</div>';

        echo '<div class="enkrat-integration">';
        echo '<h3 class="enkrat-integration__title">' . esc_html(Enkrat_Cookie_Services::name('vk_ads')) . '</h3>';
        $this->text(['vk_id'], __('Pixel ID', 'enkrat-cookie'), '', ['inputmode' => 'numeric', 'placeholder' => '3456789']);
        echo '</div>';
        $this->card_close();

        $this->card_open(__('Autoblocking', 'enkrat-cookie'), __('The plugin finds code of known services added by the theme or other plugins and keeps it from loading before consent.', 'enkrat-cookie'));
        $this->toggle(['autoblock'], __('Block known analytics and advertising services', 'enkrat-cookie'));
        foreach (['analytics', 'marketing'] as $category) {
            $this->services_list($category);
        }
        $this->detected();
        $this->card_close();

        $this->card_open(__('Video and maps', 'enkrat-cookie'), __('YouTube, Vimeo, VK Video, Rutube, Yandex Maps and Google Maps receive the visitor’s IP address when they load. With this option a placeholder is shown instead, and its button enables the “External services” category.', 'enkrat-cookie'));
        $this->toggle(['embeds'], __('Block embedded content until consent', 'enkrat-cookie'));
        $this->services_list('external');
        echo '<p class="enkrat-field__help">' . esc_html__('Maps built with a JavaScript API stay empty until consent: no placeholder is shown for them.', 'enkrat-cookie') . '</p>';
        $this->card_close();

        $this->card_open('Google Consent Mode v2');
        $this->toggle(['consent_mode'], __('Pass the visitor’s decision to Google Consent Mode', 'enkrat-cookie'), __('Google tags inside GTM learn what the visitor agreed to and limit data collection themselves.', 'enkrat-cookie'));
        $this->card_close();

        echo '<p class="enkrat-panel-intro">' . esc_html__('Your own blocking rules and the cookie list are on the Advanced tab.', 'enkrat-cookie') . '</p>';

        $this->panel_close();
    }

    /**
     * Вкладка «Продвинутое»: то, что нужно не всем. На остальных вкладках эти
     * настройки только мешали бы тем, кому хватает стандартного поведения.
     */
    private function panel_advanced(): void
    {
        $this->panel_open('advanced');

        $this->card_open(__('Banner until a choice is made', 'enkrat-cookie'));
        $this->toggle(
            ['scroll_lock'],
            __('Dim the page and do not let it scroll until the visitor chooses', 'enkrat-cookie'),
            __('The visitor sees the site only after clicking “Accept all” or “Necessary only”. Refusing is as easy as accepting, so this is not a forbidden cookie wall, but some visitors may leave the site.', 'enkrat-cookie')
        );
        $this->card_close();

        $this->panel_cookies();

        $this->card_open(__('Custom blocking rules', 'enkrat-cookie'), __('For scripts the plugin does not know: what to block until consent and what never to touch.', 'enkrat-cookie'));
        $this->textarea(
            ['custom_rules'],
            __('Also block', 'enkrat-cookie'),
            sprintf(
                /* translators: 1: rule format, 2: list of categories, 3: example rule. */
                esc_html__('One rule per line: %1$s. Categories: %2$s. Example: %3$s', 'enkrat-cookie'),
                '<code>' . esc_html__('address or code fragment | category', 'enkrat-cookie') . '</code>',
                '<code>analytics</code>, <code>marketing</code>, <code>external</code>',
                '<code>cdn.callibri.ru | analytics</code>'
            ),
            4,
            true
        );
        $this->textarea(['exclusions'], __('Never block', 'enkrat-cookie'), esc_html__('Scripts whose address or code contains these strings are left alone. One exclusion per line.', 'enkrat-cookie'), 3, true);
        $this->card_close();

        // Каталог WordPress.org не принимает плагины, которые вставляют на сайт
        // произвольный JavaScript, поэтому в его сборке этой карточки нет.

        $this->panel_white_label();
        $this->panel_stats();
        $this->developer_notes();

        $this->panel_close();
    }

    /**
     * White label. Когда он задан в коде, карточки нет: так агентство прячет
     * настройку от клиента с правами администратора.
     */
    private function panel_white_label(): void
    {
        if ($this->white_label->locked()) {
            return;
        }

        // Сведения об обновлениях меняет только редакция enkrat, поэтому в сборке для
        // каталога о них не говорится. В исходнике выполняются оба блока, и остаётся
        // текст второго - редакции enkrat.
        $about = __('For agencies: the plugin appears under your name in the Settings menu, on this page and in the plugin list. The developer’s branding and links are hidden.', 'enkrat-cookie');
        $this->card_open(__('White label', 'enkrat-cookie'), $about);
        $this->toggle(['white_label', 'enabled'], __('Show the plugin under your own name', 'enkrat-cookie'));

        // Сетка задаёт display: grid и перебила бы hidden, поэтому прячется обёртка.
        printf('<div data-show-if-checked="%s"><div class="enkrat-grid enkrat-grid--2">', esc_attr($this->id(['white_label', 'enabled'])));
        $this->text(['white_label', 'name'], __('Plugin name', 'enkrat-cookie'), '', ['placeholder' => __('Cookie Consent', 'enkrat-cookie')]);
        $this->text(['white_label', 'author'], __('Author', 'enkrat-cookie'));
        $this->text(['white_label', 'author_uri'], __('Author website', 'enkrat-cookie'), '', ['inputmode' => 'url', 'placeholder' => 'https://']);
        $this->text(['white_label', 'description'], __('Description in the plugin list', 'enkrat-cookie'), '', ['placeholder' => __('Leave empty to keep the standard one', 'enkrat-cookie')]);
        echo '</div></div>';

        printf(
            '<p class="enkrat-field__help">%s</p>',
            sprintf(
                /* translators: 1: PHP constant name, 2: file name. */
                esc_html__('Any administrator of the site sees this setting and can turn it off. To hide it from a client, set white label with the %1$s constant in %2$s instead: this card then disappears.', 'enkrat-cookie'),
                '<code>ENKRAT_COOKIE_WHITE_LABEL</code>',
                '<code>wp-config.php</code>'
            )
        );

        $this->card_close();
    }

    /**
     * Статистика установок: что именно уходит разработчику и переключатель.
     */
    private function panel_stats(): void
    {
        $this->card_open(
            __('Usage statistics', 'enkrat-cookie'),
            __('Once a day the plugin lets its developer know that it works on this site. This shows how many sites use the plugin and which versions still need support.', 'enkrat-cookie')
        );

        if (Enkrat_Cookie_Stats::locked()) {
            // Переключателя нет, а сохранённое значение должно пережить сохранение формы.
            printf('<input type="hidden" name="%s" value="%s">', esc_attr($this->name('stats')), esc_attr($this->value('stats') ? '1' : ''));
            printf(
                '<p class="enkrat-alert enkrat-alert--info">%s</p>',
                sprintf(
                    /* translators: 1: PHP constant name, 2: file name. */
                    esc_html__('Sending is turned off by the %1$s constant in %2$s.', 'enkrat-cookie'),
                    '<code>ENKRAT_COOKIE_NO_STATS</code>',
                    '<code>wp-config.php</code>'
                )
            );
        } else {
            $this->toggle(['stats'], __('Send usage statistics to the plugin developer', 'enkrat-cookie'));
            // Просьба от имени студии: при white label её некому произносить.
            if (!$this->white_label->enabled()) {
                $this->stats_nudge();
            }
        }

        echo '<ul class="enkrat-list">';
        foreach ([
            __('Sent: the site address, a random installation ID, the plugin and WordPress versions, and whether the plugin was activated, deactivated or deleted.', 'enkrat-cookie'),
            __('Never sent: email addresses, users, visitors, the consent log or settings.', 'enkrat-cookie'),
            __('Copies of the site on local addresses (localhost, .test, .local) send nothing.', 'enkrat-cookie'),
        ] as $line) {
            echo '<li>' . esc_html($line) . '</li>';
        }
        echo '</ul>';

        $this->card_close();
    }

    /**
     * Просьба оставить статистику. Скрипт показывает её, только когда переключатель
     * снимают сейчас: при уже выключенной отправке она не появляется при каждом визите.
     */
    private function stats_nudge(): void
    {
        ?>
        <div class="enkrat-nudge" data-stats-nudge hidden>
            <?php echo wp_kses($this->cookie_face('sad', 'enkrat-nudge__icon'), Enkrat_Cookie::allowed_html()); ?>
            <div class="enkrat-nudge__body">
                <p class="enkrat-nudge__title"><?php esc_html_e('Are you sure?', 'enkrat-cookie'); ?></p>
                <p class="enkrat-nudge__text"><?php esc_html_e('The plugin is completely free. Statistics put no load on your site: it is one short background request a day. But it shows us that people really need the plugin, and that motivates us most to keep improving it.', 'enkrat-cookie'); ?></p>
                <div class="enkrat-nudge__actions">
                    <button type="button" class="button button-primary" data-stats-keep><?php esc_html_e('Keep it on', 'enkrat-cookie'); ?></button>
                    <span class="enkrat-nudge__note"><?php esc_html_e('Turning it off anyway? Changed your mind? The load is zero, and the statistics contain no personal data of visitors or users.', 'enkrat-cookie'); ?></span>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Есть ли что показать на вкладке «Поддержать». При white label вкладки нет:
     * клиенту агентства просьбы студии ни к чему.
     */
    private function donations(): bool
    {
        return !$this->white_label->enabled() && ('' !== self::DONATE_CARD_URL || [] !== self::DONATE_CRYPTO);
    }

    /**
     * Вкладка «Поддержать»: оплата картой и криптокошельки. Вне формы настроек,
     * как журнал: сохранять здесь нечего.
     */
    private function panel_donate(): void
    {
        $this->panel_open('donate');
        ?>
        <div class="enkrat-card enkrat-donate">
            <div class="enkrat-donate__hero">
                <?php echo wp_kses($this->cookie_face('happy', 'enkrat-donate__icon'), Enkrat_Cookie::allowed_html()); ?>
                <div>
                    <h2 class="enkrat-card__title"><?php esc_html_e('Support the development', 'enkrat-cookie'); ?></h2>
                    <p class="enkrat-donate__intro"><?php esc_html_e('Enkrat Cookie is free and will stay free. If it saved you time or a lawyer’s fee, you can support its development with any amount. Donations help keep the country laws up to date and add new services and translations.', 'enkrat-cookie'); ?></p>
                </div>
            </div>

            <div class="enkrat-donate__ways">
                <?php if ('' !== self::DONATE_CARD_URL) : ?>
                    <div class="enkrat-donate__way enkrat-donate__way--card">
                        <div>
                            <h3 class="enkrat-donate__title"><?php esc_html_e('By card', 'enkrat-cookie'); ?></h3>
                            <p class="enkrat-donate__text"><?php esc_html_e('A secure payment page opens in a new tab.', 'enkrat-cookie'); ?></p>
                        </div>
                        <a class="button button-primary" href="<?php echo esc_url(self::DONATE_CARD_URL); ?>" target="_blank" rel="noopener"><?php esc_html_e('Donate by card', 'enkrat-cookie'); ?></a>
                    </div>
                <?php endif; ?>

                <?php if ([] !== self::DONATE_CRYPTO) : ?>
                    <div class="enkrat-donate__way">
                        <h3 class="enkrat-donate__title"><?php esc_html_e('Cryptocurrency', 'enkrat-cookie'); ?></h3>
                        <p class="enkrat-donate__text"><?php esc_html_e('Send coins only in the network shown next to the address: a transfer in another network will be lost.', 'enkrat-cookie'); ?></p>
                        <ul class="enkrat-donate__wallets">
                            <?php foreach (self::DONATE_CRYPTO as $network => $address) : ?>
                                <li class="enkrat-donate__wallet">
                                    <span class="enkrat-donate__network"><?php echo esc_html($network); ?></span>
                                    <code class="enkrat-donate__address"><?php echo esc_html($address); ?></code>
                                    <button type="button" class="button enkrat-donate__copy" data-copy="<?php echo esc_attr($address); ?>" data-copied="<?php esc_attr_e('Copied', 'enkrat-cookie'); ?>"><?php esc_html_e('Copy', 'enkrat-cookie'); ?></button>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>

            <p class="enkrat-donate__note"><?php esc_html_e('Not ready to donate? Tell your colleagues about the plugin, that helps a lot too. Thank you!', 'enkrat-cookie'); ?></p>
        </div>
        <?php
        $this->panel_close();
    }

    /**
     * Печенька с лицом: грустит в просьбе оставить статистику, радуется на вкладке поддержки.
     *
     * @param string $mood  sad или happy.
     * @param string $class Класс элемента.
     */
    private function cookie_face(string $mood, string $class): string
    {
        $face = 'sad' === $mood
            ? '<path d="M20.5 27 27 24.5M43.5 27 37 24.5M27.5 43q4.5-3.5 9 0" fill="none" stroke="#2b1a0e" stroke-width="2.2" stroke-linecap="round"/>'
                . '<path d="M44.2 33.5c-1.6 2.6-2.3 4.3-1.1 5.5a2 2 0 0 0 3-.3c.8-1.5-.3-3.1-1.9-5.2z" fill="#7cc4f2"/>'
            : '<path d="M26.5 39.5q5.5 5 11 0" fill="none" stroke="#2b1a0e" stroke-width="2.2" stroke-linecap="round"/>'
                . '<path d="M51 7.6c-1.4-2.1-4.8-1.5-4.8 1.3 0 2.3 4.8 5.1 4.8 5.1s4.8-2.8 4.8-5.1c0-2.8-3.4-3.4-4.8-1.3z" fill="#e8576a"/>';

        return sprintf(
            '<svg class="%s" viewBox="0 0 64 64" width="64" height="64" aria-hidden="true" focusable="false">'
            . '<circle cx="32" cy="32" r="27" fill="#e9b47a" stroke="#c58a4e" stroke-width="2"/>'
            . '<g fill="#7a4a24"><circle cx="18" cy="21" r="3.2"/><circle cx="45" cy="18" r="2.8"/><circle cx="49" cy="42" r="3.2"/><circle cx="16" cy="44" r="2.6"/><circle cx="34" cy="52" r="2.4"/><circle cx="31" cy="13" r="2"/></g>'
            . '<g fill="#f08a7e" opacity=".55"><ellipse cx="19.5" cy="37" rx="3.2" ry="2"/><ellipse cx="44.5" cy="37" rx="3.2" ry="2"/></g>'
            . '<g fill="#2b1a0e"><circle cx="25" cy="31" r="3.2"/><circle cx="39" cy="31" r="3.2"/></g>'
            . '<g fill="#fff"><circle cx="26.2" cy="29.8" r="1.1"/><circle cx="40.2" cy="29.8" r="1.1"/></g>'
            . '%s</svg>',
            esc_attr($class),
            $face
        );
    }

    /**
     * Карточка cookie: таблица для политики, найденные cookie и свой список.
     */
    private function panel_cookies(): void
    {
        $this->card_open(
            __('Cookies on the site', 'enkrat-cookie'),
            __('The list is used for the cookie table on the cookie policy page and for removing cookies when a visitor withdraws consent.', 'enkrat-cookie')
        );

        printf(
            '<p class="enkrat-card__description">%s</p>',
            sprintf(
                /* translators: %s: shortcode. */
                esc_html__('Add the %s shortcode to the cookie policy page: the table builds itself from the tracking codes, the services found on the site and your list below, with lifetimes and purposes.', 'enkrat-cookie'),
                '<code>[enkrat_cookie_table]</code>'
            )
        );

        // Список собирает admin.js из document.cookie этого браузера: сервер cookie
        // не читает и не хранит, ему достаточно отдать шаблоны известных cookie.
        $found = [
            'known' => $this->cookies->known_patterns(),
            'skip' => Enkrat_Cookie_Cookies::WP_PREFIXES,
            'add' => __('add to the list', 'enkrat-cookie'),
        ];
        printf(
            '<div class="enkrat-field" data-cookies-found="%s"><span class="enkrat-field__label">%s</span>'
            . '<p class="enkrat-field__help" data-cookies-found-empty>%s</p>'
            . '<ul class="enkrat-found" data-cookies-found-list hidden></ul>'
            . '<p class="enkrat-field__help" data-cookies-found-help hidden>%s</p></div>',
            esc_attr((string) wp_json_encode($found)),
            esc_html__('Found on the site', 'enkrat-cookie'),
            esc_html__('Nothing yet. Open the site in this browser, accept all cookies and come back: cookies your browser received from the site will appear here.', 'enkrat-cookie'),
            esc_html__('The plugin sees the cookies this browser keeps for the site, except those hidden from scripts, such as the WordPress login cookies. Unknown ones are not in the table until you add them to the list and describe them.', 'enkrat-cookie')
        );

        $this->textarea(
            ['custom_cookies'],
            __('Your cookies', 'enkrat-cookie'),
            sprintf(
                /* translators: 1: line format, 2: list of categories, 3: example line. */
                esc_html__('One cookie per line: %1$s. Categories: %2$s. An asterisk at the end of the name means any ending. Example: %3$s', 'enkrat-cookie'),
                '<code>' . esc_html__('name | category | lifetime | purpose', 'enkrat-cookie') . '</code>',
                '<code>necessary</code>, <code>analytics</code>, <code>marketing</code>, <code>external</code>',
                '<code>' . esc_html__('cart_id | necessary | 30 days | Keeps the shopping cart', 'enkrat-cookie') . '</code>'
            ),
            4,
            true
        );

        printf(
            '<details class="enkrat-table-preview"><summary class="enkrat-table-preview__summary">%s</summary><div class="enkrat-table-preview__body">%s</div></details>',
            esc_html__('Preview the table (saved settings)', 'enkrat-cookie'),
            wp_kses($this->cookies->shortcode(), Enkrat_Cookie::allowed_html())
        );

        $this->card_close();
    }

    private function panel_log(): void
    {
        $this->panel_open('log');

        $stats = $this->log->stats(30);
        $cards = [
            'total' => __('Total decisions', 'enkrat-cookie'),
            'accept_all' => _x('Accepted all', 'consent statistics', 'enkrat-cookie'),
            'reject_all' => _x('Necessary only', 'consent statistics', 'enkrat-cookie'),
            'custom' => _x('Custom choice', 'consent statistics', 'enkrat-cookie'),
        ];

        $this->card_open(__('Last 30 days', 'enkrat-cookie'));
        echo '<div class="enkrat-stats">';
        foreach ($cards as $key => $label) {
            printf(
                '<div class="enkrat-stat"><span class="enkrat-stat__value">%s</span><span class="enkrat-stat__label">%s</span></div>',
                esc_html(number_format_i18n($stats[$key] ?? 0)),
                esc_html($label)
            );
        }
        echo '</div>';
        if (!$this->settings->get('log')) {
            echo '<p class="enkrat-alert enkrat-alert--info">' . esc_html__('The log is turned off on the General tab, new decisions are not recorded.', 'enkrat-cookie') . '</p>';
        }
        $this->card_close();

        $this->card_open(__('Latest records', 'enkrat-cookie'));
        $rows = $this->log->latest(20);
        if ([] === $rows) {
            echo '<p class="enkrat-empty">' . esc_html__('No records yet.', 'enkrat-cookie') . '</p>';
        } else {
            printf(
                '<div class="enkrat-table-wrap"><table class="enkrat-table"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>',
                esc_html__('Date', 'enkrat-cookie'),
                esc_html__('Decision', 'enkrat-cookie'),
                esc_html__('Categories', 'enkrat-cookie'),
                esc_html__('Revision', 'enkrat-cookie'),
                esc_html__('Page', 'enkrat-cookie')
            );
            $date_format = get_option('date_format') . ' ' . get_option('time_format');
            foreach ($rows as $row) {
                printf(
                    '<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td class="enkrat-table__url">%s</td></tr>',
                    esc_html((string) wp_date($date_format, (int) strtotime($row['created_at'] . ' UTC'))),
                    esc_html($this->action_label($row['action'])),
                    wp_kses($this->categories_badges((string) $row['categories']), Enkrat_Cookie::allowed_html()),
                    (int) $row['revision'],
                    esc_html((string) wp_parse_url($row['page_url'], PHP_URL_PATH))
                );
            }
            echo '</tbody></table></div>';
        }
        printf(
            '<p><a class="button" href="%s">%s</a></p>',
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=enkrat_cookie_export'), 'enkrat_cookie_export')),
            esc_html__('Download the full log (CSV)', 'enkrat-cookie')
        );
        $this->card_close();

        $this->panel_close();
    }

    private function services_list(string $category): void
    {
        $services = Enkrat_Cookie_Services::by_category($category);
        if ([] === $services) {
            return;
        }

        printf('<fieldset class="enkrat-services"><legend>%s</legend><div class="enkrat-services__list">', esc_html($this->category_label($category)));
        foreach (array_keys($services) as $id) {
            $path = ['services', $id];
            $label = Enkrat_Cookie_Services::name($id);
            if ('google_tag_manager' === $id) {
                /* translators: %s: service name. */
                $label = sprintf(__('%s (category as set above)', 'enkrat-cookie'), $label);
            }
            printf(
                '<label class="enkrat-chip"><input type="checkbox" name="%s" value="1"%s><span>%s</span></label>',
                esc_attr($this->name(...$path)),
                checked((bool) $this->value(...$path), true, false),
                esc_html($label)
            );
        }
        echo '</div></fieldset>';
    }

    private function detected(): void
    {
        $detected = Enkrat_Cookie_Blocker::detected();
        if ([] === $detected) {
            echo '<p class="enkrat-field__help">' . esc_html__('Services found on the site will appear here after visitors open its pages.', 'enkrat-cookie') . '</p>';
            return;
        }

        echo '<div class="enkrat-detected"><p class="enkrat-detected__title">' . esc_html__('Found and blocked on the site:', 'enkrat-cookie') . '</p><ul class="enkrat-detected__list">';
        foreach ($detected as $id => $info) {
            $forget = add_query_arg(['action' => 'enkrat_cookie_forget', 'service' => rawurlencode($id)], admin_url('admin-post.php'));
            printf(
                '<li class="enkrat-detected__item"><strong>%s</strong> <span class="enkrat-detected__meta">%s</span> <a class="enkrat-detected__forget" href="%s">%s</a></li>',
                esc_html(Enkrat_Cookie_Services::name($id)),
                esc_html(sprintf(
                    /* translators: 1: human-readable time difference, 2: page path. */
                    __('%1$s ago, %2$s', 'enkrat-cookie'),
                    human_time_diff($info['time']),
                    $info['path']
                )),
                esc_url(wp_nonce_url($forget, 'enkrat_cookie_forget')),
                esc_html__('remove', 'enkrat-cookie')
            );
        }
        echo '</ul>';

        printf(
            '<p class="enkrat-detected__help">%s %s</p>',
            esc_html__('These services go into the cookie table. If you have removed a service’s code from the site, remove it here too: if the code is still on some page, the service will come back when that page is opened.', 'enkrat-cookie'),
            esc_html(sprintf(
                /* translators: %d: number of days. */
                _n('A service not seen on the site for %d day leaves the list by itself.', 'A service not seen on the site for %d days leaves the list by itself.', Enkrat_Cookie_Blocker::DETECTED_DAYS, 'enkrat-cookie'),
                Enkrat_Cookie_Blocker::DETECTED_DAYS
            ))
        );
        echo '</div>';
    }

    /**
     * Убирает сервис из найденных на сайте (admin-post.php?action=enkrat_cookie_forget).
     */
    public function forget_detected(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to change these settings.', 'enkrat-cookie'), 403);
        }
        check_admin_referer('enkrat_cookie_forget');

        $service = isset($_GET['service']) ? sanitize_key(wp_unslash($_GET['service'])) : '';
        if ('' !== $service) {
            Enkrat_Cookie_Blocker::forget($service);
        }

        wp_safe_redirect($this->page_url() . '#blocking');
        exit;
    }

    private function developer_notes(): void
    {
        ?>
        <details class="enkrat-card enkrat-dev">
            <summary class="enkrat-dev__summary"><?php esc_html_e('For developers: manual markup and API', 'enkrat-cookie'); ?></summary>
            <div class="enkrat-dev__body">
                <p>
                    <?php
                    printf(
                        /* translators: 1: type attribute, 2: src attribute, 3: data-enkrat-src attribute. */
                        esc_html__('Any script can be blocked manually: change %1$s and move %2$s to %3$s.', 'enkrat-cookie'),
                        '<code>type</code>',
                        '<code>src</code>',
                        '<code>data-enkrat-src</code>'
                    );
                    ?>
                </p>
<pre><code>&lt;script type="text/plain" data-enkrat-category="analytics"&gt;
  /* tracking code */
&lt;/script&gt;

&lt;script type="text/plain" data-enkrat-category="marketing"
        data-enkrat-src="https://example.com/pixel.js" async&gt;&lt;/script&gt;

&lt;iframe data-enkrat-category="external"
        data-enkrat-src="https://www.youtube.com/embed/ID"&gt;&lt;/iframe&gt;</code></pre>
                <p>
                    <?php
                    /* translators: %s: WordPress function name. */
                    printf(esc_html__('Scripts added with %s are blocked by handle:', 'enkrat-cookie'), '<code>wp_enqueue_script</code>');
                    ?>
                </p>
<pre><code>add_filter('enkrat_cookie_handles', fn($map) =&gt; $map + ['my-handle' =&gt; 'analytics']);</code></pre>
                <p><?php esc_html_e('JavaScript API:', 'enkrat-cookie'); ?></p>
<pre><code>EnkratCookie.mode;                  // 'consent' | 'notice' | 'off'
EnkratCookie.has('analytics');      // true | false
EnkratCookie.open();                // open the settings window
EnkratCookie.on(state =&gt; { ... });  // subscribe to changes
document.addEventListener('enkrat-cookie:change', e =&gt; console.log(e.detail));</code></pre>
                <p>
                    <?php
                    /* translators: %s: HTML attribute name. */
                    printf(esc_html__('The %s attribute on a tag excludes it from autoblocking.', 'enkrat-cookie'), '<code>data-enkrat-skip</code>');
                    ?>
                </p>
            </div>
        </details>
        <?php
    }

    /**
     * @return array<string, string>
     */
    private function tabs(): array
    {
        $tabs = [
            'general' => __('General', 'enkrat-cookie'),
            'texts' => __('Texts', 'enkrat-cookie'),
            'design' => __('Appearance', 'enkrat-cookie'),
            'categories' => __('Categories', 'enkrat-cookie'),
            'blocking' => __('Blocking', 'enkrat-cookie'),
            'advanced' => __('Advanced', 'enkrat-cookie'),
            'log' => __('Log', 'enkrat-cookie'),
        ];

        if ($this->donations()) {
            $tabs['donate'] = __('Donate', 'enkrat-cookie');
        }

        return $tabs;
    }

    /**
     * @return array<string, string>
     */
    private function mode_labels(): array
    {
        return [
            'consent' => __('Consent by category', 'enkrat-cookie'),
            'notice' => __('Notice only', 'enkrat-cookie'),
            'off' => __('No banner', 'enkrat-cookie'),
        ];
    }

    private function category_label(string $id): string
    {
        $labels = [
            'necessary' => __('Necessary', 'enkrat-cookie'),
            'analytics' => __('Analytics', 'enkrat-cookie'),
            'marketing' => __('Advertising', 'enkrat-cookie'),
            'external' => __('External services', 'enkrat-cookie'),
        ];

        return $labels[$id] ?? $id;
    }

    private function action_label(string $action): string
    {
        $labels = [
            'accept_all' => _x('Accepted all', 'consent log record', 'enkrat-cookie'),
            'reject_all' => _x('Necessary only', 'consent log record', 'enkrat-cookie'),
            'custom' => _x('Custom choice', 'consent log record', 'enkrat-cookie'),
            'notice' => _x('Acknowledged', 'consent log record', 'enkrat-cookie'),
        ];

        return $labels[$action] ?? $action;
    }

    private function categories_badges(string $json): string
    {
        $categories = json_decode($json, true);
        if (!is_array($categories) || [] === $categories) {
            return '<span class="enkrat-muted">-</span>';
        }

        $html = '';
        foreach ($categories as $id => $allowed) {
            $html .= sprintf(
                '<span class="enkrat-tag enkrat-tag--%s">%s</span> ',
                $allowed ? 'on' : 'off',
                esc_html($this->category_label((string) $id))
            );
        }

        return $html;
    }

    private function layout_preview(string $layout): string
    {
        return sprintf('<span class="enkrat-layout enkrat-layout--%s"><span class="enkrat-layout__banner"></span></span>', esc_attr($layout));
    }

    private function fab_preview(string $style): string
    {
        return sprintf('<span class="enkrat-fab-preview enkrat-fab-preview--%s"><span class="enkrat-fab-preview__shape"></span></span>', esc_attr($style));
    }

    /**
     * Адрес сайта студии с UTM-метками: по ним видно, откуда пришёл посетитель.
     *
     * @param string $placement Место ссылки в админке.
     */
    private function brand_url(string $placement): string
    {
        return add_query_arg([
            'utm_source' => 'enkrat-cookie',
            'utm_medium' => 'plugin',
            'utm_campaign' => $placement,
        ], self::BRAND_URL);
    }

    /* ------------------------------------------------------------------ разметка полей */

    private function panel_open(string $tab): void
    {
        printf(
            '<section class="enkrat-admin__panel" id="enkrat-panel-%1$s" role="tabpanel" aria-labelledby="enkrat-tab-%1$s" data-panel="%1$s">',
            esc_attr($tab)
        );
    }

    private function panel_close(): void
    {
        echo '</section>';
    }

    /**
     * @param string $title       Заголовок. Может содержать span значка, остальная разметка вырезается.
     * @param string $description Пояснение, выводится как текст.
     */
    private function card_open(string $title, string $description = ''): void
    {
        echo '<div class="enkrat-card">';
        printf('<h2 class="enkrat-card__title">%s</h2>', wp_kses($title, ['span' => ['class' => true]]));
        if ('' !== $description) {
            printf('<p class="enkrat-card__description">%s</p>', esc_html($description));
        }
    }

    private function card_close(): void
    {
        echo '</div>';
    }

    /**
     * @param string $help Подсказка. Разрешены code, strong и ссылки - строки перевода с кодом собираются через sprintf.
     */
    private function row(string $label, string $control, string $help = '', string $for = ''): void
    {
        echo '<div class="enkrat-field">';
        if ('' !== $label) {
            printf('<label class="enkrat-field__label"%s>%s</label>', '' !== $for ? ' for="' . esc_attr($for) . '"' : '', esc_html($label));
        }
        echo wp_kses($control, Enkrat_Cookie::allowed_html());
        if ('' !== $help) {
            printf('<p class="enkrat-field__help">%s</p>', wp_kses($help, ['code' => [], 'strong' => [], 'a' => ['href' => true]]));
        }
        echo '</div>';
    }

    private function text(array $path, string $label, string $help = '', array $attrs = []): void
    {
        $id = $this->id($path);
        $extra = '';
        foreach ($attrs as $key => $value) {
            $extra .= sprintf(' %s="%s"', esc_attr($key), esc_attr((string) $value));
        }

        $this->row($label, sprintf(
            '<input type="text" id="%s" name="%s" value="%s" class="enkrat-input"%s>',
            esc_attr($id),
            esc_attr($this->name(...$path)),
            esc_attr((string) $this->value(...$path)),
            $extra
        ), $help, $id);
    }

    private function number(array $path, string $label, string $help, int $min, int $max): void
    {
        $id = $this->id($path);
        $this->row($label, sprintf(
            '<input type="number" id="%s" name="%s" value="%d" min="%d" max="%d" class="enkrat-input enkrat-input--short">',
            esc_attr($id),
            esc_attr($this->name(...$path)),
            (int) $this->value(...$path),
            $min,
            $max
        ), $help, $id);
    }

    private function textarea(array $path, string $label, string $help = '', int $rows = 3, bool $code = false, bool $readonly = false): void
    {
        $id = $this->id($path);
        $this->row($label, sprintf(
            '<textarea id="%s" name="%s" rows="%d" class="enkrat-input%s"%s>%s</textarea>',
            esc_attr($id),
            esc_attr($this->name(...$path)),
            $rows,
            $code ? ' enkrat-input--code' : '',
            $readonly ? ' readonly' : '',
            esc_textarea((string) $this->value(...$path))
        ), $help, $id);
    }

    private function select(array $path, string $label, array $options, string $help = ''): void
    {
        $id = $this->id($path);
        $html = sprintf(
            '<select id="%s" name="%s" class="enkrat-input">%s</select>',
            esc_attr($id),
            esc_attr($this->name(...$path)),
            $this->options($options, (string) $this->value(...$path))
        );

        $this->row($label, $html, $help, $id);
    }

    private function page_select(array $path, string $label, string $none): void
    {
        $id = $this->id($path);
        $html = wp_dropdown_pages([
            'name' => esc_attr($this->name(...$path)),
            'id' => esc_attr($id),
            'selected' => (int) $this->value(...$path),
            // WordPress выводит этот пункт как есть, без экранирования.
            'show_option_none' => esc_html($none),
            'option_none_value' => '0',
            'class' => 'enkrat-input',
            'echo' => 0,
        ]);

        $this->row($label, (string) $html, '', $id);
    }

    private function toggle(array $path, string $label, string $help = ''): void
    {
        $this->checkbox($path, $label, $help, (bool) $this->value(...$path), 'switch');
    }

    private function checkbox(array $path, string $label, string $help, bool $checked, string $style = 'checkbox'): void
    {
        $id = $this->id($path);
        $control = sprintf(
            '<label class="enkrat-%1$s" for="%2$s"><input type="checkbox" id="%2$s" name="%3$s" value="1"%4$s>%5$s<span class="enkrat-%1$s__label">%6$s</span></label>',
            $style,
            esc_attr($id),
            esc_attr($this->name(...$path)),
            checked($checked, true, false),
            'switch' === $style ? '<span class="enkrat-switch__track" aria-hidden="true"></span>' : '',
            esc_html($label)
        );

        $this->row('', $control, $help);
    }

    private function choices(array $path, array $options, string $variant): void
    {
        $current = (string) $this->value(...$path);
        printf('<div class="enkrat-choices enkrat-choices--%s" role="radiogroup">', esc_attr($variant));

        foreach ($options as $value => $option) {
            printf(
                '<label class="enkrat-choice"><input type="radio" name="%s" value="%s"%s><span class="enkrat-choice__body">%s<span class="enkrat-choice__label">%s%s</span>%s</span></label>',
                esc_attr($this->name(...$path)),
                esc_attr((string) $value),
                checked($current, (string) $value, false),
                wp_kses($option['preview'] ?? '', Enkrat_Cookie::allowed_html()),
                esc_html($option['label']),
                isset($option['badge']) ? ' <span class="enkrat-badge enkrat-badge--accent">' . esc_html($option['badge']) . '</span>' : '',
                isset($option['description']) ? '<span class="enkrat-choice__description">' . esc_html($option['description']) . '</span>' : ''
            );
        }

        echo '</div>';
    }

    private function name(string ...$path): string
    {
        return Enkrat_Cookie_Settings::OPTION . '[' . implode('][', $path) . ']';
    }

    private function id(array $path): string
    {
        return 'enkrat-' . implode('-', $path);
    }

    /**
     * Значение поля формы. Пустой текст означает, что владелец его не менял:
     * в поле показывается перевод по умолчанию на языке сайта.
     *
     * @return mixed
     */
    private function value(string ...$path)
    {
        $value = $this->dig($this->settings->all(), $path);

        if ('' === $value) {
            $value = $this->dig($this->settings->site_text_defaults(), $path) ?? '';
        }

        return $value;
    }

    /**
     * @return mixed
     */
    private function dig(array $data, array $path)
    {
        $value = $data;
        foreach ($path as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }

    private function page_url(): string
    {
        return admin_url('options-general.php?page=' . self::PAGE);
    }
}
