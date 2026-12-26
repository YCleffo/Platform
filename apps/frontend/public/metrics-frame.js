// The parent supplies only an approved counter and a public, query-free page path.
(() => {
  const origin = new URL(location.href).origin;
  let sendPage;
  let previous = '';
  function load(src) {
    const script = document.createElement('script');
    script.async = true;
    script.referrerPolicy = 'no-referrer';
    script.src = src;
    document.head.append(script);
  }
  function yandex(id) {
    if (!/^[1-9][0-9]{0,11}$/.test(id)) return;
    const counter = Number(id);
    const ym = (...args) => ym.a.push(args);
    ym.a = [];
    ym.l = Date.now();
    window.ym = ym;
    load(`https://mc.yandex.ru/metrika/tag.js?id=${id}`);
    ym(counter, 'init', {
      defer: true,
      webvisor: false,
      clickmap: false,
      trackLinks: false,
      accurateTrackBounce: false,
    });
    return (url) => ym(counter, 'hit', url, { referer: previous });
  }
  function google(id) {
    if (!/^G-[A-Z0-9]{6,24}$/.test(id)) return;
    window.dataLayer = [];
    function gtag() {
      window.dataLayer.push(arguments);
    }
    window.gtag = gtag;
    gtag('consent', 'default', {
      ad_storage: 'denied',
      ad_user_data: 'denied',
      ad_personalization: 'denied',
      analytics_storage: 'granted',
    });
    gtag('js', new Date());
    gtag('config', id, {
      send_page_view: false,
      allow_google_signals: false,
      allow_ad_personalization_signals: false,
    });
    load(`https://www.googletagmanager.com/gtag/js?id=${id}`);
    return (url) =>
      gtag('event', 'page_view', { page_location: url, page_referrer: previous, send_to: id });
  }
  const adapters = new Map([
    ['yandex_metrica', yandex],
    ['google_analytics', google],
  ]);
  window.addEventListener('message', (event) => {
    if (event.source !== window.parent || event.origin !== origin || window.parent === window)
      return;
    const { provider, counter, page } = event.data ?? {};
    if (typeof page !== 'string' || !/^\/(?:plans(?:\/[a-zA-Z0-9._-]{1,120})?)?$/.test(page))
      return;
    const url = origin + page;
    if (previous === url) return;
    if (!sendPage) {
      if (typeof counter !== 'string') return;
      sendPage = adapters.get(provider)?.(counter);
    }
    if (sendPage) {
      sendPage(url);
      previous = url;
    }
  });
})();
