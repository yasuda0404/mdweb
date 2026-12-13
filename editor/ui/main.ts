// mdweb エディターの画面。
//   左: 公開フォルダの中身   中: ページの情報(front matter)と本文   右: プレビュー(エンジンで描画した、公開したときの見た目)

import './style.css';
import { api, ApiError, type DirNode, type FileNode, type Section, type SiteInfo, type TranslationStatus, type Translator, type TreeNode } from './api';
import { MarkdownEditor } from './editor';
import { DIRECTIVES } from './directives';
import { join, read, setField, split, type Parts } from './frontmatter';
import { nameForPasted, shrinkImage } from './images';
import { askUpload, type Destination } from './upload-dialog';

// ---------------------------------------------------------------- 状態

interface OpenFile {
  path: string;
  kind: 'page' | 'text';
  mtime: number;
  /** 最後に読み込んだ・保存した内容(変更があるかの判定に使う) */
  saved: string;
  /** ページのときの front matter(本文は編集欄にある) */
  parts: Parts | null;
}

let site: SiteInfo;
let tree: TreeNode[] = [];
let current: OpenFile | null = null;
let saving = false;
/** 開いているフォルダ(サイトごとに覚える。サイトの情報を読んでから入れる) */
const expanded = new Set<string>();
/** サイトを切り替えるとき、変更の破棄を確認済みなら true(ページを離れる確認を出さない) */
let leaving = false;

const $ = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T;

const els = {
  siteSelect: $<HTMLSelectElement>('site-select'),
  siteDir: $('site-dir'),
  tree: $('tree'),
  empty: $('empty'),
  work: $('work'),
  filePath: $('file-path'),
  fileStatus: $('file-status'),
  save: $<HTMLButtonElement>('save'),
  draft: $<HTMLButtonElement>('draft-toggle'),
  openSite: $<HTMLAnchorElement>('open-site'),
  fm: $('fm'),
  fmFields: $('fm-fields'),
  fmRaw: $<HTMLTextAreaElement>('fm-raw'),
  fmError: $('fm-error'),
  toolbar: $('toolbar'),
  cm: $('cm'),
  preview: $<HTMLIFrameElement>('preview'),
  previewNote: $('preview-note'),
  previewWidth: $<HTMLSelectElement>('preview-width'),
  previewFrame: $('preview-frame'),
  sync: $<HTMLInputElement>('sync'),
  fileInput: $<HTMLInputElement>('file-input'),
  newPage: $<HTMLButtonElement>('new-page'),
  dialog: $<HTMLDialogElement>('new-page-dialog'),
  dialogForm: $<HTMLFormElement>('new-page-form'),
  langBar: $('lang-bar'),
  deploy: $<HTMLButtonElement>('deploy'),
  deployDialog: $<HTMLDialogElement>('deploy-dialog'),
  deployForm: $<HTMLFormElement>('deploy-form'),
  translateDialog: $<HTMLDialogElement>('translate-dialog'),
  translateForm: $<HTMLFormElement>('translate-form'),
  toast: $('toast'),
};

// ---------------------------------------------------------------- 小物

let toastTimer = 0;
function toast(message: string, kind: 'info' | 'error' = 'info'): void {
  els.toast.textContent = message;
  els.toast.className = `toast show ${kind}`;
  clearTimeout(toastTimer);
  toastTimer = window.setTimeout(() => (els.toast.className = 'toast'), kind === 'error' ? 6000 : 2500);
}

function errorMessage(e: unknown): string {
  return e instanceof Error ? e.message : String(e);
}

function dirname(path: string): string {
  const i = path.lastIndexOf('/');
  return i < 0 ? '' : path.slice(0, i);
}

function isDraft(path: string): boolean {
  return path.split('/').some((p) => p.startsWith('_') && !/^_site\.ya?ml$|^_404(\.[\w-]+)?\.md$|^_theme$/.test(p));
}

function sectionOf(path: string): Section | undefined {
  const first = path.split('/')[0];
  return site.sections.find((s) => s.dir === first);
}

/** ページの公開 URL(下書きは "_" を外した場所)。 */
function pageUrl(path: string): string {
  const langs = site.languages.filter((l) => !l.base).map((l) => l.code);
  let p = path.split('/').map((s) => s.replace(/^_+/, '')).join('/');
  let prefix = '';
  const m = /\.([\w-]+)\.md$/.exec(p);
  if (m && langs.includes(m[1])) {
    prefix = `/${m[1]}`;
    p = p.slice(0, -m[0].length) + '.md';
  }
  if (p === 'index.md') return `${prefix}/`;
  p = p.replace(/(^|\/)index\.md$/, '$1').replace(/\.md$/, '/');
  return `${prefix}/${p}`.replace(/\/+/g, '/');
}

/** ファイル名の言語の印(index.en.md → en)。_site.yml の languages にある名前だけ。 */
function languageMark(name: string): string | null {
  const m = /\.([A-Za-z][A-Za-z0-9-]*)\.md$/.exec(name);
  return m && site.languages.some((l) => l.code === m[1]) ? m[1] : null;
}

function findNode(nodes: TreeNode[], path: string): TreeNode | undefined {
  for (const n of nodes) {
    if (n.path === path) return n;
    if (n.type === 'dir' && path.startsWith(n.path + '/')) {
      const found = findNode(n.children, path);
      if (found) return found;
    }
  }
  return undefined;
}

function childrenOf(dir: string): TreeNode[] {
  if (dir === '') return tree;
  const node = findNode(tree, dir);
  return node && node.type === 'dir' ? node.children : [];
}

/**
 * ページのフォルダの中のサブフォルダ(入れ子も。ほかのページのフォルダ = index.md のあるフォルダは除く)。
 */
function subfoldersOf(dir: string): DirNode[] {
  const out: DirNode[] = [];
  for (const c of childrenOf(dir)) {
    if (c.type === 'dir' && !c.index) out.push(c, ...subfoldersOf(c.path));
  }
  return out;
}

/** ページのフォルダとそのサブフォルダの画像(ページのフォルダからの相対パスと、ファイル)。 */
function imagesIn(dir: string): { ref: string; file: FileNode }[] {
  const prefix = dir === '' ? '' : dir + '/';
  return [dir, ...subfoldersOf(dir).map((d) => d.path)].flatMap((d) =>
    childrenOf(d)
      .filter((c): c is FileNode => c.type === 'file' && c.kind === 'image')
      .map((file) => ({ ref: file.path.slice(prefix.length), file })),
  );
}

/** 追加するファイルの保存先の候補: ページのフォルダ、その中のサブフォルダ、shared/。 */
function destinationsFor(pageDir: string): Destination[] {
  const prefix = pageDir === '' ? '' : pageDir + '/';
  const names = (d: string) => childrenOf(d).filter((c) => c.type === 'file').map((c) => c.name);
  const out: Destination[] = [{ value: '', label: `このページのフォルダ(${prefix || 'web/'})`, dir: pageDir, files: names(pageDir) }];
  for (const d of subfoldersOf(pageDir)) {
    out.push({ value: d.path.slice(prefix.length), label: `└ ${d.path.slice(prefix.length)}/`, dir: d.path, files: names(d.path) });
  }
  const shared = findNode(tree, 'shared');
  if (shared?.type === 'dir' && pageDir !== 'shared' && !pageDir.startsWith('shared/')) {
    out.push({ value: '/shared', label: '共有フォルダ(shared/。複数のページで使うもの)', dir: 'shared', files: names('shared') });
  }
  return out;
}

/** 開いているページから見た、ファイルへのパス(同じフォルダなら名前だけ)。 */
function relativeRef(target: string): string {
  if (!current) return '/' + target;
  const base = dirname(current.path);
  if (base === '') return target.startsWith('shared/') ? '/' + target : target;
  if (dirname(target) === base) return target.slice(base.length + 1);
  if (base !== '' && target.startsWith(base + '/')) return target.slice(base.length + 1);
  return '/' + target;
}

// ---------------------------------------------------------------- 編集欄

const editor = new MarkdownEditor(els.cm, {
  onChange: () => changed(),
  onSave: () => void save(),
  onFiles: (files, pos) => void uploadFiles(files, pos),
  onScroll: (ratio) => {
    if (els.sync.checked) scrollPreview(ratio);
  },
});

function fullSource(): string {
  if (!current) return '';
  return current.parts ? join({ ...current.parts, body: editor.text }) : editor.text;
}

function isDirty(): boolean {
  return current !== null && fullSource() !== current.saved;
}

function changed(): void {
  updateStatus();
  schedulePreview();
}

function updateStatus(): void {
  const dirty = isDirty();
  els.fileStatus.textContent = saving ? '保存中…' : dirty ? '● 未保存' : '保存済み';
  els.fileStatus.className = `file-status ${dirty ? 'dirty' : ''}`;
  els.save.disabled = !current || saving || !dirty;
  document.title = `${dirty ? '● ' : ''}${current ? current.path.split('/').slice(-2).join('/') + ' – ' : ''}mdweb エディター`;
}

// ---------------------------------------------------------------- 左: ファイルの一覧

function saveExpanded(): void {
  localStorage.setItem(`mdweb-editor-expanded:${site.contentDir}`, JSON.stringify([...expanded]));
}

function renderTree(): void {
  els.tree.replaceChildren(renderNodes(tree, 0));
}

function icon(node: TreeNode): string {
  if (node.type === 'dir') return node.index ? '📄' : '📁';
  return { page: '📝', text: '⚙️', image: '🖼', file: '📎' }[node.kind];
}

function renderNodes(nodes: TreeNode[], depth: number): HTMLUListElement {
  const ul = document.createElement('ul');
  for (const node of nodes) {
    const li = document.createElement('li');
    const row = document.createElement('div');
    row.className = 'tree-row';
    row.style.paddingLeft = `${8 + depth * 14}px`;
    // "_" で始まる名前のうち、決まった役目のものは下書きではない
    const special = node.name === '_site.yml' ? 'サイト定義' : /^_404(\.[\w-]+)?\.md$/.test(node.name) ? '404 ページ' : node.name === '_theme' ? 'テーマ' : null;
    if (node.draft && !special) row.classList.add('draft');

    const caret = document.createElement('span');
    caret.className = 'caret';
    const hasChildren = node.type === 'dir' && node.children.length > 0;
    const open = node.type === 'dir' && expanded.has(node.path);
    caret.textContent = hasChildren ? (open ? '▾' : '▸') : '';
    row.append(caret);

    const label = document.createElement('span');
    label.className = 'tree-label';
    label.textContent = `${icon(node)} ${node.name}`;
    row.append(label);

    if (node.type === 'dir' && depth === 0) {
      const s = site.sections.find((x) => x.dir === node.name);
      if (s) {
        const tag = document.createElement('span');
        tag.className = 'tree-section';
        tag.textContent = s.type === 'posts' ? `${s.title}・記事` : s.title;
        row.append(tag);
      }
    }
    const lang = node.type === 'file' ? languageMark(node.name) : null;
    if (lang) {
      const tag = document.createElement('span');
      tag.className = 'tree-lang';
      tag.textContent = lang.toUpperCase();
      tag.title = `${site.languages.find((l) => l.code === lang)?.label ?? lang} の訳文`;
      row.append(tag);
    }
    if (node.draft) {
      const tag = document.createElement('span');
      tag.className = special ? 'tree-section' : 'tree-draft';
      tag.textContent = special ?? '下書き';
      row.append(tag);
    }

    const opens = node.type === 'dir' ? node.index : node.kind === 'page' || node.kind === 'text' ? node.path : null;
    if (current && (opens === current.path || node.path === current.path)) row.classList.add('current');

    if (node.type === 'dir') {
      caret.addEventListener('click', (e) => {
        e.stopPropagation();
        toggle(node);
      });
      row.addEventListener('click', () => {
        if (node.index) {
          expanded.add(node.path);
          saveExpanded();
          void openFile(node.index);
        } else {
          toggle(node);
        }
      });
    } else if (node.kind === 'page' || node.kind === 'text') {
      row.addEventListener('click', () => void openFile(node.path));
    } else if (node.kind === 'image') {
      row.title = 'クリックで本文に挿入';
      row.addEventListener('click', () => {
        if (!current || current.kind !== 'page') return toast('先にページを開いてください');
        editor.insertBlock(`![](${relativeRef(node.path)})`);
      });
    } else {
      row.title = 'クリックで本文にリンクを挿入';
      row.addEventListener('click', () => {
        if (!current || current.kind !== 'page') return toast('先にページを開いてください');
        editor.insertBlock(`[${node.name}](${relativeRef(node.path)})`);
      });
    }

    li.append(row);
    if (node.type === 'dir' && open && hasChildren) li.append(renderNodes(node.children, depth + 1));
    ul.append(li);
  }
  return ul;
}

function toggle(node: DirNode): void {
  if (expanded.has(node.path)) expanded.delete(node.path);
  else expanded.add(node.path);
  saveExpanded();
  renderTree();
}

async function refreshTree(): Promise<void> {
  tree = await api.tree();
  renderTree();
}

/** パスまでのフォルダを開く。 */
function reveal(path: string): void {
  const parts = path.split('/');
  for (let i = 1; i < parts.length; i++) expanded.add(parts.slice(0, i).join('/'));
  saveExpanded();
}

// ---------------------------------------------------------------- ファイルを開く・保存する

async function openFile(path: string, force = false): Promise<void> {
  if (!force && current?.path === path) return;
  if (!force && isDirty() && !confirm(`「${current!.path}」に保存していない変更があります。破棄して別のファイルを開きますか？`)) return;
  try {
    const file = await api.read(path);
    const kind = path.endsWith('.md') ? 'page' : 'text';
    const parts = kind === 'page' ? split(file.source) : null;
    current = { path: file.path, kind, mtime: file.mtime, saved: file.source, parts };
    localStorage.setItem(`mdweb-editor-last:${site.contentDir}`, path);
    editor.load(parts ? parts.body : file.source);
    els.empty.hidden = true;
    els.work.hidden = false;
    els.filePath.textContent = path;
    els.fm.hidden = kind !== 'page';
    els.toolbar.hidden = kind !== 'page';
    if (parts) {
      els.fmRaw.value = parts.yaml;
      renderForm();
    }
    updateDraftButton();
    void renderLangBar();
    reveal(path);
    renderTree();
    updateStatus();
    lastPreviewScroll = 0;
    if (kind === 'page') {
      void runPreview();
    } else {
      showPreviewNote('このファイルはプレビューできません(保存すると、サイトの表示に反映されます)');
    }
  } catch (e) {
    toast(errorMessage(e), 'error');
  }
}

async function save(overwrite = false): Promise<void> {
  if (!current || saving || (!isDirty() && !overwrite)) return;
  const source = fullSource();
  saving = true;
  updateStatus();
  try {
    const r = await api.save(current.path, source, overwrite ? null : current.mtime);
    current.mtime = r.mtime;
    current.saved = source;
    toast('保存しました');
  } catch (e) {
    if (e instanceof ApiError && e.status === 409) {
      saving = false;
      if (confirm('このファイルは、ほかのアプリで書き換えられています。エディターの内容で上書きしますか？\n(キャンセルすると保存しません)')) {
        return save(true);
      }
    } else {
      toast(errorMessage(e), 'error');
    }
  } finally {
    saving = false;
    updateStatus();
  }
}

/** ほかのアプリでの変更を取り込む(画面に戻ってきたとき)。 */
async function checkExternalChanges(): Promise<void> {
  if (!site) return;
  await refreshTree().catch(() => undefined);
  if (!current || saving) return;
  const path = current.path;
  try {
    const file = await api.read(path);
    if (!current || current.path !== path || file.mtime === current.mtime) return;
    if (isDirty()) {
      toast('このファイルはほかのアプリでも書き換えられています。保存すると確認します', 'error');
    } else {
      await openFile(path, true);
      toast('ほかのアプリでの変更を読み込みました');
    }
  } catch (e) {
    if (e instanceof ApiError && e.status === 404) toast(`「${path}」が見つかりません(移動・削除されたかもしれません)`, 'error');
  }
}

function updateDraftButton(): void {
  if (!current || current.kind !== 'page' || current.path === 'index.md' || /^_404(\.[\w-]+)?\.md$/.test(current.path)) {
    els.draft.hidden = true;
    els.openSite.href = '/';
    return;
  }
  const draft = isDraft(current.path);
  els.draft.hidden = false;
  els.draft.textContent = draft ? '公開する' : '下書きにする';
  els.draft.title = draft ? 'フォルダ名の先頭の _ を外して公開します' : 'フォルダ名の先頭に _ を付けて、公開されないようにします';
  els.openSite.href = draft ? '/' : pageUrl(current.path);
}

async function toggleDraft(): Promise<void> {
  if (!current) return;
  const draft = isDraft(current.path);
  const message = draft
    ? 'このページを公開します(名前の先頭の _ を外します)。よろしいですか？'
    : 'このページを下書きにします(名前の先頭に _ を付け、サイトに出なくなります)。よろしいですか？';
  if (!confirm(message)) return;
  if (isDirty()) await save();
  if (isDirty()) return;
  try {
    const r = await api.toggleDraft(current.path);
    await refreshTree();
    await openFile(r.path, true);
    toast(r.draft ? '下書きにしました' : '公開しました(アップロードすると本番に出ます)');
  } catch (e) {
    toast(errorMessage(e), 'error');
  }
}

// ---------------------------------------------------------------- ページの情報(front matter)のフォーム

type FieldKind = 'text' | 'textarea' | 'date' | 'number' | 'tags' | 'image' | 'check-true' | 'check-false';

interface Field {
  key: string;
  label: string;
  kind: FieldKind;
  hint?: string;
  /** どの種類のページで出すか(書いてあればどれでも出す) */
  for: 'all' | 'posts' | 'pages';
}

const FIELDS: Field[] = [
  { key: 'title', label: 'タイトル', kind: 'text', for: 'all' },
  { key: 'date', label: '日付', kind: 'date', for: 'posts', hint: '一覧の並び順' },
  { key: 'tags', label: 'タグ', kind: 'tags', for: 'posts' },
  { key: 'thumbnail', label: 'サムネイル', kind: 'image', for: 'all', hint: '一覧・SNS に出す画像' },
  { key: 'excerpt', label: '抜粋', kind: 'textarea', for: 'all', hint: '一覧や SNS に出す短い説明' },
  { key: 'description', label: '説明', kind: 'text', for: 'all', hint: '検索結果に出す説明(省略時は抜粋)' },
  { key: 'order', label: '並び順', kind: 'number', for: 'pages', hint: 'メニューでの並び(小さいほど前)' },
  { key: 'nav', label: 'メニューに出す', kind: 'check-false', for: 'pages' },
  { key: 'pickup', label: '注目記事(トップの Pick Up に出す)', kind: 'check-true', for: 'posts' },
];

/** 開いている訳文が基本の言語のページから引き継ぐ値。訳文でないとき・まだ読んでいないときは null。 */
function inheritedValues(): Record<string, unknown> | null {
  return current && translation?.path === current.path ? translation.inherited : null;
}

function setFrontMatter(key: string, value: unknown): void {
  if (!current?.parts) return;
  current.parts = { ...current.parts, has: true, yaml: setField(current.parts.yaml, key, value) };
  els.fmRaw.value = current.parts.yaml;
  els.fmError.textContent = '';
  changed();
}

function renderForm(): void {
  if (!current?.parts) return;
  const { data, error } = read(current.parts.yaml);
  els.fmError.textContent = error ? `YAML の書き方に誤りがあります: ${error}` : '';
  const section = sectionOf(current.path);
  const type = section?.type ?? 'pages';
  const fields = FIELDS.filter((f) => f.for === 'all' || f.for === type || data[f.key] !== undefined);
  els.fmFields.replaceChildren(...fields.map((f) => renderField(f, data, section)));
  // 訳文では、日付・タグなどを空欄にすると基本の言語のページの値を使う
  const lang = languageMark(current.path.split('/').pop() ?? '');
  const base = site.languages.find((l) => l.base);
  if (lang && base && lang !== base.code) {
    const note = document.createElement('p');
    note.className = 'fm-note';
    note.textContent = `訳文のページです。日付・タグ・サムネイル・並び順・メニュー・注目記事は、空欄なら${base.label}のページの値を使います。`;
    els.fmFields.prepend(note);
  }
}

function renderField(field: Field, data: Record<string, unknown>, section: Section | undefined): HTMLElement {
  // 中に入力欄が 1 つなら label で囲む(タグ・サムネイルは複数あるので div)
  const wrap = document.createElement(field.kind === 'tags' || field.kind === 'image' ? 'div' : 'label');
  wrap.className = `fm-field fm-${field.kind}`;
  const caption = document.createElement('span');
  caption.className = 'fm-label';
  caption.textContent = field.label;
  if (field.hint) caption.title = field.hint;
  const value = data[field.key];

  switch (field.kind) {
    case 'text':
    case 'date':
    case 'number': {
      const input = document.createElement('input');
      input.type = field.kind === 'number' ? 'number' : field.kind === 'date' ? 'date' : 'text';
      input.value = value === undefined || value === null ? '' : String(value);
      if (field.hint) input.placeholder = field.hint;
      input.addEventListener('input', () => {
        const v = input.value;
        setFrontMatter(field.key, field.kind === 'number' ? (v === '' ? undefined : Number(v)) : v);
      });
      wrap.append(caption, input);
      break;
    }
    case 'textarea': {
      const input = document.createElement('textarea');
      input.rows = 2;
      input.value = value === undefined || value === null ? '' : String(value);
      if (field.hint) input.placeholder = field.hint;
      input.addEventListener('input', () => setFrontMatter(field.key, input.value.replace(/\n/g, ' ')));
      wrap.append(caption, input);
      break;
    }
    case 'check-true':
    case 'check-false': {
      const input = document.createElement('input');
      input.type = 'checkbox';
      // check-true: 既定は off(pickup)。check-false: 既定は on(nav)
      const fallback = field.kind === 'check-false'; // 書いていないときの値
      // 訳文で書いていないときは、基本の言語のページの値を使う
      const inherited = inheritedValues();
      const baseValue = inherited ? (typeof inherited[field.key] === 'boolean' ? inherited[field.key] : fallback) : fallback;
      const effective = typeof value === 'boolean' ? value : value === undefined || value === null ? baseValue : fallback;
      input.checked = effective === true;
      wrap.classList.add('fm-check');
      wrap.append(input, caption);
      const note = document.createElement('span');
      note.className = 'fm-inherit';
      const baseLabel = site.languages.find((l) => l.base)?.label ?? '基本の言語';
      const showNote = (written: boolean) => (note.textContent = written ? 'この言語だけ' : `${baseLabel}のページと同じ`);
      if (inherited) {
        showNote(value !== undefined && value !== null);
        wrap.append(note);
      }
      input.addEventListener('change', () => {
        // 引き継ぐ値(訳文でなければ既定の値)と同じなら行を消し、違えば true / false を書く
        const same = input.checked === baseValue;
        setFrontMatter(field.key, same ? undefined : input.checked);
        showNote(!same);
      });
      break;
    }
    case 'tags': {
      const tags = (Array.isArray(value) ? value : value === undefined || value === null || value === '' ? [] : [value]).map(String);
      const known = Object.entries(section?.tags ?? {});
      const box = document.createElement('span');
      box.className = 'fm-tag-box';
      for (const [slug, label] of known) {
        const item = document.createElement('label');
        const check = document.createElement('input');
        check.type = 'checkbox';
        check.checked = tags.includes(slug);
        check.addEventListener('change', () => {
          const now = (read(current!.parts!.yaml).data.tags as unknown[] | undefined)?.map(String) ?? [];
          const next = check.checked ? [...new Set([...now, slug])] : now.filter((t) => t !== slug);
          setFrontMatter('tags', next);
        });
        item.append(check, ` ${label}`);
        box.append(item);
      }
      const others = tags.filter((t) => !known.some(([slug]) => slug === t));
      if (!known.length || others.length) {
        const input = document.createElement('input');
        input.type = 'text';
        input.placeholder = known.length ? 'そのほかのタグ(カンマ区切り)' : 'カンマ区切り(例: web, event)';
        input.value = others.join(', ');
        input.addEventListener('input', () => {
          const free = input.value.split(/[,、]/).map((s) => s.trim()).filter(Boolean);
          const checked = known.map(([slug]) => slug).filter((slug) => tags.includes(slug));
          setFrontMatter('tags', [...checked, ...free]);
        });
        box.append(input);
      }
      wrap.append(caption, box);
      break;
    }
    case 'image': {
      const select = document.createElement('select');
      const images = imagesIn(dirname(current!.path));
      const v = value === undefined || value === null ? '' : String(value);
      const options = [['', '(なし)'], ...images.map((i) => [i.ref, i.ref] as [string, string])];
      if (v !== '' && !images.some((i) => i.ref === v)) options.push([v, v]);
      for (const [val, text] of options) {
        const o = document.createElement('option');
        o.value = val;
        o.textContent = text;
        o.selected = val === v;
        select.append(o);
      }
      select.addEventListener('change', () => setFrontMatter(field.key, select.value));
      const upload = document.createElement('button');
      upload.type = 'button';
      upload.textContent = '画像を追加…';
      upload.addEventListener('click', () => pickFiles(async (files) => {
        const added = await uploadFiles(files.slice(0, 1), null);
        if (added[0]) {
          setFrontMatter(field.key, added[0].ref);
          renderForm();
        }
      }, 'image/*'));
      const box = document.createElement('span');
      box.className = 'fm-image-box';
      box.append(select, upload);
      wrap.append(caption, box);
      break;
    }
  }
  return wrap;
}

let rawTimer = 0;
els.fmRaw.addEventListener('input', () => {
  if (!current?.parts) return;
  current.parts = { ...current.parts, has: current.parts.has || els.fmRaw.value.trim() !== '', yaml: els.fmRaw.value };
  changed();
  clearTimeout(rawTimer);
  rawTimer = window.setTimeout(renderForm, 300);
});

// ---------------------------------------------------------------- 画像・ファイルの追加

function pickFiles(onPick: (files: File[]) => void, accept = ''): void {
  els.fileInput.accept = accept;
  els.fileInput.value = '';
  els.fileInput.onchange = () => {
    const files = Array.from(els.fileInput.files ?? []);
    if (files.length) onPick(files);
  };
  els.fileInput.click();
}

/**
 * ファイルを置く。保存先(ページのフォルダ・サブフォルダ・shared)と名前はダイアログで決める。
 * pos を渡すと、本文のその位置に画像(![](…))かリンクを入れる。
 * @returns 置いたファイル(ref はページから見たパス)
 */
async function uploadFiles(files: File[], pos: number | null): Promise<{ name: string; path: string; ref: string }[]> {
  if (!current || current.kind !== 'page') {
    toast('先にページを開いてください');
    return [];
  }
  const pageDir = dirname(current.path);
  const named = files.map(nameForPasted);
  const plan = await askUpload(named, destinationsFor(pageDir), pageDir, localStorage.getItem('mdweb-editor-upload-dest') ?? '');
  if (!plan) return [];
  localStorage.setItem('mdweb-editor-upload-dest', plan.value);

  const done: { name: string; path: string; ref: string; image: boolean }[] = [];
  for (const [i, original] of named.entries()) {
    try {
      toast(`「${plan.names[i]}」を追加しています…`);
      const file = original.type.startsWith('image/') ? await shrinkImage(original) : original;
      const r = await api.upload(plan.dir, file, plan.names[i], plan.mkdir);
      done.push({ ...r, ref: relativeRef(r.path), image: file.type.startsWith('image/') || /\.(jpe?g|png|gif|webp|avif|svg)$/i.test(r.name) });
    } catch (e) {
      toast(errorMessage(e), 'error');
    }
  }
  if (!done.length) return [];
  await refreshTree();
  reveal(done[0].path);
  renderTree();
  renderForm(); // サムネイルの選択肢に、追加した画像を出す
  if (pos !== null) {
    const text = done.map((f) => (f.image ? `![](${f.ref})` : `[${f.name}](${f.ref})`)).join('\n');
    editor.insertBlock(text, pos);
  }
  toast(done.length === 1 ? `「${done[0].name}」を追加しました` : `${done.length} 個のファイルを追加しました`);
  return done;
}

// ---------------------------------------------------------------- ツールバー

function toolbarButton(label: string, title: string, run: () => void): HTMLButtonElement {
  const b = document.createElement('button');
  b.type = 'button';
  b.textContent = label;
  b.title = title;
  b.addEventListener('click', run);
  return b;
}

function buildToolbar(): void {
  const directiveMenu = document.createElement('select');
  directiveMenu.title = '記法ブロックを挿入';
  const first = document.createElement('option');
  first.textContent = '記法を挿入…';
  first.value = '';
  directiveMenu.append(first);
  for (const d of DIRECTIVES) {
    const o = document.createElement('option');
    o.value = d.name;
    o.textContent = `${d.label}(${d.name})`;
    directiveMenu.append(o);
  }
  directiveMenu.addEventListener('change', () => {
    const d = DIRECTIVES.find((x) => x.name === directiveMenu.value);
    directiveMenu.value = '';
    if (d) editor.insertSnippet(d.template);
  });

  els.toolbar.replaceChildren(
    toolbarButton('見出し', '大見出し(## )', () => editor.linePrefix('## ')),
    toolbarButton('小見出し', '小見出し(### )', () => editor.linePrefix('### ')),
    toolbarButton('太字', '太字(**…**)', () => editor.wrap('**', '**', '太字')),
    toolbarButton('リンク', 'リンク([文字](URL))', () => editor.wrap('[', '](https://)', 'リンクの文字')),
    toolbarButton('箇条書き', '箇条書き(- )', () => editor.linePrefix('- ')),
    toolbarButton('引用', '引用(> )', () => editor.linePrefix('> ')),
    toolbarButton('画像・ファイル…', 'ページのフォルダに置いて、本文に入れる(ドラッグ&ドロップや貼り付けでも追加できます)', () =>
      pickFiles((files) => void uploadFiles(files, editor.view.state.selection.main.head)),
    ),
    directiveMenu,
  );
}

// ---------------------------------------------------------------- 右: プレビュー

let previewTimer = 0;
let previewSeq = 0;
let lastPreviewScroll = 0;

function schedulePreview(): void {
  if (!current || current.kind !== 'page') return;
  clearTimeout(previewTimer);
  previewTimer = window.setTimeout(() => void runPreview(), 350);
}

function showPreviewNote(message: string): void {
  els.previewNote.textContent = message;
  els.previewNote.hidden = false;
  els.preview.hidden = true;
}

async function runPreview(): Promise<void> {
  if (!current || current.kind !== 'page') return;
  const seq = ++previewSeq;
  const path = current.path;
  try {
    const html = await api.preview(path, fullSource());
    if (seq !== previewSeq || current?.path !== path) return;
    const doc = els.preview.contentDocument;
    if (doc?.scrollingElement) lastPreviewScroll = doc.scrollingElement.scrollTop;
    els.previewNote.hidden = true;
    els.preview.hidden = false;
    els.preview.srcdoc = html;
  } catch (e) {
    if (seq === previewSeq) showPreviewNote(`プレビューできませんでした: ${errorMessage(e)}`);
  }
}

els.preview.addEventListener('load', () => {
  const doc = els.preview.contentDocument;
  if (!doc?.scrollingElement) return;
  if (els.sync.checked) scrollPreview(editor.scrollRatio());
  else doc.scrollingElement.scrollTop = lastPreviewScroll;
});

function scrollPreview(ratio: number): void {
  const s = els.preview.contentDocument?.scrollingElement;
  if (!s) return;
  s.scrollTop = ratio * (s.scrollHeight - s.clientHeight);
}

function applyPreviewWidth(): void {
  const width = els.previewWidth.value;
  els.previewFrame.dataset.width = width;
  els.preview.style.width = width === 'full' ? '100%' : `${width}px`;
  localStorage.setItem('mdweb-editor-preview-width', width);
}

// ---------------------------------------------------------------- 新しいページ

function openNewPageDialog(): void {
  const form = els.dialogForm;
  const select = form.elements.namedItem('dir') as HTMLSelectElement;
  select.replaceChildren();
  const currentSection = current ? sectionOf(current.path)?.dir : undefined;
  for (const s of site.sections) {
    const o = document.createElement('option');
    o.value = s.dir;
    o.textContent = `${s.title}(${s.dir}/)${s.type === 'posts' ? ' ・記事' : ''}`;
    o.selected = s.dir === currentSection;
    select.append(o);
  }
  const top = document.createElement('option');
  top.value = '';
  top.textContent = '(サイトの直下)';
  select.append(top);
  (form.elements.namedItem('title') as HTMLInputElement).value = '';
  (form.elements.namedItem('name') as HTMLInputElement).value = '';
  (form.elements.namedItem('draft') as HTMLInputElement).checked = false;
  $('new-page-error').textContent = '';
  els.dialog.showModal();
}

els.dialogForm.addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = els.dialogForm;
  const value = (name: string) => (form.elements.namedItem(name) as HTMLInputElement).value;
  if (isDirty() && !confirm(`「${current!.path}」に保存していない変更があります。破棄して新しいページを開きますか？`)) return;
  try {
    const r = await api.createPage(value('dir'), value('title'), value('name'), (form.elements.namedItem('draft') as HTMLInputElement).checked);
    els.dialog.close();
    await refreshTree();
    if (current) current.saved = fullSource(); // 破棄を確認済み
    await openFile(r.path, true);
    toast(`「${r.path}」を作りました`);
  } catch (e) {
    $('new-page-error').textContent = errorMessage(e);
  }
});
$('new-page-cancel').addEventListener('click', () => els.dialog.close());

// ---------------------------------------------------------------- 訳文(多言語のサイト)

/** 開いているページの各言語版 */
let translation: TranslationStatus | null = null;

async function renderLangBar(): Promise<void> {
  const path = current?.path;
  if (!path || current?.kind !== 'page' || site.languages.length === 0) {
    translation = null;
    els.langBar.hidden = true;
    return;
  }
  let status: TranslationStatus;
  try {
    status = await api.translations(path);
  } catch {
    els.langBar.hidden = true;
    return;
  }
  if (current?.path !== path) return; // 待つあいだにほかのファイルを開いた
  translation = status;
  if (status.inherited) renderForm(); // 引き継ぐ値を入力欄に出す
  const buttons = status.languages.map((l) => {
    const b = document.createElement('button');
    b.type = 'button';
    if (l.code === status.lang) {
      b.className = 'current';
      b.textContent = l.code.toUpperCase();
      b.title = `${l.label}(このページ)`;
    } else if (l.exists) {
      b.textContent = l.code.toUpperCase();
      b.title = `${l.label}: ${l.path} を開く`;
      b.addEventListener('click', () => void openFile(l.path));
    } else {
      b.className = 'missing';
      b.textContent = `＋ ${l.code.toUpperCase()}`;
      b.title = `${l.label} の訳文を作る(${l.path})`;
      b.addEventListener('click', () => openTranslateDialog(l.code));
    }
    return b;
  });
  // 訳文を開いているときは、基本の言語のページから下訳し直せる(LLM が 2 つ以上あれば、どれで訳すかを選べる)
  const extra: HTMLElement[] = [];
  const base = status.languages.find((l) => l.base);
  if (site.translators.length && base?.exists && status.lang !== base.code) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'retranslate';
    b.textContent = '↻ 下訳';
    const updateTitle = () => {
      b.title = `${base.label}のページ(${base.path})を ${translatorById(selectedProvider())?.name ?? ''} で訳し直して、本文を置き換えます(保存はしません)`;
    };
    b.addEventListener('click', () => void retranslate());
    extra.push(b);
    if (site.translators.length > 1) {
      const select = document.createElement('select');
      select.className = 'retranslate-provider';
      select.setAttribute('aria-label', '下訳に使う LLM');
      fillProviders(select);
      select.addEventListener('change', () => {
        rememberProvider(select.value);
        updateTitle();
      });
      extra.push(select);
    }
    updateTitle();
  }
  els.langBar.replaceChildren(...buttons, ...extra);
  els.langBar.hidden = false;
}

function openTranslateDialog(lang?: string): void {
  if (!current || !translation) return;
  const form = els.translateForm;
  const status = translation;
  const from = status.languages.find((l) => l.code === status.lang);
  const select = form.elements.namedItem('lang') as HTMLSelectElement;
  select.replaceChildren(
    ...status.languages
      .filter((l) => !l.exists)
      .map((l) => {
        const o = document.createElement('option');
        o.value = l.code;
        o.textContent = `${l.label}(${l.code})`;
        o.selected = l.code === lang;
        return o;
      }),
  );
  // 下訳: API キーが設定されている LLM だけを選べる。1 つもなければ選択肢ごと隠す
  const llm = $('translate-llm');
  const llmInput = llm.querySelector('input')!;
  const providerSelect = form.elements.namedItem('provider') as HTMLSelectElement;
  const hasLlm = site.translators.length > 0;
  llm.hidden = !hasLlm;
  llmInput.disabled = !hasLlm;
  fillProviders(providerSelect);
  providerSelect.onchange = () => {
    llmInput.checked = true;
  };
  // 以前の版で保存した 'gemini' は、LLM の下訳として扱う
  let mode = localStorage.getItem('mdweb-editor-translate-mode') ?? (hasLlm ? 'llm' : 'copy');
  if (mode === 'gemini') mode = 'llm';
  if (mode === 'llm' && !hasLlm) mode = 'copy';
  for (const input of form.querySelectorAll<HTMLInputElement>('input[name=mode]')) {
    input.checked = input.value === mode;
  }
  $('translate-source').textContent = `元のページ: ${current.path}(${from?.label ?? status.lang})`;
  const updateTarget = () => {
    const target = status.languages.find((l) => l.code === select.value);
    $('translate-target').textContent = target ? `作るファイル: ${target.path}` : '';
  };
  select.onchange = updateTarget;
  updateTarget();
  $('translate-error').textContent = '';
  setTranslateBusy(false);
  els.translateDialog.showModal();
}

function setTranslateBusy(busy: boolean): void {
  const submit = $<HTMLButtonElement>('translate-submit');
  submit.disabled = busy;
  submit.textContent = busy ? '訳しています…' : '作る';
  for (const el of els.translateForm.querySelectorAll<HTMLInputElement | HTMLSelectElement>('select, input')) el.disabled = busy || (el.closest('#translate-llm') !== null && !site.translators.length);
}

els.translateForm.addEventListener('submit', async (event) => {
  event.preventDefault();
  if (!current || !translation) return;
  const form = els.translateForm;
  const lang = (form.elements.namedItem('lang') as HTMLSelectElement).value;
  const mode = (form.querySelector('input[name=mode]:checked') as HTMLInputElement | null)?.value ?? 'copy';
  const provider = (form.elements.namedItem('provider') as HTMLSelectElement).value;
  if (!lang) return;
  localStorage.setItem('mdweb-editor-translate-mode', mode);
  if (mode === 'llm') rememberProvider(provider);
  const sourcePath = current.path;
  // 原文の保存していない変更も、写す・訳す対象にする(先に保存する)
  if (isDirty()) {
    if (!confirm(`「${sourcePath}」に保存していない変更があります。保存してから訳文を作りますか？`)) return;
    await save();
    if (isDirty()) return;
  }
  setTranslateBusy(true);
  $('translate-error').textContent = '';
  try {
    // 下訳は先に作る(失敗したらファイルを作らない)
    const translated = mode === 'llm' && provider ? await api.translate(sourcePath, lang, provider) : null;
    const r = await api.createTranslation(sourcePath, lang, mode === 'copy');
    els.translateDialog.close();
    await refreshTree();
    await openFile(r.path, true);
    if (translated && current?.path === r.path) {
      replaceSource(translated.source);
      toast(`「${r.path}」を作り、${translated.name} の下訳を入れました。読んで直してから保存してください`);
      if (translated.warnings.length) setTimeout(() => toast(translated.warnings.join(' '), 'error'), 2600);
    } else {
      toast(`「${r.path}」を作りました`);
    }
  } catch (e) {
    $('translate-error').textContent = errorMessage(e);
  } finally {
    setTranslateBusy(false);
  }
});
$('translate-cancel').addEventListener('click', () => els.translateDialog.close());
els.translateDialog.addEventListener('cancel', (e) => {
  if ($<HTMLButtonElement>('translate-submit').disabled) e.preventDefault(); // 訳しているあいだは閉じない
});

const PROVIDER_KEY = 'mdweb-editor-translate-provider';

/** 前回選んだ LLM(今は使えなければ、一覧の最初のもの)。 */
function selectedProvider(): string {
  let saved: string | null = null;
  try {
    saved = localStorage.getItem(PROVIDER_KEY);
  } catch {
    // 保存できない環境では、毎回一覧の最初のものにする
  }
  return translatorById(saved ?? '')?.id ?? site.translators[0]?.id ?? '';
}

function rememberProvider(id: string): void {
  try {
    localStorage.setItem(PROVIDER_KEY, id);
  } catch {
    // 覚えられなくても訳すことはできる
  }
}

function translatorById(id: string): Translator | undefined {
  return site.translators.find((t) => t.id === id);
}

/** LLM の選択肢を入れ、前回選んだものを選んでおく。 */
function fillProviders(select: HTMLSelectElement): void {
  const selected = selectedProvider();
  select.replaceChildren(
    ...site.translators.map((t) => {
      const o = document.createElement('option');
      o.value = t.id;
      o.textContent = `${t.name}(${t.model})`;
      o.selected = t.id === selected;
      return o;
    }),
  );
}

/** 開いている訳文を、基本の言語のページから下訳し直す(保存はしない)。 */
async function retranslate(): Promise<void> {
  const translator = translatorById(selectedProvider());
  if (!current || !translation || !translator) return;
  const status = translation;
  const base = status.languages.find((l) => l.base);
  if (!base?.exists) return;
  if (!confirm(`${base.label}のページ(${base.path})を ${translator.name}(${translator.model})で訳し直して、このページの本文と title などを置き換えます。\n置き換えたあと、保存するまではファイルは変わりません。よろしいですか？`)) return;
  const path = current.path;
  els.langBar.querySelectorAll<HTMLButtonElement | HTMLSelectElement>('button, select').forEach((b) => (b.disabled = true));
  toast(`${translator.name} で訳しています…`);
  try {
    const r = await api.translate(base.path, status.lang, translator.id);
    if (current?.path !== path) return;
    replaceSource(r.source);
    toast(r.warnings.length ? r.warnings.join(' ') : '下訳を入れました。読んで直してから保存してください', r.warnings.length ? 'error' : 'info');
  } catch (e) {
    toast(errorMessage(e), 'error');
  } finally {
    els.langBar.querySelectorAll<HTMLButtonElement | HTMLSelectElement>('button, select').forEach((b) => (b.disabled = false));
  }
}

/** ページの中身(front matter と本文)を置き換える。保存はしない(未保存の状態になる)。 */
function replaceSource(source: string): void {
  if (!current || current.kind !== 'page') return;
  const parts = split(source);
  current.parts = parts;
  els.fmRaw.value = parts.yaml;
  renderForm();
  editor.replace(parts.body);
  changed();
}

// ---------------------------------------------------------------- サイトの切り替え

async function renderSiteSelect(): Promise<void> {
  const list = await api.sites().catch(() => null);
  const choices = list?.sites ?? [{ dir: site.contentDir, name: '', title: site.title }];
  els.siteSelect.replaceChildren(
    ...choices.map((c) => {
      const o = document.createElement('option');
      o.value = c.dir;
      o.textContent = c.name && c.name !== c.title ? `${c.title}(${c.name})` : c.title;
      o.title = c.dir;
      o.selected = c.dir === site.contentDir;
      return o;
    }),
  );
  els.siteSelect.disabled = !list?.canSwitch || choices.length < 2;
}

async function switchSite(dir: string): Promise<void> {
  if (dir === site.contentDir) return;
  if (isDirty() && !confirm(`「${current!.path}」に保存していない変更があります。破棄してサイトを切り替えますか？`)) {
    els.siteSelect.value = site.contentDir;
    return;
  }
  try {
    await api.selectSite(dir);
    leaving = true;
    location.reload(); // 一覧・プレビュー・サイトの表示を、選んだサイトで作り直す
  } catch (e) {
    els.siteSelect.value = site.contentDir;
    toast(errorMessage(e), 'error');
  }
}

// ---------------------------------------------------------------- サーバーへ送る

/** 調べた結果(送り先ごと)。送る前に、この一覧を見せる */
let deployCheck: { target: number; count: number } | null = null;

function deployTargetSelect(): HTMLSelectElement {
  return els.deployForm.elements.namedItem('target') as HTMLSelectElement;
}

async function openDeployDialog(): Promise<void> {
  if (!site.deployTargets.length) return;
  // 保存していない変更は送られないので、先に保存する
  if (isDirty()) {
    if (!confirm(`「${current!.path}」に保存していない変更があります。保存してからサーバーへ送るファイルを調べますか？`)) return;
    await save();
    if (isDirty()) return;
  }
  const select = deployTargetSelect();
  const key = `mdweb-editor-deploy-target:${site.contentDir}`;
  let last: string | null = null;
  try {
    last = localStorage.getItem(key);
  } catch {
    // 覚えられない環境では最初の送り先にする
  }
  select.replaceChildren(
    ...site.deployTargets.map((t) => {
      const o = document.createElement('option');
      o.value = String(t.id);
      o.textContent = t.name;
      o.selected = String(t.id) === last;
      return o;
    }),
  );
  $('deploy-target-label').hidden = site.deployTargets.length < 2;
  select.onchange = () => {
    try {
      localStorage.setItem(key, select.value);
    } catch {
      // 覚えられなくても送れる
    }
    void checkDeploy();
  };
  els.deployDialog.showModal();
  await checkDeploy();
}

function setDeployBusy(busy: boolean, label?: string): void {
  const submit = $<HTMLButtonElement>('deploy-submit');
  submit.disabled = busy || !deployCheck?.count;
  submit.textContent = label ?? '送る';
  deployTargetSelect().disabled = busy;
}

/** 送るファイルを調べて、一覧に出す(まだ送らない)。 */
async function checkDeploy(): Promise<void> {
  const target = Number(deployTargetSelect().value);
  const info = site.deployTargets.find((t) => t.id === target);
  deployCheck = null;
  $('deploy-dest').textContent = info ? `送り先: ${info.dest}` : '';
  $('deploy-summary').textContent = 'サーバーと比べています…';
  $('deploy-list').replaceChildren();
  $('deploy-note').textContent = '';
  $('deploy-error').textContent = '';
  setDeployBusy(true, '送る');
  try {
    const r = await api.deploy(target, true);
    if (Number(deployTargetSelect().value) !== target) return; // 調べているあいだに送り先を変えた
    deployCheck = { target, count: r.files.length };
    const added = r.files.filter((f) => f.status === 'new').length;
    $('deploy-summary').textContent = r.files.length
      ? `送るファイル: ${r.files.length} 件(新しい ${added} 件・変わった ${r.files.length - added} 件)`
      : '送るファイルはありません(サーバーと同じです)';
    $('deploy-list').replaceChildren(
      ...r.files.map((f) => {
        const li = document.createElement('li');
        const badge = document.createElement('span');
        badge.className = `deploy-badge ${f.status}`;
        badge.textContent = f.status === 'new' ? '新' : '変';
        li.append(badge, document.createTextNode(f.path));
        return li;
      }),
    );
    if (r.notSent.length) $('deploy-note').textContent = `${r.notSent.join('・')} は送りません(サーバー用の設定と違うことが多いため。送るときは _site.yml の editor.deploy に site_yml: true と書きます)`;
  } catch (e) {
    $('deploy-summary').textContent = '';
    $('deploy-error').textContent = errorMessage(e);
  } finally {
    setDeployBusy(false);
  }
}

els.deployForm.addEventListener('submit', async (event) => {
  event.preventDefault();
  if (!deployCheck?.count) return;
  const target = deployCheck.target;
  setDeployBusy(true, '送っています…');
  $('deploy-error').textContent = '';
  try {
    const r = await api.deploy(target, false);
    els.deployDialog.close();
    toast(r.files.length ? `${r.files.length} 件を「${r.target.name}」に送りました` : '送るファイルはありませんでした');
  } catch (e) {
    $('deploy-error').textContent = errorMessage(e);
  } finally {
    setDeployBusy(false);
  }
});
$('deploy-cancel').addEventListener('click', () => els.deployDialog.close());
els.deployDialog.addEventListener('cancel', (e) => {
  if ($<HTMLButtonElement>('deploy-submit').textContent === '送っています…') e.preventDefault(); // 送っているあいだは閉じない
});

// ---------------------------------------------------------------- 起動

async function start(): Promise<void> {
  buildToolbar();
  els.previewWidth.value = localStorage.getItem('mdweb-editor-preview-width') ?? 'full';
  applyPreviewWidth();
  els.previewWidth.addEventListener('change', applyPreviewWidth);
  els.sync.checked = localStorage.getItem('mdweb-editor-sync') !== '0';
  els.sync.addEventListener('change', () => {
    localStorage.setItem('mdweb-editor-sync', els.sync.checked ? '1' : '0');
    if (els.sync.checked) scrollPreview(editor.scrollRatio());
  });
  els.save.addEventListener('click', () => void save());
  els.draft.addEventListener('click', () => void toggleDraft());
  els.newPage.addEventListener('click', openNewPageDialog);
  els.deploy.addEventListener('click', () => void openDeployDialog());
  document.addEventListener('keydown', (e) => {
    if ((e.metaKey || e.ctrlKey) && e.key === 's') {
      e.preventDefault();
      void save();
    }
  });
  window.addEventListener('beforeunload', (e) => {
    if (isDirty() && !leaving) e.preventDefault();
  });
  els.siteSelect.addEventListener('change', () => void switchSite(els.siteSelect.value));
  window.addEventListener('focus', () => void checkExternalChanges());

  try {
    site = await api.site();
  } catch (e) {
    els.empty.textContent = errorMessage(e);
    return;
  }
  for (const p of JSON.parse(localStorage.getItem(`mdweb-editor-expanded:${site.contentDir}`) ?? '[]') as string[]) expanded.add(p);
  await renderSiteSelect();
  els.deploy.hidden = !site.deployTargets.length;
  els.siteDir.textContent = site.contentDir;
  els.siteDir.title = site.contentDir;
  await refreshTree();
  updateStatus();

  const last = localStorage.getItem(`mdweb-editor-last:${site.contentDir}`);
  const first = last && findNode(tree, last) ? last : findNode(tree, 'index.md') ? 'index.md' : null;
  if (first) await openFile(first);
}

void start();
