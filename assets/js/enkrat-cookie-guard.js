// Enkrat Cookie guard. Печатается инлайном в начале <head>, раньше сторонних скриптов.
// Сервер переписывает только HTML страницы. Скрипты, которые трекеры вставляют
// динамически из внешних файлов, он не видит - их ловит этот guard.
// В страницу попадает минифицированная сборка (npm run build), исходник - при SCRIPT_DEBUG.
(() => {
  const g = window.enkratCookieGuard;
  if (!g || g.ready) {
    return;
  }
  g.ready = true;

  // Режим по стране: страна - по часовому поясу устройства, без запросов наружу.
  // Скрипт баннера берёт готовый g.mode, а не определяет страну второй раз.
  if (g.geo) {
    let zone = '';
    try {
      zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch {
      // Без Intl пояс неизвестен.
    }
    // UTC и Etc/GMT±N сообщают браузеры, которые скрывают пояс (Tor, защита от отпечатка).
    // Списки сгруппированы по региону: {notice: {America: 'New_York Chicago'}}.
    const [area, name] = zone.split(/\/(.*)/);
    g.mode = !name || area === 'Etc'
      ? g.geo.unknown
      : ['consent', 'notice', 'off'].find((mode) => g.geo[mode]?.[area]?.split(' ').includes(name)) || g.geo.rest;
  }
  if (g.mode !== 'consent') {
    g.allow = () => {};
    return;
  }

  const allowed = new Set(['necessary']);
  try {
    const match = document.cookie.match(new RegExp(`(?:^|; )${g.cookie}=([^;]*)`));
    const state = match ? JSON.parse(decodeURIComponent(match[1])) : null;
    if (state && state.r === g.rev && state.t + g.lifetime * 86400 > Date.now() / 1000) {
      Object.entries(state.c || {}).forEach(([key, value]) => value && allowed.add(key));
    }
  } catch {
    // Повреждённая cookie равна отсутствию согласия.
  }

  // Всё, что могли бы заблокировать правила, уже разрешено (частый случай для
  // вернувшегося посетителя) - перехватывать нечего, страница работает без guard.
  const pending = () => [...g.rules, ...g.frames].some((rule) => !allowed.has(rule[1]));
  if (!pending()) {
    g.allow = () => {};
    return;
  }

  const find = (value, list) => {
    const text = value ? String(value) : '';
    if (!text || g.exclusions.some((item) => text.includes(item))) {
      return null;
    }
    const rule = list.find(([pattern]) => text.includes(pattern));
    return rule && !allowed.has(rule[1]) ? rule : null;
  };

  let observer = null;
  let createElement = null;
  let patchedCreateElement = null;

  // После полного согласия наблюдатель за DOM и обёртка createElement только
  // тратят время на каждой вставке узла, поэтому снимаются.
  g.allow = (categories) => {
    categories.forEach((category) => allowed.add(category));
    if (pending()) {
      return;
    }
    observer?.disconnect();
    if (document.createElement === patchedCreateElement) {
      document.createElement = createElement;
    }
  };

  const setAttr = Element.prototype.setAttribute;
  const scriptSrc = Object.getOwnPropertyDescriptor(HTMLScriptElement.prototype, 'src');
  const scriptType = Object.getOwnPropertyDescriptor(HTMLScriptElement.prototype, 'type');
  const frameSrc = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, 'src');

  const blockScript = (el, url, rule) => {
    const type = el.getAttribute('type');
    if (type && type !== 'text/plain') {
      setAttr.call(el, 'data-enkrat-type', type);
    }
    scriptType.set.call(el, 'text/plain');
    setAttr.call(el, 'data-enkrat-category', rule[1]);
    if (url) {
      setAttr.call(el, 'data-enkrat-src', url);
    }
  };

  const blockFrame = (el, url, rule) => {
    setAttr.call(el, 'data-enkrat-category', rule[1]);
    setAttr.call(el, 'data-enkrat-src', url);
    if (g.embed) {
      el.srcdoc = g.embed.split(g.token).join(rule[2]);
    }
  };

  // Свойство src переопределяется на самом элементе: так трекер, который пишет
  // script.src = '...', получает инертный тег вместо загрузки.
  const guardSrc = (el, descriptor, list, block) => {
    Object.defineProperty(el, 'src', {
      configurable: true,
      get() {
        return this.getAttribute('data-enkrat-src') || descriptor.get.call(this);
      },
      set(url) {
        const rule = find(url, list);
        if (rule) {
          block(this, String(url), rule);
        } else {
          descriptor.set.call(this, url);
        }
      },
    });
  };

  // Обычная функция, а не стрелочная: нужен this элемента, на котором вызван setAttribute.
  const routeAttributes = (el, names) => {
    el.setAttribute = function (name, value) {
      const key = String(name).toLowerCase();
      if (names.includes(key)) {
        this[key] = value;
      } else {
        setAttr.call(this, name, value);
      }
    };
  };

  const patchScript = (el) => {
    guardSrc(el, scriptSrc, g.rules, blockScript);
    Object.defineProperty(el, 'type', {
      configurable: true,
      get() {
        return scriptType.get.call(this);
      },
      set(value) {
        if (this.hasAttribute('data-enkrat-category')) {
          setAttr.call(this, 'data-enkrat-type', value);
        } else {
          scriptType.set.call(this, value);
        }
      },
    });
    routeAttributes(el, ['src', 'type']);
  };

  const patchFrame = (el) => {
    guardSrc(el, frameSrc, g.frames, blockFrame);
    routeAttributes(el, ['src']);
  };

  // Обычная функция: createElement вызывается с this документа.
  createElement = document.createElement;
  patchedCreateElement = function (...args) {
    const el = createElement.apply(this, args);
    if (el instanceof HTMLScriptElement && g.rules.length) {
      patchScript(el);
    } else if (el instanceof HTMLIFrameElement && g.frames.length) {
      patchFrame(el);
    }
    return el;
  };
  document.createElement = patchedCreateElement;

  const isJavaScript = (el) => {
    const type = (el.getAttribute('type') || '').split(';')[0].trim().toLowerCase();
    return type === '' || type === 'module' || type.includes('javascript') || type.includes('ecmascript');
  };

  const inspect = (el) => {
    if (el.hasAttribute('data-enkrat-category') || el.hasAttribute('data-enkrat-skip') || (el.id || '').startsWith('enkrat-cookie')) {
      return;
    }
    if (el instanceof HTMLScriptElement) {
      if (!isJavaScript(el)) {
        return;
      }
      const url = el.getAttribute('src');
      const rule = find(url || el.textContent, g.rules);
      if (!rule) {
        return;
      }
      blockScript(el, url, rule);
      if (url) {
        el.removeAttribute('src');
      }
      // Firefox может исполнить вставленный парсером скрипт несмотря на смену type.
      el.addEventListener('beforescriptexecute', (event) => event.preventDefault(), { once: true });
    } else if (el instanceof HTMLIFrameElement) {
      const url = el.getAttribute('src');
      const rule = find(url, g.frames);
      if (rule) {
        el.removeAttribute('src');
        blockFrame(el, url, rule);
      }
    }
  };

  // Страховка для тегов, которые сервер не переписал: вывод после буфера,
  // document.write, разметка из AJAX. Основная защита - на сервере.
  observer = new MutationObserver((mutations) => {
    for (const mutation of mutations) {
      for (const node of mutation.addedNodes) {
        if (node.nodeType !== 1) {
          continue;
        }
        if (node instanceof HTMLScriptElement || node instanceof HTMLIFrameElement) {
          inspect(node);
        } else if (g.frames.length && node.firstElementChild) {
          node.querySelectorAll('iframe[src]').forEach(inspect);
        }
      }
    }
  });
  observer.observe(document.documentElement, { childList: true, subtree: true });
})();
