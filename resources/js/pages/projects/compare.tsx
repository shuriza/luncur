import { Head, Link, router } from '@inertiajs/react';
import {
    Archive,
    ArrowLeft,
    ArrowLeftRight,
    Download,
    FileDiff,
    GitCompareArrows,
    RotateCcw,
} from 'lucide-react';
import { useState } from 'react';
import { download as backupDownload } from '@/actions/App/Http/Controllers/ProjectBackupController';
import { dashboard as dashboardRoute } from '@/routes';
import {
    compare as compareDeployment,
    download as downloadDeployment,
    restore as restoreDeployment,
} from '@/routes/deployments';
import { diff as diffDeployment } from '@/routes/deployments';
import { show as projectShow } from '@/routes/projects';

type ChangeStatus = 'added' | 'modified' | 'removed';
type Deployment = {
    id: string;
    source: string;
    publishedAt: string;
    isCurrent: boolean;
};
type Props = {
    project: { id: string; name: string; slug: string };
    deployments: Deployment[];
    baseId: string;
    targetId: string;
    summary: Record<ChangeStatus | 'unchanged', number>;
    changes: {
        path: string;
        status: ChangeStatus;
        beforeSize: number | null;
        afterSize: number | null;
    }[];
    lockVersion: number;
    isWorkingTarget: boolean;
};

const statuses = {
    added: {
        label: 'Ditambahkan',
        color: 'bg-blue-50 text-blue-700 dark:bg-blue-950 dark:text-blue-200',
    },
    modified: {
        label: 'Diubah',
        color: 'bg-amber-50 text-amber-800 dark:bg-amber-950 dark:text-amber-200',
    },
    removed: {
        label: 'Dihapus',
        color: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200',
    },
    unchanged: {
        label: 'Tidak berubah',
        color: 'bg-muted text-muted-foreground',
    },
};
const dates = new Intl.DateTimeFormat('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short',
});
const numbers = new Intl.NumberFormat('id-ID');

function deploymentLabel(deployment: Deployment) {
    return `${dates.format(new Date(deployment.publishedAt))} · ${deployment.source === 'editor' ? 'Editor' : 'Upload'} · ${deployment.id.slice(-6)}${deployment.isCurrent ? ' · Aktif' : ''}`;
}

export default function DeploymentCompare({
    project,
    deployments,
    baseId,
    targetId,
    summary,
    changes,
    lockVersion,
    isWorkingTarget,
}: Props) {
    const [processing, setProcessing] = useState(false);
    const [selected, setSelected] = useState<string[]>([]);
    const [restoreError, setRestoreError] = useState<string | null>(null);

    function toggle(path: string) {
        setSelected((current) =>
            current.includes(path)
                ? current.filter((value) => value !== path)
                : [...current, path],
        );
    }

    /**
     * Restore the checked files from the target revision into the working copy.
     *
     * Only the chosen paths are taken, so restoring one file never discards the
     * rest of the current work. The revision this page was rendered from is sent
     * along, so a stale tab cannot overwrite newer work.
     */
    function restoreSelected() {
        if (selected.length === 0) return;

        router.post(
            restoreDeployment.url([project.id, targetId]),
            { paths: selected, base_version: lockVersion },
            {
                preserveScroll: true,
                onStart: () => {
                    setProcessing(true);
                    setRestoreError(null);
                },
                onError: (errors) =>
                    setRestoreError(
                        errors.paths ??
                            errors.base_version ??
                            'Pemulihan ditolak.',
                    ),
                onSuccess: () => setSelected([]),
                onFinish: () => setProcessing(false),
            },
        );
    }

    function compare(base: string, target: string) {
        router.get(
            compareDeployment.url([project.id, target]),
            { base },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            },
        );
    }

    return (
        <>
            <Head title={`Bandingkan revisi · ${project.name}`} />
            <div
                className="mx-auto flex w-full max-w-[1200px] flex-1 flex-col gap-5 px-4 py-5 sm:px-6 lg:px-8 lg:py-8"
                aria-busy={processing}
            >
                <Link
                    href={projectShow.url(project.id)}
                    className="text-muted-foreground inline-flex w-fit items-center gap-2 text-xs font-semibold hover:text-blue-600"
                >
                    <ArrowLeft className="size-4" /> Kembali ke proyek
                </Link>
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <span className="luncur-kicker">
                            Riwayat deployment
                        </span>
                        <h1 className="font-display mt-3 text-2xl font-extrabold sm:text-3xl">
                            Bandingkan revisi
                        </h1>
                        <p className="text-muted-foreground mt-2 text-sm break-words">
                            {project.name} · Membandingkan file tanpa mengubah
                            website aktif.
                        </p>
                    </div>
                    <GitCompareArrows className="size-8 shrink-0 text-blue-500" />
                </header>

                <section
                    className="luncur-card rounded-3xl p-5 sm:p-6"
                    aria-label="Pilih revisi"
                >
                    <div className="grid items-end gap-4 md:grid-cols-[1fr_auto_1fr]">
                        <div className="min-w-0">
                            <label
                                htmlFor="base-deployment"
                                className="mb-2 block text-xs font-bold"
                            >
                                Revisi asal
                            </label>
                            <select
                                id="base-deployment"
                                value={baseId}
                                disabled={processing}
                                onChange={(event) =>
                                    compare(event.target.value, targetId)
                                }
                                className="bg-background w-full min-w-0 rounded-xl border px-3 py-3 text-sm outline-none focus:ring-2 focus:ring-blue-500 disabled:opacity-50"
                            >
                                {deployments.map((deployment) => (
                                    <option
                                        key={deployment.id}
                                        value={deployment.id}
                                    >
                                        {deploymentLabel(deployment)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <button
                            type="button"
                            disabled={processing || baseId === targetId}
                            onClick={() => compare(targetId, baseId)}
                            className="hover:bg-muted inline-flex items-center justify-center gap-2 rounded-xl border px-4 py-3 text-xs font-semibold disabled:opacity-50"
                        >
                            <ArrowLeftRight className="size-4" /> Tukar
                        </button>
                        <div className="min-w-0">
                            <label
                                htmlFor="target-deployment"
                                className="mb-2 block text-xs font-bold"
                            >
                                Revisi tujuan
                            </label>
                            <select
                                id="target-deployment"
                                value={targetId}
                                disabled={processing}
                                onChange={(event) =>
                                    compare(baseId, event.target.value)
                                }
                                className="bg-background w-full min-w-0 rounded-xl border px-3 py-3 text-sm outline-none focus:ring-2 focus:ring-blue-500 disabled:opacity-50"
                            >
                                {deployments.map((deployment) => (
                                    <option
                                        key={deployment.id}
                                        value={deployment.id}
                                    >
                                        {deploymentLabel(deployment)}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <p className="text-muted-foreground mt-4 text-xs leading-5">
                        Perubahan dihitung dari asal ke tujuan berdasarkan isi
                        file (SHA-256), termasuk file biner. Penggantian nama
                        muncul sebagai file dihapus dan ditambahkan.
                    </p>
                </section>

                <section
                    className="grid grid-cols-2 gap-3 sm:grid-cols-4"
                    aria-label="Ringkasan perubahan"
                >
                    {(
                        Object.keys(statuses) as Array<keyof typeof statuses>
                    ).map((status) => (
                        <div
                            key={status}
                            className="luncur-card rounded-2xl p-4"
                        >
                            <p className="text-muted-foreground text-xs font-semibold">
                                {statuses[status].label}
                            </p>
                            <p className="font-display mt-2 text-2xl font-extrabold">
                                {numbers.format(summary[status])}
                            </p>
                        </div>
                    ))}
                </section>

                <section
                    className="luncur-card overflow-hidden rounded-3xl"
                    aria-label="File yang berubah"
                >
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b p-5">
                        <h2 className="font-display text-lg font-bold">
                            File yang berubah
                        </h2>
                        <a
                            href={downloadDeployment.url([
                                project.id,
                                targetId,
                            ])}
                            download
                            className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-blue-700"
                        >
                            <Download className="size-3.5" /> Unduh ZIP tujuan
                        </a>
                        {/*
                            The portable backup is a different artefact from the
                            plain ZIP: it carries the manifest and serving
                            configuration needed to import the revision as a new
                            project.
                        */}
                        <a
                            href={backupDownload.url({
                                project: project.id,
                                deployment: targetId,
                            })}
                            className="hover:bg-muted inline-flex items-center gap-2 rounded-xl border px-4 py-2.5 text-xs font-semibold"
                        >
                            <Archive className="size-3.5" /> Unduh cadangan
                        </a>
                    </div>
                    {changes.length === 0 ? (
                        <div className="px-6 py-12 text-center">
                            <GitCompareArrows className="mx-auto size-9 text-blue-400" />
                            <h3 className="mt-4 font-bold">
                                Tidak ada perubahan file
                            </h3>
                            <p className="text-muted-foreground mt-2 text-sm">
                                {baseId === targetId
                                    ? 'Kedua pilihan menunjuk revisi yang sama. Pilih revisi lain untuk membandingkan.'
                                    : 'Path dan isi seluruh file identik pada kedua revisi.'}
                            </p>
                        </div>
                    ) : (
                        <ul className="divide-y">
                            {changes.map((change) => (
                                <li
                                    key={change.path}
                                    className="flex flex-col justify-between gap-3 px-5 py-4 sm:flex-row sm:items-center"
                                >
                                    <div className="min-w-0">
                                        <p className="font-mono text-xs font-semibold break-all">
                                            {change.path}
                                        </p>
                                        <p className="text-muted-foreground mt-1.5 text-xs">
                                            Asal:{' '}
                                            {change.beforeSize === null
                                                ? 'Tidak ada'
                                                : `${numbers.format(change.beforeSize)} B`}
                                            {' → '}Tujuan:{' '}
                                            {change.afterSize === null
                                                ? 'Tidak ada'
                                                : `${numbers.format(change.afterSize)} B`}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-2">
                                        {change.status !== 'removed' && (
                                            <label className="inline-flex items-center gap-1.5 text-[10px] font-semibold">
                                                <input
                                                    type="checkbox"
                                                    checked={selected.includes(
                                                        change.path,
                                                    )}
                                                    onChange={() =>
                                                        toggle(change.path)
                                                    }
                                                    aria-label={`Pilih ${change.path} untuk dipulihkan`}
                                                />
                                                Pulihkan
                                            </label>
                                        )}
                                        {change.status === 'modified' && (
                                            <Link
                                                href={diffDeployment.url(
                                                    [project.id, targetId],
                                                    {
                                                        query: {
                                                            base: baseId,
                                                            path: change.path,
                                                        },
                                                    },
                                                )}
                                                className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2.5 py-1 text-[10px] font-semibold"
                                            >
                                                <FileDiff className="size-3" />{' '}
                                                Diff teks
                                            </Link>
                                        )}
                                        <span
                                            className={`w-fit shrink-0 rounded-full px-2.5 py-1 text-[10px] font-bold ${statuses[change.status].color}`}
                                        >
                                            {statuses[change.status].label}
                                        </span>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}

                    {changes.length > 0 && (
                        <div className="flex flex-wrap items-center gap-3 border-t px-5 py-4">
                            <button
                                type="button"
                                disabled={processing || selected.length === 0}
                                onClick={restoreSelected}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-3 py-1.5 text-[11px] font-bold text-white disabled:opacity-50"
                            >
                                <RotateCcw className="size-3.5" />
                                Pulihkan {selected.length} file ke ruang kerja
                            </button>
                            <span className="text-muted-foreground text-[11px]">
                                Hanya file yang dicentang yang disalin. Revisi
                                lain tidak berubah.
                            </span>
                            {restoreError !== null && (
                                <span className="text-[11px] text-red-600">
                                    {restoreError}
                                </span>
                            )}
                        </div>
                    )}
                </section>

                {isWorkingTarget && (
                    <p className="text-muted-foreground text-[11px]">
                        Revisi tujuan sudah menjadi ruang kerja, jadi
                        memulihkannya hanya menyalin ulang isi yang sama.
                    </p>
                )}
            </div>
        </>
    );
}

DeploymentCompare.layout = {
    breadcrumbs: [
        { title: 'Proyek', href: dashboardRoute() },
        { title: 'Perbandingan', href: '#' },
    ],
};
