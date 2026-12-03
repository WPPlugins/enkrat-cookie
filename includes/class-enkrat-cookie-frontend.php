<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Фронтенд: guard в <head>, счётчики, скрипт баннера и его конфигурация, шорткод.
 */
final class Enkrat_Cookie_Frontend
{
    public const COOKIE = 'enkrat_cookie';

    /** Параметр адреса и действие nonce для ссылок предпросмотра со страницы настроек. */
    public const PREVIEW_PARAM = 'enkrat_cookie_preview';
    public const PREVIEW_ACTION = 'enkrat_cookie_preview';

    /**
     * Флаги JSON для данных внутри тега script. HEX_TAG экранирует < и >: текст
     * из настроек не сможет закрыть тег </script>.
     */
    private const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * Атрибуты, по которым популярные оптимизаторы (LiteSpeed, WP Rocket, Cloudflare
     * Rocket Loader, Jetpack Boost, WP Fastest Cache) оставляют скрипт на месте.
     * Guard обязан выполниться первым: отложенный или склеенный, он опоздает.
     */
    private const OPTIMIZER_SKIP = [
        'data-no-optimize' => '1',
        'data-no-defer' => '1',
        'data-no-minify' => '1',
        'data-cfasync' => 'false',
        'data-pagespeed-no-defer' => true,
        'data-jetpack-boost' => 'ignore',
        'data-wpfc-render' => 'false',
        'nowprocket' => true,
    ];

    private Enkrat_Cookie_Settings $settings;
    private Enkrat_Cookie_Rules $rules;
    private Enkrat_Cookie_Blocker $blocker;
    private Enkrat_Cookie_Placeholder $placeholder;
    private Enkrat_Cookie_Builders $builders;

    /** Режим из ссылки предпросмотра; null - обычный просмотр. Читается один раз за запрос. */
    private ?string $preview = null;
    private bool $preview_checked = false;

    public function __construct(
        Enkrat_Cookie_Settings $settings,
        Enkrat_Cookie_Rules $rules,
        Enkrat_Cookie_Blocker $blocker,
        Enkrat_Cookie_Placeholder $placeholder,
        Enkrat_Cookie_Builders $builders
    ) {
        $this->settings = $settings;
        $this->rules = $rules;
        $this->blocker = $blocker;
        $this->placeholder = $placeholder;
        $this->builders = $builders;
    }

    /**
     * Подключает хуки фронтенда.
     */
    public function register(): void
    {
        add_shortcode('enkrat_cookie_settings', [$this, 'shortcode']);
        add_shortcode('enkrat_cookie_button', [$this, 'button_shortcode']);

        if (!$this->settings->get('enabled')) {
            return;
        }

        // Guard должен встать раньше любых сторонних скриптов в <head>.
        add_action('wp_head', [$this, 'print_guard'], -9999);
        add_action('wp_head', [$this, 'print_integrations'], 20);
        add_action('wp_enqueue_scripts', [$this, 'enqueue']);
        add_filter('wp_script_attributes', [$this, 'script_attributes']);
        add_filter('wp_inline_script_attributes', [$this, 'script_attributes']);
    }

    /**
     * Печатает инлайновый guard, который перехватывает динамически вставленные трекеры.
     */
    public function print_guard(): void
    {
        if (!$this->has_guard()) {
            return;
        }

        // Название сервиса вставляется в HTML заглушки как есть, поэтому экранируется здесь:
        // перевод - внешние данные, как и любой текст из .po-файла.
        $frames = array_map(
            static fn(array $rule): array => [$rule[0], $rule[1], esc_html(Enkrat_Cookie_Services::name($rule[2]))],
            $this->rules->frame_rules()
        );

        // С правилами по странам режим выбирает guard: он выполняется первым,
        // и скрипт баннера потом берёт готовый ответ у него.
        $preview_mode = $this->preview_mode();
        $config = [
            'mode' => '' !== $preview_mode ? $preview_mode : 'consent',
            'geo' => '' !== $preview_mode ? null : $this->settings->geo(),
            'cookie' => self::COOKIE,
            'rev' => (int) $this->settings->get('revision'),
            'lifetime' => (int) $this->settings->get('lifetime'),
            'rules' => array_map(static fn(array $rule): array => [$rule[0], $rule[1]], $this->rules->script_rules()),
            'frames' => $frames,
            'exclusions' => $this->settings->exclusions(),
            'embed' => [] !== $frames ? $this->placeholder->template() : '',
            'token' => Enkrat_Cookie_Placeholder::TOKEN,
        ];

        wp_print_inline_script_tag(
            'window.enkratCookieGuard=' . wp_json_encode($config, self::JSON_FLAGS) . ";\n" . $this->guard_source(),
            ['id' => 'enkrat-cookie-guard'] + self::OPTIMIZER_SKIP
        );
    }

    /**
     * Выводит счётчики и свой код. В режиме согласия - заблокированными до согласия.
     *
     * noscript-версии счётчиков не выводятся намеренно: посетитель без JavaScript
     * не может дать согласие, а пиксель в noscript загрузился бы без него.
     */
    public function print_integrations(): void
    {
        // Правки в конструкторе - не визиты.
        if ($this->builders->active()) {
            return;
        }

        $consent_mode = $this->settings->is_consent_mode();

        foreach ($this->integration_scripts() as [$category, $attributes, $js]) {
            if ($consent_mode) {
                $attributes = $this->blocker->gate_attributes($attributes, $category);
            }
            if (null === $js) {
                wp_print_script_tag($attributes);
            } else {
                wp_print_inline_script_tag($js, $attributes);
            }
        }

    }

    /**
     * Подключает скрипт баннера и его конфигурацию.
     */
    public function enqueue(): void
    {
        // Холсту скрипт нужен, чтобы нарисовать кнопки из шорткода и плавающую кнопку,
        // а интерфейсу редактора - ничего: иначе кнопка была бы видна дважды.
        if (Enkrat_Cookie_Builders::EDITOR === $this->builders->context()) {
            return;
        }

        wp_enqueue_script(
            'enkrat-cookie',
            ENKRAT_COOKIE_URL . 'assets/js/enkrat-cookie' . Enkrat_Cookie::asset_suffix() . '.js',
            [],
            ENKRAT_COOKIE_VERSION,
            ['in_footer' => true, 'strategy' => 'defer']
        );

        // Данные кодируются прямо в месте вывода: так видно, что в тег script они
        // попадают только как JSON.
        wp_add_inline_script(
            'enkrat-cookie',
            'window.enkratCookieConfig=' . wp_json_encode($this->client_config(), self::JSON_FLAGS) . ';',
            'before'
        );
    }

    /**
     * Адрес предпросмотра баннера для страницы настроек.
     *
     * Ссылка подписана nonce: без него параметр в адресе ничего не делает, и чужая
     * ссылка не переключит администратору режим баннера.
     *
     * @param string $mode Режим из Enkrat_Cookie_Geo::MODES или пустая строка - режим сайта.
     */
    public static function preview_url(string $mode = ''): string
    {
        return add_query_arg([
            self::PREVIEW_PARAM => '' !== $mode ? $mode : '1',
            '_wpnonce' => wp_create_nonce(self::PREVIEW_ACTION),
        ], home_url('/'));
    }

    /**
     * Добавляет скриптам плагина атрибуты-исключения для оптимизаторов.
     *
     * @param array $attributes Атрибуты тега script.
     * @return array
     */
    public function script_attributes(array $attributes): array
    {
        $id = (string) ($attributes['id'] ?? '');

        return 0 === strpos($id, 'enkrat-cookie') ? $attributes + self::OPTIMIZER_SKIP : $attributes;
    }

    /**
     * Шорткод [enkrat_cookie_settings label="Настройки cookie"].
     *
     * @param array|string $atts Атрибуты шорткода.
     */
    public function shortcode($atts): string
    {
        $atts = shortcode_atts(['label' => ''], is_array($atts) ? $atts : [], 'enkrat_cookie_settings');

        return $this->settings_link((string) $atts['label']);
    }

    /**
     * Шорткод [enkrat_cookie_button text="Настройки cookie"].
     *
     * @param array|string $atts Атрибуты шорткода.
     */
    public function button_shortcode($atts): string
    {
        $atts = shortcode_atts(['text' => ''], is_array($atts) ? $atts : [], 'enkrat_cookie_button');

        return $this->settings_button((string) $atts['text']);
    }

    /**
     * Место для кнопки настроек - той же круглой кнопки с печенькой, что плавает
     * в углу, но в потоке страницы, например в подвале. В углу она спорит с чатами
     * и кнопками звонка, а в подвале её ищут там же, где ссылку на политику.
     *
     * Кнопку рисует скрипт в Shadow DOM, чтобы стили темы её не меняли. Атрибут
     * data-enkrat-cookie="open" делает место ссылкой на настройки: клик ловит общий
     * обработчик, а плавающая кнопка на такой странице не показывается.
     * Размер круглой кнопки резервируется сразу, чтобы подвал не прыгал.
     *
     * @param string $text Подпись рядом со значком. Пустая строка - только значок.
     */
    public function settings_button(string $text = ''): string
    {
        if (!$this->settings->get('enabled')) {
            return '';
        }

        if ('' !== $text) {
            return sprintf('<span class="enkrat-cookie-button" data-enkrat-cookie="open" data-enkrat-cookie-button data-text="%s"></span>', esc_attr($text));
        }

        return '<span class="enkrat-cookie-button" data-enkrat-cookie="open" data-enkrat-cookie-button style="display:inline-block;width:44px;height:44px;vertical-align:middle"></span>';
    }

    /**
     * HTML ссылки «Настройки cookie». Стилей у ссылки нет намеренно -
     * она наследует оформление футера или меню темы.
     *
     * @param string $label Текст ссылки, пустая строка - из настроек.
     */
    public function settings_link(string $label = ''): string
    {
        $label = '' !== $label ? $label : $this->settings->text('link_label');

        return sprintf(
            '<a href="#enkrat-cookie" class="enkrat-cookie-link" data-enkrat-cookie="open" role="button">%s</a>',
            esc_html($label)
        );
    }

    /**
     * Конфигурация для скрипта баннера.
     *
     * @return array<string, mixed>
     */
    public function client_config(): array
    {
        $s = $this->settings;

        $categories = [];
        foreach (array_merge(['necessary'], $s->enabled_categories()) as $id) {
            $categories[] = [
                'id' => $id,
                'title' => $s->category_text($id, 'title'),
                'description' => $s->category_text($id, 'description'),
                'required' => 'necessary' === $id,
                'services' => $this->category_services($id),
            ];
        }

        $links = [];
        $policy_url = $s->policy_url();
        if ('' !== $policy_url) {
            $links[] = ['url' => $policy_url, 'label' => $s->text('policy_label')];
        }
        $cookie_url = $s->cookie_policy_url();
        if ('' !== $cookie_url) {
            $links[] = ['url' => $cookie_url, 'label' => $s->text('cookie_label')];
        }
        $consent_url = $s->consent_url();
        if ('' !== $consent_url) {
            $links[] = ['url' => $consent_url, 'label' => $s->text('consent_label')];
        }

        $preview_mode = $this->preview_mode();
        $modes = '' !== $preview_mode ? [$preview_mode] : $s->modes();
        $is_consent = $s->is_consent_mode();
        $builder = $this->builders->is_canvas();

        // Текст баннера уходит в innerHTML. Сохранённый текст уже прошёл wp_kses при
        // сохранении, но перевод по умолчанию и правка опции в обход формы - нет.
        // Уведомление нужно и там, где баннера нет: ссылка «Настройки cookie» показывает его.
        $message = static fn(string $key): string => wp_kses($s->text($key), Enkrat_Cookie_Settings::ALLOWED_MESSAGE_TAGS);

        return [
            'version' => ENKRAT_COOKIE_VERSION,
            'mode' => $modes[0],
            // Если guard выведен, страну он уже определил, второй раз списки поясов не нужны.
            'geo' => '' === $preview_mode && !$this->has_guard() ? $s->geo() : null,
            'cookie' => self::COOKIE,
            'rev' => (int) $s->get('revision'),
            'lifetime' => (int) $s->get('lifetime'),
            'css' => ENKRAT_COOKIE_URL . 'assets/css/enkrat-cookie' . Enkrat_Cookie::asset_suffix() . '.css?ver=' . ENKRAT_COOKIE_VERSION,
            'log' => $s->get('log') ? rest_url('enkrat-cookie/v1/consent') : '',
            'preview' => $this->is_preview(),
            'builder' => $builder,
            'consentMode' => $is_consent && $s->get('consent_mode'),
            'ui' => [
                'layout' => $s->get('layout'),
                'theme' => $s->get('theme'),
                'radius' => $s->get('radius'),
                'font' => $s->get('font'),
                'buttons' => $s->get('buttons'),
                'icon' => (bool) $s->get('show_icon'),
                'fab' => $is_consent && $s->get('fab') && (!$builder || $s->get('builder_fab')),
                'lock' => (bool) $s->get('scroll_lock'),
                'fabStyle' => $s->get('fab_style'),
                'fabPosition' => $s->get('fab_position'),
                'colors' => $s->palette(),
            ],
            'texts' => [
                'title' => $s->text('title'),
                'message' => in_array('consent', $modes, true) ? $message('message') : '',
                'notice' => [] !== array_diff($modes, ['consent']) ? $message('notice_message') : '',
                'accept' => $s->text('btn_accept'),
                'reject' => $s->text('btn_reject'),
                'settings' => $s->text('btn_settings'),
                'save' => $s->text('btn_save'),
                'ok' => $s->text('btn_ok'),
                'modalTitle' => $s->text('modal_title'),
                'modalIntro' => $s->text('modal_intro'),
                'link' => $s->text('link_label'),
                'fab' => $s->text('fab_text'),
                'close' => __('Close', 'enkrat-cookie'),
                'alwaysOn' => __('Always active', 'enkrat-cookie'),
                'region' => __('Cookie notice', 'enkrat-cookie'),
            ],
            'links' => $links,
            'categories' => $categories,
            'cookies' => $is_consent ? $this->rules->cookies_by_category() : [],
        ];
    }

    /**
     * Теги счётчиков: [категория, атрибуты, код]. Код null - внешний скрипт по src.
     *
     * Сниппеты повторяют официальные коды установки, чтобы счётчики работали
     * так же, как при ручной вставке.
     *
     * @return array<int, array{0: string, 1: array<string, string|bool>, 2: string|null}>
     */
    private function integration_scripts(): array
    {
        $s = $this->settings;
        $snippets = [];

        $ym_id = (string) $s->get('ym_id');
        if ('' !== $ym_id) {
            $params = [
                'clickmap' => (bool) $s->get('ym_clickmap'),
                'trackLinks' => (bool) $s->get('ym_track_links'),
                'accurateTrackBounce' => (bool) $s->get('ym_accurate_bounce'),
                'webvisor' => (bool) $s->get('ym_webvisor'),
            ];
            $js = '(function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};'
                . 'm[i].l=1*new Date();for(var j=0;j<document.scripts.length;j++){if(document.scripts[j].src===r){return;}}'
                . 'k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})'
                . '(window,document,"script","https://mc.yandex.ru/metrika/tag.js","ym");'
                . 'ym(' . (int) $ym_id . ',"init",' . wp_json_encode($params) . ');';
            $snippets[] = ['analytics', ['id' => 'enkrat-ym'], $js];
        }

        $ga_id = (string) $s->get('ga_id');
        if ('' !== $ga_id) {
            $snippets[] = ['analytics', ['src' => 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode($ga_id), 'async' => true, 'id' => 'enkrat-ga'], null];
            $snippets[] = [
                'analytics',
                ['id' => 'enkrat-ga-config'],
                'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
                . 'gtag("js",new Date());gtag("config",' . wp_json_encode($ga_id) . ');',
            ];
        }

        $gtm_id = (string) $s->get('gtm_id');
        if ('' !== $gtm_id) {
            $js = '(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({"gtm.start":new Date().getTime(),event:"gtm.js"});'
                . 'var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!="dataLayer"?"&l="+l:"";'
                . 'j.async=true;j.src="https://www.googletagmanager.com/gtm.js?id="+i+dl;f.parentNode.insertBefore(j,f);})'
                . '(window,document,"script","dataLayer",' . wp_json_encode($gtm_id) . ');';
            $snippets[] = [(string) $s->get('gtm_category'), ['id' => 'enkrat-gtm'], $js];
        }

        $vk_id = (string) $s->get('vk_id');
        if ('' !== $vk_id) {
            $js = 'var _tmr=window._tmr||(window._tmr=[]);'
                . '_tmr.push({id:' . wp_json_encode($vk_id) . ',type:"pageView",start:(new Date()).getTime()});'
                . '(function(d,w,id){if(d.getElementById(id))return;var ts=d.createElement("script");ts.async=true;ts.id=id;'
                . 'ts.src="https://top-fwz1.mail.ru/js/code.js";var s=d.getElementsByTagName("script")[0];'
                . 's.parentNode.insertBefore(ts,s);})(document,window,"tmr-code");';
            $snippets[] = ['marketing', ['id' => 'enkrat-vk'], $js];
        }

        return $snippets;
    }

    /**
     * Названия сервисов категории для окна настроек: подключённые через плагин
     * плюс перечисленные владельцем вручную. Список не угадывается - показываем
     * только то, что действительно настроено.
     *
     * @return string[]
     */
    private function category_services(string $category): array
    {
        $s = $this->settings;
        $names = [];

        if ('analytics' === $category) {
            if ('' !== $s->get('ym_id')) {
                $names[] = Enkrat_Cookie_Services::name('yandex_metrika');
            }
            if ('' !== $s->get('ga_id')) {
                $names[] = Enkrat_Cookie_Services::name('google_analytics');
            }
        }
        if ('marketing' === $category && '' !== $s->get('vk_id')) {
            $names[] = Enkrat_Cookie_Services::name('vk_ads');
        }
        if ('' !== $s->get('gtm_id') && $s->get('gtm_category') === $category) {
            $names[] = Enkrat_Cookie_Services::name('google_tag_manager');
        }

        $manual = (string) ($s->get('categories')[$category]['services'] ?? '');
        foreach (explode(',', $manual) as $name) {
            $name = trim($name);
            if ('' !== $name) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    private function is_preview(): bool
    {
        return null !== $this->preview_request();
    }

    /**
     * Режим из адреса предпросмотра: ссылка с enkrat_cookie_preview=notice показывает
     * сайт так, как его видит посетитель из страны с этим режимом. Пустая строка -
     * режим определяется как обычно.
     */
    private function preview_mode(): string
    {
        return (string) $this->preview_request();
    }

    /**
     * Запрос предпросмотра: null - обычный просмотр, пустая строка - предпросмотр
     * в режиме сайта, иначе режим из ссылки.
     *
     * Предпросмотр открывается только по ссылке со страницы настроек: нужны право
     * управлять настройками и nonce этой ссылки (см. preview_url()).
     */
    private function preview_request(): ?string
    {
        if ($this->preview_checked) {
            return $this->preview;
        }
        $this->preview_checked = true;

        if (!isset($_GET[self::PREVIEW_PARAM], $_GET['_wpnonce']) || !current_user_can('manage_options')) {
            return null;
        }

        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), self::PREVIEW_ACTION)) {
            return null;
        }

        $mode = sanitize_key(wp_unslash($_GET[self::PREVIEW_PARAM]));

        return $this->preview = in_array($mode, Enkrat_Cookie_Geo::MODES, true) ? $mode : '';
    }

    /**
     * Выводится ли guard: он нужен, только если хоть что-то блокируется до согласия.
     * В редакторе конструктора не блокируется ничего.
     */
    private function has_guard(): bool
    {
        return $this->settings->is_consent_mode() && $this->rules->has_rules() && !$this->builders->active();
    }

    /**
     * Код guard: он печатается в каждую страницу, поэтому берётся минифицированная
     * сборка. Исходник - только при SCRIPT_DEBUG, для отладки.
     */
    private function guard_source(): string
    {
        static $source = null;

        if (null === $source) {
            $source = trim((string) file_get_contents(ENKRAT_COOKIE_DIR . 'assets/js/enkrat-cookie-guard' . Enkrat_Cookie::asset_suffix() . '.js'));
        }

        return $source;
    }
}
