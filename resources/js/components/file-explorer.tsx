import {
    ChevronDown,
    ChevronRight,
    File,
    FileCode2,
    FileImage,
    FileText,
    Folder,
    FolderOpen,
    Search,
} from 'lucide-react';
import { useMemo, useState } from 'react';

export type ExplorerFile = {
    id: number;
    path: string;
    mimeType: string;
    size: number;
    editable: boolean;
    changed?: boolean;
};

type TreeNode = {
    name: string;
    path: string;
    file?: ExplorerFile;
    children: Map<string, TreeNode>;
};

type Filter = 'all' | 'text' | 'image' | 'other' | 'changed';

type Props = {
    files: ExplorerFile[];
    selectedId: number | null;
    onSelect: (file: ExplorerFile) => void;
    onUpload?: (targetDirectory: string) => void;
    onCreate?: (targetDirectory: string) => void;
    onRename?: (file: ExplorerFile) => void;
    onDelete?: (file: ExplorerFile) => void;
    onBatchMove?: (files: ExplorerFile[]) => void;
    onBatchDelete?: (files: ExplorerFile[]) => void;
    readOnly?: boolean;
};

function iconFor(file: ExplorerFile) {
    if (file.mimeType.startsWith('image/')) return FileImage;
    if (file.editable) return FileCode2;
    if (file.mimeType.startsWith('text/')) return FileText;
    return File;
}

function buildTree(files: ExplorerFile[]): TreeNode {
    const root: TreeNode = { name: '', path: '', children: new Map() };

    for (const file of files) {
        const segments = file.path.split('/');
        let node = root;
        let path = '';

        segments.forEach((segment, index) => {
            path = path === '' ? segment : `${path}/${segment}`;
            const isLeaf = index === segments.length - 1;

            if (!node.children.has(segment)) {
                node.children.set(segment, {
                    name: segment,
                    path,
                    children: new Map(),
                });
            }

            node = node.children.get(segment)!;
            if (isLeaf) {
                node.file = file;
            }
        });
    }

    return root;
}

function matchesFilter(file: ExplorerFile, filter: Filter): boolean {
    switch (filter) {
        case 'text':
            return file.editable;
        case 'image':
            return file.mimeType.startsWith('image/');
        case 'other':
            return !file.editable && !file.mimeType.startsWith('image/');
        case 'changed':
            return file.changed === true;
        default:
            return true;
    }
}

function formatSize(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

export default function FileExplorer({
    files,
    selectedId,
    onSelect,
    onUpload,
    onCreate,
    onRename,
    onDelete,
    onBatchMove,
    onBatchDelete,
    readOnly = false,
}: Props) {
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<Filter>('all');
    const [collapsed, setCollapsed] = useState<Set<string>>(new Set());
    const [checked, setChecked] = useState<Set<number>>(new Set());
    const [activeDirectory, setActiveDirectory] = useState('');

    const visible = useMemo(() => {
        const needle = query.trim().toLowerCase();

        return files.filter((file) => {
            if (!matchesFilter(file, filter)) return false;
            if (needle === '') return true;

            return file.path.toLowerCase().includes(needle);
        });
    }, [files, filter, query]);

    const tree = useMemo(() => buildTree(visible), [visible]);
    const selected = files.filter((file) => checked.has(file.id));

    function toggleCollapse(path: string) {
        setCollapsed((current) => {
            const next = new Set(current);
            if (next.has(path)) next.delete(path);
            else next.add(path);
            return next;
        });
    }

    function toggleChecked(file: ExplorerFile) {
        setChecked((current) => {
            const next = new Set(current);
            if (next.has(file.id)) next.delete(file.id);
            else next.add(file.id);
            return next;
        });
    }

    function renderNode(node: TreeNode, depth: number) {
        const entries = Array.from(node.children.values()).sort(
            (left, right) => {
                const leftFolder = left.file === undefined;
                const rightFolder = right.file === undefined;
                if (leftFolder !== rightFolder) return leftFolder ? -1 : 1;

                return left.name.localeCompare(right.name);
            },
        );

        return entries.map((child) => {
            const isFolder = child.file === undefined;
            const isCollapsed = collapsed.has(child.path);
            const isSelected =
                child.file !== undefined && child.file.id === selectedId;

            if (isFolder) {
                return (
                    <li key={child.path}>
                        <button
                            type="button"
                            onClick={() => {
                                toggleCollapse(child.path);
                                setActiveDirectory(child.path);
                            }}
                            aria-expanded={!isCollapsed}
                            className="text-muted-foreground hover:bg-muted flex w-full items-center gap-1.5 rounded-md px-2 py-1.5 text-left text-xs font-semibold"
                            style={{ paddingLeft: `${depth * 12 + 8}px` }}
                        >
                            {isCollapsed ? (
                                <ChevronRight className="size-3.5 shrink-0" />
                            ) : (
                                <ChevronDown className="size-3.5 shrink-0" />
                            )}
                            {isCollapsed ? (
                                <Folder className="size-3.5 shrink-0" />
                            ) : (
                                <FolderOpen className="size-3.5 shrink-0" />
                            )}
                            <span className="truncate">{child.name}</span>
                        </button>
                        {!isCollapsed && (
                            <ul>{renderNode(child, depth + 1)}</ul>
                        )}
                    </li>
                );
            }

            const file = child.file!;
            const Icon = iconFor(file);

            return (
                <li key={child.path}>
                    <div
                        className={`group flex items-center gap-1 rounded-md pr-1 ${isSelected ? 'bg-blue-50 dark:bg-blue-950/60' : 'hover:bg-muted'}`}
                        style={{ paddingLeft: `${depth * 12 + 8}px` }}
                    >
                        {!readOnly && (
                            <input
                                type="checkbox"
                                className="size-3.5 shrink-0"
                                checked={checked.has(file.id)}
                                onChange={() => toggleChecked(file)}
                                aria-label={`Pilih ${file.path}`}
                            />
                        )}
                        <button
                            type="button"
                            onClick={() => {
                                onSelect(file);
                                setActiveDirectory(
                                    file.path.includes('/')
                                        ? file.path.slice(
                                              0,
                                              file.path.lastIndexOf('/'),
                                          )
                                        : '',
                                );
                            }}
                            aria-current={isSelected ? 'true' : undefined}
                            className="flex min-w-0 flex-1 items-center gap-1.5 py-1.5 text-left text-xs"
                        >
                            <Icon className="size-3.5 shrink-0 text-blue-600" />
                            <span className="truncate">{child.name}</span>
                            {file.changed && (
                                <span
                                    className="size-1.5 shrink-0 rounded-full bg-amber-500"
                                    title="Ada perubahan belum disimpan"
                                />
                            )}
                            <span className="text-muted-foreground ml-auto shrink-0 pl-2 text-[10px]">
                                {formatSize(file.size)}
                            </span>
                        </button>
                        {!readOnly && (
                            /*
                             * Hidden by opacity, never by `display`, so the row
                             * actions stay in the tab order and can reveal
                             * themselves when focused. `group-hover` alone left
                             * them unreachable on a touch device, which has no
                             * hover at all, and unreachable by keyboard, because
                             * a `display: none` button cannot be focused.
                             */
                            <span className="flex shrink-0 gap-1 opacity-0 group-focus-within:opacity-100 group-hover:opacity-100 pointer-coarse:opacity-100">
                                {onRename && (
                                    <button
                                        type="button"
                                        onClick={() => onRename(file)}
                                        className="text-muted-foreground rounded px-1.5 py-0.5 text-[10px] font-semibold hover:text-blue-700 focus-visible:opacity-100"
                                    >
                                        Ubah nama
                                    </button>
                                )}
                                {onDelete && (
                                    <button
                                        type="button"
                                        onClick={() => onDelete(file)}
                                        className="text-muted-foreground rounded px-1.5 py-0.5 text-[10px] font-semibold text-red-600 hover:text-red-700 focus-visible:opacity-100"
                                    >
                                        Hapus
                                    </button>
                                )}
                            </span>
                        )}
                    </div>
                </li>
            );
        });
    }

    return (
        <div className="flex min-h-0 flex-col">
            <div className="space-y-2 border-b p-3">
                <div className="text-muted-foreground flex items-center gap-2 rounded-lg border bg-white px-2.5 py-1.5 text-xs dark:bg-slate-900">
                    <Search className="size-3.5 shrink-0" />
                    <input
                        type="search"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder="Cari nama file"
                        aria-label="Cari file"
                        className="min-w-0 flex-1 bg-transparent outline-none"
                    />
                </div>
                <div
                    className="flex flex-wrap gap-1"
                    role="group"
                    aria-label="Filter file"
                >
                    {(
                        [
                            ['all', 'Semua'],
                            ['text', 'Teks'],
                            ['image', 'Gambar'],
                            ['other', 'Lainnya'],
                            ['changed', 'Berubah'],
                        ] as Array<[Filter, string]>
                    ).map(([value, label]) => (
                        <button
                            key={value}
                            type="button"
                            aria-pressed={filter === value}
                            onClick={() => setFilter(value)}
                            className={`rounded-md px-2 py-1 text-[10px] font-bold ${filter === value ? 'bg-blue-600 text-white' : 'text-muted-foreground hover:bg-blue-50 dark:hover:bg-blue-950'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                {!readOnly && (
                    <div className="flex flex-wrap gap-1">
                        {onCreate && (
                            <button
                                type="button"
                                onClick={() => onCreate(activeDirectory)}
                                className="hover:bg-muted rounded-md border px-2 py-1 text-[10px] font-semibold"
                            >
                                + File
                            </button>
                        )}
                        {onUpload && (
                            <button
                                type="button"
                                onClick={() => onUpload(activeDirectory)}
                                className="hover:bg-muted rounded-md border px-2 py-1 text-[10px] font-semibold"
                            >
                                Unggah aset
                            </button>
                        )}
                    </div>
                )}
            </div>

            {!readOnly && selected.length > 0 && (
                <div className="flex flex-wrap items-center gap-2 border-b bg-amber-50 px-3 py-2 text-xs dark:bg-amber-950/30">
                    <span className="font-semibold">
                        {selected.length} dipilih
                    </span>
                    {onBatchMove && (
                        <button
                            type="button"
                            onClick={() => onBatchMove(selected)}
                            className="rounded-md border px-2 py-1 text-[10px] font-semibold"
                        >
                            Pindahkan
                        </button>
                    )}
                    {onBatchDelete && (
                        <button
                            type="button"
                            onClick={() => onBatchDelete(selected)}
                            className="rounded-md border border-red-300 px-2 py-1 text-[10px] font-semibold text-red-700"
                        >
                            Hapus
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => setChecked(new Set())}
                        className="text-muted-foreground rounded-md px-2 py-1 text-[10px] font-semibold"
                    >
                        Bersihkan pilihan
                    </button>
                </div>
            )}

            <ul
                className="min-h-0 flex-1 overflow-y-auto p-2"
                aria-label="Daftar file proyek"
            >
                {visible.length === 0 ? (
                    <li className="text-muted-foreground px-3 py-6 text-center text-xs">
                        Tidak ada file yang cocok.
                    </li>
                ) : (
                    renderNode(tree, 0)
                )}
            </ul>

            <p className="text-muted-foreground border-t px-3 py-2 text-[10px]">
                {visible.length} dari {files.length} file ditampilkan. Aktif:{' '}
                {activeDirectory === '' ? 'root' : activeDirectory}
            </p>
        </div>
    );
}
