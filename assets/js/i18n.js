// Переключатель языка сайта: RU/EN.
//
// Механика: тексты обоих языков лежат в разметке рядом (data-lang="ru" /
// data-lang="en"), а видимость решает CSS от <html lang>. Этот скрипт не
// переписывает тексты, а только меняет lang, запоминает выбор и отражает его
// в адресе (?lang=en) — так ссылку на английскую версию можно переслать.
// Без JS страница остаётся на русском — это её обычное состояние в файле.
(function () {
  'use strict';
  var KEY = 'actl-lang';
  var current = 'ru';

  // Язык можно передать ссылкой: ?lang=en. Такой адрес можно отправить другому
  // человеку — страница откроется сразу на нужном языке. Параметр из адреса
  // сильнее сохранённого выбора: ссылка должна работать на чужом устройстве.
  function urlLang() {
    var m = location.search.match(/[?&]lang=(ru|en)(?:&|#|$)/);
    return m ? m[1] : '';
  }

  function detect() {
    // Русский — язык по умолчанию; EN включается явно: параметром в ссылке
    // или сохранённым выбором. Язык браузера не учитываем — страница всегда
    // открывается на русском, если не сказано иное.
    var fromUrl = urlLang();
    if (fromUrl) {
      try { localStorage.setItem(KEY, fromUrl); } catch (e) {}
      return fromUrl;
    }
    try {
      var saved = localStorage.getItem(KEY);
      if (saved === 'ru' || saved === 'en') return saved;
    } catch (e) {}
    return 'ru';
  }

  // Держим язык в адресной строке: у EN — ?lang=en, у RU параметр убираем
  // (русский и так по умолчанию). replaceState меняет адрес без новой записи
  // в истории, поэтому кнопка «назад» ведёт себя как раньше, а скопированная
  // ссылка всегда открывает тот же язык, что был на экране.
  function syncUrl(lang) {
    try {
      var u = new URL(location.href);
      if (lang === 'en') u.searchParams.set('lang', 'en');
      else u.searchParams.delete('lang');
      history.replaceState(null, '', u.href);
    } catch (e) {}
  }

  // Ссылки на App Store: при EN-языке сайта они должны вести на англоязычную
  // страницу магазина. Apple принимает в адресе сегмент витрины /en/ и сам
  // перебрасывает на US-витрину с английским названием приложения, поэтому
  // меняем код витрины (ru/by/us/...) на en и параметр языка l на en.
  // Исходный адрес запоминаем в data-атрибуте, чтобы возврат на RU
  // восстанавливал его точно, без накопления замен.
  function syncStoreLinks(lang) {
    var links = document.querySelectorAll('a[href*="apps.apple.com"]');
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      var base = a.getAttribute('data-href-ru');
      if (base === null) {
        base = a.getAttribute('href');
        if (base) a.setAttribute('data-href-ru', base);
      }
      if (!base) continue;
      a.setAttribute('href', lang === 'en'
        ? base
            .replace(/(apps\.apple\.com\/)[a-z]{2}\//, '$1en/')
            .replace(/([?&]l=)[^&#]*/, '$1en')
        : base);
    }
  }

  function apply(lang) {
    current = lang === 'en' ? 'en' : 'ru';
    document.documentElement.lang = current;
    syncUrl(current);
    syncStoreLinks(current);
    if (document.body) {
      var t = document.body.getAttribute('data-title-' + current);
      if (t) document.title = t;
    }
    var input = document.querySelector('input[name="lang"]');
    if (input) input.value = current;
    var buttons = document.querySelectorAll('.lang-switch button');
    for (var i = 0; i < buttons.length; i++) {
      var on = buttons[i].getAttribute('data-set-lang') === current;
      buttons[i].classList.toggle('active', on);
      buttons[i].setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    window.dispatchEvent(new CustomEvent('langchange', { detail: { lang: current } }));
  }

  // Кнопки живут в шапке. Разметку страниц не трогаем: один скрипт на все
  // страницы сам добавляет переключатель в .nav, поэтому новая страница
  // получает его одним <script>, без копипасты кнопок.
  //
  // Шапка бывает двух видов: общая из layout.js (плейсхолдер #site-header,
  // у которого есть только логотип) и старая ручная разметка <header class="site">
  // в юридических страницах. Переключатель нужен в обеих, поэтому ищем любую
  // header.site .nav, а не только общую. Если header.site на странице нет
  // вовсе (например, добавили новый документ без шапки), собираем минимальную
  // шапку с логотипом сами — выбор языка должен быть всегда.
  function headerNav() {
    var nav = document.querySelector('header.site .nav');
    if (nav) return nav;
    var header = document.createElement('header');
    header.className = 'site';
    header.innerHTML = '<div class="wrap nav"><a class="logo" href="' + rootFromPage() + 'index.html">' +
      '<span class="logo-mark">AT</span><span>AppCreatorsTechnoLab<small>' +
      '<span data-lang="ru">сборник приложений</span><span data-lang="en">app collection</span>' +
      '</small></span></a></div>';
    var main = document.querySelector('main');
    if (main && main.parentNode) main.parentNode.insertBefore(header, main);
    else document.body.insertBefore(header, document.body.firstChild);
    return header.querySelector('.nav');
  }

  // Корень сайта для минимальной шапки: страница лежит в /apps/<slug>/ или в корне.
  function rootFromPage() {
    return /\/apps\/[^/]+\//.test(location.pathname) ? '../../' : '';
  }

  function buildSwitch() {
    var nav = headerNav();
    if (!nav || nav.querySelector('.lang-switch')) return;
    var box = document.createElement('div');
    box.className = 'lang-switch';
    box.setAttribute('role', 'group');
    box.setAttribute('aria-label', 'Язык / Language');
    var codes = ['ru', 'en'];
    for (var i = 0; i < codes.length; i++) {
      (function (code) {
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = code.toUpperCase();
        b.setAttribute('data-set-lang', code);
        b.addEventListener('click', function () {
          try { localStorage.setItem(KEY, code); } catch (e) {}
          apply(code);
        });
        box.appendChild(b);
      })(codes[i]);
    }
    nav.appendChild(box);
  }

  function start() {
    buildSwitch();
    apply(detect());
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }

  window.siteLang = function () { return current; };
})();
