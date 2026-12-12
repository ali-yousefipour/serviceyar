(function () {
  'use strict';
  if (new URLSearchParams(location.search).has('embed')) document.documentElement.classList.add('assistant-embedded');
  const form = document.getElementById('assistantForm');
  if (!form) return;
  const input = document.getElementById('assistantQuestion');
  const feed = document.getElementById('assistantFeed');
  const status = document.getElementById('assistantStatus');
  const knowledge = window.ServiceYarAssistantKnowledge;
  const engine = window.ServiceYarGuideAssistant;
  if (!knowledge || !engine) {
    status.textContent = 'دستیار بارگذاری نشد؛ صفحه را تازه‌سازی کنید یا راهنمای سامانه را باز کنید.';
    input.disabled = true;
    return;
  }
  function element(tag, text, className) {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    if (className) node.className = className;
    return node;
  }
  let userDisplayName = '';
  function address(text) {
    return userDisplayName ? userDisplayName + ' عزیز، ' + text : text;
  }
  if (new URLSearchParams(location.search).get('embed') === '1') {
    window.addEventListener('message', event => {
      if (event.origin !== location.origin || event.source !== window.parent || event.data?.type !== 'serviceyar:assistant:user-name') return;
      const name = typeof event.data.name === 'string'
        ? event.data.name.replace(/[\u0000-\u001f\u007f]/g, '').replace(/\s+/g, ' ').trim().slice(0, 80)
        : '';
      userDisplayName = name === 'کاربر سامانه' ? '' : name;
    });
  }
  let followFrame = 0;
  function followText(node) {
    if (followFrame) return;
    followFrame = requestAnimationFrame(() => {
      followFrame = 0;
      if (feed.scrollHeight > feed.clientHeight + 1) {
        feed.scrollTop = feed.scrollHeight;
        return;
      }
      const bottom = node?.parentElement?.getBoundingClientRect().bottom;
      const safeBottom = window.innerHeight - 88;
      if (Number.isFinite(bottom) && bottom > safeBottom) window.scrollBy(0, bottom - safeBottom);
    });
  }
  function showChapter(parent, chapter) {
    parent.append(element('h3', chapter.title), element('p', chapter.summary), element('p', 'مسیر دسترسی: ' + chapter.path, 'assistant-route'));
    const steps = element('ol');
    chapter.steps.forEach((step, index) => steps.append(element('li', (index + 1) + '. ' + step)));
    parent.append(steps);
    if (chapter.note) parent.append(element('p', chapter.note, 'assistant-note'));
    const source = element('a', 'مشاهده آموزش کامل در راهنما ↗', 'assistant-source');
    source.href = '/guide/#' + encodeURIComponent(chapter.id);
    source.target = '_blank'; source.rel = 'noopener';
    parent.append(source);
    if (chapter.image && /^images\/[a-zA-Z0-9._-]+\.(png|jpg)$/.test(chapter.image)) {
      const figure = element('figure');
      const link = element('a'); link.href = '/guide/' + chapter.image; link.dataset.syImageViewer = 'true'; link.setAttribute('aria-label', 'بزرگ‌نمایی: ' + chapter.title);
      const image = element('img'); image.src = link.href; image.alt = chapter.imageCaption || chapter.title; image.loading = 'lazy';
      link.addEventListener('click', event => {
        event.preventDefault();
        if (window.parent !== window) window.parent.postMessage({ type: 'serviceyar:image-viewer:open', src: link.href, alt: image.alt }, location.origin);
        else window.ServiceYarImageViewer?.open(link.href, image.alt, link);
      });
      link.append(image); figure.append(link, element('figcaption', 'تصویر نمونه؛ برای نمایش تمام‌صفحه و بزرگ‌نمایی انتخاب کنید.')); parent.append(figure);
    }
  }
  const messages = {
    greeting: 'سلام! بگویید چه کاری می‌خواهید انجام دهید؛ مثلاً «چطور دانش‌آموز ثبت کنم؟»',
    long: 'لطفاً سؤال را کوتاه‌تر و در حداکثر ۶۰۰ نویسه بنویسید.',
    action: 'من مراحل انجام کار را نشان می‌دهم و هیچ ثبت، پرداخت یا تغییری در سامانه انجام نمی‌دهم. برای انجام عملیات، با حساب مجاز وارد بخش مربوط شوید.',
    private: 'به پرونده‌ها و مانده حساب اشخاص دسترسی ندارم و نمی‌توانم مبلغ شخصی اعلام کنم. برای مشاهده مبلغ واقعی، گزارش مربوط را در حساب کاربری خود باز کنید.',
    unknown: 'برای این سؤال، آموزش مرتبطی در راهنمای سامانه پیدا نکردم. نام بخش یا کار موردنظر را مشخص‌تر بنویسید؛ مثلاً «تنظیم اقساط».',
  };
  let activeTyping = null;
  function typeAnswer(answer) {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return false;
    const walker = document.createTreeWalker(answer, NodeFilter.SHOW_TEXT);
    const nodes = [];
    const hidden = new Map();
    while (walker.nextNode()) {
      const node = walker.currentNode;
      if (!node.data.trim()) continue;
      const reveal = [];
      let ancestor = node.parentElement;
      while (ancestor && ancestor !== answer) {
        if (!hidden.has(ancestor)) {
          hidden.set(ancestor, ancestor.style.display);
          ancestor.style.display = 'none';
        }
        reveal.push(ancestor);
        ancestor = ancestor.parentElement;
      }
      nodes.push({ node, text: node.data, reveal });
    }
    if (!nodes.length) return false;
    const answerDisplay = answer.style.display;
    answer.style.display = 'none';
    nodes.forEach(item => { item.node.data = ''; });
    answer.classList.add('assistant-typing');
    const skip = element('button', 'نمایش کامل پاسخ', 'assistant-skip');
    skip.type = 'button';
    answer.prepend(skip);
    let nodeIndex = 0, charIndex = 0, timer;
    let finished = false;
    function finish() {
      if (finished) return;
      finished = true; clearTimeout(timer);
      nodes.forEach(item => { item.node.data = item.text; });
      hidden.forEach((display, node) => { node.style.display = display; });
      answer.style.display = answerDisplay;
      answer.classList.remove('assistant-typing'); skip.remove();
      if (followFrame) { cancelAnimationFrame(followFrame); followFrame = 0; }
      followText(nodes[nodes.length - 1].node);
      if (activeTyping && activeTyping.finish === finish) activeTyping = null;
    }
    skip.addEventListener('click', () => { finish(); status.textContent = 'پاسخ کامل نمایش داده شد.'; });
    activeTyping = { finish };
    function typeNext() {
      if (finished) return;
      while (nodeIndex < nodes.length && charIndex >= nodes[nodeIndex].text.length) { nodeIndex++; charIndex = 0; }
      if (nodeIndex >= nodes.length) { finish(); status.textContent = 'پاسخ کامل نمایش داده شد.'; return; }
      const item = nodes[nodeIndex];
      if (charIndex === 0) {
        answer.style.display = answerDisplay;
        item.reveal.forEach(node => { node.style.display = hidden.get(node); });
      }
      const stepPrefix = charIndex === 0 && item.node.parentElement?.tagName === 'LI'
        ? (item.text.match(/^\d+[.)]\s/)?.[0].length || 0)
        : 0;
      const count = stepPrefix ? stepPrefix + 1 : /[،؛.!؟:\n]/.test(item.text[charIndex]) ? 1 : 2 + Math.floor(Math.random() * 2);
      item.node.data += item.text.slice(charIndex, charIndex + count);
      charIndex += count;
      followText(item.node);
      const pause = /[،؛.!؟]/.test(item.text[charIndex - 1]) ? 115 : 28 + Math.random() * 27;
      timer = setTimeout(typeNext, pause);
    }
    typeNext();
    return !finished;
  }
  function ask(question) {
    const result = engine.answerQuestion(question, knowledge.chapters);
    if (result.kind === 'empty') {
      status.textContent = address('ابتدا سؤال خود را بنویسید.'); input.focus(); return;
    }
    document.documentElement.classList.add('assistant-has-messages');
    const user = element('section', '', 'assistant-user');
    user.append(element('strong', 'پرسش شما'), element('p', question));
    const answer = element('section', '', 'assistant-answer');
    answer.append(element('p', address('پاسخ راهنمای شما'), 'assistant-answer-label'));
    if (messages[result.kind]) answer.append(element('p', address(messages[result.kind])));
    if (result.kind === 'answer') showChapter(answer, result.matches[0].chapter);
    const related = result.kind === 'answer' ? result.matches.slice(1) : result.matches;
    if (related.length) {
      answer.append(element('h4', 'آموزش‌های مرتبط'));
      const links = element('div', '', 'assistant-related');
      related.forEach(({ chapter }) => {
        const button = element('button', chapter.title); button.type = 'button';
        button.addEventListener('click', () => {
          const section = element('section', '', 'assistant-answer');
          section.append(element('p', address('آموزش انتخاب‌شده'), 'assistant-answer-label'));
          showChapter(section, chapter); feed.append(section); trimFeed(); section.scrollIntoView({ behavior: 'smooth', block: 'start' }); typeAnswer(section);
        });
        links.append(button);
      });
      answer.append(links);
    }
    if (activeTyping) activeTyping.finish();
    feed.append(user, answer); trimFeed();
    input.value = '';
    answer.scrollIntoView({ behavior: 'smooth', block: 'start' });
    status.textContent = typeAnswer(answer) ? 'پاسخ در حال نمایش است.' : 'پاسخ کامل نمایش داده شد.';
  }
  function trimFeed() {
    while (feed.children.length > 24) feed.firstElementChild.remove();
  }
  form.addEventListener('submit', event => { event.preventDefault(); ask(input.value.trim()); });
  document.querySelectorAll('[data-assistant-question]').forEach(button => button.addEventListener('click', () => ask(button.dataset.assistantQuestion)));
  document.getElementById('assistantClear').addEventListener('click', () => {
    if (activeTyping) activeTyping.finish();
    feed.replaceChildren(); document.documentElement.classList.remove('assistant-has-messages'); input.value = ''; status.textContent = address('گفتگو پاک شد. سؤال تازه‌ای بنویسید.'); input.focus();
  });
})();
