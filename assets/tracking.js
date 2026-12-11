(function () {
  'use strict';
  if (!window.SCA_MCP_TRACK) return;

  function cookieGet(name) {
    var match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }
  function cookieSet(name, value, days) {
    var expires = new Date(Date.now() + days * 864e5).toUTCString();
    document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + expires + '; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }
  function randomId() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID().replace(/-/g, '');
    return 'xxxxxxxxxxxx4xxxyxxxxxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      var r = Math.random() * 16 | 0;
      return (c === 'x' ? r : (r & 3 | 8)).toString(16);
    });
  }
  var sessionId = '';
  var attr = {};
  var consentAllowed = false;

  function clearTrackingCookies() {
    cookieSet('epc_sid', '', -1);
    cookieSet('epc_attribution', '', -1);
    sessionId = '';
    attr = {};
  }

  function checkConsentAndInitialize() {
    if (typeof window.wp_has_consent !== 'function' || !window.wp_has_consent('statistics')) {
      consentAllowed = false;
      clearTrackingCookies();
      return;
    }

    consentAllowed = true;
  sessionId = cookieGet('epc_sid');
  if (!sessionId) { sessionId = randomId(); cookieSet('epc_sid', sessionId, 30); }

  attr = { session_id: sessionId, utm_source: '', utm_medium: '', utm_campaign: '', landing_path: location.pathname, referrer_host: '' };
  if (SCA_MCP_TRACK.attribution) {
    var existing = {};
    try { existing = JSON.parse(cookieGet('epc_attribution') || '{}') || {}; } catch (e) { existing = {}; }
    var params = new URLSearchParams(location.search);
    var incoming = {
      utm_source: params.get('utm_source') || '',
      utm_medium: params.get('utm_medium') || '',
      utm_campaign: params.get('utm_campaign') || ''
    };
    var refHost = '';
    try {
      if (document.referrer) {
        var ref = new URL(document.referrer);
        if (ref.hostname && ref.hostname !== location.hostname) refHost = ref.hostname;
      }
    } catch (e) {}
    attr = {
      session_id: sessionId,
      utm_source: incoming.utm_source || existing.utm_source || '',
      utm_medium: incoming.utm_medium || existing.utm_medium || '',
      utm_campaign: incoming.utm_campaign || existing.utm_campaign || '',
      landing_path: existing.landing_path || location.pathname,
      referrer_host: refHost || existing.referrer_host || ''
    };
    if (incoming.utm_source || incoming.utm_medium || incoming.utm_campaign || !existing.session_id) {
      attr.landing_path = location.pathname;
    }
    cookieSet('epc_attribution', JSON.stringify(attr), 30);
  }

  }

  document.addEventListener('wp_listen_for_consent_change', function (event) {
    var changes = event && event.detail ? event.detail : {};
    if (!Object.prototype.hasOwnProperty.call(changes, 'statistics')) return;
    if (changes.statistics === 'allow') {
      checkConsentAndInitialize();
    } else {
      consentAllowed = false;
      clearTrackingCookies();
    }
  });

  if (window.waitfor_consent_hook && typeof window.wp_consent_type === 'undefined') {
    document.addEventListener('wp_consent_type_defined', checkConsentAndInitialize);
  } else {
    checkConsentAndInitialize();
  }

  function matches(el, selector) {
    if (!selector || !el || !el.closest) return false;
    try { return !!el.closest(selector); } catch (e) { return false; }
  }
  function productId() {
    var body = document.body;
    if (!body) return 0;
    var m = (body.className || '').match(/postid-(\d+)/);
    if (m) return parseInt(m[1], 10) || 0;
    var p = document.querySelector('[data-product_id], [data-product-id]');
    if (p) return parseInt(p.getAttribute('data-product_id') || p.getAttribute('data-product-id'), 10) || 0;
    return 0;
  }
  function send(type) {
    if (!consentAllowed || !SCA_MCP_TRACK.enabled || !type || !SCA_MCP_TRACK.endpoint) return;
    var payload = {
      event_type: type,
      page_path: location.pathname,
      product_id: productId(),
      session_id: sessionId,
      utm_source: attr.utm_source,
      utm_medium: attr.utm_medium,
      utm_campaign: attr.utm_campaign,
      referrer_host: attr.referrer_host
    };
    try {
      fetch(SCA_MCP_TRACK.endpoint, {
        method: 'POST', credentials: 'same-origin', keepalive: true,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      }).catch(function () {});
    } catch (e) {}
  }
  document.addEventListener('click', function (event) {
    var el = event.target && event.target.closest ? event.target.closest('a,button,[role="button"],[data-epc-event]') : null;
    if (!el) return;
    var type = el.getAttribute('data-epc-event') || '';
    var href = (el.getAttribute('href') || '').toLowerCase();
    if (!type && (href.indexOf('tel:') === 0 || matches(el, SCA_MCP_TRACK.selectors && SCA_MCP_TRACK.selectors.call))) type = 'call_click';
    if (!type && (href.indexOf('wa.me') !== -1 || href.indexOf('whatsapp') !== -1 || matches(el, SCA_MCP_TRACK.selectors && SCA_MCP_TRACK.selectors.whatsapp))) type = 'whatsapp_click';
    if (!type && (matches(el, SCA_MCP_TRACK.selectors && SCA_MCP_TRACK.selectors.joinchat) || matches(el, '.joinchat__button'))) type = 'joinchat_click';
    if (!type && matches(el, SCA_MCP_TRACK.selectors && SCA_MCP_TRACK.selectors.inquiry)) type = 'price_inquiry_click';
    if (type === 'call' || type === 'phone') type = 'call_click';
    if (type === 'inquiry' || type === 'price_inquiry') type = 'price_inquiry_click';
    if (type === 'whatsapp') type = 'whatsapp_click';
    if (type === 'joinchat') type = 'joinchat_click';
    if (type && ['call_click','price_inquiry_click','whatsapp_click','joinchat_click','custom_click'].indexOf(type) !== -1) send(type);
  }, true);

  document.addEventListener('submit', function (event) {
    if (event.target && event.target.tagName === 'FORM' && (matches(event.target, SCA_MCP_TRACK.selectors && SCA_MCP_TRACK.selectors.form) || event.target.getAttribute('data-epc-event') === 'form_submit_attempt')) send('form_submit_attempt');
  }, true);
})();
