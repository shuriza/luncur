import { Head, Link, router } from '@inertiajs/react';
import {
    index as storageIndex,
    inspect as inspectStorage,
    prune as pruneStorage,
} from '@/routes/storage';
import { index as trashIndex } from '@/routes/trash';
import {
    AlertTriangle,
    Database,
    HardDrive,
    RefreshCcw,
    ShieldCheck,
} from 'lucide-react';

/**
 * Counts from the last inspect/prune, flashed onto the page by the redirect.
 * A full scan on every load would be far too expensive, so this is null until
 * the owner asks for one.
 */
type Maintenance = {
    orphan_directories: number;
    orphan_project_directories: number;
    missing_directories: number;
    incomplete_directories: number;
    stale_staging: number;
    stale_exports: number;
    stale_backups: number;
    stale_incoming: number;
    cleaned: number | null;
    kept: number | null;
};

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
    maintenance: Maintenance | null;
    projects: ProjectUsage[];
};

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    if (bytes < 1024 * 1024 * 1024)
        return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    return `${(bytes / 1024 / 1024 / 1024).toFixed(2)} GB`;
}

/**
 * The maintenance categories, in the order the page reports them.
 *
 * `scope` marks where a category can be observed at all: snapshot directories
 * are attributable to an account through their project row, while staging,
 * exports, backups, and parked uploads are named with random identifiers and
 * belong to nobody in particular — a scoped run can neither see nor delete
 * them, so they are only ever reported by the platform-wide operator pass.
 */
const categories: Array<{
    key: keyof Omit<Maintenance, 'cleaned' | 'kept'>;
    label: string;
    scope: 'akun' | 'platform';
    /** Files missing from a snapshot: real data loss, not leftover space. */
    loss?: boolean;
}> = [
    {
        key: 'orphan_directories',
        label: 'Direktori revisi tanpa baris',
        scope: 'akun',
    },
    {
        key: 'orphan_project_directories',
        label: 'Direktori proyek tanpa baris',
        scope: 'akun',
    },
    {
        key: 'missing_directories',
        label: 'Baris tanpa direktori',
        scope: 'akun',
        loss: true,
    },
    {
        key: 'incomplete_directories',
        label: 'Snapshot tidak lengkap',
        scope: 'akun',
        loss: true,
    },
    {
        key: 'stale_staging',
        label: 'Staging lama',
        scope: 'platform',
    },
    {
        key: 'stale_exports',
        label: 'Ekspor lama',
        scope: 'platform',
    },
    {
        key: 'stale_backups',
        label: 'Cadangan lama',
        scope: 'platform',
    },
    {
        key: 'stale_incoming',
        label: 'Unggahan tertinggal',
        scope: 'platform',
    },
];

export default function StorageIndex({
    quota,
    freeSpace,
    maintenance,
    projects,
}: Props) {
    const lossy =
        maintenance === null
            ? 0
            : maintenance.missing_directories +
              maintenance.incomplete_directories;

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
                        Revisi bersifat tetap: satu revisi hanya hilang bersama
                        proyeknya. Proyek di sampah dibersihkan otomatis oleh{' '}
                        <code className="font-mono text-[11px]">
                            luncur:purge-trash
                        </code>{' '}
                        setelah jendela retensi, atau lebih awal dari halaman
                        Sampah.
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
                                    inspectStorage.url(),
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
                                    pruneStorage.url(),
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
                        Kedua tombol di atas hanya bekerja pada artefak milik
                        akun ini: direktori snapshot yang dapat ditelusuri lewat
                        proyek Anda. Snapshot yang dirujuk rilis, ruang kerja,
                        atau link aktif tidak pernah dihapus, dan pembersihan
                        hanya menyentuh artefak yang lebih tua dari satu jam.
                        Staging, ekspor, cadangan, dan unggahan tertinggal tidak
                        dapat dipetakan ke satu akun, jadi hanya operator yang
                        dapat membersihkannya.
                    </p>
                </section>

                {maintenance !== null && (
                    <section
                        className="luncur-card space-y-3 rounded-2xl p-5"
                        aria-label="Hasil pemeriksaan penyimpanan"
                    >
                        <h2 className="flex items-center gap-2 text-sm font-bold">
                            {lossy > 0 ? (
                                <AlertTriangle className="size-4 text-red-600" />
                            ) : (
                                <ShieldCheck className="size-4 text-blue-600" />
                            )}
                            Hasil pemeriksaan terakhir
                        </h2>
                        {maintenance.cleaned !== null && (
                            <p className="text-xs font-semibold">
                                {maintenance.cleaned} artefak dibersihkan,{' '}
                                {maintenance.kept} masih dipakai atau terlalu
                                baru.
                            </p>
                        )}
                        <dl className="grid grid-cols-2 gap-2 text-xs sm:grid-cols-4">
                            {categories.map((category) => {
                                const count = maintenance[category.key];

                                return (
                                    <div
                                        key={category.key}
                                        className={
                                            category.loss && count > 0
                                                ? 'rounded-lg bg-red-50 px-2 py-1.5 dark:bg-red-950/40'
                                                : undefined
                                        }
                                    >
                                        <dt className="text-muted-foreground text-[10px]">
                                            {category.label}
                                        </dt>
                                        <dd
                                            className={`font-bold ${category.loss && count > 0 ? 'text-red-700 dark:text-red-300' : ''}`}
                                        >
                                            {count}
                                            <span className="text-muted-foreground ml-1 text-[9px] font-normal">
                                                {category.scope === 'akun'
                                                    ? 'akun ini'
                                                    : 'platform'}
                                            </span>
                                        </dd>
                                    </div>
                                );
                            })}
                        </dl>
                        {lossy > 0 && (
                            <p className="rounded-lg bg-red-50 px-2 py-1.5 text-[11px] text-red-800 dark:bg-red-950/60 dark:text-red-300">
                                Ada snapshot yang berkasnya hilang dari disk.
                                Isinya tidak dapat dipulihkan dari sini —
                                pulihkan dari cadangan portabel bila ada, atau
                                unggah ulang.
                            </p>
                        )}
                    </section>
                )}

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
                                            : `${project.retention.candidates.length} revisi tidak dirujuk (${formatBytes(project.retention.reclaimable)}). Tidak ada yang menghapus satu revisi saja: ruang itu baru bebas bila proyeknya dihapus.`}
                                    </p>
                                    {project.isTrashed && (
                                        <p className="text-muted-foreground mt-1 text-[10px]">
                                            Proyek ini di sampah; seluruh
                                            berkasnya dibebaskan oleh
                                            luncur:purge-trash setelah jendela
                                            retensi, atau dengan{' '}
                                            <Link
                                                href={trashIndex()}
                                                className="font-semibold text-blue-700 underline dark:text-blue-300"
                                            >
                                                penghapusan permanen dari
                                                halaman Sampah
                                            </Link>
                                            .
                                        </p>
                                    )}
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
    breadcrumbs: [{ title: 'Penyimpanan', href: storageIndex() }],
};
