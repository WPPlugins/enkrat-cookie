/**
 * Enkrat Cookie: баннер и менеджер согласий.
 *
 * Интерфейс живёт в Shadow DOM: стили темы не проникают внутрь, а стили баннера
 * не выходят наружу, поэтому баннер выглядит одинаково на любом сайте.
 */
(() => {
  'use strict';

  const config = window.enkratCookieConfig;
  // Элемент страницы с id="EnkratCookie" браузер тоже отдаёт как window.EnkratCookie.
  // Повторный запуск узнаётся по методу API, иначе такой элемент отключил бы баннер.
  if (!config || typeof window.EnkratCookie?.has === 'function') {
    return;
  }

  const MODES = ['consent', 'notice', 'off'];

  const DAY = 86400;
  const SCRIPT_TIMEOUT = 5000;
  const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])';
  const BUTTON_SLOT = '[data-enkrat-cookie-button]';
  // Класс - для конструкторов страниц, где у кнопки нельзя задать свой атрибут.
  const SETTINGS_LINKS = '[data-enkrat-cookie="open"], .enkrat-cookie-open, a[href$="#enkrat-cookie"]';
  const root = document.documentElement;

  // Режим по стране обычно уже определил guard в <head>. Если guard нет (на сайте
  // нечего блокировать), страна определяется здесь тем же способом - по часовому поясу.
  const detectMode = () => {
    const { geo } = config;
    // Принимается только режим из списка. Без guard имя window.enkratCookieGuard
    // свободно, и элемент записи с таким id подменил бы режим: в «не согласии»
    // счётчики запускаются сразу.
    const guardMode = window.enkratCookieGuard?.mode;
    if (MODES.includes(guardMode)) {
      return guardMode;
    }
    if (!geo) {
      return config.mode;
    }
    let zone = '';
    try {
      zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch {
      // Без Intl пояс неизвестен.
    }
    const [area, name] = zone.split(/\/(.*)/);
    if (!name || area === 'Etc') {
      return geo.unknown;
    }
    return MODES.find((mode) => geo[mode]?.[area]?.split(' ').includes(name)) || geo.rest;
  };

  // consent - согласие с блокировкой, notice - только уведомление, off - без баннера.
  const mode = detectMode();
  const isConsentMode = mode === 'consent';
  // В конструкторе кнопка видна при любом режиме: страницу правят для всех посетителей.
  const hasFab = config.ui.fab && (isConsentMode || config.builder);
  const optional = config.categories.filter((category) => !category.required).map((category) => category.id);
  const listeners = new Set();
  const ui = {};

  const ICONS = {
    cookie: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5"/><path d="M8.5 8.5v.01M16 15.5v.01M12 12v.01M11 17v.01M7 14v.01"/></svg>',
    close: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>',
  };

  /* ------------------------------------------------------------- хранение */

  const readState = () => {
    const match = document.cookie.match(new RegExp(`(?:^|; )${config.cookie}=([^;]*)`));
    if (!match) {
      return null;
    }
    try {
      return JSON.parse(decodeURIComponent(match[1]));
    } catch {
      return null;
    }
  };

  // Выбор действителен только для текущей редакции настроек и в пределах срока.
  // Категорию, добавленную позже, посетитель не видел - его нужно спросить снова.
  const isValid = (value) => {
    if (!value || typeof value !== 'object' || value.r !== config.rev) {
      return false;
    }
    if (typeof value.t !== 'number' || value.t + config.lifetime * DAY < Date.now() / 1000) {
      return false;
    }
    return !isConsentMode || optional.every((id) => value.c && Object.hasOwn(value.c, id));
  };

  const writeState = (value) => {
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `${config.cookie}=${encodeURIComponent(JSON.stringify(value))}; path=/; max-age=${config.lifetime * DAY}; SameSite=Lax${secure}`;
  };

  let state = (() => {
    const stored = readState();
    return isValid(stored) ? stored : null;
  })();

  const has = (category) => {
    if (category === 'necessary' || !isConsentMode) {
      return true;
    }
    return Boolean(state?.c?.[category]);
  };

  const currentChoice = () => Object.fromEntries(optional.map((id) => [id, has(id)]));

  const snapshot = () => ({
    given: Boolean(state),
    categories: Object.fromEntries(config.categories.map(({ id }) => [id, has(id)])),
    revision: config.rev,
    timestamp: state ? state.t : null,
  });

  /* ------------------------------------------------ активация заблокированного */

  // Скрипт исполняется один раз при вставке в документ, поэтому смены type мало:
  // нужен новый элемент с теми же атрибутами.
  const runScript = (node) => new Promise((resolve) => {
    const fresh = document.createElement('script');

    for (const { name, value } of [...node.attributes]) {
      if (name !== 'type' && name !== 'src' && !name.startsWith('data-enkrat-')) {
        fresh.setAttribute(name, value);
      }
    }
    if (node.nonce) {
      fresh.nonce = node.nonce;
    }

    const type = node.getAttribute('data-enkrat-type');
    if (type) {
      fresh.setAttribute('type', type);
    }

    const src = node.getAttribute('data-enkrat-src');
    // Синхронный в исходной разметке скрипт должен загрузиться раньше следующих:
    // инлайновый код после него рассчитывает на уже определённые функции.
    const ordered = Boolean(src) && !node.hasAttribute('async') && !node.hasAttribute('defer');

    if (src) {
      if (ordered) {
        fresh.async = false;
        fresh.addEventListener('load', resolve, { once: true });
        fresh.addEventListener('error', resolve, { once: true });
        setTimeout(resolve, SCRIPT_TIMEOUT);
      }
      fresh.src = src;
    } else {
      fresh.text = node.textContent;
    }

    node.replaceWith(fresh);

    if (!ordered) {
      resolve();
    }
  });

  const revealElement = (node) => {
    node.setAttribute('data-enkrat-activated', '');
    const src = node.getAttribute('data-enkrat-src');
    if (src) {
      node.removeAttribute('srcdoc');
      node.setAttribute('src', src);
    }
  };

  const runActivation = async () => {
    // Проверка типа, а не просто наличия: см. detectMode() про элементы с таким id.
    const guard = window.enkratCookieGuard;
    if (typeof guard?.allow === 'function') {
      guard.allow(config.categories.map(({ id }) => id).filter(has));
    }

    const nodes = document.querySelectorAll('[data-enkrat-category]:not([data-enkrat-activated])');
    // Порядок документа сохраняется: gtag.js должен выполниться раньше инлайнового gtag().
    for (const node of nodes) {
      if (!has(node.getAttribute('data-enkrat-category'))) {
        continue;
      }
      if (node instanceof HTMLScriptElement) {
        await runScript(node);
      } else {
        revealElement(node);
      }
    }
  };

  let activationQueue = Promise.resolve();
  const activate = () => {
    activationQueue = activationQueue.then(runActivation).catch((error) => console.error('[enkrat-cookie]', error));
    return activationQueue;
  };

  /* ---------------------------------------------------- отзыв и уведомления */

  // Сервисы ставят свои cookie на домен сайта, поэтому их можно удалить.
  // Перебираются все родительские домены: Метрика и GA пишут на .example.com.
  const removeCookies = (categories) => {
    const patterns = categories.flatMap((id) => config.cookies[id] || []);
    if (!patterns.length) {
      return;
    }

    const matches = (name) => patterns.some((pattern) => (pattern.endsWith('*') ? name.startsWith(pattern.slice(0, -1)) : name === pattern));
    const parts = window.location.hostname.split('.');
    const domains = [''];
    for (let i = 0; i < parts.length - 1; i += 1) {
      domains.push(`; domain=.${parts.slice(i).join('.')}`);
    }

    document.cookie.split(';')
      .map((pair) => pair.split('=')[0].trim())
      .filter(matches)
      .forEach((name) => domains.forEach((domain) => {
        document.cookie = `${name}=; path=/; max-age=0${domain}`;
      }));

    try {
      Object.keys(window.localStorage).filter(matches).forEach((key) => window.localStorage.removeItem(key));
    } catch {
      // localStorage недоступен (приватный режим) - удалять нечего.
    }
  };

  // gtag обязан получать именно объект arguments: массив Consent Mode не распознаёт.
  function gtag() {
    window.dataLayer = window.dataLayer || [];
    window.dataLayer.push(arguments);
  }

  const consentModeState = () => {
    const analytics = has('analytics') ? 'granted' : 'denied';
    const ads = has('marketing') ? 'granted' : 'denied';
    return { analytics_storage: analytics, ad_storage: ads, ad_user_data: ads, ad_personalization: ads };
  };

  const syncWpConsent = () => {
    if (typeof window.wp_set_consent !== 'function') {
      return;
    }
    const value = (category) => (has(category) ? 'allow' : 'deny');
    window.wp_set_consent('statistics', value('analytics'));
    window.wp_set_consent('statistics-anonymous', value('analytics'));
    window.wp_set_consent('marketing', value('marketing'));
  };

  const syncRootAttributes = () => {
    config.categories.forEach(({ id }) => root.setAttribute(`data-enkrat-${id}`, has(id) ? '1' : '0'));
  };

  const announce = () => {
    const detail = snapshot();
    syncRootAttributes();
    if (config.consentMode) {
      gtag('consent', 'update', consentModeState());
    }
    syncWpConsent();
    listeners.forEach((listener) => {
      try {
        listener(detail);
      } catch (error) {
        console.error('[enkrat-cookie]', error);
      }
    });
    document.dispatchEvent(new CustomEvent('enkrat-cookie:change', { detail }));
    if (Array.isArray(window.dataLayer)) {
      window.dataLayer.push({ event: 'enkrat_cookie_update', enkratCookie: detail.categories });
    }
  };

  const actionFor = (categories) => {
    if (!isConsentMode) {
      return 'notice';
    }
    const values = optional.map((id) => Boolean(categories[id]));
    if (values.every(Boolean)) {
      return 'accept_all';
    }
    return values.some(Boolean) ? 'custom' : 'reject_all';
  };

  const sendLog = (action, categories) => {
    if (!config.log || typeof window.fetch !== 'function') {
      return;
    }
    // keepalive: запрос переживёт перезагрузку страницы после отзыва согласия.
    window.fetch(config.log, {
      method: 'POST',
      keepalive: true,
      credentials: 'omit',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action,
        categories,
        rev: config.rev,
        url: window.location.origin + window.location.pathname,
      }),
    }).catch(() => {});
  };

  const commit = (categories) => {
    const revoked = optional.filter((id) => has(id) && !categories[id]);
    const choice = Object.fromEntries(optional.map((id) => [id, Boolean(categories[id])]));

    state = { r: config.rev, c: choice, t: Math.floor(Date.now() / 1000) };
    writeState(state);
    sendLog(actionFor(choice), choice);

    if (revoked.length) {
      // Уже выполненный код не выгрузить, а cookie на чужих доменах не удалить.
      // Перезагрузка - единственный честный способ привести страницу к новому выбору.
      removeCookies(revoked);
      window.location.reload();
      return;
    }

    hideLayer(ui.banner);
    closeModal();
    holdPage(false);
    showEntry();
    announce();
    activate();
  };

  const acceptAll = () => commit(Object.fromEntries(optional.map((id) => [id, true])));
  const rejectAll = () => commit({});
  const acceptCategory = (id) => {
    if (optional.includes(id)) {
      commit({ ...currentChoice(), [id]: true });
    }
  };

  /* ------------------------------------------------------------------- UI */

  const h = (tag, props = {}, ...children) => {
    const el = document.createElement(tag);
    Object.entries(props).forEach(([key, value]) => {
      if (value === false || value === null || value === undefined) {
        return;
      }
      if (key === 'class') {
        el.className = value;
      } else if (key === 'html') {
        el.innerHTML = value;
      } else {
        el.setAttribute(key, value === true ? '' : value);
      }
    });
    el.append(...children.flat().filter((child) => child !== null && child !== undefined && child !== false));
    return el;
  };

  const button = (label, variant, action, extra = {}) => h('button', { type: 'button', class: `ek-btn ek-btn--${variant}`, 'data-action': action, ...extra }, label);

  const buildLinks = () => (config.links.length
    ? h('p', { class: 'ek-links' }, config.links.map(({ url, label }) => h('a', { href: url, target: '_blank', rel: 'noopener' }, label)))
    : null);

  const buildBanner = () => {
    const { texts } = config;
    const actions = isConsentMode
      ? [
        button(texts.reject, config.ui.buttons === 'equal' ? 'primary' : 'secondary', 'reject'),
        button(texts.accept, 'primary', 'accept'),
        button(texts.settings, 'ghost', 'settings'),
      ]
      : [button(texts.ok, 'primary', 'ok')];

    return h('section', { class: 'ek-banner', role: 'region', 'aria-label': texts.region, hidden: true },
      h('div', { class: 'ek-banner__inner' },
        h('div', { class: 'ek-banner__content' },
          h('div', { class: 'ek-banner__head' },
            config.ui.icon ? h('span', { class: 'ek-banner__icon', html: ICONS.cookie }) : null,
            h('h2', { class: 'ek-banner__title' }, texts.title)),
          h('p', { class: 'ek-banner__text', html: isConsentMode ? texts.message : texts.notice }),
          buildLinks()),
        h('div', { class: `ek-banner__actions${isConsentMode ? '' : ' ek-banner__actions--single'}` }, actions)));
  };

  const buildCategory = (category) => {
    const titleId = `ek-cat-${category.id}`;
    const descriptionId = `${titleId}-desc`;
    const control = category.required
      ? h('span', { class: 'ek-badge' }, config.texts.alwaysOn)
      : h('label', { class: 'ek-switch' },
        h('input', { type: 'checkbox', role: 'switch', 'data-category': category.id, 'aria-labelledby': titleId, 'aria-describedby': descriptionId }),
        h('span', { class: 'ek-switch__track', 'aria-hidden': 'true' }, h('span', { class: 'ek-switch__thumb' })));

    return h('li', { class: 'ek-cat' },
      h('div', { class: 'ek-cat__head' },
        h('h3', { class: 'ek-cat__title', id: titleId }, category.title),
        control),
      h('p', { class: 'ek-cat__desc', id: descriptionId }, category.description),
      category.services.length
        ? h('ul', { class: 'ek-chips' }, category.services.map((name) => h('li', { class: 'ek-chip' }, name)))
        : null);
  };

  const buildModal = () => {
    const { texts } = config;
    ui.panel = h('div', { class: 'ek-modal__panel', tabindex: '-1' },
      h('div', { class: 'ek-modal__header' },
        h('h2', { class: 'ek-modal__title', id: 'ek-modal-title' }, texts.modalTitle),
        h('button', { type: 'button', class: 'ek-icon-btn', 'data-action': 'close', 'aria-label': texts.close, html: ICONS.close })),
      h('div', { class: 'ek-modal__body' },
        h('p', { class: 'ek-modal__intro' }, texts.modalIntro),
        h('ul', { class: 'ek-cats' }, config.categories.map(buildCategory)),
        buildLinks()),
      h('div', { class: 'ek-modal__footer' },
        button(texts.save, 'outline', 'save'),
        button(texts.accept, 'primary', 'accept')));

    return h('div', { class: 'ek-modal', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'ek-modal-title', hidden: true },
      h('div', { class: 'ek-modal__backdrop', 'data-action': 'close' }),
      ui.panel);
  };

  // Круглая кнопка со значком или текстовая плашка у нижнего края экрана:
  // подпись понятнее значка, а места плашка занимает не больше.
  const buildFab = () => (config.ui.fabStyle === 'tab'
    ? h('button', {
      type: 'button',
      class: 'ek-fab ek-fab--tab',
      'data-action': 'settings',
      title: config.texts.link,
      hidden: true,
    }, config.texts.fab)
    : h('button', {
      type: 'button',
      class: 'ek-fab',
      'data-action': 'settings',
      'aria-label': config.texts.link,
      title: config.texts.link,
      hidden: true,
      html: ICONS.cookie,
    }));

  // Отдельный Shadow DOM со своей копией стилей. Файл стилей один на все хосты,
  // браузер скачает его один раз.
  const createHost = (layout, children) => {
    const host = document.createElement('enkrat-cookie');
    if (config.ui.font === 'inherit') {
      host.setAttribute('data-font', 'inherit');
    }
    const shadow = host.attachShadow({ mode: 'open' });
    const stylesheet = h('link', { rel: 'stylesheet', href: config.css });
    const { colors } = config.ui;

    // Баннер показывается только после загрузки стилей, иначе мелькнёт голая разметка.
    const loaded = new Promise((resolve) => {
      stylesheet.addEventListener('load', resolve, { once: true });
      stylesheet.addEventListener('error', resolve, { once: true });
    });

    shadow.append(
      stylesheet,
      h('style', {}, `:host{--ek-accent:${colors.accent};--ek-accent-fg:${colors.accent_fg};--ek-accent-dark:${colors.accent_dark};--ek-accent-dark-fg:${colors.accent_dark_fg}}`),
      h('div', {
        class: 'ek',
        'data-theme': config.ui.theme,
        'data-layout': layout,
        'data-radius': config.ui.radius,
        'data-font': config.ui.font,
        'data-fab': config.ui.fabPosition,
      }, children),
    );
    shadow.addEventListener('click', onUiClick);

    return { host, loaded };
  };

  // Хост добавляется в <html>, а не в <body>: трансформации, фильтры и inert,
  // которые темы вешают на body, не сломают позиционирование и не заблокируют баннер.
  const mount = () => {
    if (ui.ready) {
      return ui.ready;
    }

    ui.banner = buildBanner();
    ui.modal = isConsentMode ? buildModal() : null;
    ui.fab = hasFab ? buildFab() : null;
    ui.backdrop = config.ui.lock ? h('div', { class: 'ek-backdrop', hidden: true }) : null;
    ui.modal?.addEventListener('keydown', onModalKeydown);

    const { host, loaded } = createHost(config.ui.layout, [ui.backdrop, ui.banner, ui.modal, ui.fab]);
    root.append(host);
    ui.host = host;
    ui.ready = loaded;

    return ui.ready;
  };

  // Кнопки настроек на месте шорткода [enkrat_cookie_button]. Своего обработчика
  // у них нет: место помечено data-enkrat-cookie="open", и клик, всплывший из
  // Shadow DOM, ловит общий обработчик ссылок на настройки.
  const mountButtons = () => {
    document.querySelectorAll(BUTTON_SLOT).forEach((slot) => {
      if (slot.firstElementChild) {
        return;
      }
      const text = slot.getAttribute('data-text');
      const button = h('button', {
        type: 'button',
        class: text ? 'ek-page-btn ek-page-btn--text' : 'ek-page-btn',
        'aria-label': text ? null : config.texts.link,
        title: config.texts.link,
        html: ICONS.cookie,
      }, text);
      const { host } = createHost('button', [button]);
      host.setAttribute('data-inline', '');
      slot.append(host);
    });
  };

  // Фокус может быть внутри Shadow DOM баннера или кнопки из шорткода.
  const activeElement = () => {
    let element = document.activeElement;
    while (element?.shadowRoot?.activeElement) {
      element = element.shadowRoot.activeElement;
    }
    return element;
  };

  const showLayer = (el) => {
    if (!el) {
      return;
    }
    el.hidden = false;
    // Двойной кадр: класс должен добавиться после того, как браузер отрисует
    // элемент без него, иначе анимация появления не сработает.
    requestAnimationFrame(() => requestAnimationFrame(() => el.classList.add('is-visible')));
  };

  const hideLayer = (el) => {
    if (!el || el.hidden) {
      return;
    }
    el.classList.remove('is-visible');
    setTimeout(() => {
      if (!el.classList.contains('is-visible')) {
        el.hidden = true;
      }
    }, 300);
  };

  const showBanner = async () => {
    await mount();
    hideLayer(ui.fab);
    showLayer(ui.banner);
    // Без баннера (off) его показывает только ссылка на настройки: держать страницу незачем.
    if (config.ui.lock && !state && mode !== 'off') {
      holdPage(true);
    }
  };

  // Плавающая кнопка после выбора. Она не нужна там, где кнопка или ссылка
  // на настройки уже есть в разметке страницы, - в углу она только спорила бы
  // с чатами и кнопками звонка.
  const showEntry = async () => {
    if (!state || !hasFab || document.querySelector(SETTINGS_LINKS)) {
      return;
    }
    await mount();
    showLayer(ui.fab);
  };

  // inert на body отключает страницу под модалкой для мыши, клавиатуры и скринридеров.
  // Хост баннера лежит вне body, поэтому сам остаётся доступным.
  const lockPage = (locked) => {
    const { body } = document;
    if (locked) {
      ui.saved = { overflow: root.style.overflow, gutter: root.style.scrollbarGutter, inert: body.inert };
      // Место под полосу прокрутки резервируется, только если она есть:
      // иначе страница без прокрутки сама сдвинется на её ширину.
      if (window.innerWidth > root.clientWidth) {
        root.style.scrollbarGutter = 'stable';
      }
      root.style.overflow = 'hidden';
      body.inert = true;
    } else if (ui.saved) {
      root.style.overflow = ui.saved.overflow;
      root.style.scrollbarGutter = ui.saved.gutter;
      body.inert = ui.saved.inert;
      ui.saved = null;
    }
  };

  // Настройка «до выбора»: страница затемнена и не листается, пока посетитель не
  // ответит. В отличие от lockPage, страница остаётся доступной для чтения
  // скринридером, а окно настроек поверх неё сохраняет и восстанавливает это состояние.
  const holdPage = (held) => {
    if (held && !ui.held) {
      ui.held = { overflow: root.style.overflow, gutter: root.style.scrollbarGutter };
      if (window.innerWidth > root.clientWidth) {
        root.style.scrollbarGutter = 'stable';
      }
      root.style.overflow = 'hidden';
      showLayer(ui.backdrop);
    } else if (!held && ui.held) {
      root.style.overflow = ui.held.overflow;
      root.style.scrollbarGutter = ui.held.gutter;
      ui.held = null;
      hideLayer(ui.backdrop);
    }
  };

  const openModal = async () => {
    if (!isConsentMode) {
      showBanner();
      return;
    }
    await mount();
    if (!ui.modal.hidden) {
      return;
    }

    ui.modal.querySelectorAll('input[data-category]').forEach((input) => {
      input.checked = has(input.getAttribute('data-category'));
    });

    ui.returnFocus = activeElement();
    hideLayer(ui.banner);
    hideLayer(ui.fab);
    lockPage(true);
    showLayer(ui.modal);
    ui.panel.focus({ preventScroll: true });
  };

  const closeModal = () => {
    if (!ui.modal || ui.modal.hidden) {
      return;
    }
    hideLayer(ui.modal);
    lockPage(false);

    if (!state) {
      showLayer(ui.banner);
    } else {
      showEntry();
    }

    // Кнопка «Настроить» исчезает вместе с баннером после выбора - фокус на неё
    // не возвращаем, иначе он потеряется на скрытом элементе.
    const target = ui.returnFocus;
    ui.returnFocus = null;
    const insideBanner = Boolean(target && ui.banner.contains(target));
    if (target?.isConnected && typeof target.focus === 'function' && (!insideBanner || !state)) {
      target.focus({ preventScroll: true });
    }
  };

  const saveFromModal = () => {
    const choice = Object.fromEntries(optional.map((id) => [id, Boolean(ui.modal.querySelector(`input[data-category="${id}"]`)?.checked)]));
    commit(choice);
  };

  const onUiClick = (event) => {
    const target = event.target.closest('[data-action]');
    if (!target || config.builder) {
      return;
    }
    const handlers = {
      accept: acceptAll,
      reject: rejectAll,
      ok: () => commit({}),
      settings: openModal,
      close: closeModal,
      save: saveFromModal,
    };
    handlers[target.getAttribute('data-action')]?.();
  };

  const onModalKeydown = (event) => {
    if (event.key === 'Escape') {
      event.preventDefault();
      closeModal();
      return;
    }
    if (event.key !== 'Tab') {
      return;
    }

    const items = [...ui.modal.querySelectorAll(FOCUSABLE)];
    if (!items.length) {
      return;
    }
    const first = items[0];
    const last = items[items.length - 1];
    const active = activeElement();

    if (event.shiftKey && (active === first || active === ui.panel)) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && active === last) {
      event.preventDefault();
      first.focus();
    }
  };

  const onDocumentClick = (event) => {
    const trigger = event.target instanceof Element
      ? event.target.closest(SETTINGS_LINKS)
      : null;
    if (trigger) {
      event.preventDefault();
      openModal();
    }
  };

  /* ------------------------------------------------- редактор конструктора */

  const CANVAS_MESSAGE = 'enkrat-cookie:canvas';
  const PING_MESSAGE = 'enkrat-cookie:ping';

  // Холст конструктора показывает страницу такой, какой её видит посетитель после
  // выбора: с кнопкой настроек, но без баннера. Кнопки окно настроек не открывают:
  // в редакторе клик выбирает элемент, а сохранённый выбор перезагрузил бы холст
  // вместе с несохранёнными правками.
  const initBuilder = () => {
    const framed = window.parent !== window;
    let yielded = false;
    let ready = false;
    let queued = false;

    const refresh = async () => {
      queued = false;
      mountButtons();
      if (!hasFab || !ready || yielded) {
        return;
      }
      if (document.querySelector(SETTINGS_LINKS)) {
        hideLayer(ui.fab);
        return;
      }
      await mount();
      if (!yielded) {
        showLayer(ui.fab);
      }
    };
    const schedule = () => {
      if (!queued) {
        queued = true;
        requestAnimationFrame(refresh);
      }
    };

    // Интерфейс редактора, который не распознан по адресу, тоже загружает сайт.
    // Холст во фрейме сообщает о себе, и окно редактора убирает свою кнопку.
    // Кто из двух загрузится первым, заранее неизвестно, поэтому окно редактора
    // ещё и спрашивает свои фреймы.
    const reportCanvas = () => window.parent.postMessage(CANVAS_MESSAGE, window.location.origin);
    window.addEventListener('message', (event) => {
      if (event.origin !== window.location.origin) {
        return;
      }
      if (event.data === CANVAS_MESSAGE) {
        yielded = true;
        ui.host?.remove();
      } else if (event.data === PING_MESSAGE && framed) {
        reportCanvas();
      }
    });
    if (framed) {
      reportCanvas();
    }
    for (let i = 0; i < window.frames.length; i += 1) {
      window.frames[i].postMessage(PING_MESSAGE, window.location.origin);
    }

    // Конструктор дорисовывает элементы после загрузки, в том числе кнопку из шорткода.
    new MutationObserver(schedule).observe(root, { childList: true, subtree: true });

    // Окну верхнего уровня нужна пауза: если это интерфейс редактора, его холст
    // ещё грузится и должен успеть о себе сообщить.
    const start = () => setTimeout(() => {
      ready = true;
      schedule();
    }, framed ? 0 : 1500);
    if (document.readyState === 'complete') {
      start();
    } else {
      window.addEventListener('load', start, { once: true });
    }
    schedule();
  };

  /* ------------------------------------------------------------------ API */

  const api = Object.freeze({
    version: config.version,
    mode,
    has,
    get: snapshot,
    given: () => Boolean(state),
    open: openModal,
    show: showBanner,
    acceptAll,
    rejectAll,
    acceptCategory,
    // Повторный проход по разметке, если заблокированные теги добавлены после загрузки.
    rescan: activate,
    reset: () => {
      removeCookies(optional);
      document.cookie = `${config.cookie}=; path=/; max-age=0`;
      window.location.reload();
    },
    on: (listener) => {
      if (typeof listener !== 'function') {
        return () => {};
      }
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
  });

  window.EnkratCookie = api;

  const init = () => {
    // По атрибуту тема может спрятать ссылку «Настройки cookie» там, где баннера нет.
    root.setAttribute('data-enkrat-mode', mode);
    syncRootAttributes();
    if (config.builder) {
      initBuilder();
      return;
    }
    if (config.consentMode) {
      gtag('consent', 'default', consentModeState());
    }
    syncWpConsent();
    activate();
    document.addEventListener('click', onDocumentClick);

    // Кнопки настроек не срочные: их стили и разметка подождут, пока
    // браузер не освободится от загрузки самой страницы.
    const idle = window.requestIdleCallback || ((callback) => setTimeout(callback, 200));
    if (document.querySelector(BUTTON_SLOT)) {
      idle(mountButtons, { timeout: 3000 });
    }

    // Без баннера (off) всё уже разрешено: has() отвечает true, и activate()
    // запустил заблокированное. Ссылка на настройки покажет уведомление.
    if (window.location.hash === '#enkrat-cookie') {
      openModal();
    } else if (mode !== 'off' && (!state || config.preview)) {
      showBanner();
    } else {
      idle(showEntry, { timeout: 3000 });
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
  } else {
    init();
  }
})();
