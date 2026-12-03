<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Реестр известных сервисов аналитики, рекламы и встраиваемого контента.
 *
 * Поля сервиса:
 * - urls    - фрагменты адресов скриптов, пикселей и noscript-iframe;
 * - code    - регулярные выражения для инлайнового кода, в котором нет адреса загрузчика;
 * - frames  - фрагменты адресов встраиваемого контента, вместо него показывается заглушка;
 * - cookies - first-party cookie сервиса, удаляются при отзыве согласия (`*` - префикс).
 *
 * Порядок важен: правила проверяются сверху вниз до первого совпадения,
 * поэтому более узкие шаблоны (gtag/js?id=AW-) стоят раньше общих (gtag/js).
 *
 * Названия сервисов переводятся отдельно, в name(): реестр нужен ещё до init,
 * когда переводы грузить нельзя.
 */
final class Enkrat_Cookie_Services
{
    /**
     * Полный список сервисов.
     *
     * @return array<string, array{category: string, urls: string[], code: string[], frames: string[], cookies: string[]}>
     */
    public static function all(): array
    {
        static $services = null;

        if (null !== $services) {
            return $services;
        }

        $list = [
            'google_ads' => [
                'category' => 'marketing',
                'urls' => ['googletagmanager.com/gtag/js?id=AW-', 'googleadservices.com/pagead/conversion', 'googleads.g.doubleclick.net'],
                'code' => ['/gtag\(\s*[\'"]config[\'"]\s*,\s*[\'"]AW-/'],
                'cookies' => ['_gcl_*', '_gac_*'],
            ],
            'yandex_metrika' => [
                'category' => 'analytics',
                'urls' => ['mc.yandex.ru/metrika', 'mc.yandex.com/metrika', 'mc.yandex.ru/watch', 'mc.yandex.com/watch', 'mc.webvisor.org/metrika', 'mc.webvisor.com/metrika', 'yastatic.net/s3/metrika'],
                'code' => ['/\bym\s*\(\s*\d+\s*,\s*[\'"]init[\'"]/', '/\bnew\s+Ya\.Metrika2?\s*\(/'],
                // Без подчёркивания: в localStorage Метрика пишет ключи _ym<номер счётчика>_lsid и подобные.
                'cookies' => ['_ym*'],
            ],
            'google_analytics' => [
                'category' => 'analytics',
                'urls' => ['googletagmanager.com/gtag/js', 'google-analytics.com/analytics.js', 'google-analytics.com/ga.js'],
                'code' => ['/gtag\(\s*[\'"]config[\'"]\s*,\s*[\'"](G|UA)-/', '/\bga\(\s*[\'"]create[\'"]/'],
                'cookies' => ['_ga', '_ga_*', '_gid', '_gat*', '_dc_gtm_*'],
            ],
            'google_tag_manager' => [
                'category' => 'marketing',
                'urls' => ['googletagmanager.com/gtm.js', 'googletagmanager.com/ns.html'],
            ],
            'vk_ads' => [
                'category' => 'marketing',
                'urls' => ['top-fwz1.mail.ru', 'top.mail.ru/counter', 'vk.com/rtrg', 'vk.ru/rtrg'],
                'code' => ['/VK\.Retargeting/'],
                'cookies' => ['tmr_*', 'domain_sid'],
            ],
            'yandex_ads' => [
                'category' => 'marketing',
                'urls' => ['an.yandex.ru', 'yandex.ru/ads/system/context.js'],
                'code' => ['/Ya\.Context\.AdvManager/'],
            ],
            'meta_pixel' => [
                'category' => 'marketing',
                'urls' => ['connect.facebook.net', 'facebook.com/tr'],
                'code' => ['/fbq\(\s*[\'"]init[\'"]/'],
                'cookies' => ['_fbp', '_fbc'],
            ],
            'tiktok_pixel' => [
                'category' => 'marketing',
                'urls' => ['analytics.tiktok.com'],
                'cookies' => ['_ttp', 'ttcsid*', 'ttclid', '_tt_enable_cookie'],
            ],
            'microsoft_ads' => [
                'category' => 'marketing',
                'urls' => ['bat.bing.com'],
                'cookies' => ['_uetsid', '_uetvid', '_uetmsclkid'],
            ],
            'linkedin_insight' => [
                'category' => 'marketing',
                'urls' => ['snap.licdn.com/li.lms-analytics', 'px.ads.linkedin.com'],
                'code' => ['/_linkedin_partner_id/'],
                'cookies' => ['li_fat_id', 'li_giant', 'li_adsId'],
            ],
            'pinterest_tag' => [
                'category' => 'marketing',
                'urls' => ['s.pinimg.com/ct/', 'ct.pinterest.com'],
                'code' => ['/\bpintrk\(\s*[\'"]load[\'"]/'],
                'cookies' => ['_pin_unauth', '_epik', '_derived_epik'],
            ],
            'x_pixel' => [
                'category' => 'marketing',
                'urls' => ['static.ads-twitter.com', 'analytics.twitter.com'],
                'code' => ['/\btwq\(\s*[\'"](config|init)[\'"]/'],
                'cookies' => ['_twclid', '_twpid', '_twsid'],
            ],
            'seznam_sklik' => [
                'category' => 'marketing',
                'urls' => ['c.seznam.cz/js/rc.js'],
                'code' => ['/\brc\.retargetingHit\b/'],
                'cookies' => ['sznaiid'],
            ],
            'liveinternet' => [
                'category' => 'analytics',
                'urls' => ['counter.yadro.ru'],
            ],
            'hotjar' => [
                'category' => 'analytics',
                'urls' => ['static.hotjar.com', 'script.hotjar.com'],
                'code' => ['/_hjSettings/'],
                'cookies' => ['_hj*'],
            ],
            'clarity' => [
                'category' => 'analytics',
                'urls' => ['clarity.ms/tag'],
                'cookies' => ['_clck', '_clsk'],
            ],
            'calltouch' => [
                'category' => 'analytics',
                'urls' => ['mod.calltouch.ru'],
                'cookies' => ['_ct', '_ct_*', 'cted', 'call_s'],
            ],
            'roistat' => [
                'category' => 'analytics',
                'urls' => ['cloud.roistat.com'],
                'code' => ['/roistatProjectId/'],
                'cookies' => ['roistat_*'],
            ],
            'youtube' => [
                'category' => 'external',
                'urls' => ['youtube.com/iframe_api', 'youtube.com/player_api'],
                'frames' => ['youtube.com/embed', 'youtube-nocookie.com/embed'],
            ],
            'vk_video' => [
                'category' => 'external',
                'frames' => ['vk.com/video_ext.php', 'vk.ru/video_ext.php', 'vkvideo.ru/video_ext.php'],
            ],
            'rutube' => [
                'category' => 'external',
                'frames' => ['rutube.ru/play/embed'],
            ],
            'dzen' => [
                'category' => 'external',
                'frames' => ['dzen.ru/embed'],
            ],
            'vimeo' => [
                'category' => 'external',
                'urls' => ['player.vimeo.com/api'],
                'frames' => ['player.vimeo.com'],
            ],
            'yandex_maps' => [
                'category' => 'external',
                'urls' => ['api-maps.yandex.ru'],
                'frames' => ['yandex.ru/map-widget', 'yandex.com/map-widget', 'api-maps.yandex.ru/frame'],
            ],
            'google_maps' => [
                'category' => 'external',
                'urls' => ['maps.googleapis.com/maps/api'],
                'frames' => ['google.com/maps/embed', 'maps.google.com/maps'],
            ],
        ];

        $services = [];
        foreach ($list as $id => $service) {
            $services[$id] = $service + ['urls' => [], 'code' => [], 'frames' => [], 'cookies' => []];
        }

        return $services;
    }

    /**
     * Название сервиса на языке интерфейса.
     *
     * @param string $id Идентификатор сервиса. custom - свои правила владельца сайта.
     */
    public static function name(string $id): string
    {
        static $names = null;

        if (null === $names) {
            $names = [
                'google_ads' => 'Google Ads',
                'yandex_metrika' => __('Yandex Metrica', 'enkrat-cookie'),
                'google_analytics' => 'Google Analytics',
                'google_tag_manager' => 'Google Tag Manager',
                'vk_ads' => __('VK Ads / Top.Mail.Ru', 'enkrat-cookie'),
                'yandex_ads' => __('Yandex Advertising Network', 'enkrat-cookie'),
                'meta_pixel' => 'Meta Pixel',
                'tiktok_pixel' => 'TikTok Pixel',
                'microsoft_ads' => 'Microsoft Advertising',
                'linkedin_insight' => 'LinkedIn Insight Tag',
                'pinterest_tag' => 'Pinterest Tag',
                'x_pixel' => 'X (Twitter) Pixel',
                'seznam_sklik' => 'Seznam Sklik',
                'liveinternet' => 'LiveInternet',
                'hotjar' => 'Hotjar',
                'clarity' => 'Microsoft Clarity',
                'calltouch' => 'Calltouch',
                'roistat' => 'Roistat',
                'youtube' => 'YouTube',
                'vk_video' => __('VK Video', 'enkrat-cookie'),
                'rutube' => 'Rutube',
                'dzen' => __('Dzen', 'enkrat-cookie'),
                'vimeo' => 'Vimeo',
                'yandex_maps' => __('Yandex Maps', 'enkrat-cookie'),
                'google_maps' => __('Google Maps', 'enkrat-cookie'),
                'custom' => __('Custom rules', 'enkrat-cookie'),
            ];
        }

        return $names[$id] ?? $id;
    }

    /**
     * Идентификаторы всех сервисов.
     *
     * @return string[]
     */
    public static function ids(): array
    {
        return array_keys(self::all());
    }

    /**
     * Сервисы одной категории.
     *
     * @param string $category Ключ категории.
     * @return array<string, array> Сервисы, индексированные по идентификатору.
     */
    public static function by_category(string $category): array
    {
        return array_filter(self::all(), static fn(array $service): bool => $service['category'] === $category);
    }
}
