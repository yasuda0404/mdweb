// front matter(先頭の --- で囲んだ YAML)の分割・結合と、1 項目だけの書き換え。
// フォームから項目を変えても、ほかの行やコメント(# 一覧に出す画像 など)はそのまま残す。

import { parse as parseYaml } from 'yaml';

export interface Parts {
  /** front matter があったか(なければ、項目を足したときに作る) */
  has: boolean;
  /** --- と --- の間 */
  yaml: string;
  /** 閉じの --- の行の後ろ */
  body: string;
}

// エンジン(FrontMatter.php)と同じ判定
const FRONT = /^﻿?---\r?\n([\s\S]*?)\r?\n---[ \t]*(?:\r?\n|$)/;

export function split(source: string): Parts {
  const m = FRONT.exec(source);
  if (!m) return { has: false, yaml: '', body: source };
  return { has: true, yaml: m[1].replace(/\r\n/g, '\n'), body: source.slice(m[0].length) };
}

export function join(parts: Parts): string {
  if (!parts.has && parts.yaml.trim() === '') return parts.body;
  return `---\n${parts.yaml.replace(/\n+$/, '')}\n---\n${parts.body}`;
}

/** YAML を読む。書き間違いがあれば error に理由。 */
export function read(yaml: string): { data: Record<string, unknown>; error: string | null } {
  try {
    const data = parseYaml(yaml) as unknown;
    if (data === null || data === undefined) return { data: {}, error: null };
    if (typeof data !== 'object' || Array.isArray(data)) return { data: {}, error: 'front matter は「項目: 値」の形で書いてください' };
    return { data: data as Record<string, unknown>, error: null };
  } catch (e) {
    return { data: {}, error: e instanceof Error ? e.message.split('\n')[0] : String(e) };
  }
}

/** 値の後ろのコメント(  # …)の位置。引用符の中の # はコメントではない。 */
function commentStart(line: string, valueFrom: number): number {
  let i = valueFrom;
  while (i < line.length && line[i] === ' ') i++;
  const q = line[i];
  if (q === '"' || q === "'") {
    for (i++; i < line.length; i++) {
      if (q === '"' && line[i] === '\\') { i++; continue; }
      if (line[i] === q) {
        if (q === "'" && line[i + 1] === "'") { i++; continue; }
        break;
      }
    }
  }
  const rest = line.slice(i);
  const m = /\s#/.exec(rest);
  return m ? i + m.index + 1 : -1;
}

/** 文字列を YAML の値として書く。そのままで同じ値に読めるなら引用符を付けない。 */
function scalar(value: string, inFlow = false): string {
  if (value !== '' && !/^\s|\s$/.test(value) && !(inFlow && /[,[\]{}]/.test(value))) {
    try {
      const back = parseYaml(`v: ${value}`) as { v: unknown } | null;
      const date = /^\d{4}-\d{2}-\d{2}$/.test(value);
      if (back && (back.v === value || date) && !value.includes('#')) return value;
    } catch {
      // 引用符を付ける
    }
  }
  return JSON.stringify(value);
}

export function format(value: unknown): string {
  if (typeof value === 'boolean' || typeof value === 'number') return String(value);
  if (Array.isArray(value)) return `[${value.map((v) => scalar(String(v), true)).join(', ')}]`;
  return scalar(String(value));
}

/**
 * 1 項目を書き換える。value が undefined・null・'' なら、その項目の行を消す。
 * 書いてある行(コメントにした行 "# thumbnail: …" も)があればその場所で置き換え、行末のコメントを残す。
 * なければ末尾に足す。
 */
export function setField(yaml: string, key: string, value: unknown): string {
  const lines = yaml === '' ? [] : yaml.split('\n');
  const keyRe = new RegExp(`^${key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\s*:`);
  const remove = value === undefined || value === null || value === '';

  let index = lines.findIndex((l) => keyRe.test(l));
  let commented = false;
  if (index < 0) {
    index = lines.findIndex((l) => keyRe.test(l.replace(/^#\s*/, '')) && l.startsWith('#'));
    commented = index >= 0;
  }

  if (index < 0) {
    if (remove) return yaml;
    return [...lines.filter((l, i) => !(i === lines.length - 1 && l === '')), `${key}: ${format(value)}`].join('\n');
  }

  // 書いてある行に続く、字下げした行・"- " の行(ブロック形式のリストなど)もその項目の中身
  let end = index + 1;
  if (!commented) {
    while (end < lines.length && /^(\s+\S|-\s)/.test(lines[end])) end++;
  }

  if (remove) {
    if (commented) return yaml;
    lines.splice(index, end - index);
    return lines.join('\n');
  }

  const original = commented ? lines[index].replace(/^#\s*/, '') : lines[index];
  const colon = original.indexOf(':');
  const cs = commentStart(original, colon + 1);
  let line = `${key}: ${format(value)}`;
  if (cs >= 0) {
    // コメントの位置(桁)をなるべくそろえる
    line = line.length < cs - 1 ? line.padEnd(cs) + original.slice(cs) : `${line}  ${original.slice(cs)}`;
  }
  lines.splice(index, end - index, line);
  return lines.join('\n');
}
