(function () {
  'use strict';
  if (new URLSearchParams(window.location.search).get('embed') === '1' || !('HTMLDialogElement' in window)) return;

  const imageDialog = document.createElement('dialog');
  imageDialog.className = 'sy-image-viewer';
  imageDialog.setAttribute('aria-labelledby', 'sy-image-viewer-caption');
  const imageToolbar = document.createElement('div');
  imageToolbar.className = 'sy-image-viewer-toolbar';
  const imageCaption = document.createElement('strong');
  imageCaption.id = 'sy-image-viewer-caption';
  imageCaption.className = 'sy-image-viewer-caption';
  const zoomOut = document.createElement('button');
  zoomOut.type = 'button'; zoomOut.className = 'sy-image-viewer-control';
  zoomOut.setAttribute('aria-label', 'کوچک‌نمایی تصویر'); zoomOut.textContent = '−';
  const zoomLevel = document.createElement('span');
  zoomLevel.className = 'sy-image-viewer-zoom'; zoomLevel.setAttribute('aria-live', 'polite');
  const zoomIn = document.createElement('button');
  zoomIn.type = 'button'; zoomIn.className = 'sy-image-viewer-control';
  zoomIn.setAttribute('aria-label', 'بزرگ‌نمایی تصویر'); zoomIn.textContent = '+';
  const zoomReset = document.createElement('button');
  zoomReset.type = 'button'; zoomReset.className = 'sy-image-viewer-reset';
  zoomReset.textContent = 'بازنشانی زوم';
  const imageClose = document.createElement('button');
  imageClose.type = 'button'; imageClose.className = 'sy-image-viewer-close';
  imageClose.setAttribute('aria-label', 'بستن تصویر'); imageClose.textContent = '×';
  imageToolbar.append(imageCaption, zoomOut, zoomLevel, zoomIn, zoomReset, imageClose);
  const imageStage = document.createElement('div');
  imageStage.className = 'sy-image-viewer-stage';
  const enlargedImage = document.createElement('img');
  enlargedImage.className = 'sy-image-viewer-image';
  enlargedImage.draggable = false;
  imageStage.append(enlargedImage);
  imageDialog.append(imageToolbar, imageStage);
  document.body.append(imageDialog);

  let zoom = 1, offsetX = 0, offsetY = 0, dragStart = null, returnFocus = null;
  function applyZoom() {
    enlargedImage.style.transform = `translate(${offsetX}px,${offsetY}px) scale(${zoom})`;
    enlargedImage.style.cursor = zoom > 1 ? (dragStart ? 'grabbing' : 'grab') : 'zoom-in';
    zoomLevel.textContent = Math.round(zoom * 100) + '٪';
  }
  function setZoom(value) {
    zoom = Math.max(1, Math.min(4, value));
    if (zoom === 1) offsetX = offsetY = 0;
    applyZoom();
  }
  function safeImageUrl(source) {
    try {
      const url = new URL(source, window.location.href);
      return url.origin === window.location.origin && /^\/guide\/images\/[a-zA-Z0-9._-]+\.(?:png|jpe?g|webp)$/i.test(url.pathname) ? url.href : null;
    } catch { return null; }
  }
  function openImage(source, alt, trigger) {
    const url = safeImageUrl(source);
    if (!url) return false;
    returnFocus = trigger || document.activeElement;
    enlargedImage.src = url;
    enlargedImage.alt = typeof alt === 'string' && alt.trim() ? alt : 'تصویر راهنمای سرویس‌یار';
    imageCaption.textContent = enlargedImage.alt;
    dragStart = null; setZoom(1);
    if (!imageDialog.open) imageDialog.showModal();
    imageClose.focus();
    return true;
  }
  window.ServiceYarImageViewer = { open: openImage };

  zoomIn.addEventListener('click', () => setZoom(zoom + .5));
  zoomOut.addEventListener('click', () => setZoom(zoom - .5));
  zoomReset.addEventListener('click', () => setZoom(1));
  imageClose.addEventListener('click', () => imageDialog.close());
  imageDialog.addEventListener('click', event => { if (event.target === imageDialog) imageDialog.close(); });
  imageDialog.addEventListener('close', () => {
    enlargedImage.removeAttribute('src');
    if (returnFocus && returnFocus.isConnected) returnFocus.focus();
  });
  imageStage.addEventListener('wheel', event => {
    event.preventDefault(); setZoom(zoom + (event.deltaY < 0 ? .25 : -.25));
  }, { passive: false });
  enlargedImage.addEventListener('dblclick', () => setZoom(zoom === 1 ? 2 : 1));
  enlargedImage.addEventListener('pointerdown', event => {
    if (zoom <= 1) return;
    dragStart = { x: event.clientX - offsetX, y: event.clientY - offsetY };
    enlargedImage.setPointerCapture(event.pointerId); applyZoom();
  });
  enlargedImage.addEventListener('pointermove', event => {
    if (!dragStart) return;
    offsetX = event.clientX - dragStart.x; offsetY = event.clientY - dragStart.y; applyZoom();
  });
  enlargedImage.addEventListener('pointerup', () => { dragStart = null; applyZoom(); });
  imageDialog.addEventListener('keydown', event => {
    if (event.key === '+' || event.key === '=') { event.preventDefault(); setZoom(zoom + .5); }
    else if (event.key === '-') { event.preventDefault(); setZoom(zoom - .5); }
    else if (event.key === '0') { event.preventDefault(); setZoom(1); }
  });

  document.addEventListener('click', event => {
    const link = event.target.closest('a[data-sy-image-viewer]');
    if (!link) return;
    event.preventDefault();
    openImage(link.href, link.querySelector('img')?.alt || link.getAttribute('aria-label'), link);
  });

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
    frame.addEventListener('load', () => {
      const name = document.getElementById('syAccountName')?.textContent?.replace(/\s+/g, ' ').trim().slice(0, 80) || '';
      frame.contentWindow?.postMessage({ type: 'serviceyar:assistant:user-name', name }, window.location.origin);
    }, { once: true });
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
  window.addEventListener('message', event => {
    if (event.origin !== window.location.origin || event.source !== frame.contentWindow || !dialog.open) return;
    if (event.data?.type !== 'serviceyar:image-viewer:open') return;
    openImage(event.data.src, event.data.alt, frame);
  });
})();
