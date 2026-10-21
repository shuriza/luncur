import { Head, router, usePage } from '@inertiajs/react';
import { AlertTriangle, RefreshCcw, ServerCog, Trash2 } from 'lucide-react';
import { useState } from 'react';
import AccountPlanController from '@/actions/App/Http/Controllers/AccountPlanController';
import {
    index as operatorIndex,
    purge as purgeProject,
    resume as resumeProject,
    suspend as suspendProject,
} from '@/routes/operator';
import { prune as prunePlatform } from '@/routes/operator/storage';

type OperatorProject = {
    id: string;
    name: string;
    slug: string;
    owner: string | null;
    isSuspended: boolean;
    isTrashed: boolean;
    reason: string | null;
    suspendedAt: string | null;
    deployments: number;
};
type OperatorAccount = {
    id: number;
    name: string;
    email: string;
    plan: string;
    effectivePlan: string;
    paymentStatus: string | null;
    override: string | null;
    overrideReason: string | null;
    overrideAt: string | null;
    projects: number;
};

type PlanOption = {
    id: string;
    label: string;
    projects: number;
    storage_bytes: number;
    collaboration: boolean;
};

type AuditEvent = {
    id: number;
    action: string;
    label: string;
    isPlatform: boolean;
    details: Record<string, unknown>;
    actor: string | null;
    project: string | null;
    createdAt: string | null;
};

type AuditPage = {
    data: AuditEvent[];
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

type Props = {
    projects: OperatorProject[];
    accounts: OperatorAccount[];
    planOptions: PlanOption[];
    audit: AuditPage;
    auditFilters: { action: string; project: string };
    auditActions: Array<{ value: string; label: string }>;
    readiness: {
        status: string;
        ready: boolean;
        checks: Record<
            string,
            { status: string; severity: string; detail: string }
        >;
    };

    storage: {
        orphan_directories: string[];
        orphan_project_directories: string[];
        missing_directories: string[];
        incomplete_directories: string[];
        stale_staging: string[];
        stale_exports: string[];
        stale_backups: string[];
        stale_incoming: string[];
    };
    freeSpace: number | null;
    queuedJobs: number;
    failedJobs: number;
    counts: {
        projects: number;
        trashed: number;
        suspended: number;
        deployments: number;
        processing: number;
        failed: number;
        oldestProcessingSeconds: number | null;
    };
};

/**
 * The same checks `/readyz` answers and `luncur:doctor` prints. The verdict is
 * shared, so a degraded advisory component — a log mailer — reads as "needs
 * attention" here without claiming the instance has stopped serving.
 */
const READINESS_LABELS: Record<string, string> = {
    database: 'Basis data',
    storage: 'Penyimpanan',
    queue: 'Antrean',
    mail: 'Email',
};

const READINESS_STATUS_LABELS: Record<string, string> = {
    ok: 'Sehat',
    degraded: 'Perlu perhatian',
    down: 'Tidak tersedia',
};

const SEVERITY_LABELS: Record<string, string> = {
    critical: 'kritis',
    advisory: 'peringatan',
};

function readinessStatusClass(status: string): string {
    if (status === 'down')
        return 'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300';
    if (status === 'degraded')
        return 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300';

    return 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300';
}

function formatBytes(bytes: number | null): string {
    if (bytes === null) return 'Tidak diketahui';
    if (bytes < 1024 * 1024 * 1024)
        return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    return `${(bytes / 1024 / 1024 / 1024).toFixed(2)} GB`;
}

export default function OperatorIndex({
    projects,
    accounts,
    planOptions,
    audit,
    auditFilters,
    auditActions,
    readiness,
    storage,
    freeSpace,
    queuedJobs,
    failedJobs,
    counts,
}: Props) {
    const { flash } = usePage().props;
    const [reasons, setReasons] = useState<Record<string, string>>({});
    const [pruning, setPruning] = useState(false);
    const [auditAction, setAuditAction] = useState(auditFilters.action);
    const [auditProject, setAuditProject] = useState(auditFilters.project);

    const issues =
        storage.orphan_directories.length +
        storage.orphan_project_directories.length +
        storage.missing_directories.length +
        storage.incomplete_directories.length +
        storage.stale_staging.length +
        storage.stale_exports.length +
        storage.stale_backups.length +
        storage.stale_incoming.length;

    /**
     * The categories the maintenance pass reports, in the order it removes
     * them. Every one is listed: leaving a category out of this panel let it
     * grow unnoticed while the total still looked clean.
     */
    const categories: Array<[string, string[]]> = [
        ['Direktori revisi tanpa baris', storage.orphan_directories],
        ['Direktori proyek tanpa baris', storage.orphan_project_directories],
        ['Baris tanpa direktori', storage.missing_directories],
        ['Snapshot tidak lengkap', storage.incomplete_directories],
        ['Staging lama', storage.stale_staging],
        ['Ekspor lama', storage.stale_exports],
        ['Cadangan lama', storage.stale_backups],
        ['Unggahan tertinggal', storage.stale_incoming],
    ];

    /**
     * Platform-wide maintenance pass.
     *
     * The owner-scoped pass on the storage page can only reach artefacts
     * attributable to one account; staging, exports, backups, and parked
     * uploads carry random identifiers and belong to nobody, so sweeping them
     * is an operator action. The counts come back in the flash message.
     */
    function runPlatformPrune() {
        if (
            !window.confirm(
                'Jalankan pembersihan platform? Artefak yang terbukti tidak dirujuk dan lebih tua dari satu jam akan dihapus untuk seluruh akun.',
            )
        ) {
            return;
        }

        router.post(
            prunePlatform.url(),
            {},
            {
                preserveScroll: true,
                onStart: () => setPruning(true),
                onFinish: () => setPruning(false),
            },
        );
    }

    function changePlan(account: OperatorAccount, plan: string) {
        router.patch(
            AccountPlanController.change.url(account.id),
            { plan },
            {
                preserveScroll: true,
            },
        );
    }

    function setOverride(
        account: OperatorAccount,
        plan: string,
        reason: string,
    ) {
        router.patch(
            AccountPlanController.setOverride.url(account.id),
            { plan, reason },
            { preserveScroll: true },
        );
    }

    function clearOverride(account: OperatorAccount) {
        router.delete(AccountPlanController.clearOverride.url(account.id), {
            preserveScroll: true,
        });
    }

    /**
     * Permanently removing a tenant's project is the most consequential action
     * on this panel, so it is a deliberate two-step: the project must already
     * be in the trash, and the operator confirms the irreversible part.
     */
    function purge(project: OperatorProject) {
        if (
            !window.confirm(
                `Hapus permanen “${project.name}”? Seluruh file dan riwayatnya ikut terhapus dan tidak dapat dipulihkan.`,
            )
        ) {
            return;
        }

        router.delete(purgeProject.url(project.id), {
            preserveScroll: true,
        });
    }

    function suspend(project: OperatorProject) {
        const reason = (reasons[project.id] ?? '').trim();
        if (reason === '') return;

        router.post(
            suspendProject.url(project.id),
            { reason },
            { preserveScroll: true },
        );
    }

    function applyAuditFilter(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        router.get(
            operatorIndex.url({
                query: {
                    audit_action: auditAction,
                    audit_project: auditProject,
                },
            }),
            {},
            { preserveScroll: true, preserveState: true, replace: true },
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

                {/*
                    One banner for every action on this page: suspend, resume,
                    and the platform maintenance pass. The maintenance pass
                    reports how many artefacts it removed and how many it kept,
                    so the numbers are read from the message the controller
                    flashes.
                */}
                {flash.success && (
                    <p className="rounded-2xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300">
                        {flash.success}
                    </p>
                )}
                {flash.error && (
                    <p className="rounded-2xl border border-red-300 bg-red-50 px-4 py-3 text-xs font-semibold text-red-800 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300">
                        {flash.error}
                    </p>
                )}

                <section className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    {(
                        [
                            ['Proyek', counts.projects],
                            ['Revisi', counts.deployments],
                            ['Di sampah', counts.trashed],
                            ['Ditangguhkan', counts.suspended],
                            ['Antrean job', queuedJobs],
                            ['Job gagal', failedJobs],
                            ['Revisi diproses', counts.processing],
                            ['Revisi gagal', counts.failed],
                            [
                                'Tertahan terlama',
                                counts.oldestProcessingSeconds === null
                                    ? '—'
                                    : `${Math.floor(counts.oldestProcessingSeconds / 60)} mnt`,
                            ],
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

                <section className="luncur-card space-y-3 rounded-2xl p-5">
                    <h2 className="flex items-center gap-2 text-sm font-bold">
                        {readiness.ready ? (
                            <ServerCog className="size-4 text-blue-600" />
                        ) : (
                            <AlertTriangle className="size-4 text-red-600" />
                        )}
                        Kesiapan instance
                    </h2>
                    <p className="text-muted-foreground text-xs">
                        Laporan yang sama dengan <code>/readyz</code> dan{' '}
                        <code>luncur:doctor</code>. Komponen kritis yang
                        benar-benar tidak tersedia mengeluarkan instance dari
                        rotasi; komponen peringatan tidak.
                    </p>
                    <p className="text-xs font-semibold">
                        {readiness.ready
                            ? 'Siap menerima trafik.'
                            : 'Tidak siap menerima trafik.'}
                    </p>
                    <ul className="space-y-2">
                        {Object.entries(readiness.checks).map(
                            ([key, check]) => (
                                <li
                                    key={key}
                                    className="flex flex-wrap items-center gap-2 rounded-xl border p-2.5 text-xs"
                                >
                                    <span className="font-semibold">
                                        {READINESS_LABELS[key] ?? key}
                                    </span>
                                    <span
                                        className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${readinessStatusClass(check.status)}`}
                                    >
                                        {READINESS_STATUS_LABELS[
                                            check.status
                                        ] ?? check.status}
                                    </span>
                                    <span className="text-muted-foreground text-[10px] uppercase">
                                        {SEVERITY_LABELS[check.severity] ??
                                            check.severity}
                                    </span>
                                    <span className="text-muted-foreground ml-auto text-[11px]">
                                        {check.detail}
                                    </span>
                                </li>
                            ),
                        )}
                    </ul>
                </section>

                <section className="luncur-card space-y-3 rounded-2xl p-5">
                    <h2 className="flex items-center gap-2 text-sm font-bold">
                        {issues > 0 ? (
                            <AlertTriangle className="size-4 text-amber-600" />
                        ) : (
                            <ServerCog className="size-4 text-blue-600" />
                        )}
                        Penyimpanan seluruh platform
                    </h2>
                    <dl className="grid grid-cols-2 gap-2 text-xs sm:grid-cols-4">
                        {categories.map(([label, entries]) => (
                            <div key={label}>
                                <dt className="text-muted-foreground text-[10px]">
                                    {label}
                                </dt>
                                <dd
                                    className={`font-bold ${entries.length > 0 ? 'text-amber-700 dark:text-amber-300' : ''}`}
                                >
                                    {entries.length}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <p className="text-muted-foreground text-[11px] leading-4">
                        Pembersihan platform menghapus artefak yang terbukti
                        tidak dirujuk dan lebih tua dari satu jam — termasuk
                        milik akun lain. Snapshot yang dirujuk rilis, ruang
                        kerja, atau link aktif tidak pernah dihapus, dan tidak
                        ada revisi yang dihapus karena tidak dirujuk.
                    </p>
                    <button
                        type="button"
                        disabled={pruning}
                        onClick={runPlatformPrune}
                        className="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 px-3 py-2 text-xs font-bold text-amber-800 disabled:opacity-50 dark:border-amber-800 dark:text-amber-300"
                    >
                        <RefreshCcw className="size-3.5" />
                        {pruning
                            ? 'Membersihkan…'
                            : 'Bersihkan penyimpanan platform'}
                    </button>
                </section>

                <section className="luncur-card space-y-3 rounded-2xl p-5">
                    <h2 className="text-sm font-bold">Paket akun</h2>
                    <p className="text-muted-foreground text-xs">
                        Operator menetapkan tier yang menentukan batas proyek,
                        penyimpanan, dan kolaborasi. Override entitlement
                        mengalahkan penetapan langsung dan langganan, wajib
                        beralasan, dan dapat dibatalkan.
                    </p>
                    <div className="space-y-2">
                        {accounts.map((account) => (
                            <div
                                key={account.id}
                                className="space-y-2 rounded-xl border p-3"
                            >
                                <div className="flex flex-wrap items-center gap-3">
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-xs font-bold">
                                            {account.email}
                                        </p>
                                        <p className="text-muted-foreground text-[11px]">
                                            {account.name} · {account.projects}{' '}
                                            proyek
                                        </p>
                                        <p className="text-muted-foreground text-[11px]">
                                            Paket efektif:{' '}
                                            {account.effectivePlan}
                                            {account.effectivePlan !==
                                                account.plan &&
                                                ` (penetapan: ${account.plan})`}
                                            {account.paymentStatus &&
                                                ` · pembayaran: ${account.paymentStatus}`}
                                        </p>
                                    </div>
                                    <select
                                        value={account.plan}
                                        onChange={(event) =>
                                            changePlan(
                                                account,
                                                event.target.value,
                                            )
                                        }
                                        aria-label={`Paket ${account.email}`}
                                        className="rounded-lg border px-2 py-1.5 text-xs"
                                    >
                                        {planOptions.map((plan) => (
                                            <option
                                                key={plan.id}
                                                value={plan.id}
                                            >
                                                {plan.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                {account.override !== null && (
                                    <div className="flex flex-wrap items-center gap-2 rounded-lg border border-amber-300 bg-amber-50 p-2 text-[11px] text-amber-900 dark:bg-amber-950/30 dark:text-amber-100">
                                        <AlertTriangle className="size-3" />
                                        Override: {account.override}
                                        {account.overrideReason
                                            ? ` — ${account.overrideReason}`
                                            : ''}
                                        <button
                                            type="button"
                                            onClick={() =>
                                                clearOverride(account)
                                            }
                                            className="ml-auto rounded-lg border px-2 py-0.5 font-semibold"
                                        >
                                            Batalkan override
                                        </button>
                                    </div>
                                )}
                                <div className="flex flex-wrap items-center gap-2">
                                    <select
                                        defaultValue=""
                                        onChange={(event) => {
                                            if (event.target.value !== '') {
                                                setOverride(
                                                    account,
                                                    event.target.value,
                                                    'Override operator',
                                                );
                                                event.target.value = '';
                                            }
                                        }}
                                        aria-label={`Override entitlement ${account.email}`}
                                        className="rounded-lg border px-2 py-1 text-[11px]"
                                    >
                                        <option value="">Set override…</option>
                                        {planOptions.map((plan) => (
                                            <option
                                                key={plan.id}
                                                value={plan.id}
                                            >
                                                {plan.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        ))}
                    </div>
                </section>

                <section className="luncur-card space-y-3 rounded-2xl p-5">
                    <h2 className="text-sm font-bold">Audit platform</h2>
                    <p className="text-muted-foreground text-xs">
                        Aktivitas terbaru lintas akun dan proyek. Detail tidak
                        mengandung isi file privat.
                    </p>
                    <form
                        className="flex flex-wrap items-end gap-2"
                        onSubmit={applyAuditFilter}
                    >
                        <label className="space-y-1 text-[11px] font-semibold">
                            <span>Action</span>
                            <select
                                value={auditAction}
                                onChange={(event) =>
                                    setAuditAction(event.target.value)
                                }
                                className="block rounded-lg border px-2 py-1.5 text-xs"
                            >
                                <option value="">Semua action</option>
                                {auditActions.map((action) => (
                                    <option
                                        key={action.value}
                                        value={action.value}
                                    >
                                        {action.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="space-y-1 text-[11px] font-semibold">
                            <span>Project ID</span>
                            <input
                                value={auditProject}
                                onChange={(event) =>
                                    setAuditProject(event.target.value)
                                }
                                placeholder="ULID project"
                                className="block w-56 rounded-lg border px-2 py-1.5 text-xs"
                            />
                        </label>
                        <button
                            type="submit"
                            className="rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-bold text-white"
                        >
                            Filter
                        </button>
                    </form>
                    <ul className="divide-y rounded-xl border">
                        {audit.data.map((event) => (
                            <li key={event.id} className="px-3 py-2.5 text-xs">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-semibold">
                                        {event.label}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {event.actor ?? 'sistem'}
                                    </span>
                                    {event.project && (
                                        <span className="text-muted-foreground">
                                            · {event.project}
                                        </span>
                                    )}
                                    <time className="text-muted-foreground ml-auto text-[10px]">
                                        {event.createdAt
                                            ? new Date(
                                                  event.createdAt,
                                              ).toLocaleString('id-ID')
                                            : '—'}
                                    </time>
                                </div>
                                {Object.keys(event.details).length > 0 && (
                                    <p className="text-muted-foreground mt-1 truncate text-[10px]">
                                        {JSON.stringify(event.details)}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                    {audit.last_page > 1 && (
                        <div className="flex items-center gap-2 text-xs">
                            {audit.prev_page_url ? (
                                <a
                                    className="rounded border px-2 py-1 font-semibold"
                                    href={audit.prev_page_url}
                                >
                                    Sebelumnya
                                </a>
                            ) : null}
                            <span className="text-muted-foreground">
                                {audit.current_page} / {audit.last_page}
                            </span>
                            {audit.next_page_url ? (
                                <a
                                    className="rounded border px-2 py-1 font-semibold"
                                    href={audit.next_page_url}
                                >
                                    Berikutnya
                                </a>
                            ) : null}
                        </div>
                    )}
                </section>

                <section className="space-y-3">
                    <h2 className="text-sm font-bold">
                        Penangguhan dan penghapusan proyek
                    </h2>
                    <p className="text-muted-foreground text-xs">
                        Penangguhan menghentikan pelayanan publik tanpa
                        menghapus file. Penghapusan permanen hanya tersedia
                        untuk proyek yang sudah berada di sampah, dan tercatat
                        sebagai aktivitas platform.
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
                                    {project.isTrashed && (
                                        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                            DI SAMPAH
                                        </span>
                                    )}
                                    <span className="text-muted-foreground ml-auto text-[11px]">
                                        {project.owner}
                                    </span>
                                </div>
                                {project.isTrashed ? (
                                    <button
                                        type="button"
                                        onClick={() => purge(project)}
                                        className="mt-3 inline-flex items-center gap-1 rounded-lg border border-red-300 px-3 py-1.5 text-xs font-bold text-red-700 dark:border-red-800 dark:text-red-300"
                                    >
                                        <Trash2 className="size-3.5" /> Hapus
                                        permanen
                                    </button>
                                ) : project.isSuspended ? (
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
                                                    resumeProject.url(
                                                        project.id,
                                                    ),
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
    breadcrumbs: [{ title: 'Operator', href: operatorIndex() }],
};
