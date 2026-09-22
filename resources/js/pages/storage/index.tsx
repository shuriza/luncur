import { Head, router } from '@inertiajs/react';
import { Database, HardDrive, RefreshCcw, ShieldCheck } from 'lucide-react';

type RetentionPlan = {
    candidates: Array<{ id: string; size: number; reason: string }>;
    reclaimable: number;
    protected: number;
};

type ProjectUsage = {
    id: string;
    name: string;
    slug: string;
    isTrashed: boolean;
    usage: number;
    deployments: number;
    retention: RetentionPlan;
};

type Props = {
    quota: {
        used: number;
        reserved: number;
        limit: number;
        remaining: number;
        percent: number;
    };
    freeSpace: number | null;
    projects: ProjectUsage[];
};

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    if (bytes < 1024 * 1024 * 1024)
        return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    return `${(bytes / 1024 / 1024 / 1024).toFixed(2)} GB`;
}

export default function StorageIndex({ quota, freeSpace, projects }: Props) {
    return (
        <>
            <Head title="Penyimpanan" />
            <div className="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-5 px-4 py-5 sm:px-6 lg:py-8">
                <div>
                    <h1 className="font-display flex items-center gap-2 text-2xl font-bold">
                        <HardDrive className="size-5 text-blue-600" />{' '}
                        Penyimpanan
                    </h1>
                    <p className="text-muted-foreground mt-1 text-sm">
                        Setiap revisi disimpan permanen, jadi semuanya dihitung.
                        Luncur tidak menghapus riwayat secara otomatis.
                    </p>
                </div>

                <section className="luncur-card space-y-3 rounded-2xl p-5">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <p className="text-sm font-bold">
                            {formatBytes(quota.used + quota.reserved)} dari{' '}
                            {formatBytes(quota.limit)}
                        </p>
                        <p className="text-muted-foreground text-xs">
                            {quota.percent}% terpakai
                        </p>
                    </div>
                    <div
                        className="h-2 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800"
                        role="progressbar"
                        aria-valuenow={quota.percent}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-label="Pemakaian penyimpanan"
                    >
                        <div
                            className={`h-full ${quota.percent > 90 ? 'bg-red-500' : 'bg-blue-600'}`}
                            style={{ width: `${quota.percent}%` }}
                        />
                    </div>
                    <dl className="text-muted-foreground grid grid-cols-2 gap-2 text-xs sm:grid-cols-4">
                        <div>
                            <dt>Terpakai</dt>
                            <dd className="text-foreground font-bold">
                                {formatBytes(quota.used)}
                            </dd>
                        </div>
                        <div>
                            <dt>Direservasi</dt>
                            <dd className="text-foreground font-bold">
                                {formatBytes(quota.reserved)}
                            </dd>
                        </div>
                        <div>
                            <dt>Sisa kuota</dt>
                            <dd className="text-foreground font-bold">
                                {formatBytes(quota.remaining)}
                            </dd>
                        </div>
                        <div>
                            <dt>Ruang disk host</dt>
                            <dd className="text-foreground font-bold">
                                {freeSpace === null
                                    ? 'Tidak diketahui'
                                    : formatBytes(freeSpace)}
                            </dd>
                        </div>
                    </dl>
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={() =>
                                router.post(
                                    '/storage/inspect',
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                            className="inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold"
                        >
                            <ShieldCheck className="size-3.5" /> Periksa
                            konsistensi
                        </button>
                        <button
                            type="button"
                            onClick={() =>
                                router.post(
                                    '/storage/prune',
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                            className="inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold"
                        >
                            <RefreshCcw className="size-3.5" /> Bersihkan berkas
                            sementara
                        </button>
                    </div>
                    <p className="text-muted-foreground text-[10px] leading-4">
                        Pembersihan hanya menyentuh berkas sementara dan
                        direktori yatim yang lebih tua dari satu jam. Snapshot
                        yang dirujuk rilis, ruang kerja, atau link aktif tidak
                        pernah dihapus.
                    </p>
                </section>

                <section className="space-y-3">
                    <h2 className="flex items-center gap-2 text-sm font-bold">
                        <Database className="size-4 text-blue-600" /> Pemakaian
                        per proyek
                    </h2>
                    {projects.length === 0 ? (
                        <p className="text-muted-foreground text-xs">
                            Belum ada proyek.
                        </p>
                    ) : (
                        <ul className="space-y-2">
                            {projects.map((project) => (
                                <li
                                    key={project.id}
                                    className="luncur-card rounded-2xl p-4"
                                >
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="text-sm font-bold">
                                            {project.name}
                                        </span>
                                        {project.isTrashed && (
                                            <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                                DI SAMPAH
                                            </span>
                                        )}
                                        <span className="text-muted-foreground ml-auto text-xs">
                                            {project.deployments} revisi ·{' '}
                                            {formatBytes(project.usage)}
                                        </span>
                                    </div>
                                    <p className="text-muted-foreground mt-1.5 text-[11px]">
                                        {project.retention.candidates.length ===
                                        0
                                            ? 'Semua revisi masih dirujuk rilis, ruang kerja, atau link aktif.'
                                            : `${project.retention.candidates.length} revisi tidak dirujuk; simulasi retensi dapat membebaskan ${formatBytes(project.retention.reclaimable)}. Penghapusan tetap manual.`}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}

StorageIndex.layout = {
    breadcrumbs: [{ title: 'Penyimpanan', href: '/storage' }],
};
