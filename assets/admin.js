(function () {
  'use strict';
  if (!window.EACM_ADMIN) return;
  var start = document.getElementById('eacm-export-start');
  var status = document.getElementById('eacm-export-status');
  var bar = document.getElementById('eacm-progress-bar');
  var pct = document.getElementById('eacm-progress-text');
  var message = document.getElementById('eacm-progress-message');
  var notes = document.getElementById('eacm-progress-notes');
  var download = document.getElementById('eacm-download');
  var cancel = document.getElementById('eacm-export-cancel');
  var jobId = '';
  var stopped = false;

  function request(action, data) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', EACM_ADMIN.nonce);
    Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    return fetch(EACM_ADMIN.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error(json && json.data && json.data.message ? json.data.message : 'خطای نامشخص در درخواست.');
        return json.data;
      });
  }
  function render(data) {
    var progress = Math.max(0, Math.min(100, parseInt(data.progress || 0, 10)));
    bar.style.width = progress + '%';
    pct.textContent = progress + '٪';
    message.textContent = data.message || EACM_ADMIN.strings.working;
    if (notes && data.notes) {
      notes.innerHTML = '';
      data.notes.forEach(function (n) {
        var li = document.createElement('li'); li.textContent = n; notes.appendChild(li);
      });
    }
    if (data.status === 'failed') {
      start.disabled = false;
      cancel.hidden = true;
    }
    if (data.status === 'complete' && data.download_url) {
      download.href = data.download_url;
      download.hidden = false;
      start.disabled = false;
      cancel.hidden = true;
      message.textContent = EACM_ADMIN.strings.done;
    }
  }
  function step() {
    if (stopped || !jobId) return;
    request('eacm_export_step', { job_id: jobId }).then(function (data) {
      render(data);
      if (data.status !== 'complete' && data.status !== 'failed') window.setTimeout(step, 450);
    }).catch(function (err) {
      message.textContent = err.message || EACM_ADMIN.strings.failed;
      start.disabled = false;
      cancel.hidden = true;
    });
  }
  if (start) start.addEventListener('click', function () {
    start.disabled = true; stopped = false; jobId = ''; download.hidden = true; cancel.hidden = false;
    status.hidden = false; bar.style.width = '0%'; pct.textContent = '۰٪'; message.textContent = EACM_ADMIN.strings.starting; notes.innerHTML = '';
    request('eacm_export_start', { days: document.getElementById('eacm-days').value, inspect_limit: (document.getElementById('eacm-inspect-limit') || { value: '0' }).value }).then(function (data) {
      jobId = data.job_id; step();
    }).catch(function (err) {
      message.textContent = err.message || EACM_ADMIN.strings.failed;
      start.disabled = false; cancel.hidden = true;
    });
  });
  if (cancel) cancel.addEventListener('click', function () {
    if (!jobId) { stopped = true; start.disabled = false; return; }
    stopped = true;
    request('eacm_export_cancel', { job_id: jobId }).then(function () {
      message.textContent = 'گزارش لغو شد.'; start.disabled = false; cancel.hidden = true;
    }).catch(function (err) { message.textContent = err.message; });
  });
  document.querySelectorAll('.eacm-copy').forEach(function (button) {
    button.addEventListener('click', function () {
      var text = button.getAttribute('data-copy') || '';
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () { button.textContent = 'کپی شد'; });
      } else {
        window.prompt('آدرس را کپی کنید:', text);
      }
    });
  });

  /* ---------- Index / rich results / CWV panel ---------- */
  function indexRequest(action, data) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', EACM_ADMIN.indexNonce);
    Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    return fetch(EACM_ADMIN.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json || !json.success) throw new Error(json && json.data && json.data.message ? json.data.message : 'خطای نامشخص در درخواست.');
        return json.data;
      });
  }
  var idxMsg = document.getElementById('eacm-index-message');
  var idxSync = document.getElementById('eacm-index-sync');
  var idxRun = document.getElementById('eacm-index-run');
  var idxStop = document.getElementById('eacm-index-stop');
  var idxReset = document.getElementById('eacm-index-reset');
  var idxRunning = false;
  function say(text) { if (idxMsg) idxMsg.textContent = text; }
  function setBusy(busy) {
    [idxSync, idxRun, idxReset].forEach(function (b) { if (b) b.disabled = busy; });
    if (idxStop) idxStop.hidden = !busy;
  }
  function idxLoop(done) {
    if (!idxRunning) { setBusy(false); say('بررسی متوقف شد. برای دیدن آمار جدید صفحه را تازه کنید.'); return; }
    indexRequest('eacm_index_step', {}).then(function (d) {
      done += d.processed || 0;
      say('بررسی شد: ' + done + ' URL · باقی‌مانده: ' + d.pending + ' · سهمیه امروز: ' + (d.quota_used_today || 0) + ' / 2000' + (d.message ? ' — ' + d.message : ''));
      if (d.fatal || d.quota_hit || d.pending === 0 || (d.processed === 0 && !d.message)) {
        idxRunning = false; setBusy(false);
        say('پایان این اجرا. بررسی‌شده: ' + done + ' · باقی‌مانده: ' + d.pending + (d.message ? ' — ' + d.message : '') + ' — صفحه را تازه کنید.');
        return;
      }
      window.setTimeout(function () { idxLoop(done); }, 300);
    }).catch(function (err) { idxRunning = false; setBusy(false); say(err.message); });
  }
  if (idxSync) idxSync.addEventListener('click', function () {
    setBusy(true); idxStop.hidden = true; say('در حال خواندن سایت‌مپ‌ها، صفحات سرچ کنسول و محتوای وردپرس...');
    indexRequest('eacm_index_sync', {}).then(function (d) {
      setBusy(false);
      say('همگام‌سازی انجام شد. کل URLها: ' + d.total_in_queue + ' (سایت‌مپ ' + d.by_source.sitemap + '، سرچ کنسول +' + d.by_source.gsc + '، وردپرس +' + d.by_source.wp + ')' + (d.notes && d.notes.length ? ' — ' + d.notes.join(' | ') : ''));
    }).catch(function (err) { setBusy(false); say(err.message); });
  });
  if (idxRun) idxRun.addEventListener('click', function () {
    idxRunning = true; setBusy(true); say('در حال بررسی URLها...'); idxLoop(0);
  });
  if (idxStop) idxStop.addEventListener('click', function () { idxRunning = false; });
  if (idxReset) idxReset.addEventListener('click', function () {
    if (!window.confirm('همه نتایج بررسی ایندکس پاک شود؟')) return;
    indexRequest('eacm_index_reset', {}).then(function (d) { say(d.message); window.location.reload(); }).catch(function (err) { say(err.message); });
  });

  function el(tag, text, cls) { var n = document.createElement(tag); if (text !== undefined && text !== null) n.textContent = String(text); if (cls) n.className = cls; return n; }
  function table(headers, rows) {
    var t = el('table', null, 'widefat striped eacm-log-table'); var thead = el('thead'); var tr = el('tr');
    headers.forEach(function (h) { tr.appendChild(el('th', h)); }); thead.appendChild(tr); t.appendChild(thead);
    var tb = el('tbody');
    rows.forEach(function (r) { var row = el('tr'); r.forEach(function (c) { row.appendChild(el('td', c === null || c === undefined ? '—' : c)); }); tb.appendChild(row); });
    t.appendChild(tb); return t;
  }
  function fmtMetric(m) {
    if (!m || m.p75 === null || m.p75 === undefined) return '—';
    var v = m.unit === 'ms' ? Math.round(m.p75) + ' ms' : String(m.p75);
    return v + ' · ' + m.status + (m.good_pct !== null ? ' (good ' + m.good_pct + '%)' : '');
  }
  function renderLive(what, d, out) {
    out.innerHTML = '';
    if (what === 'sitemaps') {
      out.appendChild(table(['Sitemap', 'Type', 'Errors', 'Warnings', 'Last downloaded', 'Submitted / Indexed'], (d.sitemaps || []).map(function (s) {
        var c = (s.contents || []).map(function (x) { return x.type + ': ' + (x.submitted === null ? '?' : x.submitted) + '/' + (x.indexed === null ? '?' : x.indexed); }).join(', ');
        return [s.path, s.is_index ? 'index' : s.type, s.errors, s.warnings, s.last_downloaded, c];
      })));
    } else if (what === 'https') {
      var rows = [
        ['Homepage uses https', d.homepage_is_https ? 'yes' : 'NO'],
        ['HTTPS homepage reachable / valid certificate', d.https_homepage && d.https_homepage.ok ? 'OK (' + d.https_homepage.status_code + ')' : 'FAILED: ' + (d.https_homepage ? d.https_homepage.error : '')],
        ['HTTP → HTTPS redirect', d.http_to_https_redirect ? (d.http_to_https_redirect.ok ? 'OK (' + d.http_to_https_redirect.status_code + ')' : 'PROBLEM: ' + (d.http_to_https_redirect.status_code || d.http_to_https_redirect.error || '')) : '—'],
        ['HSTS header', d.hsts_header || 'not set'],
        ['Inspected URLs on http://', d.from_inspected_urls ? d.from_inspected_urls.http_urls_in_queue : 0],
        ['Google canonical is http://', d.from_inspected_urls ? d.from_inspected_urls.google_canonical_is_http : 0],
        ['Sitemap URLs on http://', d.from_inspected_urls ? d.from_inspected_urls.sitemap_urls_http : 0]
      ];
      out.appendChild(table(['Check', 'Result'], rows));
    } else if (what === 'cwv') {
      var rows2 = [];
      ['PHONE', 'DESKTOP'].forEach(function (ff) {
        var r = d.origin_results[ff]; if (!r) return;
        var m = r.metrics || {};
        rows2.push(['ORIGIN · ' + ff, r.cwv_status, fmtMetric(m.LCP), fmtMetric(m.INP), fmtMetric(m.CLS), fmtMetric(m.TTFB)]);
      });
      (d.pages || []).forEach(function (p) { var m = p.metrics || {}; rows2.push([p.target, p.cwv_status, fmtMetric(m.LCP), fmtMetric(m.INP), fmtMetric(m.CLS), fmtMetric(m.TTFB)]); });
      out.appendChild(table(['Target', 'CWV', 'LCP p75', 'INP p75', 'CLS p75', 'TTFB p75'], rows2));
      if (d.pages_error) out.appendChild(el('p', d.pages_error));
    } else if (what === 'properties') {
      out.appendChild(table(['Property', 'Permission'], (d.properties || []).map(function (p) { return [p.site_url, p.permission]; })));
      out.appendChild(el('p', d.configured_property_found ? 'Property تنظیم‌شده پیدا شد: ' + d.configured_property : (d.hint || '')));
    }
  }
  document.querySelectorAll('.eacm-live').forEach(function (button) {
    button.addEventListener('click', function () {
      var out = document.getElementById('eacm-live-output'); var what = button.getAttribute('data-what');
      out.textContent = 'در حال دریافت...';
      indexRequest('eacm_index_live', { what: what }).then(function (d) { renderLive(what, d, out); })
        .catch(function (err) { out.textContent = err.message; });
    });
  });
})();
