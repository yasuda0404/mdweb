// エディターの API(editor/src/Api.php)の呼び出し。

export interface Section {
  dir: string;
  title: string;
  type: 'pages' | 'posts';
  tags: Record<string, string>;
}

export interface SiteInfo {
  title: string;
  contentDir: string;
  version: string;
  languages: { code: string; label: string; base: boolean }[];
  /** 下訳に使える LLM。API キーが環境変数に設定されているものだけ(なければ空) */
  translators: Translator[];
  /** サーバーへ送る先(_site.yml の editor.deploy)。なければ空 */
  deployTargets: DeployTarget[];
  sections: Section[];
}

export interface DeployTarget {
  id: number;
  name: string;
  /** host:path(画面に出す送り先) */
  dest: string;
  /** _site.yml も送るか */
  siteYml: boolean;
}

export interface DeployResult {
  files: { path: string; status: 'new' | 'changed' }[];
  /** 手元にあるが送らない設定ファイル(_site.yml など) */
  notSent: string[];
  target: { id: number; name: string; dest: string };
}

export interface Translator {
  /** gemini・openai・claude */
  id: string;
  name: string;
  model: string;
}

export interface LanguageVersion {
  code: string;
  label: string;
  base: boolean;
  /** その言語のファイル(なければ作るときの名前) */
  path: string;
  exists: boolean;
}

export interface TranslationStatus {
  path: string;
  lang: string;
  languages: LanguageVersion[];
  /** 訳文のとき、基本の言語のページから引き継ぐ値(date・tags・pickup など。基本の言語のページに書いてあるもの)。それ以外は null */
  inherited: Record<string, unknown> | null;
}

export interface Translated {
  path: string;
  exists: boolean;
  source: string;
  warnings: string[];
  provider: string;
  name: string;
  model: string;
}

export interface SiteChoice {
  dir: string;
  name: string;
  title: string;
}

export interface SiteList {
  current: string;
  canSwitch: boolean;
  sites: SiteChoice[];
}

export interface DirNode {
  type: 'dir';
  name: string;
  path: string;
  index: string | null;
  draft: boolean;
  children: TreeNode[];
}

export interface FileNode {
  type: 'file';
  name: string;
  path: string;
  kind: 'page' | 'text' | 'image' | 'file';
  draft: boolean;
  size: number;
}

export type TreeNode = DirNode | FileNode;

export interface FileData {
  path: string;
  source: string;
  mtime: number;
}

export class ApiError extends Error {
  constructor(message: string, readonly status: number) {
    super(message);
  }
}

async function call<T>(method: 'GET' | 'POST', endpoint: string, body?: unknown): Promise<T> {
  const headers: Record<string, string> = { 'X-Mdweb-Editor': '1' };
  let payload: BodyInit | undefined;
  if (body instanceof FormData) {
    payload = body;
  } else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let res: Response;
  try {
    res = await fetch(`/_edit/api/${endpoint}`, { method, headers, body: payload });
  } catch {
    throw new ApiError('エディターのサーバーにつながりません。mise run edit が動いているか確かめてください', 0);
  }
  const data = (await res.json().catch(() => ({ error: `サーバーのエラー(${res.status})` }))) as T & { error?: string };
  if (!res.ok) throw new ApiError(data.error ?? `エラー(${res.status})`, res.status);
  return data;
}

export const api = {
  site: () => call<SiteInfo>('GET', 'site'),
  tree: () => call<{ tree: TreeNode[] }>('GET', 'tree').then((r) => r.tree),
  read: (path: string) => call<FileData>('GET', `file?path=${encodeURIComponent(path)}`),
  save: (path: string, source: string, mtime: number | null) => call<{ mtime: number }>('POST', 'file', { path, source, mtime }),
  preview: (path: string, source: string) => call<{ html: string }>('POST', 'preview', { path, source }).then((r) => r.html),
  createPage: (dir: string, title: string, name: string, draft: boolean) =>
    call<{ path: string; url: string }>('POST', 'page', { dir, title, name, draft }),
  /** name: 付ける名前(拡張子は元のファイルのもの)。mkdir: フォルダがなければ作る */
  upload: (dir: string, file: File, name?: string, mkdir = false) => {
    const form = new FormData();
    form.append('dir', dir);
    form.append('file', file, file.name);
    if (name !== undefined) form.append('name', name);
    if (mkdir) form.append('mkdir', '1');
    return call<{ path: string; name: string }>('POST', 'upload', form);
  },
  rename: (from: string, to: string) => call<{ path: string }>('POST', 'rename', { from, to }),
  sites: () => call<SiteList>('GET', 'sites'),
  selectSite: (dir: string) => call<{ dir: string }>('POST', 'sites', { dir }),
  translations: (path: string) => call<TranslationStatus>('GET', `translations?path=${encodeURIComponent(path)}`),
  createTranslation: (path: string, lang: string, copyBody: boolean) =>
    call<{ path: string; source: string }>('POST', 'translation', { path, lang, copyBody }),
  /** 下訳(保存はしない)。source を渡すと、保存していない本文を訳す */
  translate: (path: string, lang: string, provider: string, source?: string) =>
    call<Translated>('POST', 'translate', { path, lang, provider, source }),
  /** サーバーへ送る。dryRun なら送るファイルを調べるだけ */
  deploy: (target: number, dryRun: boolean) => call<DeployResult>('POST', 'deploy', { target, dryRun }),
  toggleDraft: (path: string) => call<{ path: string; draft: boolean }>('POST', 'draft', { path }),
};
