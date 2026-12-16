(function () {
  'use strict';
  if (!window.EACM_TRACK || !window.EACM_TRACK.enabled) return;

  function cookieGet(name) {
    var match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }

  function cookieSet(name, value, days) {
    var expires = new Date(Date.now() + days * 864e5).toUTCString();
    document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + expires + '; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }

  function cookieDelete(name) {
    cookieSet(name, '', -1);
  }

  function randomId() {
    if (!window.crypto || !window.crypto.getRandomValues) return '';
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    return Array.prototype.map.call(bytes, function (byte) {
      return ('0' + byte.toString(16)).slice(-2);
    }).join('');
  }

  var sessionId = '';
  var consentAllowed = false;

  function clearTrackingCookies() {
    cookieDelete('eacm_sid');
    cookieDelete('eacm_attribution');
    cookieDelete('epc_sid');
    cookieDelete('epc_attribution');
    sessionId = '';
  }

  function checkConsentAndInitialize() {
    if (typeof window.wp_has_consent !== 'function' || !window.wp_has_consent('statistics')) {
      consentAllowed = false;
      clearTrackingCookies();
      return;
    }

    consentAllowed = true;
    sessionId = cookieGet('eacm_sid');
    if (!/^[a-f0-9]{32}$/i.test(sessionId)) {
      var legacySession = cookieGet('epc_sid');
      sessionId = /^[a-f0-9]{32}$/i.test(legacySession) ? legacySession.toLowerCase() : randomId();
    }
    if (sessionId) cookieSet('eacm_sid', sessionId, 30);
  }

  document.addEventListener('wp_listen_for_consent_change', function (event) {
    var changes = event && event.detail ? event.detail : {};
    if (!Object.prototype.hasOwnProperty.call(changes, 'statistics')) return;
    if (changes.statistics === 'allow') checkConsentAndInitialize();
    else {
      consentAllowed = false;
      clearTrackingCookies();
    }
  });

  if (window.waitfor_consent_hook && typeof window.wp_consent_type === 'undefined') {
    document.addEventListener('wp_consent_type_defined', checkConsentAndInitialize);
  } else {
    checkConsentAndInitialize();
  }

  function matches(element, selector) {
    if (!selector || !element || !element.closest) return false;
    try { return !!element.closest(selector); } catch (error) { return false; }
  }

  function productId() {
    var body = document.body;
    if (!body) return 0;
    var match = (body.className || '').match(/postid-(\d+)/);
    if (match) return parseInt(match[1], 10) || 0;
    var product = document.querySelector('[data-product_id], [data-product-id]');
    if (product) return parseInt(product.getAttribute('data-product_id') || product.getAttribute('data-product-id'), 10) || 0;
    return 0;
  }

  function attributionData() {
    var raw = cookieGet('eacm_attribution');
    if (!raw) raw = cookieGet('epc_attribution');
    try { return JSON.parse(raw || '{}') || {}; } catch (error) { return {}; }
  }

  function send(type) {
    if (!consentAllowed || !sessionId || !/^[a-f0-9]{32}$/i.test(sessionId) || !type || !EACM_TRACK.endpoint) return;
    var attribution = attributionData();
    var payload = {
      event_type: type,
      page_path: location.pathname,
      product_id: productId(),
      session_id: sessionId,
      utm_source: attribution.utm_source || '',
      utm_medium: attribution.utm_medium || '',
      utm_campaign: attribution.utm_campaign || '',
      referrer_host: attribution.referrer_host || ''
    };
    try {
      fetch(EACM_TRACK.endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: { 'Content-Type': 'application/json', 'X-EACM-Nonce': EACM_TRACK.nonce },
        body: JSON.stringify(payload)
      }).catch(function () {});
    } catch (error) {}
  }

  document.addEventListener('click', function (event) {
    var element = event.target && event.target.closest ? event.target.closest('a,button,[role="button"],[data-eacm-event]') : null;
    if (!element) return;
    var type = element.getAttribute('data-eacm-event') || '';
    var href = (element.getAttribute('href') || '').toLowerCase();
    if (!type && (href.indexOf('tel:') === 0 || matches(element, EACM_TRACK.selectors && EACM_TRACK.selectors.call))) type = 'call_click';
    if (!type && (href.indexOf('wa.me') !== -1 || href.indexOf('whatsapp') !== -1 || matches(element, EACM_TRACK.selectors && EACM_TRACK.selectors.whatsapp))) type = 'whatsapp_click';
    if (!type && (matches(element, EACM_TRACK.selectors && EACM_TRACK.selectors.joinchat) || matches(element, '.joinchat__button'))) type = 'joinchat_click';
    if (!type && matches(element, EACM_TRACK.selectors && EACM_TRACK.selectors.inquiry)) type = 'price_inquiry_click';
    if (type === 'call' || type === 'phone') type = 'call_click';
    if (type === 'inquiry' || type === 'price_inquiry') type = 'price_inquiry_click';
    if (type === 'whatsapp') type = 'whatsapp_click';
    if (type === 'joinchat') type = 'joinchat_click';
    if (['call_click', 'price_inquiry_click', 'whatsapp_click', 'joinchat_click', 'custom_click'].indexOf(type) !== -1) send(type);
  }, true);

  document.addEventListener('submit', function (event) {
    if (event.target && event.target.tagName === 'FORM' && (matches(event.target, EACM_TRACK.selectors && EACM_TRACK.selectors.form) || event.target.getAttribute('data-eacm-event') === 'form_submit_attempt')) {
      send('form_submit_attempt');
    }
  }, true);
})();
