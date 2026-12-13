// 本文の編集欄(CodeMirror 6)。Markdown の色分け、::: 記法の目印と補完、画像の貼り付け・ドロップ。

import { basicSetup } from 'codemirror';
import { EditorState, RangeSetBuilder, type Extension } from '@codemirror/state';
import { Decoration, EditorView, ViewPlugin, keymap, type DecorationSet, type ViewUpdate } from '@codemirror/view';
import { markdown, markdownLanguage } from '@codemirror/lang-markdown';
import { autocompletion, snippet, snippetCompletion, type CompletionContext, type CompletionResult } from '@codemirror/autocomplete';
import { indentWithTab } from '@codemirror/commands';
import { DIRECTIVES } from './directives';

export interface EditorHooks {
  onChange: (text: string) => void;
  onSave: () => void;
  onFiles: (files: File[], pos: number) => void;
  onScroll: (ratio: number) => void;
}

// ::: の行に目印を付ける
const fenceLine = Decoration.line({ class: 'cm-directive-fence' });
const insideLine = Decoration.line({ class: 'cm-directive-body' });

function directiveDecorations(view: EditorView): DecorationSet {
  const builder = new RangeSetBuilder<Decoration>();
  const doc = view.state.doc;
  // 入れ子も数えるため、文書の先頭から数える(ページは長くないので十分速い)
  let depth = 0;
  let fence: string | null = null;
  for (let n = 1; n <= doc.lines; n++) {
    const line = doc.line(n);
    const text = line.text;
    const code = /^ {0,3}(`{3,}|~{3,})/.exec(text);
    if (fence === null && code) {
      fence = code[1][0];
    } else if (fence !== null && new RegExp(`^ {0,3}\\${fence}{3,}\\s*$`).test(text)) {
      fence = null;
    } else if (fence === null && /^:::\s*[a-z]/i.test(text)) {
      depth++;
      builder.add(line.from, line.from, fenceLine);
      continue;
    } else if (fence === null && depth > 0 && /^:::\s*$/.test(text)) {
      depth--;
      builder.add(line.from, line.from, fenceLine);
      continue;
    }
    if (depth > 0) builder.add(line.from, line.from, insideLine);
  }
  return builder.finish();
}

const directivePlugin = ViewPlugin.fromClass(
  class {
    decorations: DecorationSet;
    constructor(view: EditorView) {
      this.decorations = directiveDecorations(view);
    }
    update(u: ViewUpdate) {
      if (u.docChanged) this.decorations = directiveDecorations(u.view);
    }
  },
  { decorations: (v) => v.decorations },
);

// 行の先頭で ::: と打つと、記法の候補を出す
function directiveCompletions(context: CompletionContext): CompletionResult | null {
  const m = context.matchBefore(/^:::\s*[\w-]*$/);
  if (!m) return null;
  const line = context.state.doc.lineAt(context.pos);
  if (m.from !== line.from) return null;
  return {
    from: m.from,
    options: DIRECTIVES.map((d) => snippetCompletion(d.template.replace(/\n$/, ''), { label: `::: ${d.name}`, detail: d.label, info: d.detail, type: 'keyword' })),
    validFor: /^:::\s*[\w-]*$/,
  };
}

export class MarkdownEditor {
  readonly view: EditorView;
  private suppress = false;

  constructor(parent: HTMLElement, private readonly hooks: EditorHooks) {
    this.view = new EditorView({ parent, state: this.state('') });
    this.view.scrollDOM.addEventListener('scroll', () => {
      const s = this.view.scrollDOM;
      const max = s.scrollHeight - s.clientHeight;
      this.hooks.onScroll(max > 0 ? s.scrollTop / max : 0);
    });
  }

  private extensions(): Extension[] {
    return [
      basicSetup,
      EditorView.lineWrapping,
      markdown({ base: markdownLanguage }),
      directivePlugin,
      autocompletion({ override: [directiveCompletions] }),
      keymap.of([
        { key: 'Mod-s', preventDefault: true, run: () => { this.hooks.onSave(); return true; } },
        indentWithTab,
      ]),
      EditorView.updateListener.of((u) => {
        if (u.docChanged && !this.suppress) this.hooks.onChange(u.state.doc.toString());
      }),
      EditorView.domEventHandlers({
        paste: (event, view) => {
          const files = Array.from(event.clipboardData?.files ?? []);
          if (!files.length) return false;
          event.preventDefault();
          this.hooks.onFiles(files, view.state.selection.main.head);
          return true;
        },
        drop: (event, view) => {
          const files = Array.from(event.dataTransfer?.files ?? []);
          if (!files.length) return false;
          event.preventDefault();
          const pos = view.posAtCoords({ x: event.clientX, y: event.clientY }) ?? view.state.selection.main.head;
          this.hooks.onFiles(files, pos);
          return true;
        },
      }),
    ];
  }

  private state(doc: string): EditorState {
    return EditorState.create({ doc, extensions: this.extensions() });
  }

  /** 別のファイルを開く(元に戻す履歴も新しくする)。 */
  load(text: string): void {
    this.suppress = true;
    this.view.setState(this.state(text));
    this.suppress = false;
    this.view.scrollDOM.scrollTop = 0;
  }

  /** 本文を丸ごと置き換える(変更として扱い、元に戻せる)。 */
  replace(text: string): void {
    this.view.dispatch({ changes: { from: 0, to: this.view.state.doc.length, insert: text } });
  }

  get text(): string {
    return this.view.state.doc.toString();
  }

  /** 位置 pos に文字を入れる。行の途中なら前後に改行を足して、独立した行にする。 */
  insertBlock(text: string, pos = this.view.state.selection.main.head): void {
    const line = this.view.state.doc.lineAt(pos);
    const before = pos === line.from ? '' : '\n';
    const after = pos === line.to && line.to === this.view.state.doc.length ? '' : pos === line.to ? '' : '\n';
    const insert = before + text + after;
    this.view.dispatch({ changes: { from: pos, insert }, selection: { anchor: pos + insert.length }, scrollIntoView: true });
    this.view.focus();
  }

  /** スニペット(${…} の入力欄つき)を、カーソルの行の下に入れる。 */
  insertSnippet(template: string): void {
    const state = this.view.state;
    const head = state.selection.main.head;
    const line = state.doc.lineAt(head);
    let from = head;
    let prefix = '';
    if (line.text.trim() !== '') {
      from = line.to;
      prefix = '\n\n';
    }
    snippet(prefix + template)(this.view, null, from, from);
    this.view.focus();
  }

  /** 選んでいる文字を前後で囲む(太字・リンクなど)。 */
  wrap(before: string, after: string, placeholder: string): void {
    const { from, to } = this.view.state.selection.main;
    const selected = this.view.state.sliceDoc(from, to) || placeholder;
    this.view.dispatch({
      changes: { from, to, insert: before + selected + after },
      selection: { anchor: from + before.length, head: from + before.length + selected.length },
    });
    this.view.focus();
  }

  /** 行の先頭に付ける(見出し・リスト)。 */
  linePrefix(prefix: string): void {
    const state = this.view.state;
    const line = state.doc.lineAt(state.selection.main.head);
    const stripped = line.text.replace(/^(#{1,6}\s+|[-*]\s+|\d+\.\s+|>\s+)/, '');
    const current = line.text.slice(0, line.text.length - stripped.length);
    const insert = current === prefix ? stripped : prefix + stripped;
    this.view.dispatch({ changes: { from: line.from, to: line.to, insert }, selection: { anchor: line.from + insert.length } });
    this.view.focus();
  }

  /** 何割まで読み進んだか(スクロールを合わせるのに使う)。 */
  scrollRatio(): number {
    const s = this.view.scrollDOM;
    const max = s.scrollHeight - s.clientHeight;
    return max > 0 ? s.scrollTop / max : 0;
  }
}
