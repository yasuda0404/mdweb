// 画像・ファイルを追加するときのダイアログ: 保存先(ページのフォルダ・その中のサブフォルダ・新しいサブフォルダ・shared)と、
// ファイルごとの名前を決める。

/** 保存先の候補 */
export interface Destination {
  /** 選択肢の値(ページのフォルダからの相対パス。"" はページのフォルダ、"/shared" のように / で始まるものはサイトからのパス) */
  value: string;
  label: string;
  /** 公開フォルダからの相対パス */
  dir: string;
  /** そのフォルダにあるファイルの名前(同じ名前の確認に使う) */
  files: string[];
}

export interface UploadPlan {
  dir: string;
  /** フォルダを作る */
  mkdir: boolean;
  /** 選んだ保存先(次に開いたとき最初に選ぶ) */
  value: string;
  /** ファイルごとの名前(拡張子なし) */
  names: string[];
}

export const NEW_FOLDER = '\u0000new';

const $ = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T;

/** サーバー(Workspace::safeFileName)と同じ置き換え。 */
export function safeStem(stem: string): string {
  return stem.normalize('NFC').replace(/[^\p{L}\p{N}_-]+/gu, '-').replace(/^[-_]+|[-_]+$/g, '') || 'file';
}

function splitName(name: string): [string, string] {
  const m = /^(.*?)(\.[^.]+)?$/.exec(name)!;
  return [m[1] || name, (m[2] ?? '').toLowerCase().replace('.jpeg', '.jpg')];
}

function formatSize(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/**
 * ダイアログを開く。やめたら null。
 * @param dest 最初に選ぶ保存先(候補になければページのフォルダ)
 */
export function askUpload(files: File[], destinations: Destination[], pageDir: string, dest: string): Promise<UploadPlan | null> {
  const dialog = $<HTMLDialogElement>('upload-dialog');
  const form = $<HTMLFormElement>('upload-form');
  const select = form.elements.namedItem('dest') as HTMLSelectElement;
  const newDir = form.elements.namedItem('newdir') as HTMLInputElement;
  const newDirLabel = $('upload-newdir-label');
  const list = $('upload-files');
  const error = $('upload-error');
  const urls: string[] = [];

  select.replaceChildren(
    ...destinations.map((d) => new Option(d.label, d.value, false, d.value === dest)),
    new Option('＋ 新しいサブフォルダ…', NEW_FOLDER),
  );
  if (!destinations.some((d) => d.value === dest)) select.value = '';
  newDir.value = '';
  error.textContent = '';
  $('upload-title').textContent = files.length === 1 ? '画像・ファイルを追加' : `${files.length} 個の画像・ファイルを追加`;

  // ファイルごとの行: 見本・名前の入力欄・拡張子・大きさ・最終的な名前
  const rows = files.map((file) => {
    const [stem, ext] = splitName(file.name);
    const row = document.createElement('div');
    row.className = 'upload-row';
    const thumb = document.createElement('div');
    thumb.className = 'upload-thumb';
    if (file.type.startsWith('image/')) {
      const img = document.createElement('img');
      const url = URL.createObjectURL(file);
      urls.push(url);
      img.src = url;
      img.alt = '';
      thumb.append(img);
    } else {
      thumb.textContent = ext.replace('.', '').toUpperCase() || 'FILE';
    }
    const input = document.createElement('input');
    input.type = 'text';
    input.value = safeStem(stem);
    input.required = true;
    input.setAttribute('aria-label', `${file.name} の名前`);
    const extLabel = document.createElement('span');
    extLabel.className = 'upload-ext';
    extLabel.textContent = ext;
    const note = document.createElement('div');
    note.className = 'upload-note';
    const name = document.createElement('div');
    name.className = 'upload-name';
    name.append(input, extLabel);
    const body = document.createElement('div');
    body.className = 'upload-body';
    body.append(name, note);
    row.append(thumb, body);
    return { file, input, note, ext, row };
  });
  list.replaceChildren(...rows.map((r) => r.row));

  /** 名前の確認(置き換え後の名前・同じ名前があるか・ほかの行と重なるか)を表示する。 */
  const refresh = () => {
    const isNew = select.value === NEW_FOLDER;
    newDirLabel.hidden = !isNew;
    const existing = isNew ? [] : destinations.find((d) => d.value === select.value)?.files ?? [];
    const taken = new Set(existing.map((n) => n.toLowerCase()));
    for (const r of rows) {
      const final = safeStem(r.input.value.trim()) + r.ext;
      const notes = [r.file.name !== final ? `元の名前: ${r.file.name || '(貼り付け)'}` : '', formatSize(r.file.size)];
      if (r.input.value.trim() !== '' && safeStem(r.input.value.trim()) !== r.input.value.trim()) notes.push(`「${final}」として置きます`);
      if (taken.has(final.toLowerCase())) notes.push('同じ名前があるので、末尾に -2 などを付けます');
      taken.add(final.toLowerCase());
      r.note.textContent = notes.filter(Boolean).join('・');
    }
  };
  for (const r of rows) r.input.addEventListener('input', refresh);
  select.onchange = () => {
    refresh();
    if (select.value === NEW_FOLDER) newDir.focus();
  };
  refresh();

  return new Promise((resolve) => {
    let result: UploadPlan | null = null;
    form.onsubmit = (event) => {
      event.preventDefault();
      let dir: string;
      let mkdir = false;
      let value = select.value;
      if (value === NEW_FOLDER) {
        const name = newDir.value.trim();
        if (!/^[\p{L}\p{N}_][\p{L}\p{N}._-]*$/u.test(name)) {
          error.textContent = 'サブフォルダの名前は、文字・数字・-・_ で書いてください(先頭に . は使えません。例: images)';
          newDir.focus();
          return;
        }
        dir = pageDir === '' ? name : `${pageDir}/${name}`;
        value = name;
        mkdir = true;
      } else {
        dir = destinations.find((d) => d.value === value)?.dir ?? pageDir;
      }
      if (rows.some((r) => r.input.value.trim() === '')) {
        error.textContent = '名前を入れてください';
        return;
      }
      result = { dir, mkdir, value, names: rows.map((r) => r.input.value.trim()) };
      dialog.close();
    };
    $('upload-cancel').onclick = () => dialog.close();
    dialog.addEventListener(
      'close',
      () => {
        urls.forEach((u) => URL.revokeObjectURL(u));
        resolve(result);
      },
      { once: true },
    );
    dialog.showModal();
    rows[0]?.input.select();
  });
}
