import { indentLess, indentMore } from '@codemirror/commands';
import { openSearchPanel } from '@codemirror/search';
import {
    Annotation,
    Compartment,
    EditorState,
    Transaction,
} from '@codemirror/state';
import type { Extension } from '@codemirror/state';
import { oneDark } from '@codemirror/theme-one-dark';
import { EditorView, keymap } from '@codemirror/view';
import { basicSetup } from 'codemirror';
import {
    IndentDecrease,
    IndentIncrease,
    Save,
    Search,
    WrapText,
} from 'lucide-react';
import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';

type Props = {
    path: string;
    value: string;
    onChange: (value: string) => void;
    onSave: () => void;
    readOnly?: boolean;
};

async function loadLanguage(path: string): Promise<Extension> {
    // The file extension selects the parser at runtime; lazy chunks keep unused parsers out of the editor load.
    const extension = path.split('.').pop()?.toLowerCase();
    switch (extension) {
        case 'html':
        case 'htm':
            return (await import('@codemirror/lang-html')).html();
        case 'css':
            return (await import('@codemirror/lang-css')).css();
        case 'js':
        case 'mjs':
        case 'cjs':
        case 'jsx':
        case 'ts':
        case 'tsx':
            return (await import('@codemirror/lang-javascript')).javascript({
                jsx: extension === 'jsx' || extension === 'tsx',
                typescript: extension === 'ts' || extension === 'tsx',
            });
        case 'json':
        case 'map':
            return (await import('@codemirror/lang-json')).json();
        case 'xml':
        case 'svg':
            return (await import('@codemirror/lang-xml')).xml();
        case 'md':
        case 'markdown':
            return (await import('@codemirror/lang-markdown')).markdown();
        default:
            return [];
    }
}

const editorTheme = EditorView.theme({
    '&': { height: 'min(65vh, 640px)', minHeight: '280px', fontSize: '13px' },
    '.cm-scroller': { overflow: 'auto', fontFamily: 'ui-monospace, monospace' },
    '.cm-content': { padding: '12px 0' },
    '.cm-focused': { outline: 'none' },
    '.cm-search': {
        display: 'flex',
        flexWrap: 'wrap',
        gap: '6px',
        padding: '8px',
    },
    '.cm-search input': { maxWidth: '100%' },
    '.cm-search button': { minHeight: '36px' },
});

const searchLabels = EditorState.phrases.of({
    Find: 'Cari',
    Replace: 'Ganti',
    next: 'Berikutnya',
    previous: 'Sebelumnya',
    all: 'Semua',
    replace: 'Ganti',
    'replace all': 'Ganti semua',
    'match case': 'Huruf besar/kecil',
    regexp: 'Ekspresi reguler',
    'by word': 'Kata utuh',
    close: 'Tutup',
    'No matches': 'Tidak ditemukan',
    'Go to line': 'Ke baris',
    go: 'Buka',
});

export default function CodeEditor(props: Props) {
    // A different file must never inherit the previous file's undo history.
    return <FileEditor key={props.path} {...props} />;
}

function FileEditor({
    path,
    value,
    onChange,
    onSave,
    readOnly = false,
}: Props) {
    const host = useRef<HTMLDivElement>(null);
    const view = useRef<EditorView | null>(null);
    const latest = useRef({ value, onChange, onSave, readOnly });
    const [compartments] = useState(() => ({
        language: new Compartment(),
        wrapping: new Compartment(),
        editing: new Compartment(),
    }));
    const [wrapping, setWrapping] = useState(false);
    const [languageError, setLanguageError] = useState(false);
    const helpId = useId();

    useLayoutEffect(() => {
        latest.current = { value, onChange, onSave, readOnly };
    }, [value, onChange, onSave, readOnly]);

    useLayoutEffect(() => {
        if (!host.current) return;
        const editor = new EditorView({
            parent: host.current,
            state: EditorState.create({
                doc: latest.current.value,
                extensions: [
                    keymap.of([
                        {
                            key: 'Mod-s',
                            preventDefault: true,
                            run: () => {
                                if (!latest.current.readOnly)
                                    latest.current.onSave();
                                return true;
                            },
                        },
                    ]),
                    basicSetup,
                    oneDark,
                    editorTheme,
                    searchLabels,
                    // Keep CR and mixed line endings verbatim, including pasted text.
                    // CodeMirror's default splitter would normalize them to LF.
                    EditorState.lineSeparator.of('\n'),
                    EditorView.contentAttributes.of({
                        'aria-label': `Editor kode ${path}`,
                        'aria-describedby': helpId,
                        'aria-multiline': 'true',
                        spellcheck: 'false',
                        autocapitalize: 'off',
                        autocorrect: 'off',
                    }),
                    compartments.language.of([]),
                    compartments.wrapping.of([]),
                    compartments.editing.of([
                        EditorState.readOnly.of(latest.current.readOnly),
                        EditorView.editable.of(!latest.current.readOnly),
                    ]),
                    EditorView.updateListener.of((update) => {
                        if (
                            update.docChanged &&
                            update.transactions.some(
                                (transaction) =>
                                    transaction.docChanged &&
                                    !transaction.annotation(externalChange),
                            )
                        ) {
                            latest.current.onChange(
                                update.state.doc.toString(),
                            );
                        }
                    }),
                ],
            }),
        });
        view.current = editor;
        return () => {
            view.current = null;
            editor.destroy();
        };
    }, [compartments, helpId, path]);

    useLayoutEffect(() => {
        const editor = view.current;
        if (!editor) return;
        const previous = editor.state.doc.toString();
        if (previous === value) return;
        // A minimal replacement maps selection around unchanged text instead of
        // moving the cursor to the end on every server refresh or draft recovery.
        let from = 0;
        while (
            from < previous.length &&
            from < value.length &&
            previous[from] === value[from]
        )
            from++;
        let oldEnd = previous.length;
        let newEnd = value.length;
        while (
            oldEnd > from &&
            newEnd > from &&
            previous[oldEnd - 1] === value[newEnd - 1]
        ) {
            oldEnd--;
            newEnd--;
        }
        editor.dispatch({
            changes: { from, to: oldEnd, insert: value.slice(from, newEnd) },
            annotations: [
                externalChange.of(true),
                Transaction.addToHistory.of(false),
            ],
        });
    }, [value]);

    useLayoutEffect(() => {
        view.current?.dispatch({
            effects: compartments.editing.reconfigure([
                EditorState.readOnly.of(readOnly),
                EditorView.editable.of(!readOnly),
            ]),
        });
    }, [compartments, readOnly]);

    useLayoutEffect(() => {
        view.current?.dispatch({
            effects: compartments.wrapping.reconfigure(
                wrapping ? EditorView.lineWrapping : [],
            ),
        });
    }, [compartments, wrapping]);

    useEffect(() => {
        let cancelled = false;
        void loadLanguage(path)
            .then((language) => {
                if (!cancelled)
                    view.current?.dispatch({
                        effects: compartments.language.reconfigure(language),
                    });
            })
            .catch(() => {
                if (!cancelled) setLanguageError(true);
            });
        return () => {
            cancelled = true;
        };
    }, [compartments, path]);

    const buttonClass =
        'inline-flex min-h-10 items-center gap-2 rounded-lg px-3 py-2 text-xs font-semibold hover:bg-blue-50 hover:text-blue-700 focus-visible:outline-2 focus-visible:outline-blue-600 disabled:opacity-50 dark:hover:bg-blue-950';

    return (
        <div className="min-w-0 overflow-hidden rounded-xl border">
            <div
                className="flex flex-wrap items-center gap-1 border-b bg-slate-50 p-2 dark:bg-slate-950"
                role="group"
                aria-label="Alat editor kode"
            >
                <button
                    type="button"
                    className={buttonClass}
                    onClick={() => {
                        if (view.current) openSearchPanel(view.current);
                    }}
                >
                    <Search className="size-4" aria-hidden="true" /> Cari /
                    ganti
                </button>
                <button
                    type="button"
                    className={buttonClass}
                    aria-label="Tambah indentasi"
                    disabled={readOnly}
                    onClick={() => {
                        if (view.current) {
                            indentMore(view.current);
                            view.current.focus();
                        }
                    }}
                >
                    <IndentIncrease className="size-4" aria-hidden="true" />{' '}
                    <span className="sr-only sm:not-sr-only">Indentasi</span>
                </button>
                <button
                    type="button"
                    className={buttonClass}
                    aria-label="Kurangi indentasi"
                    disabled={readOnly}
                    onClick={() => {
                        if (view.current) {
                            indentLess(view.current);
                            view.current.focus();
                        }
                    }}
                >
                    <IndentDecrease className="size-4" aria-hidden="true" />{' '}
                    <span className="sr-only sm:not-sr-only">Kurangi</span>
                </button>
                <button
                    type="button"
                    className={buttonClass}
                    aria-pressed={wrapping}
                    onClick={() => setWrapping((current) => !current)}
                >
                    <WrapText className="size-4" aria-hidden="true" /> Bungkus
                    baris
                </button>
                <button
                    type="button"
                    className={`${buttonClass} text-blue-600`}
                    disabled={readOnly}
                    onClick={onSave}
                >
                    <Save className="size-4" aria-hidden="true" /> Simpan
                </button>
            </div>
            <div ref={host} className="min-w-0 text-left" />
            <p
                id={helpId}
                className="text-muted-foreground border-t px-3 py-2 text-xs leading-5"
            >
                {readOnly
                    ? 'Mode baca saja. '
                    : 'Ctrl/Cmd + S untuk menyimpan. '}
                Ctrl/Cmd + F untuk mencari. Tab memindahkan fokus keluar editor.
            </p>
            {languageError && (
                <p
                    role="status"
                    className="px-3 pb-3 text-xs text-amber-700 dark:text-amber-400"
                >
                    Pewarnaan sintaks gagal dimuat. Isi file tetap dapat dibaca
                    dan diedit.
                </p>
            )}
        </div>
    );
}

// External value updates must not be reported back as user edits.
const externalChange = Annotation.define<boolean>();
