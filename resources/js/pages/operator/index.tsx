import { Head, router } from '@inertiajs/react';
import { AlertTriangle, ServerCog } from 'lucide-react';
import { useState } from 'react';

type OperatorProject = {
    id: string;
    name: string;
    slug: string;
    owner: string | null;
    isSuspended: boolean;
    reason: string | null;
    suspendedAt: string | null;
    deployments: number;
};

type Props = {
    projects: OperatorProject[];
    storage: {
        orphan_directories: string[];
        missing_directories: string[];
        incomplete_directories: string[];
        stale_staging: string[];
        stale_exports: string[];
    };
    freeSpace: number | null;
    queuedJobs: number;
    failedJobs: number;
    counts: {
        projects: number;
        trashed: number;
        suspended: number;
        deployments: number;
    };
};

function formatBytes(bytes: number | null): string {
    if (bytes === null) return 'Tidak diketahui';
    if (bytes < 1024 * 1024 * 1024)
        return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    return `${(bytes / 1024 / 1024 / 1024).toFixed(2)} GB`;
}

export default function OperatorIndex({
    projects,
    storage,
    freeSpace,
    queuedJobs,
    failedJobs,
    counts,
}: Props) {
    const [reasons, setReasons] = useState<Record<string, string>>({});

    const issues =
        storage.orphan_directories.length +
        storage.missing_directories.length +
        storage.incomplete_directories.length +
        storage.stale_staging.length +
        storage.stale_exports.length;

    function suspend(project: OperatorProject) {
        const reason = (reasons[project.id] ?? '').trim();
        if (reason === '') return;

        router.post(
            `/operator/projects/${project.id}/suspend`,
            { reason },
            { preserveScroll: true },
        );
    }

    return (
        <>
            <Head title="Operator" />
            <div className="mx-auto flex w-full max-w-4xl flex-1 flex-col gap-5 px-4 py-5 sm:px-6 lg:py-8">
                <div>
                    <h1 className="font-display flex items-center gap-2 text-2xl font-bold">
                        <ServerCog className="size-5 text-blue-600" /> Panel
                        operator
                    </h1>
                    <p className="text-muted-foreground mt-1 text-sm">
                        Hanya akun yang terdaftar sebagai operator. Kewenangan
                        ini mengatur status layanan dan tidak memberi akses
                        otomatis ke isi website privat.
                    </p>
                </div>

                <section className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {(
                        [
                            ['Proyek', counts.projects],
                            ['Revisi', counts.deployments],
                            ['Di sampah', counts.trashed],
                            ['Ditangguhkan', counts.suspended],
                            ['Antrean job', queuedJobs],
                            ['Job gagal', failedJobs],
                            ['Ruang disk', formatBytes(freeSpace)],
                            ['Masalah storage', issues],
                        ] as Array<[string, string | number]>
                    ).map(([label, value]) => (
                        <div
                            key={label}
                            className="luncur-card rounded-2xl p-4"
                        >
                            <p className="text-muted-foreground text-[11px] font-semibold uppercase">
                                {label}
                            </p>
                            <p className="font-display mt-1 text-xl font-extrabold">
                                {value}
                            </p>
                        </div>
                    ))}
                </section>

                {issues > 0 && (
                    <section className="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-xs dark:border-amber-800 dark:bg-amber-950/40">
                        <p className="flex items-center gap-2 font-bold">
                            <AlertTriangle className="size-4" /> Penyimpanan
                            perlu diperiksa
                        </p>
                        <ul className="mt-2 space-y-1">
                            <li>
                                Direktori yatim:{' '}
                                {storage.orphan_directories.length}
                            </li>
                            <li>
                                Direktori hilang:{' '}
                                {storage.missing_directories.length}
                            </li>
                            <li>
                                Snapshot tidak lengkap:{' '}
                                {storage.incomplete_directories.length}
                            </li>
                            <li>
                                Staging lama: {storage.stale_staging.length}
                            </li>
                            <li>
                                Berkas ekspor lama:{' '}
                                {storage.stale_exports.length}
                            </li>
                        </ul>
                    </section>
                )}

                <section className="space-y-3">
                    <h2 className="text-sm font-bold">Penangguhan proyek</h2>
                    <p className="text-muted-foreground text-xs">
                        Penangguhan menghentikan pelayanan publik tanpa
                        menghapus file, dan tercatat sebagai aktivitas proyek.
                    </p>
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
                                    <span className="text-muted-foreground font-mono text-[11px]">
                                        /s/{project.slug}/
                                    </span>
                                    {project.isSuspended && (
                                        <span className="rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700 dark:bg-red-950 dark:text-red-300">
                                            DITANGGUHKAN
                                        </span>
                                    )}
                                    <span className="text-muted-foreground ml-auto text-[11px]">
                                        {project.owner}
                                    </span>
                                </div>
                                {project.isSuspended ? (
                                    <>
                                        {project.reason && (
                                            <p className="mt-1.5 text-xs">
                                                {project.reason}
                                            </p>
                                        )}
                                        <p className="text-muted-foreground mt-1 text-[11px]">
                                            Sejak{' '}
                                            {project.suspendedAt
                                                ? new Date(
                                                      project.suspendedAt,
                                                  ).toLocaleString('id-ID')
                                                : '—'}
                                        </p>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.post(
                                                    `/operator/projects/${project.id}/resume`,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="hover:bg-muted mt-3 rounded-lg border px-3 py-1.5 text-xs font-semibold"
                                        >
                                            Buka penangguhan
                                        </button>
                                    </>
                                ) : (
                                    <div className="mt-3 flex flex-wrap gap-2">
                                        <input
                                            value={reasons[project.id] ?? ''}
                                            onChange={(event) =>
                                                setReasons((current) => ({
                                                    ...current,
                                                    [project.id]:
                                                        event.target.value,
                                                }))
                                            }
                                            placeholder="Alasan penangguhan"
                                            aria-label={`Alasan penangguhan ${project.name}`}
                                            className="min-w-0 flex-1 rounded-lg border px-3 py-1.5 text-xs"
                                        />
                                        <button
                                            type="button"
                                            disabled={
                                                (
                                                    reasons[project.id] ?? ''
                                                ).trim() === ''
                                            }
                                            onClick={() => suspend(project)}
                                            className="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-bold text-red-700 disabled:opacity-50"
                                        >
                                            Tangguhkan
                                        </button>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
            </div>
        </>
    );
}

OperatorIndex.layout = {
    breadcrumbs: [{ title: 'Operator', href: '/operator' }],
};
