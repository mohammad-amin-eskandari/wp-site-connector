(function () {
  'use strict';
  if (!window.SCA_MCP_ADMIN) return;
  var start = document.getElementById('epc-export-start');
  var status = document.getElementById('epc-export-status');
  var bar = document.getElementById('epc-progress-bar');
  var pct = document.getElementById('epc-progress-text');
  var message = document.getElementById('epc-progress-message');
  var notes = document.getElementById('epc-progress-notes');
  var download = document.getElementById('epc-download');
  var cancel = document.getElementById('epc-export-cancel');
  var jobId = '';
  var stopped = false;

  function request(action, data) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', SCA_MCP_ADMIN.nonce);
    Object.keys(data || {}).forEach(function (key) { body.append(key, data[key]); });
    return fetch(SCA_MCP_ADMIN.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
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
    message.textContent = data.message || SCA_MCP_ADMIN.strings.working;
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
      message.textContent = SCA_MCP_ADMIN.strings.done;
    }
  }
  function step() {
    if (stopped || !jobId) return;
    request('epc_export_step', { job_id: jobId }).then(function (data) {
      render(data);
      if (data.status !== 'complete' && data.status !== 'failed') window.setTimeout(step, 450);
    }).catch(function (err) {
      message.textContent = err.message || SCA_MCP_ADMIN.strings.failed;
      start.disabled = false;
      cancel.hidden = true;
    });
  }
  if (start) start.addEventListener('click', function () {
    start.disabled = true; stopped = false; jobId = ''; download.hidden = true; cancel.hidden = false;
    status.hidden = false; bar.style.width = '0%'; pct.textContent = '۰٪'; message.textContent = SCA_MCP_ADMIN.strings.starting; notes.innerHTML = '';
    request('epc_export_start', { days: document.getElementById('epc-days').value }).then(function (data) {
      jobId = data.job_id; step();
    }).catch(function (err) {
      message.textContent = err.message || SCA_MCP_ADMIN.strings.failed;
      start.disabled = false; cancel.hidden = true;
    });
  });
  if (cancel) cancel.addEventListener('click', function () {
    if (!jobId) { stopped = true; start.disabled = false; return; }
    stopped = true;
    request('epc_export_cancel', { job_id: jobId }).then(function () {
      message.textContent = 'گزارش لغو شد.'; start.disabled = false; cancel.hidden = true;
    }).catch(function (err) { message.textContent = err.message; });
  });
  document.querySelectorAll('.epc-copy').forEach(function (button) {
    button.addEventListener('click', function () {
      var text = button.getAttribute('data-copy') || '';
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () { button.textContent = 'کپی شد'; });
      } else {
        window.prompt('آدرس را کپی کنید:', text);
      }
    });
  });
})();
