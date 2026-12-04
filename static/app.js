(function () {
  'use strict';
  var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
  var $ = function (s, r) { return (r || document).querySelector(s); };

  function show(el, msg) { if (!el) return; el.textContent = msg; el.classList.remove('hidden'); }

  function post(url, data) {
    return fetch(url, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: new URLSearchParams(data), credentials: 'same-origin' })
      .then(function (r) { return r.json(); });
  }

  // Confirm dialogs for forms with data-confirm
  document.addEventListener('submit', function (ev) {
    var m = ev.target.getAttribute && ev.target.getAttribute('data-confirm');
    if (m && !window.confirm(m)) ev.preventDefault();
  });

  var page = document.body.getAttribute('data-page');

  /* ---------- Create page ---------- */
  var form = $('#create-form');
  if (form) {
    var rates = JSON.parse(form.getAttribute('data-rates'));
    var have = parseInt(form.getAttribute('data-credits'), 10);
    var maxMb = parseInt(form.getAttribute('data-max-mb'), 10);
    var video = $('#video'), prev = $('#vpreview'), cost = $('#cost'), res = $('#resolution');
    var seconds = 0;

    var refreshCost = function () {
      if (!seconds) { cost.textContent = 'Choose a video to see the cost'; return; }
      var billed = Math.ceil(Math.min(seconds, 30));
      var total = billed * rates[res.value];
      cost.textContent = 'Cost: ' + total + ' credits (' + billed + ' s at ' + res.value + ')' + (total > have ? ' - you need more credits' : '');
    };

    video.addEventListener('change', function () {
      seconds = 0; refreshCost();
      var f = video.files[0];
      if (!f) { prev.classList.add('hidden'); return; }
      if (f.size > maxMb * 1048576) { show($('#err'), 'This video is bigger than ' + maxMb + ' MB.'); return; }
      $('#err').classList.add('hidden');
      prev.src = URL.createObjectURL(f);
      prev.classList.remove('hidden');
      prev.onloadedmetadata = function () {
        seconds = prev.duration || 0;
        if (seconds < 4) show($('#err'), 'The video must be at least 4 seconds long.');
        refreshCost();
      };
    });
    res.addEventListener('change', refreshCost);

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var err = $('#err'), bar = $('#bar'), go = $('#go');
      err.classList.add('hidden');
      var fd = new FormData(form);
      go.disabled = true; bar.classList.remove('hidden'); bar.firstElementChild.style.width = '0%';
      var xhr = new XMLHttpRequest();
      xhr.open('POST', 'api.php?a=create');
      xhr.setRequestHeader('X-CSRF-Token', csrf);
      xhr.upload.onprogress = function (e) {
        if (e.lengthComputable) bar.firstElementChild.style.width = Math.round(e.loaded / e.total * 100) + '%';
      };
      xhr.onload = function () {
        var r = {};
        try { r = JSON.parse(xhr.responseText); } catch (x) { r = { ok: false, error: 'The server sent an unexpected answer.' }; }
        if (r.ok) { window.location = 'app.php?page=jobs'; return; }
        go.disabled = false; bar.classList.add('hidden');
        show(err, r.error || 'Something went wrong.');
      };
      xhr.onerror = function () { go.disabled = false; bar.classList.add('hidden'); show(err, 'Network error. Try again.'); };
      xhr.send(fd);
    });
  }

  /* ---------- Jobs page: poll running jobs, delete ---------- */
  if (page === 'jobs') {
    var timer = setInterval(function () {
      var active = document.querySelectorAll('.job[data-active="1"]');
      if (!active.length) { clearInterval(timer); return; }
      active.forEach(function (card) {
        fetch('api.php?a=job&id=' + encodeURIComponent(card.getAttribute('data-id')), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (r) {
            if (!r.ok) return;
            var badge = $('.badge', card);
            badge.textContent = r.job.label;
            badge.className = 'badge s-' + r.job.status;
            if (!r.job.active) window.location.reload();
          }).catch(function () {});
      });
    }, 8000);

    document.addEventListener('click', function (ev) {
      var b = ev.target.closest('.js-delete');
      if (!b) return;
      if (!window.confirm('Delete this video? This cannot be undone.')) return;
      var card = b.closest('.job');
      post('api.php?a=delete', { id: card.getAttribute('data-id') }).then(function (r) {
        if (r.ok) card.remove(); else window.alert(r.error || 'Could not delete.');
      });
    });
  }

  /* ---------- Credits page: buy ---------- */
  document.querySelectorAll('.js-buy').forEach(function (btn) {
    btn.addEventListener('click', function () {
      btn.disabled = true;
      post('api.php?a=checkout', { pack: btn.getAttribute('data-pack') }).then(function (r) {
        if (r.ok && r.url) { window.location = r.url; return; }
        btn.disabled = false;
        show($('#err'), r.error || 'Could not start the payment.');
      }).catch(function () { btn.disabled = false; show($('#err'), 'Network error. Try again.'); });
    });
  });
})();
