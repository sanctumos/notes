/* Sanctum Notes - public share page progressive enhancement (no dependencies).
 * - "Copy link" button in the header (hidden until the Clipboard API is available).
 * - A small "Copy" button on every fenced code block.
 * The page is fully readable without this file. */
(function () {
  'use strict';

  if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
    return;
  }

  function flash(button, text, status) {
    var original = button.getAttribute('data-label') || button.textContent;
    button.setAttribute('data-label', original);
    button.textContent = text;
    if (status) {
      status.textContent = text;
    }
    window.setTimeout(function () {
      button.textContent = original;
      if (status) {
        status.textContent = '';
      }
    }, 1600);
  }

  function copy(text, button, status) {
    navigator.clipboard.writeText(text).then(
      function () { flash(button, 'Copied', status); },
      function () { flash(button, 'Copy failed', status); }
    );
  }

  function init() {
    var linkButton = document.querySelector('[data-share-copy]');
    var status = document.querySelector('.share-copy-status');
    if (linkButton) {
      var path = linkButton.getAttribute('data-share-url') || '';
      var url = path.charAt(0) === '/' ? window.location.origin + path : window.location.href.split('#')[0];
      linkButton.hidden = false;
      linkButton.addEventListener('click', function () { copy(url, linkButton, status); });
    }

    var blocks = document.querySelectorAll('.share-prose pre.md-code');
    Array.prototype.forEach.call(blocks, function (pre) {
      var code = pre.querySelector('code');
      if (!code || !pre.parentNode) {
        return;
      }
      var wrap = document.createElement('div');
      wrap.className = 'share-code';
      pre.parentNode.insertBefore(wrap, pre);
      wrap.appendChild(pre);
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'share-code-copy';
      button.textContent = 'Copy';
      button.setAttribute('aria-label', 'Copy code');
      button.addEventListener('click', function () { copy(code.textContent || '', button, status); });
      wrap.appendChild(button);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
