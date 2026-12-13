// mdweb 標準テーマ: スマートフォンのメニュー開閉と、コードの色付け
(() => {
  const toggle = document.querySelector('.st-menu-toggle');
  if (toggle) {
    const close = () => {
      document.body.classList.remove('st-nav-open');
      toggle.setAttribute('aria-expanded', 'false');
    };
    toggle.addEventListener('click', () => {
      const open = document.body.classList.toggle('st-nav-open');
      toggle.setAttribute('aria-expanded', String(open));
    });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') close(); });
    matchMedia('(min-width: 961px)').addEventListener('change', close);
  }

  if (window.hljs) {
    document.querySelectorAll('.markdown-body pre code').forEach((el) => {
      if (!/\blanguage-/.test(el.className)) el.classList.add('language-plaintext');
      window.hljs.highlightElement(el);
    });
  }
})();
