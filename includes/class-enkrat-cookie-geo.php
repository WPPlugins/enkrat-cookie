<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Режим баннера по стране посетителя: согласие, уведомление или ничего.
 *
 * Страна определяется в браузере по часовому поясу устройства (Europe/Berlin - Германия),
 * а не по IP. Запрос к стороннему сервису геолокации передал бы ему IP посетителя
 * до согласия, а база GeoIP на сервере сделала бы HTML разным для разных стран
 * и сломала бы полностраничный кеш. VPN часовой пояс не меняет, поэтому
 * определяется страна, где человек находится на самом деле.
 *
 * Режим страны складывается из трёх слоёв, от важного к общему: исключения владельца
 * сайта, закон страны (если включён) и режим для всех остальных. Сервер превращает
 * это в списки часовых поясов, браузер ищет в них свой пояс.
 */
final class Enkrat_Cookie_Geo
{
    /** Режимы от строгого к мягкому: при споре правил побеждает более строгий. */
    public const MODES = ['consent', 'notice', 'off'];

    /** Группы стран, которые можно выбрать в исключениях одной строкой. */
    public const GROUPS = [
        // Аландские острова и заморские регионы Франции - тоже территория ЕС,
        // но у них свои коды ISO и свои часовые пояса.
        'EU' => ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'AX', 'GF', 'GP', 'MF', 'MQ', 'RE', 'YT'],
        'EEA' => ['EU', 'IS', 'LI', 'NO'],
    ];

    /**
     * Законы всех стран о cookie (сведения на октябрь 2026 по текстам законов,
     * руководствам надзорных органов и обзорам DLA Piper и IAPP). Списки обновляются
     * вместе с плагином, поэтому сайту не нужно пересохранять настройки, когда меняется
     * закон. Страны, которых нет ни в одном списке, своего закона о персональных
     * данных не имеют.
     */
    private const LAW = [
        // Закон или надзорный орган требует согласия до запуска аналитики и рекламы.
        // В спорных случаях выбран более строгий режим: владелец сайта может
        // перевести страну в уведомление исключением.
        'consent' => [
            // Европа. CH, GG и SJ - формально право отказа, но отказаться до запуска
            // счётчиков у нас можно только в режиме согласия.
            'EEA', 'GB', 'CH', 'GG', 'SJ', 'AD', 'AL', 'BY', 'GI', 'MC', 'MD', 'ME', 'MK', 'RS', 'RU', 'VA',
            // СНГ и Центральная Азия.
            'AM', 'AZ', 'KG', 'KZ', 'TJ', 'TM', 'UZ',
            // Ближний Восток.
            'AE', 'EG', 'IL', 'JO', 'KW', 'OM', 'SA', 'SY', 'TR',
            // Африка.
            'AO', 'BF', 'BJ', 'CD', 'CG', 'CI', 'CM', 'DZ', 'EH', 'GA', 'GN', 'GQ', 'KE', 'MA', 'ML', 'MR',
            'NE', 'NG', 'SN', 'TD', 'TG', 'TN', 'TZ', 'UG', 'ZA', 'ZM',
            // Америка. CA - из-за Квебека (закон 25: трекинг выключен по умолчанию):
            // провинцию по часовому поясу не отличить от Онтарио.
            'AR', 'BR', 'CA', 'CL', 'CO', 'CR', 'CU', 'DO', 'EC', 'PA', 'PE', 'SV', 'TT', 'UY', 'VG',
            // Азия и Океания. BL, NC, PF, PM, WF - французские территории вне ЕС с законом Франции.
            'BT', 'CN', 'ID', 'KR', 'LA', 'MN', 'MY', 'NP', 'PH', 'TH', 'VN', 'VU', 'BL', 'NC', 'PF', 'PM', 'WF',
        ],
        // Закон требует информировать посетителя или разрешает отказ после запуска
        // (opt-out), но не предварительное согласие.
        'notice' => [
            'BA', 'FO', 'GE', 'GL', 'IM', 'JE', 'SM', 'UA',
            'BH', 'IR', 'LB', 'QA',
            'BI', 'BW', 'CF', 'CV', 'DJ', 'ET', 'GH', 'GM', 'GW', 'KM', 'LR', 'LS', 'LY', 'MG', 'MU', 'MW',
            'MZ', 'RW', 'SC', 'SL', 'SO', 'ST', 'SZ', 'ZW',
            'AG', 'AS', 'AW', 'BB', 'BM', 'BQ', 'BS', 'BZ', 'CW', 'GD', 'GU', 'GY', 'JM', 'KN', 'KY', 'LC',
            'MP', 'MX', 'NI', 'PR', 'SX', 'US', 'VE', 'VI',
            'AU', 'BN', 'CC', 'CX', 'HK', 'JP', 'MM', 'MO', 'NF', 'NZ', 'SG', 'TO', 'TW',
        ],
    ];

    /**
     * Законы о согласии, которые уже приняты, но ещё не действуют. До указанной даты
     * страна получает уведомление, с этой даты - согласие, без обновления плагина.
     */
    private const LAW_FROM = [
        'LK' => '2027-01-01',
        'BD' => '2027-05-06',
        'IN' => '2027-05-13',
        'PY' => '2027-11-27',
    ];

    /**
     * Старые названия поясов. Chrome берёт названия из CLDR и отдаёт, например,
     * Asia/Calcutta вместо Asia/Kolkata, а PHP знает страну только у нового названия.
     */
    private const LEGACY_ZONES = [
        'Africa/Asmera' => 'ER',
        'America/Buenos_Aires' => 'AR',
        'America/Catamarca' => 'AR',
        'America/Coral_Harbour' => 'CA',
        'America/Cordoba' => 'AR',
        'America/Godthab' => 'GL',
        'America/Indianapolis' => 'US',
        'America/Jujuy' => 'AR',
        'America/Louisville' => 'US',
        'America/Mendoza' => 'AR',
        'America/Montreal' => 'CA',
        'America/Nipigon' => 'CA',
        'America/Pangnirtung' => 'CA',
        'America/Rainy_River' => 'CA',
        'America/Thunder_Bay' => 'CA',
        'America/Yellowknife' => 'CA',
        'Asia/Calcutta' => 'IN',
        'Asia/Istanbul' => 'TR',
        'Asia/Katmandu' => 'NP',
        'Asia/Rangoon' => 'MM',
        'Asia/Saigon' => 'VN',
        'Atlantic/Faeroe' => 'FO',
        'Atlantic/Jan_Mayen' => 'SJ',
        'Australia/Currie' => 'AU',
        'Europe/Belfast' => 'GB',
        'Europe/Kiev' => 'UA',
        'Europe/Nicosia' => 'CY',
        'Europe/Tiraspol' => 'MD',
        'Europe/Uzhgorod' => 'UA',
        'Europe/Zaporozhye' => 'UA',
        'Pacific/Enderbury' => 'KI',
        'Pacific/Ponape' => 'FM',
        'Pacific/Truk' => 'FM',
    ];

    /**
     * Исключения из формы настроек: код страны или группы => режим.
     *
     * Неизвестные коды и режимы отбрасываются. Если одна страна добавлена дважды,
     * остаётся более строгий режим.
     *
     * @param mixed $input Строки формы [{country, mode}, ...].
     * @return array<string, string>
     */
    public static function sanitize_rules($input): array
    {
        $rules = [];

        foreach (is_array($input) ? $input : [] as $row) {
            // Строка формы - всегда пара строк; всё остальное прислал не браузер.
            if (!is_array($row) || !is_string($row['country'] ?? null) || !is_string($row['mode'] ?? null)) {
                continue;
            }
            $country = strtoupper(trim($row['country']));
            $mode = $row['mode'];
            if (!in_array($mode, self::MODES, true) || !self::is_known($country)) {
                continue;
            }
            $rules[$country] = self::stricter($rules[$country] ?? null, $mode);
        }

        return $rules;
    }

    /**
     * Режимы, которые встречаются у посетителей, от строгого к мягкому.
     *
     * @param bool                  $law   Учитывать закон страны.
     * @param array<string, string> $rules Исключения: страна => режим.
     * @param string                $other Режим для стран без закона (или всех стран, если закон не учитывается).
     * @return string[]
     */
    public static function modes(bool $law, array $rules, string $other): array
    {
        $used = array_merge(array_values($rules), [$other], $law ? ['consent', 'notice'] : []);

        return array_values(array_intersect(self::MODES, $used));
    }

    /**
     * Данные для браузера: режим => {регион => названия поясов через пробел}, например
     * {"notice": {"America": "New_York Chicago"}}. Данные печатаются в каждую страницу,
     * поэтому сжаты: самый частый режим не передаётся вовсе (rest - браузер выбирает его
     * для любого пояса не из списков), а регион пояса не повторяется у каждого названия.
     * Разметка всего мира так занимает около 2 КБ вместо 6.
     *
     * Пояс скрывают Tor Browser и защита от отпечатка браузера - они сообщают UTC.
     * Такому посетителю достаётся самый строгий из режимов (unknown): где он на самом
     * деле, неизвестно, а за просмотр без согласия отвечает владелец сайта.
     *
     * @param bool                  $law   Учитывать закон страны.
     * @param array<string, string> $rules Исключения: страна => режим.
     * @param string                $other Режим для остальных стран.
     * @return array<string, mixed>
     */
    public static function client(bool $law, array $rules, string $other): array
    {
        $assigned = self::assignments($law, $rules);
        $modes = [];
        foreach (self::world() as $zone => $country) {
            $modes[$zone] = $assigned[$country] ?? $other;
        }

        $counts = array_count_values($modes);
        arsort($counts);
        $rest = (string) array_key_first($counts);

        $data = [];
        foreach ($modes as $zone => $mode) {
            if ($mode !== $rest) {
                [$area, $name] = explode('/', $zone, 2);
                $data[$mode][$area] = isset($data[$mode][$area]) ? $data[$mode][$area] . ' ' . $name : $name;
            }
        }
        $data['rest'] = $rest;
        $data['unknown'] = self::modes($law, $rules, $other)[0] ?? $other;

        return $data;
    }

    /**
     * Страны по требованию закона на сегодня: consent, notice и off - страны без закона.
     *
     * @return array<string, string[]>
     */
    public static function law(): array
    {
        $law = array_fill_keys(self::MODES, []);
        foreach (self::law_assignments() as $country => $mode) {
            $law[$mode][] = $country;
        }
        $law['off'] = array_values(array_diff(self::countries(), array_keys(self::law_assignments())));

        return $law;
    }

    /**
     * Коды всех стран мира, у которых есть свой часовой пояс.
     *
     * @return string[]
     */
    public static function countries(): array
    {
        return array_values(array_unique(self::world()));
    }

    /**
     * Страны группы, вложенные группы раскрыты: EEA включает EU.
     *
     * @return string[]
     */
    public static function members(string $group): array
    {
        $countries = [];
        foreach (self::GROUPS[$group] ?? [] as $member) {
            array_push($countries, ...(isset(self::GROUPS[$member]) ? self::members($member) : [$member]));
        }

        return array_values(array_unique($countries));
    }

    /**
     * Режим каждой страны: исключение для страны важнее исключения для группы,
     * оба важнее закона.
     *
     * @param bool                  $law   Учитывать закон страны.
     * @param array<string, string> $rules Исключения: страна => режим.
     * @return array<string, string> Страна => режим.
     */
    private static function assignments(bool $law, array $rules): array
    {
        $explicit = [];
        $grouped = [];

        foreach ($rules as $code => $mode) {
            if (isset(self::GROUPS[$code])) {
                foreach (self::members($code) as $country) {
                    $grouped[$country] = self::stricter($grouped[$country] ?? null, $mode);
                }
            } else {
                $explicit[$code] = $mode;
            }
        }

        return $explicit + $grouped + ($law ? self::law_assignments() : []);
    }

    /**
     * Режим каждой страны по закону на сегодня.
     *
     * @return array<string, string> Страна => consent или notice.
     */
    private static function law_assignments(): array
    {
        static $law = null;

        if (null === $law) {
            $law = [];
            $today = gmdate('Y-m-d');
            foreach (self::LAW_FROM as $country => $date) {
                $law[$country] = $date <= $today ? 'consent' : 'notice';
            }
            foreach (self::LAW as $mode => $codes) {
                foreach ($codes as $code) {
                    foreach (isset(self::GROUPS[$code]) ? self::members($code) : [$code] as $country) {
                        $law[$country] = $mode;
                    }
                }
            }
        }

        return $law;
    }

    private static function is_known(string $code): bool
    {
        return isset(self::GROUPS[$code]) || in_array($code, self::world(), true);
    }

    private static function stricter(?string $current, string $mode): string
    {
        return null === $current ? $mode : self::MODES[min(array_search($current, self::MODES, true), array_search($mode, self::MODES, true))];
    }

    /**
     * Все часовые пояса мира со страной: современные названия из базы PHP и старые,
     * которые ещё отдают браузеры. Пояса без страны (UTC, Etc/GMT+3) не входят.
     *
     * @return array<string, string> Пояс => код страны.
     */
    private static function world(): array
    {
        static $zones = null;

        if (null === $zones) {
            $zones = self::LEGACY_ZONES;
            foreach (DateTimeZone::listIdentifiers() as $zone) {
                $country = (string) (timezone_location_get(new DateTimeZone($zone))['country_code'] ?? '');
                if (1 === preg_match('/^[A-Z]{2}$/', $country)) {
                    $zones[$zone] = $country;
                }
            }
        }

        return $zones;
    }
}
