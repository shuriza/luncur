import { router, WhenMounted } from '@inertiajs/react';
import { Save } from 'lucide-react';
import {
    lazy,
    Suspense,
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { useProjectDrafts } from '@/hooks/use-project-drafts';
import type { ExplorerFile } from '@/components/file-explorer';

const CodeEditor = lazy(() => import('@/components/code-editor'));

/**
 * A pending edit, together with the revision it was written against.
 *
 * The version is carried per draft rather than read from the current render:
 * saving or publishing moves `lockVersion` on, and a draft keyed to the old
 * value could then never be found again — not to discard it, and not to tell
 * the server which revision the user actually started from.
 */
type Draft = { content: string; baseVersion: string };

type DraftState = Record<string, Draft>;

type Props = {
    accountId: number | string | null;
    projectId: string;
    lockVersion: number;
    files: ExplorerFile[];
    selectedFile: {
        id: number;
        path: string;
        content: string | null;
        editable: boolean;
    } | null;
    onSave: (changes: Record<string, Draft>) => void;
    processing: boolean;
    errors: Record<string, string>;
    /** Incremented by the parent each time a save is accepted. */
    savedTick: number;
    /** Reports which paths currently hold unsaved edits. */
    onDraftPathsChange: (paths: string[]) => void;
};

/**
 * Editor workspace.
 *
 * Edits live in local state and are mirrored to IndexedDB so a reload or crash
 * does not lose work. Nothing is written to the server until the user saves;
 * saving several files produces a single revision.
 */
export default function EditorPanel({
    accountId,
    projectId,
    lockVersion,
    files,
    selectedFile,
    onSave,
    processing,
    errors,
    savedTick,
    onDraftPathsChange,
}: Props) {
    const baseVersion = String(lockVersion);
    const [drafts, setDrafts] = useState<DraftState>({});
    const [recovery, setRecovery] = useState<
        Array<{
            path: string;
            content: string;
            baseVersion: string;
            updatedAt: number;
        }>
    >([]);
    const [storageError, setStorageError] = useState<string | null>(null);
    const storage = useProjectDrafts(accountId, projectId);
    const timer = useRef<number | null>(null);
    /*
     * Saving is itself an Inertia visit, so the unsaved-changes guard below
     * would otherwise ask "leave this page?" before every save — and a user who
     * declined would never learn that their work was not sent.
     */
    const saving = useRef(false);
    const selectedPath = selectedFile?.path ?? null;

    // Load any stored drafts for this project on mount. They are offered, never
    // applied automatically, because the revision they were written against may
    // have moved on.
    useEffect(() => {
        let cancelled = false;

        void storage
            .list()
            .then((entries) => {
                if (cancelled) return;
                setRecovery(
                    entries.map((entry) => ({
                        path: entry.path,
                        content: entry.content,
                        baseVersion: entry.baseVersion,
                        updatedAt: entry.updatedAt,
                    })),
                );
            })
            .catch((error: unknown) => {
                if (!cancelled) setStorageError(String(error));
            });

        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [projectId, accountId]);

    // Persist the current edit set, debounced so typing does not thrash storage.
    useEffect(() => {
        if (Object.keys(drafts).length === 0) return;

        if (timer.current !== null) window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => {
            for (const [path, draft] of Object.entries(drafts)) {
                void storage
                    .write(draft.baseVersion, path, draft.content)
                    .catch((error: unknown) => setStorageError(String(error)));
            }
        }, 600);

        return () => {
            if (timer.current !== null) window.clearTimeout(timer.current);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [drafts, baseVersion]);

    const changedPaths = useMemo(() => Object.keys(drafts), [drafts]);

    /*
     * Report the edited paths so the file tree can mark them. The identity of
     * `changedPaths` changes on every keystroke, so the signal is a joined
     * string: the parent only needs to know when the set itself changes.
     */
    const changedKey = changedPaths.join('\n');

    useEffect(() => {
        onDraftPathsChange(changedKey === '' ? [] : changedKey.split('\n'));
    }, [changedKey, onDraftPathsChange]);

    const setValue = useCallback(
        (path: string, value: string) => {
            setDrafts((current) => ({
                ...current,
                [path]: {
                    content: value,
                    // Keep the version the edit started from; adopting the
                    // newest one would claim the edit was made against work the
                    // user never saw.
                    baseVersion: current[path]?.baseVersion ?? baseVersion,
                },
            }));
        },
        [baseVersion],
    );

    const currentValue =
        selectedPath === null
            ? ''
            : (drafts[selectedPath]?.content ?? selectedFile?.content ?? '');

    function discard(path: string) {
        const draft = drafts[path];

        setDrafts((current) => {
            const next = { ...current };
            delete next[path];
            return next;
        });
        void storage
            .delete(draft?.baseVersion ?? baseVersion, path)
            .catch(() => undefined);
    }

    function acceptRecovered(
        path: string,
        content: string,
        recoveredBaseVersion: string,
    ) {
        if (recoveredBaseVersion !== baseVersion) {
            setStorageError(
                `Draft ${path} berasal dari revisi ${recoveredBaseVersion}, sedangkan ruang kerja sekarang revisi ${baseVersion}. Muat ulang file terbaru sebelum menggabungkan perubahan secara manual.`,
            );
            return;
        }
        setDrafts((current) => ({
            ...current,
            [path]: { content, baseVersion: recoveredBaseVersion },
        }));
        setRecovery((current) =>
            current.filter((entry) => entry.path !== path),
        );
    }

    function dismissRecovered(path: string, recoveredBaseVersion: string) {
        setRecovery((current) =>
            current.filter((entry) => entry.path !== path),
        );
        void storage.delete(recoveredBaseVersion, path).catch(() => undefined);
    }

    function save() {
        if (Object.keys(drafts).length === 0) return;
        const versions = new Set(
            Object.values(drafts).map((draft) => draft.baseVersion),
        );
        if (versions.size !== 1 || !versions.has(baseVersion)) return;
        saving.current = true;
        onSave({ ...drafts });
    }

    // The request that resolves the drafts is finished, so the guard may arm
    // again for the next navigation.
    useEffect(() => {
        if (!processing) saving.current = false;
    }, [processing]);

    /*
     * The server accepted the batch, so the local copies have served their
     * purpose. Without this they stayed behind: the unsaved-changes guard kept
     * asking before every navigation, and the recovery banner offered content
     * the server already had.
     */
    useEffect(() => {
        if (savedTick === 0) return;

        if (timer.current !== null) window.clearTimeout(timer.current);
        setDrafts({});
        setRecovery([]);
        void storage.clearProject().catch(() => undefined);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [savedTick]);

    useEffect(() => {
        if (errors.files === undefined) return;
        // A rejected save keeps the drafts so the user can retry.
        setStorageError(null);
    }, [errors.files]);

    /*
     * Drafts are local until saved, so navigating away would silently drop
     * them. Both a full reload and an Inertia visit are held back while drafts
     * exist. A browser only permits a generic prompt for the former; an Inertia
     * visit can ask a real question, because the navigation is ours to cancel.
     */
    useEffect(() => {
        if (changedPaths.length === 0) return;

        function warnBeforeUnload(event: BeforeUnloadEvent) {
            event.preventDefault();
            event.returnValue = '';
        }

        function warnBeforeNavigate() {
            if (saving.current) return true;

            return window.confirm(
                'Ada perubahan yang belum disimpan. Tinggalkan halaman ini?',
            );
        }

        window.addEventListener('beforeunload', warnBeforeUnload);
        const stopListening = router.on('before', warnBeforeNavigate);

        return () => {
            window.removeEventListener('beforeunload', warnBeforeUnload);
            stopListening();
        };
    }, [changedPaths.length]);

    const editorLoading = (
        <p
            role="status"
            className="text-muted-foreground grid min-h-70 place-items-center rounded-2xl border border-dashed text-xs"
        >
            Memuat editor…
        </p>
    );

    return (
        <div className="space-y-3">
            {recovery.length > 0 && (
                <div className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs dark:border-amber-800 dark:bg-amber-950/40">
                    <p className="font-bold">
                        Ditemukan {recovery.length} draft lokal yang belum
                        disimpan
                    </p>
                    <ul className="mt-2 space-y-1">
                        {recovery.map((entry) => (
                            <li
                                key={entry.path}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <span className="font-mono">{entry.path}</span>
                                <span className="text-muted-foreground">
                                    {new Date(entry.updatedAt).toLocaleString(
                                        'id-ID',
                                    )}
                                </span>
                                <button
                                    type="button"
                                    onClick={() =>
                                        acceptRecovered(
                                            entry.path,
                                            entry.content,
                                            entry.baseVersion,
                                        )
                                    }
                                    className="rounded-md border px-2 py-0.5 font-semibold"
                                >
                                    Pulihkan
                                </button>
                                <button
                                    type="button"
                                    onClick={() =>
                                        dismissRecovered(
                                            entry.path,
                                            entry.baseVersion,
                                        )
                                    }
                                    className="text-muted-foreground rounded-md px-2 py-0.5 font-semibold"
                                >
                                    Buang
                                </button>
                            </li>
                        ))}
                    </ul>
                    <p className="text-muted-foreground mt-2 text-[10px]">
                        Draft ditulis terhadap revisi{' '}
                        {recovery
                            .map((entry) => entry.baseVersion)
                            .filter(
                                (version, index, all) =>
                                    all.indexOf(version) === index,
                            )
                            .join(', ')}
                        , sedangkan revisi kerja sekarang {baseVersion}. Periksa
                        dulu sebelum menyimpan.
                    </p>
                </div>
            )}

            {storageError && (
                <p className="rounded-lg border border-red-300 bg-red-50 p-2 text-[11px] text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
                    Draft lokal tidak dapat disimpan: {storageError}
                </p>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-xs">
                    {changedPaths.length === 0 ? (
                        <span className="text-muted-foreground">
                            Tidak ada perubahan yang belum disimpan.
                        </span>
                    ) : (
                        <span className="font-semibold text-amber-700 dark:text-amber-300">
                            {changedPaths.length} file berubah · disimpan
                            sebagai satu revisi
                        </span>
                    )}
                </p>
                <div className="flex gap-1.5">
                    {changedPaths.length > 0 && (
                        <button
                            type="button"
                            onClick={() => {
                                for (const path of changedPaths) discard(path);
                            }}
                            className="hover:bg-muted rounded-lg border px-3 py-1.5 text-xs font-semibold"
                        >
                            Batalkan perubahan
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={save}
                        disabled={
                            processing ||
                            changedPaths.length === 0 ||
                            changedPaths.some(
                                (path) =>
                                    drafts[path]?.baseVersion !== baseVersion,
                            )
                        }
                        className="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-bold text-white disabled:opacity-50"
                    >
                        <Save className="size-3.5" />
                        {processing ? 'Menyimpan…' : 'Simpan revisi kerja'}
                    </button>
                </div>
            </div>

            {errors.files && (
                <p className="rounded-lg border border-red-300 bg-red-50 p-2 text-[11px] text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
                    {errors.files}
                </p>
            )}
            {errors.base_version && (
                <p className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-[11px] text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                    {errors.base_version}
                </p>
            )}
            {changedPaths.some(
                (path) => drafts[path]?.baseVersion !== baseVersion,
            ) && (
                <p
                    role="alert"
                    className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-[11px] text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    Revisi ruang kerja berubah sejak draft ini dimulai. Simpan
                    akan ditolak sampai Anda memuat ulang, meninjau perubahan
                    terbaru, lalu menyalin atau memulihkan draft secara sengaja.
                </p>
            )}

            {selectedFile === null || selectedPath === null ? (
                <p className="text-muted-foreground rounded-2xl border border-dashed p-8 text-center text-xs">
                    Pilih file untuk mulai mengedit.
                </p>
            ) : selectedFile.editable ? (
                <WhenMounted fallback={editorLoading}>
                    <Suspense fallback={editorLoading}>
                        <CodeEditor
                            path={selectedPath}
                            value={currentValue}
                            onChange={(value) => setValue(selectedPath, value)}
                            onSave={save}
                            readOnly={processing}
                        />
                    </Suspense>
                </WhenMounted>
            ) : (
                <p className="text-muted-foreground rounded-2xl border border-dashed p-8 text-center text-xs">
                    {selectedPath} bukan file teks, jadi tidak dapat diedit di
                    sini. Anda masih bisa memindahkan atau menghapusnya.
                </p>
            )}

            <p className="text-muted-foreground text-[10px]">
                {files.length} file pada revisi kerja. Ctrl/Cmd + S menyimpan.
            </p>
        </div>
    );
}
