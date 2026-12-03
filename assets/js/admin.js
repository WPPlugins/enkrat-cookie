(() => {
  const tabs = [...document.querySelectorAll('.enkrat-admin__tab')];
  const panels = [...document.querySelectorAll('.enkrat-admin__panel')];
  const savebar = document.querySelector('[data-savebar]');
  const referer = document.querySelector('.enkrat-admin__form input[name="_wp_http_referer"]');
  const STORAGE_KEY = 'enkratCookieTab';

  if (!tabs.length) {
    return;
  }

  const remember = (name) => {
    try {
      window.localStorage.setItem(STORAGE_KEY, name);
    } catch {
      // localStorage недоступен - вкладка просто не запомнится.
    }
  };

  const recall = () => {
    try {
      return window.localStorage.getItem(STORAGE_KEY) || '';
    } catch {
      return '';
    }
  };

  const activate = (name, focus = false) => {
    const current = tabs.some((tab) => tab.dataset.tab === name) ? name : tabs[0].dataset.tab;

    tabs.forEach((tab) => {
      const selected = tab.dataset.tab === current;
      tab.setAttribute('aria-selected', String(selected));
      tab.tabIndex = selected ? 0 : -1;
      if (selected && focus) {
        tab.focus();
      }
    });
    panels.forEach((panel) => {
      panel.hidden = panel.dataset.panel !== current;
    });
    if (savebar) {
      savebar.hidden = ['log', 'donate'].includes(current);
    }

    // options.php возвращает на адрес из _wp_http_referer. Хеш в нём
    // открывает после сохранения ту же вкладку, а не первую.
    if (referer) {
      referer.value = `${referer.value.split('#')[0]}#${current}`;
    }
    remember(current);
  };

  tabs.forEach((tab, index) => {
    tab.addEventListener('click', (event) => {
      event.preventDefault();
      window.history.replaceState(null, '', `#${tab.dataset.tab}`);
      activate(tab.dataset.tab);
    });

    tab.addEventListener('keydown', (event) => {
      const offsets = { ArrowRight: 1, ArrowLeft: -1 };
      if (!(event.key in offsets)) {
        return;
      }
      event.preventDefault();
      const next = tabs[(index + offsets[event.key] + tabs.length) % tabs.length];
      window.history.replaceState(null, '', `#${next.dataset.tab}`);
      activate(next.dataset.tab, true);
    });
  });

  window.addEventListener('hashchange', () => activate(window.location.hash.slice(1)));
  activate(window.location.hash.slice(1) || recall());

  // Цвет: палитра и текстовое поле синхронизируются в обе стороны.
  const picker = document.querySelector('[data-color-picker]');
  const hex = document.querySelector('[data-color-hex]');
  if (picker && hex) {
    picker.addEventListener('input', () => {
      hex.value = picker.value;
    });
    hex.addEventListener('input', () => {
      if (/^#[0-9a-f]{6}$/i.test(hex.value)) {
        picker.value = hex.value.toLowerCase();
      }
    });
  }

  // Подсказки, которые зависят от выбранного режима работы.
  const modeInputs = [...document.querySelectorAll('input[name$="[mode]"]')];
  const dependents = [...document.querySelectorAll('[data-show-if-mode]')];
  const syncMode = () => {
    const mode = modeInputs.find((input) => input.checked)?.value;
    dependents.forEach((el) => {
      el.hidden = el.dataset.showIfMode !== mode;
    });
  };
  modeInputs.forEach((input) => input.addEventListener('change', syncMode));
  syncMode();

  // Поля, которые нужны только при включённом переключателе.
  document.querySelectorAll('[data-show-if-checked]').forEach((el) => {
    const toggle = document.getElementById(el.dataset.showIfChecked);
    if (!toggle) {
      return;
    }
    const sync = () => {
      el.hidden = !toggle.checked;
    };
    toggle.addEventListener('change', sync);
    sync();
  });

  // Просьба оставить статистику: только когда её выключают сейчас, а не при каждом
  // открытии вкладки с уже выключенной отправкой.
  const statsToggle = document.querySelector('input[type="checkbox"][name$="[stats]"]');
  const nudge = document.querySelector('[data-stats-nudge]');
  if (statsToggle && nudge) {
    statsToggle.addEventListener('change', () => {
      nudge.hidden = statsToggle.checked;
    });
    nudge.querySelector('[data-stats-keep]').addEventListener('click', () => {
      statsToggle.checked = true;
      nudge.hidden = true;
      statsToggle.focus();
    });
  }

  // Адрес кошелька - в буфер одной кнопкой: вручную длинный адрес легко выделить не целиком.
  document.querySelectorAll('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
      const label = button.textContent;
      try {
        await navigator.clipboard.writeText(button.dataset.copy);
        button.textContent = button.dataset.copied;
        setTimeout(() => {
          button.textContent = label;
        }, 2000);
      } catch {
        // Буфер недоступен (админка по http): выделяем адрес, остаётся нажать Ctrl+C.
        const address = button.previousElementSibling;
        window.getSelection()?.selectAllChildren(address);
      }
    });
  });

  // Найденные cookie - имена из document.cookie этого браузера. Сервер их не получает:
  // cookie входа WordPress помечены HttpOnly, скрипту они не видны, а остальные cookie
  // самого WordPress отсекаются по префиксам. Список строится через textContent: имя
  // cookie может поставить любой скрипт на домене, и как разметку его вставлять нельзя.
  const found = document.querySelector('[data-cookies-found]');
  const cookieList = document.querySelector('textarea[name$="[custom_cookies]"]');
  if (found && cookieList) {
    const { known, skip, add } = JSON.parse(found.dataset.cookiesFound);
    const matches = (name, pattern) => (pattern.endsWith('*') ? name.startsWith(pattern.slice(0, -1)) : name === pattern);
    const names = [...new Set(document.cookie.split(';').map((part) => part.split('=')[0].trim()))]
      .filter((name) => /^[A-Za-z0-9_.-]{1,128}$/.test(name) && !skip.some((prefix) => name.startsWith(prefix)))
      .sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }));
    const list = found.querySelector('[data-cookies-found-list]');

    names.forEach((name) => {
      const owner = Object.entries(known).find(([pattern]) => matches(name, pattern))?.[1] ?? '';
      const item = document.createElement('li');
      const code = document.createElement('code');
      code.textContent = name;
      item.className = owner ? 'enkrat-found__item' : 'enkrat-found__item enkrat-found__item--unknown';
      item.append(code, ' ');

      if (owner) {
        const label = document.createElement('span');
        label.className = 'enkrat-found__owner';
        label.textContent = owner;
        item.append(label);
      } else {
        // Неизвестная cookie - строкой в свой список: остаётся вписать категорию,
        // срок и назначение, а не набирать имя вручную.
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'button-link enkrat-found__add';
        button.textContent = add;
        button.addEventListener('click', () => {
          const line = `${name} | necessary |  | `;
          cookieList.value = cookieList.value.trim() ? `${cookieList.value.trimEnd()}\n${line}` : line;
          item.remove();
          cookieList.focus();
          cookieList.setSelectionRange(cookieList.value.length, cookieList.value.length);
        });
        item.append(button);
      }
      list.append(item);
    });

    list.hidden = !names.length;
    found.querySelector('[data-cookies-found-help]').hidden = !names.length;
    found.querySelector('[data-cookies-found-empty]').hidden = names.length > 0;
  }

  // Правила по странам. Названия стран - из Intl.DisplayNames на языке админки:
  // так не нужен свой справочник на 250 стран и его переводы.
  const geoRoot = document.querySelector('[data-geo]');
  if (geoRoot) {
    const geo = JSON.parse(geoRoot.dataset.geo);
    const lang = document.documentElement.lang || 'en';
    const displayNames = (() => {
      try {
        return new Intl.DisplayNames([lang], { type: 'region' });
      } catch {
        return null;
      }
    })();
    const nameOf = (code) => {
      if (geo.groups[code]) {
        return geo.groups[code].label;
      }
      try {
        return displayNames?.of(code) || code;
      } catch {
        return code;
      }
    };
    const byName = (a, b) => nameOf(a).localeCompare(nameOf(b), lang);

    const lawMode = {};
    Object.entries(geo.law).forEach(([mode, codes]) => codes.forEach((code) => {
      lawMode[code] = mode;
    }));

    // Пример у режима: сначала узнаваемые страны, а Евросоюз одной строкой вместо 27 стран.
    const examples = (codes) => {
      const left = new Set(codes);
      const shown = [];
      geo.featured.forEach((code) => {
        const members = geo.groups[code]?.members || [code];
        if (shown.length < 8 && members.every((member) => left.has(member))) {
          shown.push(nameOf(code));
          members.forEach((member) => left.delete(member));
        }
      });
      if (!shown.length) {
        [...left].sort(byName).slice(0, 5).forEach((code) => {
          shown.push(nameOf(code));
          left.delete(code);
        });
      }
      return left.size ? `${shown.join(', ')} ${geo.texts.more.replace('%d', left.size)}` : shown.join(', ');
    };

    Object.entries(geo.law).forEach(([mode, codes]) => {
      const sample = geoRoot.querySelector(`[data-geo-examples="${mode}"]`);
      const list = geoRoot.querySelector(`[data-geo-all="${mode}"]`);
      if (sample) {
        sample.textContent = examples(codes);
      }
      if (list) {
        list.textContent = [...codes].sort(byName).map(nameOf).join(', ');
      }
    });

    // Без учёта закона блок закона и подсказки «по закону» не нужны, а режим
    // для стран без закона становится режимом для всех стран.
    const lawToggle = geoRoot.querySelector('input[name$="[geo_law]"]');
    const syncLaw = () => {
      geoRoot.querySelectorAll('[data-geo-law-only]').forEach((el) => {
        el.hidden = !lawToggle.checked;
      });
      geoRoot.querySelectorAll('[data-geo-all-only]').forEach((el) => {
        el.hidden = lawToggle.checked;
      });
    };
    lawToggle.addEventListener('change', syncLaw);

    const lawHint = (code) => {
      if (!code) {
        return '';
      }
      const modes = new Set((geo.groups[code]?.members || [code]).map((member) => lawMode[member] || 'off'));
      const mode = modes.size === 1 ? [...modes][0] : '';
      if (!mode) {
        return '';
      }
      return mode === 'off' ? geo.texts.noLaw : geo.texts.byLaw.replace('%s', geo.modes[mode]);
    };

    // Список стран один на все строки: собирается один раз и копируется.
    const countryOptions = (() => {
      const fragment = document.createDocumentFragment();
      fragment.append(new Option(geo.texts.choose, ''));
      [[geo.texts.groups, Object.keys(geo.groups)], [geo.texts.countries, [...geo.countries].sort(byName)]].forEach(([label, codes]) => {
        const group = document.createElement('optgroup');
        group.label = label;
        codes.forEach((code) => group.append(new Option(nameOf(code), code)));
        fragment.append(group);
      });
      return fragment;
    })();

    const setupRule = (row) => {
      const select = row.querySelector('[data-geo-country]');
      const hint = row.querySelector('[data-geo-rule-law]');
      const { value } = select;
      select.replaceChildren(countryOptions.cloneNode(true));
      select.value = value;
      const sync = () => {
        hint.textContent = lawHint(select.value);
      };
      select.addEventListener('change', sync);
      sync();
      row.querySelector('[data-geo-rule-remove]').addEventListener('click', () => row.remove());
    };

    const rules = geoRoot.querySelector('[data-geo-rules]');
    const template = geoRoot.querySelector('[data-geo-rule-template]');
    let nextIndex = rules.children.length;
    rules.querySelectorAll('[data-geo-rule]').forEach(setupRule);

    geoRoot.querySelector('[data-geo-rule-add]').addEventListener('click', () => {
      const row = template.content.firstElementChild.cloneNode(true);
      row.querySelectorAll('[name]').forEach((field) => {
        field.name = field.name.replace('__index__', String(nextIndex));
      });
      nextIndex += 1;
      rules.append(row);
      setupRule(row);
      syncLaw();
      row.querySelector('[data-geo-country]').focus();
    });
    syncLaw();

    // Какой режим достанется самому администратору - тем же способом, что у посетителей.
    const check = geoRoot.querySelector('[data-geo-check]');
    let zone = '';
    try {
      zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch {
      // Без Intl пояс неизвестен.
    }
    const [area, name] = zone.split(/\/(.*)/);
    const saved = geo.check;
    const mode = !name || area === 'Etc'
      ? saved.unknown
      : ['consent', 'notice', 'off'].find((key) => saved[key]?.[area]?.split(' ').includes(name)) || saved.rest;
    check.textContent = geo.texts.check.replace('%1$s', zone || 'UTC').replace('%2$s', geo.modes[mode]);
    check.hidden = false;
  }
})();
