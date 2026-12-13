// mdweb: 一覧ブロック(::: list)の絞り込みボタンと「もっと見る」、ギャラリー(::: gallery)の拡大表示、スライダー(::: slider)
// URL の ?tag=movie で、最初からそのタグに絞り込む(押したボタンも URL に反映する)
document.querySelectorAll('.md-listing').forEach((listing) => {
  const items = [...listing.querySelectorAll('.md-list > li')];
  const size = Number(listing.dataset.pageSize) || 0;
  const buttons = [...listing.querySelectorAll('.md-filter button')];
  const more = listing.querySelector('.md-more');
  const initial = new URLSearchParams(location.search).get('tag');
  let filter = initial && items.some((li) => (li.dataset.tags || '').split(' ').includes(initial)) ? initial : '*';
  let shown = size;
  const press = () => buttons.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.filter === filter)));

  const apply = () => {
    const matched = items.filter((li) => filter === '*' || (li.dataset.tags || '').split(' ').includes(filter));
    items.forEach((li) => { li.hidden = true; });
    matched.forEach((li, i) => { li.hidden = size > 0 && i >= shown; });
    if (more) more.hidden = !(size > 0 && matched.length > shown);
  };

  buttons.forEach((button) => button.addEventListener('click', () => {
    filter = button.dataset.filter;
    shown = size;
    press();
    const url = new URL(location.href);
    if (filter === '*') url.searchParams.delete('tag'); else url.searchParams.set('tag', filter);
    history.replaceState(null, '', url);
    apply();
  }));
  more?.addEventListener('click', () => { shown += size; apply(); });

  const filterBar = listing.querySelector('.md-filter');
  if (filterBar) filterBar.hidden = false;
  press();
  apply();
});

// mdweb: ギャラリー(::: gallery)の画像をクリックすると拡大表示する。「閉じる」ボタン・Esc・背景のクリックで閉じる
const galleries = document.querySelectorAll('.md-gallery');
if (galleries.length && typeof HTMLDialogElement === 'function') {
  const dialog = document.createElement('dialog');
  dialog.className = 'md-lightbox';
  dialog.innerHTML = '<button type="button" class="md-lightbox-close"></button><figure><img alt=""><figcaption></figcaption></figure>';
  const close = dialog.querySelector('.md-lightbox-close');
  const image = dialog.querySelector('img');
  const caption = dialog.querySelector('figcaption');
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => { if (event.target === dialog || event.target.tagName === 'FIGURE') dialog.close(); });
  dialog.addEventListener('close', () => { image.removeAttribute('src'); });
  document.body.append(dialog);

  galleries.forEach((gallery) => gallery.addEventListener('click', (event) => {
    const link = event.target.closest('a');
    const thumb = link?.querySelector('img');
    if (!thumb || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    close.textContent = gallery.dataset.close || 'Close';
    image.src = link.href;
    image.alt = thumb.alt;
    caption.textContent = thumb.alt;
    dialog.showModal();
    close.focus();
  }));
}

// mdweb: スライダー(::: slider)。「前へ」「次へ」ボタンと点の印で切り替える。
// data-interval(秒)があれば自動でも切り替える(ボタンでも切り替えられ、押すと次の切り替えまでの時間がやり直しになる)。
// 自動の切り替えは、一時停止ボタン・マウスを載せている間・キーボードで操作している間・タブが隠れている間は止まる。
// JavaScript が動かない環境では、横にスクロール(スワイプ)して見られる
document.querySelectorAll('.md-slider').forEach((slider) => {
  const track = slider.querySelector('.md-slider-track');
  const slides = [...track.children];
  if (slides.length < 2) return;
  const interval = Number(slider.dataset.interval) * 1000 || 0;
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
  const button = (className, label, text) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = className;
    b.setAttribute('aria-label', label);
    b.title = label;
    b.innerHTML = text;
    return b;
  };
  const prev = button('md-slider-prev', slider.dataset.prev || 'Previous', '<span aria-hidden="true">‹</span>');
  const next = button('md-slider-next', slider.dataset.next || 'Next', '<span aria-hidden="true">›</span>');
  const nav = document.createElement('div');
  nav.className = 'md-slider-nav';
  const dots = slides.map((slide, i) => {
    const dot = button('md-slider-dot', slide.getAttribute('aria-label') || String(i + 1), '');
    dot.addEventListener('click', () => { go(i); restart(); });
    nav.append(dot);
    return dot;
  });
  slider.append(prev, next, nav);

  let current = 0;
  const go = (i) => {
    current = (i + slides.length) % slides.length;
    track.scrollTo({ left: current * track.clientWidth, behavior: reduce.matches ? 'auto' : 'smooth' });
    mark();
  };
  const mark = () => {
    slides.forEach((slide, i) => slide.setAttribute('aria-hidden', String(i !== current)));
    dots.forEach((dot, i) => dot.setAttribute('aria-current', String(i === current)));
  };
  // スワイプ・横スクロールで動かしたときも、表示中の 1 枚に合わせる
  let scrollTimer;
  track.addEventListener('scroll', () => {
    clearTimeout(scrollTimer);
    scrollTimer = setTimeout(() => {
      const i = Math.round(track.scrollLeft / track.clientWidth);
      if (i !== current && i >= 0 && i < slides.length) { current = i; mark(); restart(); }
    }, 120);
  });
  window.addEventListener('resize', () => { track.scrollTo({ left: current * track.clientWidth }); });
  track.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      event.preventDefault();
      go(current + (event.key === 'ArrowLeft' ? -1 : 1));
      restart();
    }
  });
  prev.addEventListener('click', () => { go(current - 1); restart(); });
  next.addEventListener('click', () => { go(current + 1); restart(); });

  // 自動の切り替え
  let timer = 0;
  let paused = false;   // 一時停止ボタンで止めた
  let hover = false;    // マウスを載せている間は止める
  let focus = false;    // キーボードで操作している間は止める(マウスで押したボタンのフォーカスでは止めない)
  const stop = () => { clearTimeout(timer); timer = 0; };
  const restart = () => {
    stop();
    if (interval && !paused && !hover && !focus && !document.hidden) {
      timer = setTimeout(() => { go(current + 1); restart(); }, interval);
    }
  };
  if (interval) {
    const toggle = button('md-slider-toggle', '', '');
    const label = () => {
      const text = paused ? (slider.dataset.play || 'Play') : (slider.dataset.pause || 'Pause');
      toggle.setAttribute('aria-label', text);
      toggle.title = text;
      toggle.innerHTML = paused
        ? '<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2 1 L9 5 L2 9 Z" fill="currentColor"/></svg>'
        : '<svg viewBox="0 0 10 10" aria-hidden="true"><path d="M2 1 H4 V9 H2 Z M6 1 H8 V9 H6 Z" fill="currentColor"/></svg>';
    };
    toggle.addEventListener('click', () => { paused = !paused; label(); restart(); });
    nav.append(toggle);
    label();
    const keyboard = (el) => el !== toggle && el.matches(':focus-visible');
    slider.addEventListener('mouseenter', () => { hover = true; restart(); });
    slider.addEventListener('mouseleave', () => { hover = false; restart(); });
    slider.addEventListener('focusin', (event) => { focus = keyboard(event.target); restart(); });
    slider.addEventListener('focusout', (event) => { if (!slider.contains(event.relatedTarget)) { focus = false; restart(); } });
    document.addEventListener('visibilitychange', restart);
  }
  slider.classList.add('md-slider-ready');
  mark();
  restart();
});
