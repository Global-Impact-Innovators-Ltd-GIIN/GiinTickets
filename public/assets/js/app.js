/* GIIN Ticketing System - app.js
   Theme toggle (light default), delegated tooltips, hold countdown,
   seat picking. No em dashes or en dashes in this file. */
(function () {
  'use strict';

  /* Theme toggle: light is the default. Stored choice wins after that. */
  var toggle = document.getElementById('themeToggle');
  function paintTheme() {
    var theme = document.documentElement.getAttribute('data-theme') || 'light';
    if (toggle) {
      toggle.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
      toggle.setAttribute('data-tip', theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
    }
  }
  if (toggle) {
    toggle.addEventListener('click', function () {
      var next = (document.documentElement.getAttribute('data-theme') || 'light') === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-theme', next);
      try { localStorage.setItem('gts-theme', next); } catch (e) {}
      paintTheme();
    });
    paintTheme();
  }

  /* Delegated tooltips: hover, keyboard focus, long press on touch. */
  var tip = document.createElement('div');
  tip.id = 'tooltip';
  document.body.appendChild(tip);
  var tipTimer = null;
  var longPressTimer = null;
  function showTip(target) {
    var text = target.getAttribute('data-tip') || target.getAttribute('aria-label') || target.getAttribute('title');
    if (!text) { return; }
    var r = target.getBoundingClientRect();
    tip.textContent = text;
    tip.style.display = 'block';
    var w = tip.offsetWidth;
    var left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2));
    var top = r.top - tip.offsetHeight - 8;
    if (top < 8) { top = r.bottom + 8; }
    tip.style.left = left + 'px';
    tip.style.top = top + 'px';
  }
  function hideTip() { tip.style.display = 'none'; }
  document.addEventListener('mouseover', function (e) {
    var t = e.target.closest('[data-tip], [aria-label]');
    clearTimeout(tipTimer);
    if (t) { tipTimer = setTimeout(function () { showTip(t); }, 350); }
    else { hideTip(); }
  });
  document.addEventListener('focusin', function (e) {
    var t = e.target.closest ? e.target.closest('[data-tip], [aria-label]') : null;
    if (t) { showTip(t); }
  });
  document.addEventListener('focusout', hideTip);
  document.addEventListener('touchstart', function (e) {
    var t = e.target.closest ? e.target.closest('[data-tip], [aria-label]') : null;
    if (!t) { return; }
    clearTimeout(longPressTimer);
    longPressTimer = setTimeout(function () { showTip(t); }, 450);
  }, { passive: true });
  document.addEventListener('touchend', function () { clearTimeout(longPressTimer); hideTip(); });
  document.addEventListener('scroll', hideTip, true);
  document.addEventListener('click', hideTip);

  /* Hold countdown: elements with data-countdown-to (ISO datetime). */
  function tickCountdowns() {
    document.querySelectorAll('[data-countdown-to]').forEach(function (el) {
      var end = new Date(el.getAttribute('data-countdown-to').replace(' ', 'T') + 'Z').getTime();
      var left = Math.max(0, Math.floor((end - Date.now()) / 1000));
      var m = Math.floor(left / 60);
      var s = left % 60;
      el.textContent = (m < 10 ? '0' + m : m) + ':' + (s < 10 ? '0' + s : s);
      if (left === 0 && el.getAttribute('data-expired-action') === 'reload') {
        window.location.reload();
      }
    });
  }
  if (document.querySelector('[data-countdown-to]')) {
    tickCountdowns();
    setInterval(tickCountdowns, 1000);
  }

  /* Seat picking: buttons with class seat and data-seat-id, inside a form
     with hidden inputs holder. Selected seats are tracked in the form. */
  var seatForm = document.getElementById('seatForm');
  if (seatForm) {
    var maxSeats = parseInt(seatForm.getAttribute('data-max-seats') || '10', 10);
    var pickedBox = document.getElementById('pickedSeats');
    var pickedCount = document.getElementById('pickedCount');
    var pickedTotal = document.getElementById('pickedTotal');
    var perSeat = parseFloat(seatForm.getAttribute('data-per-seat') || '0');
    var picked = [];
    function refreshPicked() {
      if (pickedCount) { pickedCount.textContent = picked.length; }
      if (pickedTotal) { pickedTotal.textContent = 'L$' + (picked.length * perSeat).toLocaleString('en-US'); }
      if (pickedBox) {
        pickedBox.innerHTML = '';
        picked.forEach(function (id) {
          var input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'seat_ids[]';
          input.value = id;
          pickedBox.appendChild(input);
        });
      }
      var submit = seatForm.querySelector('button[type="submit"]');
      if (submit) { submit.disabled = picked.length === 0; }
    }
    seatForm.addEventListener('click', function (e) {
      var btn = e.target.closest('button.seat');
      if (!btn || btn.disabled) { return; }
      var id = btn.getAttribute('data-seat-id');
      var i = picked.indexOf(id);
      if (i >= 0) {
        picked.splice(i, 1);
        btn.classList.remove('sel');
        btn.setAttribute('aria-pressed', 'false');
      } else {
        if (picked.length >= maxSeats) {
          alert('You picked the maximum of ' + maxSeats + ' seats for this order.');
          return;
        }
        picked.push(id);
        btn.classList.add('sel');
        btn.setAttribute('aria-pressed', 'true');
      }
      refreshPicked();
    });
    refreshPicked();
  }
})();
