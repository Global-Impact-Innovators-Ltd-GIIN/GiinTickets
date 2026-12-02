/* GIIN Ticketing System - app.js
   Theme toggle (light default), delegated tooltips, hold countdown,
   currency toggle, share button with toast, seat picking with
   removable chips and a live dual currency total.
   No em dashes or en dashes in this file. */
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

  /* Currency toggle: buttons with data-currency flip every
     .money-dual amount between its L$ and US$ text. The choice is
     remembered on the device, so it holds across the buy steps. */
  var currentCurrency = 'LD';
  try { currentCurrency = localStorage.getItem('gts-currency') === 'USD' ? 'USD' : 'LD'; } catch (e) {}
  var refreshPickedFn = null;
  function paintCurrency(cur) {
    currentCurrency = cur === 'USD' ? 'USD' : 'LD';
    document.querySelectorAll('.money-dual').forEach(function (el) {
      var text = currentCurrency === 'USD' ? el.getAttribute('data-usd') : el.getAttribute('data-ld');
      if (text !== null) { el.textContent = text; }
    });
    document.querySelectorAll('[data-currency]').forEach(function (btn) {
      btn.classList.toggle('active', btn.getAttribute('data-currency') === currentCurrency);
    });
    try { localStorage.setItem('gts-currency', currentCurrency); } catch (e) {}
    if (refreshPickedFn) { refreshPickedFn(); }
  }
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-currency]') : null;
    if (btn) { paintCurrency(btn.getAttribute('data-currency')); }
  });
  paintCurrency(currentCurrency);

  /* Toast: one short confirmation at the bottom of the screen. */
  var toastTimer = null;
  function showToast(message) {
    var old = document.querySelector('.toast');
    if (old) { old.remove(); }
    var toast = document.createElement('div');
    toast.className = 'toast';
    toast.textContent = message;
    document.body.appendChild(toast);
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toast.remove(); }, 2500);
  }

  /* Share button: copy the event link, then confirm with a toast. */
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-share-url]') : null;
    if (!btn) { return; }
    var url = btn.getAttribute('data-share-url');
    function done(ok) {
      showToast(ok ? 'Event link copied.' : 'Could not copy the link. Long press the address bar to copy it.');
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(url).then(function () { done(true); }, function () { done(false); });
    } else {
      var area = document.createElement('textarea');
      area.value = url;
      area.style.position = 'fixed';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
      area.remove();
      done(ok);
    }
  });

  /* Seat picking: buttons with class seat and data-seat-id, inside a form
     with hidden inputs holder. Selected seats are tracked in the form,
     shown as removable chips, and the total follows the currency toggle.
     Seats already held by this session start selected. */
  var seatForm = document.getElementById('seatForm');
  if (seatForm) {
    var maxSeats = parseInt(seatForm.getAttribute('data-max-seats') || '10', 10);
    var pickedBox = document.getElementById('pickedSeats');
    var pickedChips = document.getElementById('pickedChips');
    var pickedCount = document.getElementById('pickedCount');
    var pickedTotal = document.getElementById('pickedTotal');
    var perSeat = parseFloat(seatForm.getAttribute('data-per-seat') || '0');
    var rate = parseFloat(seatForm.getAttribute('data-rate') || '0');
    var picked = [];
    var pickedLabels = {};
    function moneyText(ld) {
      if (currentCurrency === 'USD' && rate > 0) {
        return '$' + (ld / rate).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      }
      return 'L$' + ld.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function seatLabel(btn) {
      return 'Row ' + btn.getAttribute('data-row') + ' Seat ' + btn.getAttribute('data-seat');
    }
    function refreshPicked() {
      var totalLd = picked.length * perSeat;
      if (pickedCount) { pickedCount.textContent = picked.length; }
      if (pickedTotal) {
        pickedTotal.setAttribute('data-ld', 'L$' + totalLd.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
        pickedTotal.setAttribute('data-usd', rate > 0 ? '$' + (totalLd / rate).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : pickedTotal.getAttribute('data-ld'));
        pickedTotal.textContent = moneyText(totalLd);
      }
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
      if (pickedChips) {
        pickedChips.innerHTML = '';
        picked.forEach(function (id) {
          var chip = document.createElement('span');
          chip.className = 'seat-chip';
          chip.textContent = pickedLabels[id] || ('Seat ' + id);
          var x = document.createElement('button');
          x.type = 'button';
          x.className = 'chip-x';
          x.setAttribute('data-seat-id', id);
          x.setAttribute('aria-label', 'Remove ' + (pickedLabels[id] || ('Seat ' + id)));
          x.textContent = '×';
          chip.appendChild(x);
          pickedChips.appendChild(chip);
        });
      }
      var submit = seatForm.querySelector('button[type="submit"]');
      if (submit) { submit.disabled = picked.length === 0; }
    }
    refreshPickedFn = refreshPicked;
    function deselectSeat(id) {
      var i = picked.indexOf(id);
      if (i < 0) { return; }
      picked.splice(i, 1);
      delete pickedLabels[id];
      var btn = seatForm.querySelector('button.seat[data-seat-id="' + id + '"]');
      if (btn) { btn.classList.remove('sel'); btn.setAttribute('aria-pressed', 'false'); }
      refreshPicked();
    }
    seatForm.addEventListener('click', function (e) {
      var chipX = e.target.closest ? e.target.closest('.chip-x') : null;
      if (chipX) { deselectSeat(chipX.getAttribute('data-seat-id')); return; }
      var btn = e.target.closest('button.seat');
      if (!btn || btn.disabled) { return; }
      var id = btn.getAttribute('data-seat-id');
      var i = picked.indexOf(id);
      if (i >= 0) {
        deselectSeat(id);
      } else {
        if (picked.length >= maxSeats) {
          alert('You picked the maximum of ' + maxSeats + ' seats for this order.');
          return;
        }
        picked.push(id);
        pickedLabels[id] = seatLabel(btn);
        btn.classList.add('sel');
        btn.setAttribute('aria-pressed', 'true');
        refreshPicked();
      }
    });
    // Seats this session already holds start selected, so the count,
    // the chips and the total match what the map shows.
    seatForm.querySelectorAll('button.seat.sel').forEach(function (btn) {
      var id = btn.getAttribute('data-seat-id');
      if (picked.indexOf(id) < 0) {
        picked.push(id);
        pickedLabels[id] = seatLabel(btn);
      }
    });
    refreshPicked();
  }
})();
