(function () {
  var sections = Array.prototype.slice.call(document.querySelectorAll('main section'));
  var rail = document.getElementById('rail');
  if (!rail || rail.getAttribute('data-stages') === null) return;
  var KEY = 'muster-starter-done';
  var done = {};
  try { done = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { done = {}; }

  function save() { try { localStorage.setItem(KEY, JSON.stringify(done)); } catch (e) {} }
  function paint() {
    var n = 0;
    sections.forEach(function (s) {
      var on = !!done[s.id];
      if (on) n++;
      var link = rail.querySelector('a[href="#' + s.id + '"]');
      if (link) link.classList.toggle('done', on);
      var box = s.querySelector('input[type=checkbox]');
      if (box) box.checked = on;
    });
    document.getElementById('count').textContent = n + ' of ' + sections.length + ' stages done';
    document.getElementById('bar').style.width = Math.round(n / sections.length * 100) + '%';
  }

  sections.forEach(function (s, i) {
    var li = document.createElement('li');
    var a = document.createElement('a');
    a.href = '#' + s.id;
    var num = document.createElement('span'); num.className = 'n'; num.textContent = String(i + 1).padStart(2, '0');
    var text = document.createElement('span'); text.textContent = s.getAttribute('data-title');
    var tick = document.createElement('span'); tick.className = 'tick'; tick.setAttribute('aria-hidden', 'true');
    a.appendChild(num); a.appendChild(text); a.appendChild(tick); li.appendChild(a); rail.appendChild(li);

    var label = document.createElement('label'); label.className = 'check';
    var box = document.createElement('input'); box.type = 'checkbox'; box.id = 'done-' + s.id;
    box.addEventListener('change', function () { done[s.id] = box.checked; save(); paint(); });
    label.appendChild(box); label.appendChild(document.createTextNode('This stage is done'));
    s.appendChild(label);
  });

  Array.prototype.forEach.call(document.querySelectorAll('.cmd'), function (cmd) {
    var button = document.createElement('button');
    button.type = 'button'; button.textContent = 'Copy';
    button.addEventListener('click', function () {
      var text = cmd.querySelector('pre').innerText.split('\n').map(function (l) { return l.replace(/\s+#.*$/, ''); }).join('\n');
      var ok = function () { button.textContent = 'Copied'; setTimeout(function () { button.textContent = 'Copy'; }, 1400); };
      var no = function () { button.textContent = 'Select and copy'; setTimeout(function () { button.textContent = 'Copy'; }, 1800); };
      try { navigator.clipboard.writeText(text).then(ok, no); } catch (e) { no(); }
    });
    cmd.appendChild(button);
  });
  paint();
})();

// Pages made from Markdown: a Copy button on every command block.
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('.doc pre'), function (pre) {
    var button = document.createElement('button');
    button.type = 'button'; button.className = 'copy'; button.textContent = 'Copy';
    button.addEventListener('click', function () {
      var text = pre.querySelector('code').innerText;
      var ok = function () { button.textContent = 'Copied'; setTimeout(function () { button.textContent = 'Copy'; }, 1400); };
      var no = function () { button.textContent = 'Select and copy'; setTimeout(function () { button.textContent = 'Copy'; }, 1800); };
      try { navigator.clipboard.writeText(text).then(ok, no); } catch (e) { no(); }
    });
    pre.appendChild(button);
  });
})();
