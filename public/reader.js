// Keyboard shortcuts on article pages. Each one follows a link that is on the page anyway (marked with
// data-key), so everything still works without this script. Keys: n next and p previous message in the
// thread, f first, l last, r reply, u up to the group. Ignored while typing, and with Ctrl, Alt, Cmd or Shift.
(function () {
  'use strict';
  document.documentElement.classList.add('keys');
  document.addEventListener('keydown', function (e) {
    if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || e.isComposing) return;
    var t = e.target;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT|BUTTON)$/.test(t.tagName))) return;
    var key = e.key.length === 1 ? e.key.toLowerCase() : ''; // caps lock gives "N"
    if (!/^[a-z]$/.test(key)) return;
    var link = document.querySelector('a[data-key="' + key + '"]');
    if (!link) return;
    e.preventDefault();
    link.click();
  });
})();
