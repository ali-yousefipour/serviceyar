(function () {
  'use strict';
  if (new URLSearchParams(window.location.search).get('embed') === '1' || !('HTMLDialogElement' in window)) return;

  const launcher = document.createElement('button');
  launcher.type = 'button';
  launcher.className = 'sy-assistant-launcher';
  launcher.setAttribute('aria-label', 'باز کردن دستیار راهنمای سرویس‌یار');
  launcher.setAttribute('aria-haspopup', 'dialog');
  launcher.setAttribute('aria-expanded', 'false');
  const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  icon.setAttribute('aria-hidden', 'true'); icon.setAttribute('viewBox', '0 0 24 24'); icon.setAttribute('fill', 'none');
  for (const d of ['M12 3.5a8.5 8.5 0 0 0-7.2 13l-1.1 3.2 3.5-.9A8.5 8.5 0 1 0 12 3.5Z', 'M9.6 9a2.45 2.45 0 1 1 4.2 1.7c-1.1 1.1-1.8 1.4-1.8 3M12 17.4h.01']) {
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path'); path.setAttribute('d', d); icon.append(path);
  }
  launcher.append(icon);

  const dialog = document.createElement('dialog');
  dialog.className = 'sy-assistant-dialog';
  dialog.setAttribute('aria-labelledby', 'sy-assistant-title');
  const header = document.createElement('header');
  header.className = 'sy-assistant-dialog-header';
  const title = document.createElement('h2');
  title.id = 'sy-assistant-title';
  title.textContent = 'دستیار راهنمای سرویس‌یار';
  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'sy-assistant-close';
  close.setAttribute('aria-label', 'بستن دستیار راهنما');
  close.textContent = '×';
  const frame = document.createElement('iframe');
  frame.title = 'گفتگو با دستیار راهنما';
  frame.loading = 'lazy';
  frame.referrerPolicy = 'same-origin';
  header.append(title, close);
  dialog.append(header, frame);
  document.body.append(launcher, dialog);

  function open() {
    frame.src = '/guide/assistant.html?embed=1';
    dialog.showModal();
    launcher.setAttribute('aria-expanded', 'true');
    close.focus();
  }
  function shut() {
    if (dialog.open) dialog.close();
  }
  launcher.addEventListener('click', open);
  close.addEventListener('click', shut);
  dialog.addEventListener('click', event => { if (event.target === dialog) shut(); });
  dialog.addEventListener('close', () => {
    frame.removeAttribute('src');
    launcher.setAttribute('aria-expanded', 'false');
    launcher.focus();
  });
})();
