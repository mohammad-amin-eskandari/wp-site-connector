(function () {
  'use strict';
  if (!window.EACM_ATTRIBUTION || !window.EACM_ATTRIBUTION.enabled) return;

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

  function clearCookies() {
    cookieDelete('eacm_sid');
    cookieDelete('eacm_attribution');
    cookieDelete('epc_sid');
    cookieDelete('epc_attribution');
  }

  function initializeAttribution() {
    if (typeof window.wp_has_consent !== 'function' || !window.wp_has_consent('statistics')) {
      clearCookies();
      return;
    }

    var sessionId = cookieGet('eacm_sid');
    if (!/^[a-f0-9]{32}$/i.test(sessionId)) {
      var legacySession = cookieGet('epc_sid');
      sessionId = /^[a-f0-9]{32}$/i.test(legacySession) ? legacySession.toLowerCase() : randomId();
    }
    if (!sessionId) return;
    cookieSet('eacm_sid', sessionId, 30);

    var existing = {};
    var rawExisting = cookieGet('eacm_attribution') || cookieGet('epc_attribution');
    try { existing = JSON.parse(rawExisting || '{}') || {}; } catch (error) { existing = {}; }

    var params = new URLSearchParams(location.search);
    var incoming = {
      utm_source: params.get('utm_source') || '',
      utm_medium: params.get('utm_medium') || '',
      utm_campaign: params.get('utm_campaign') || ''
    };
    var referrerHost = '';
    try {
      if (document.referrer) {
        var referrer = new URL(document.referrer);
        if (referrer.hostname && referrer.hostname !== location.hostname) referrerHost = referrer.hostname;
      }
    } catch (error) {}

    var attribution = {
      session_id: sessionId,
      utm_source: (incoming.utm_source || existing.utm_source || '').slice(0, 190),
      utm_medium: (incoming.utm_medium || existing.utm_medium || '').slice(0, 190),
      utm_campaign: (incoming.utm_campaign || existing.utm_campaign || '').slice(0, 190),
      landing_path: (incoming.utm_source || incoming.utm_medium || incoming.utm_campaign || !existing.session_id ? location.pathname : (existing.landing_path || location.pathname)).slice(0, 900),
      referrer_host: (referrerHost || existing.referrer_host || '').slice(0, 190)
    };
    cookieSet('eacm_attribution', JSON.stringify(attribution), 30);
  }

  document.addEventListener('wp_listen_for_consent_change', function (event) {
    var changes = event && event.detail ? event.detail : {};
    if (!Object.prototype.hasOwnProperty.call(changes, 'statistics')) return;
    if (changes.statistics === 'allow') initializeAttribution();
    else clearCookies();
  });

  if (window.waitfor_consent_hook && typeof window.wp_consent_type === 'undefined') {
    document.addEventListener('wp_consent_type_defined', initializeAttribution);
  } else {
    initializeAttribution();
  }
})();
