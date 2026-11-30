// Общая шапка и футер сайта.
//
// Единственное место, где живут навигация и подвал. Страницы содержат только
// плейсхолдеры:
//   <div id="site-header"></div>
//   <script src=".../assets/js/layout.js?v=..."></script>
//   ...
//   <div id="site-footer"></div>
// Скрипт сам понимает, на какой странице он находится (главная, приложение,
// legal, support), и строит ссылки от корня сайта. Корень вычисляется от src
// скрипта, поэтому схема работает и на домене, и локально через file://.
(function () {
  'use strict';

  var script = document.currentScript;
  var src = script && script.src ? script.src : '';
  var root = src.replace(/assets\/js\/layout\.js(?:\?.*)?$/, '');
  if (!root) {
    // Запасной путь, если src недоступен: корень по URL страницы.
    root = location.href.replace(/[^/]*$/, '');
    var m = root.match(/^(.*\/)apps\/[^/]+\/$/);
    if (m) root = m[1];
  }

  var appMatch = location.pathname.match(/\/apps\/([^/]+)\//);
  var rawSlug = appMatch ? appMatch[1] : '';
  var page = (location.pathname.split('/').pop() || 'index.html').toLowerCase();
  var isSupport = page === 'support.html' || page === 'support.php';
  var isLegal = page === 'legal.html';

  // Порядок совпадает с legal.html и прежним футером главной.
  var APPS = [
    { slug: 'videonyanya', ru: 'Видеоняня · BabyCamera Free', en: 'BabyCamera Free · Видеоняня' },
    { slug: 'garant', ru: 'Архив гарантий', en: 'Warranty Archive' },
    { slug: 'health-diary', ru: 'Дневник здоровья', en: 'Health Diary' },
    { slug: 'iskorka', ru: 'Копим с Искоркой', en: 'Sparky Savings' },
    { slug: 'smenka', ru: 'Сменка', en: 'Smenka' },
    { slug: 'snore-detector', ru: 'Детектор храпа', en: 'Snore Detector' },
    { slug: 'travelme', ru: 'TravelMe', en: 'TravelMe' },
    { slug: 'iok', ru: 'IOK — Я в порядке', en: 'IOK (I\'m OK)' },
    { slug: 'recall', ru: 'AI RecAll', en: 'AI RecAll' },
    { slug: 'miryadom', ru: 'Мы рядом', en: 'My Ryadom' },
    { slug: 'avtobiograf', ru: 'Голос семьи', en: 'Voice of the Family' }
  ];

  // Ссылки на документы строим только для известных приложений: неизвестный
  // slug из URL не должен попадать в href.
  var slug = APPS.some(function (a) { return a.slug === rawSlug; }) ? rawSlug : '';

  function bi(ru, en) {
    return '<span data-lang="ru">' + ru + '</span><span data-lang="en">' + en + '</span>';
  }

  var logo = '<span class="logo-mark">AT</span><span>AppCreatorsTechnoLab<small>' +
    bi('сборник приложений', 'app collection') + '</small></span>';

  var supportHref = root + 'support.html' + (slug ? '?app=' + slug : '');

  // В шапке только логотип; переключатель языка добавляет i18n.js. Все ссылки
  // («Приложения», «Поддержка», правовые документы) живут в футере.
  var header = '<header class="site"><div class="wrap nav">' +
    '<a class="logo" href="' + root + 'index.html">' + logo + '</a>' +
    '</div></header>';

  var appLinks = APPS.map(function (a) {
    return '<a href="' + root + 'apps/' + a.slug + '/index.html">' + bi(a.ru, a.en) + '</a>';
  }).join(''); // чипы: стили см. .fchips a в style.css

  var privacyHref;
  var termsHref;
  if (slug) {
    privacyHref = root + 'apps/' + slug + '/privacy.html';
    termsHref = root + 'apps/' + slug + '/terms.html';
  } else if (isLegal) {
    privacyHref = '#privacy';
    termsHref = '#terms';
  } else {
    privacyHref = root + 'legal.html#privacy';
    termsHref = root + 'legal.html#terms';
  }

  // Десктоп: слева бренд с описанием и поддержкой, справа — приложения
  // облачками (fapps). На мобильном — столбец в порядке разметки.
  var footer = '<footer class="site-footer"><div class="wrap">' +
    '<div class="fgrid">' +
      '<div class="fbrand">' +
        '<a class="logo" href="' + root + 'index.html">' + logo + '</a>' +
        '<p>' + bi('Небольшая независимая команда. Делаем приложения, которые уважают приватность и работают офлайн.', 'A small independent team. We build apps that respect privacy and work offline.') + '</p>' +
        '<div class="fsupport-block">' +
          '<b>' + bi('Поддержка', 'Support') + '</b>' +
          '<a href="' + supportHref + '">' + bi('Страница поддержки', 'Support page') + '</a>' +
          '<a href="mailto:appcreators.technolab@ya.ru">appcreators.technolab@ya.ru</a>' +
        '</div>' +
      '</div>' +
      '<div class="fapps">' +
        '<b>' + bi('Приложения', 'Apps') + '</b>' +
        '<div class="fchips">' + appLinks + '</div>' +
      '</div>' +
    '</div>' +
    '<div class="fbottom">' +
      '<span>© ' + new Date().getFullYear() + ' AppCreatorsTechnoLab</span>' +
      '<span>' + bi('Сделано с заботой · данные остаются у вас', 'Built with care · your data stays yours') + '</span>' +
    '</div>' +
    '<div class="flegal">' +
      (isSupport ? '' : '<a class="fsupport" href="' + supportHref + '">' + bi('Поддержка', 'Support') + '</a>') +
      '<a href="' + privacyHref + '">' + bi('Политика конфиденциальности', 'Privacy Policy') + '</a>' +
      '<a href="' + termsHref + '">' + bi('Условия использования', 'Terms of Use') + '</a>' +
    '</div>' +
  '</div></footer>';

  // outerHTML, а не innerHTML: шапка должна стать прямым потомком body, иначе
  // position:sticky работает только внутри плейсхолдера и шапка уезжает.
  var host = document.getElementById('site-header');
  if (host) host.outerHTML = header;

  function renderFooter() {
    var f = document.getElementById('site-footer');
    if (f) f.outerHTML = footer;
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', renderFooter);
  } else {
    renderFooter();
  }
})();
