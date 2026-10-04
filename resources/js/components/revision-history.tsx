import { Link } from '@inertiajs/react';
import {
    Archive,
    Download,
    Eye,
    GitCompareArrows,
    History,
    RotateCcw,
    Rocket,
} from 'lucide-react';
import { download as backupDownload } from '@/actions/App/Http/Controllers/ProjectBackupController';
import {
    compare as compareDeployment,
    download as downloadDeployment,
    preview as previewDeployment,
} from '@/routes/deployments';

export type Revision = {
    id: string;
    source: string;
    originalName: string | null;
    note: string | null;
    fileCount: number;
    totalSize: number;
    status: string;
    failureReason: string | null;
    publishedAt: string | null;
    actor: string | null;
    isWorking: boolean;
    isPublished: boolean;
    heartbeatAt?: string | null;
    ageSeconds?: number;
};

type Props = {
    projectSlug: string;
    projectId: string;
    revisions: Revision[];
    pagination: {
        currentPage: number;
        lastPage: number;
        prevUrl: string | null;
        nextUrl: string | null;
        total: number;
    };
    onPublish: (revision: Revision) => void;
    onRestore: (revision: Revision) => void;
    busy: boolean;
    canPublish: boolean;
    canUpdate?: boolean;
};

const sourceLabel: Record<string, string> = {
    upload: 'Unggahan',
    editor: 'Editor',
    restore: 'Pemulihan',
    duplicate: 'Duplikasi',
};

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

export default function RevisionHistory({
    projectSlug,
    projectId,
    revisions,
    pagination,
    onPublish,
    onRestore,
    busy,
    canPublish,
    canUpdate = true,
}: Props) {
    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-muted-foreground text-xs">
                    {pagination.total} revisi tersimpan. Setiap perubahan
                    menghasilkan snapshot baru.
                </p>
                {pagination.lastPage > 1 && (
                    <nav
                        className="flex items-center gap-2 text-xs"
                        aria-label="Navigasi riwayat"
                    >
                        {pagination.prevUrl ? (
                            <Link
                                href={pagination.prevUrl}
                                preserveScroll
                                className="hover:bg-muted rounded-md border px-2 py-1 font-semibold"
                            >
                                Sebelumnya
                            </Link>
                        ) : (
                            <span className="text-muted-foreground rounded-md border px-2 py-1 opacity-50">
                                Sebelumnya
                            </span>
                        )}
                        <span className="text-muted-foreground">
                            {pagination.currentPage} / {pagination.lastPage}
                        </span>
                        {pagination.nextUrl ? (
                            <Link
                                href={pagination.nextUrl}
                                preserveScroll
                                className="hover:bg-muted rounded-md border px-2 py-1 font-semibold"
                            >
                                Berikutnya
                            </Link>
                        ) : (
                            <span className="text-muted-foreground rounded-md border px-2 py-1 opacity-50">
                                Berikutnya
                            </span>
                        )}
                    </nav>
                )}
            </div>

            <ul className="space-y-2">
                {revisions.map((revision) => (
                    <li
                        key={revision.id}
                        className="luncur-card flex flex-wrap items-start gap-3 rounded-2xl p-4"
                    >
                        <History className="mt-0.5 size-4 shrink-0 text-blue-600" />
                        <div className="min-w-0 flex-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <p className="text-sm font-bold">
                                    {sourceLabel[revision.source] ??
                                        revision.source}
                                </p>
                                {revision.isWorking && (
                                    <span className="rounded-full bg-blue-50 px-2 py-0.5 text-[10px] font-bold text-blue-700 dark:bg-blue-950 dark:text-blue-300">
                                        RUANG KERJA
                                    </span>
                                )}
                                {revision.isPublished && (
                                    <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">
                                        PUBLIK
                                    </span>
                                )}
                                {revision.status === 'processing' && (
                                    <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-bold text-amber-700 dark:bg-amber-950 dark:text-amber-300">
                                        SEDANG DISIAPKAN
                                    </span>
                                )}
                                {revision.status === 'failed' && (
                                    <span className="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700 dark:bg-red-950 dark:text-red-300">
                                        GAGAL
                                    </span>
                                )}
                            </div>
                            <p className="text-muted-foreground mt-1 text-xs">
                                {revision.publishedAt
                                    ? new Date(
                                          revision.publishedAt,
                                      ).toLocaleString('id-ID')
                                    : 'Waktu belum tersedia'}{' '}
                                · {revision.fileCount} file ·{' '}
                                {formatBytes(revision.totalSize)}
                                {revision.actor ? ` · ${revision.actor}` : ''}
                            </p>
                            {revision.status === 'failed' &&
                                revision.failureReason && (
                                    <p className="mt-1.5 rounded-lg bg-red-50 px-2 py-1 text-xs text-red-800 dark:bg-red-950/60 dark:text-red-300">
                                        {revision.failureReason}
                                    </p>
                                )}
                            {revision.status === 'processing' && (
                                <p className="mt-1.5 rounded-lg bg-amber-50 px-2 py-1 text-xs text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                                    Revisi sedang diproses selama{' '}
                                    {Math.floor(
                                        (revision.ageSeconds ?? 0) / 60,
                                    )}{' '}
                                    menit. Heartbeat terakhir{' '}
                                    {revision.heartbeatAt
                                        ? new Date(
                                              revision.heartbeatAt,
                                          ).toLocaleTimeString('id-ID')
                                        : 'belum tersedia'}
                                    . Muat ulang halaman untuk status terbaru;
                                    batas tanpa progres 30 menit.
                                </p>
                            )}
                            {revision.status === 'failed' && (
                                <p className="mt-1.5 rounded-lg bg-slate-50 px-2 py-1 text-xs text-slate-700 dark:bg-slate-900">
                                    Berkas sumber tidak disimpan setelah
                                    kegagalan. Unggah ulang arsip membuat revisi
                                    baru; riwayat ini tetap untuk audit.
                                </p>
                            )}
                            {revision.note && (
                                <p className="mt-1.5 text-xs">
                                    {revision.note}
                                </p>
                            )}
                            {revision.originalName && (
                                <p className="text-muted-foreground mt-1 truncate font-mono text-[10px]">
                                    {revision.originalName}
                                </p>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-1.5">
                            {canUpdate &&
                                canPublish &&
                                !revision.isPublished &&
                                revision.status === 'ready' && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => onPublish(revision)}
                                        className="inline-flex items-center gap-1 rounded-lg bg-blue-600 px-2.5 py-1.5 text-[10px] font-bold text-white disabled:opacity-50"
                                    >
                                        <Rocket className="size-3" />{' '}
                                        Publikasikan
                                    </button>
                                )}
                            {canUpdate &&
                                !revision.isWorking &&
                                revision.status === 'ready' && (
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => onRestore(revision)}
                                        className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2.5 py-1.5 text-[10px] font-semibold disabled:opacity-50"
                                    >
                                        <RotateCcw className="size-3" />{' '}
                                        Pulihkan
                                    </button>
                                )}
                            {revision.status === 'ready' && (
                                <>
                                    <a
                                        href={previewDeployment.url({
                                            project: projectSlug,
                                            deployment: revision.id,
                                        })}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2.5 py-1.5 text-[10px] font-semibold"
                                    >
                                        <Eye className="size-3" /> Pratinjau
                                    </a>
                                    <Link
                                        href={compareDeployment.url([
                                            projectSlug,
                                            revision.id,
                                        ])}
                                        className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2.5 py-1.5 text-[10px] font-semibold"
                                    >
                                        <GitCompareArrows className="size-3" />{' '}
                                        Bandingkan
                                    </Link>
                                    <a
                                        href={downloadDeployment.url([
                                            projectSlug,
                                            revision.id,
                                        ])}
                                        className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2.5 py-1.5 text-[10px] font-semibold"
                                    >
                                        <Download className="size-3" /> ZIP
                                    </a>
                                    {/*
                                        Portable backup: the archive carries a
                                        versioned manifest and the serving
                                        configuration, so it can be imported as
                                        a new draft instead of only unzipped by
                                        hand.
                                    */}
                                    <a
                                        href={backupDownload.url({
                                            project: projectId,
                                            deployment: revision.id,
                                        })}
                                        className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2.5 py-1.5 text-[10px] font-semibold"
                                    >
                                        <Archive className="size-3" /> Cadangan
                                    </a>
                                </>
                            )}
                        </div>
                    </li>
                ))}
            </ul>

            <p className="text-muted-foreground text-[10px]">
                Proyek {projectId.slice(0, 8)} · riwayat tidak pernah ditimpa.
            </p>
        </div>
    );
}
