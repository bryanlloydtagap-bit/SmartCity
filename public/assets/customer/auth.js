
(function () {
  var form = document.getElementById('auth-form');
  document.querySelectorAll('[data-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(btn.dataset.toggle), show = input.type === 'password';
      input.type = show ? 'text' : 'password'; btn.textContent = show ? 'Hide' : 'Show';
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  });
  document.querySelectorAll('[data-fill]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var p = btn.dataset.fill.split('|');
      document.getElementById('username').value = p[0]; document.getElementById('password').value = p[1];
      document.getElementById('password').focus();
    });
  });
  form.addEventListener('submit', function () {           // prevents double-submits and shows progress
    var b = form.querySelector('.submit'); if (b.disabled) return;
    window.setTimeout(function () { b.disabled = true; }, 0);
  });
})();
