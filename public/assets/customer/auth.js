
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
  form.addEventListener('submit', function (event) {      // requires both fields before submitting
    var b = form.querySelector('.submit');
    if (b.disabled) { event.preventDefault(); return; }
    var username = document.getElementById('username').value.trim();
    var password = document.getElementById('password').value.trim();
    if (!username || !password) {
      event.preventDefault();
      var alert = document.querySelector('.alert');
      if (!alert) {
        alert = document.createElement('div');
        alert.className = 'alert';
        alert.setAttribute('role', 'alert');
        var icon = document.createElement('span'); icon.textContent = '⚠';
        var text = document.createElement('span'); text.textContent = 'Please enter both your username and password.';
        alert.appendChild(icon); alert.appendChild(text);
        form.insertAdjacentElement('beforebegin', alert);
      } else {
        alert.querySelector('span:last-child').textContent = 'Please enter both your username and password.';
      }
      alert.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      return;
    }
    window.setTimeout(function () { b.disabled = true; }, 0);
  });
})();
