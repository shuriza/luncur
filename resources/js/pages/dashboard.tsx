import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useAutoAnimate } from '@formkit/auto-animate/react';
import {
    Activity,
    ArrowUpRight,
    FolderOpen,
    Grid2X2,
    HardDrive,
    LayoutList,
    Plus,
    Rocket,
    Search,
    Trash2,
    UploadCloud,
} from 'lucide-react';
import { motion, useReducedMotion } from 'motion/react';
import { ChangeEvent, FormEvent, useEffect, useState } from 'react';
import { toast } from 'sonner';
import ProjectBackupController from '@/actions/App/Http/Controllers/ProjectBackupController';
import { dashboard as dashboardRoute } from '@/routes';
import { index as activityIndex } from '@/routes/activity';
import { index as plansIndex } from '@/routes/plans';
import {
    duplicate as duplicateProject,
    show as projectShow,
    store as storeProject,
} from '@/routes/projects';
import { index as storageIndex } from '@/routes/storage';
import { index as trashIndex } from '@/routes/trash';
import CiPanel from '@/components/ci-panel';
import IntegrationGenerator from '@/components/integration-generator';
import TemplateGallery from '@/components/template-gallery';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

type Project = {
    id: string;
    name: string;
    slug: string;
    lockVersion: number;
    isPublished: boolean;
    isSuspended: boolean;
    publicUrl: string;
    deploymentsCount: number;
    fileCount: number;
    totalSize: number;
    publishedAt: string | null;
    updatedAt: string | null;
};

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

type DashboardProps = {
    projects: Paginated<Project>;
    filters: { q: string; status: string; sort: string; per_page: number };
    stats: {
        projects: number;
        published: number;
        draft: number;
        deployments: number;
        storageBytes: number;
        storageLimit: number;
        trashed: number;
        plan: string;
        planLabel: string;
        projectLimit: number;
    };
    apiBaseUrl: string;
    projectChoices: { id: string; name: string }[];
};

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    if (bytes < 1024 * 1024 * 1024)
        return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    return `${(bytes / 1024 / 1024 / 1024).toFixed(2)} GB`;
}

function formatDate(value: string | null): string {
    if (!value) return 'Belum ada aktivitas';
    return new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' }).format(
        new Date(value),
    );
}

export default function Dashboard({
    projects,
    filters,
    stats,
    apiBaseUrl,
    projectChoices,
}: DashboardProps) {
    const { flash } = usePage().props;
    const reduceMotion = useReducedMotion();
    const [dialogOpen, setDialogOpen] = useState(false);
    const [importing, setImporting] = useState(false);
    const [importError, setImportError] = useState<string | null>(null);
    const [view, setView] = useState<'grid' | 'list'>(() =>
        typeof window !== 'undefined' &&
        window.localStorage.getItem('luncur-view') === 'list'
            ? 'list'
            : 'grid',
    );
    const [query, setQuery] = useState(filters.q);
    const [listRef, enableListAnimation] = useAutoAnimate<HTMLDivElement>({
        duration: 220,
    });
    const form = useForm<{ name: string; slug: string; upload: File | null }>({
        name: '',
        slug: '',
        upload: null,
    });

    useEffect(() => {
        if (flash.success) toast.success(flash.success);
    }, [flash.success]);

    useEffect(() => {
        enableListAnimation(!reduceMotion);
    }, [enableListAnimation, reduceMotion]);

    useEffect(() => {
        window.localStorage.setItem('luncur-view', view);
    }, [view]);

    /*
     * The status, sort, and page-size controls all apply the moment they change,
     * so a search box that waited for Enter read as a dead control: typing a term
     * left the list untouched until the key was pressed. The visit is debounced
     * because every keystroke would otherwise be a request, and Enter still
     * applies immediately.
     */
    useEffect(() => {
        if (query === filters.q) return;

        const timer = window.setTimeout(() => applyFilters(), 300);

        return () => window.clearTimeout(timer);
    }, [query]);

    function applyFilters(overrides: Partial<typeof filters> = {}) {
        const next = { ...filters, ...overrides, q: query };
        const params: Record<string, string> = {};
        if (next.q) params.q = next.q;
        if (next.status !== 'all') params.status = next.status;
        if (next.sort !== 'updated') params.sort = next.sort;
        if (next.per_page !== 12) params.per_page = String(next.per_page);

        router.get(dashboardRoute.url(), params, {
            preserveState: true,
            replace: true,
        });
    }

    function search(event: FormEvent) {
        event.preventDefault();
        applyFilters();
    }

    function deploy(event: FormEvent) {
        event.preventDefault();

        // A template supplies the file through state, so the browser's own
        // "required" check cannot be relied on to catch a missing upload.
        if (!form.data.upload) {
            form.setError('upload', 'Pilih file HTML atau ZIP lebih dulu.');
            return;
        }

        form.post(storeProject.url(), {
            forceFormData: true,
            onSuccess: () => {
                setDialogOpen(false);
                form.reset();
            },
        });
    }

    function duplicate(project: Project) {
        const name = window.prompt(
            'Nama proyek salinan:',
            `${project.name} (salinan)`,
        );
        if (!name) return;

        router.post(
            duplicateProject.url(project.id),
            { name },
            { preserveScroll: true },
        );
    }

    /**
     * Import a portable backup as a new draft.
     *
     * The archive is the only input: the project name and the serving
     * configuration come from the manifest inside it, so there is no name field
     * here that the server would ignore. The route carries the same
     * `throttle:project-creation` limiter as the create form, so a refusal is
     * reported exactly the way that form reports one.
     */
    function importBackup(file: File) {
        router.post(
            ProjectBackupController.importMethod.url(),
            { backup: file },
            {
                forceFormData: true,
                onStart: () => {
                    setImporting(true);
                    setImportError(null);
                },
                onError: (errors) =>
                    setImportError(
                        errors.backup ??
                            errors.name ??
                            'Cadangan tidak dapat diimpor.',
                    ),
                /*
                 * A 429 carries no field errors, so `onError` never sees it and
                 * Inertia would answer with its generic "not a valid Inertia
                 * response" dialog. Returning false claims the response and
                 * leaves the reason where every other import failure appears.
                 */
                onHttpException: (response) => {
                    if (response.status === 429) {
                        setImportError(
                            'Terlalu banyak permintaan membuat proyek. Coba lagi nanti.',
                        );

                        return false;
                    }
                },
                onFinish: () => setImporting(false),
            },
        );
    }

    const storagePercent =
        stats.storageLimit > 0
            ? Math.min(
                  100,
                  Math.round((stats.storageBytes / stats.storageLimit) * 100),
              )
            : 0;

    return (
        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
            <Head title="Proyek" />
            <div className="mx-auto flex w-full max-w-[1500px] flex-1 flex-col gap-7 px-4 py-5 sm:px-6 lg:px-8 lg:py-8">
                <motion.section
                    initial={reduceMotion ? false : { opacity: 0, y: 14 }}
                    animate={{ opacity: 1, y: 0 }}
                    transition={{ duration: 0.45 }}
                    className="luncur-gradient luncur-grid relative overflow-hidden rounded-[28px] px-6 py-8 text-white shadow-[0_28px_70px_rgba(21,94,239,.24)] sm:px-9 lg:px-12 lg:py-11"
                >
                    <div className="relative z-10 grid items-center gap-9 lg:grid-cols-[1.15fr_.85fr]">
                        <div>
                            <span className="inline-flex items-center gap-2 rounded-full border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-semibold tracking-[.08em] uppercase backdrop-blur">
                                <Rocket className="size-3.5" /> siap meluncur
                            </span>
                            <h1 className="font-display mt-5 max-w-2xl text-4xl leading-[1.05] font-extrabold sm:text-5xl lg:text-[58px]">
                                Dari file jadi website.
                            </h1>
                            <p className="mt-4 max-w-xl text-sm leading-6 text-blue-50/85 sm:text-base">
                                Unggah HTML atau ZIP. Luncur menyiapkan URL
                                publik, riwayat revisi, pratinjau perangkat, dan
                                editor dalam satu alur. Pekerjaan disimpan
                                sebagai draft sampai Anda publikasikan.
                            </p>
                            <DialogTrigger asChild>
                                <button
                                    type="button"
                                    className="luncur-focus mt-7 inline-flex items-center gap-2 rounded-xl bg-white px-5 py-3 text-sm font-bold text-blue-700 shadow-[0_12px_30px_rgba(0,30,100,.2)] transition hover:-translate-y-0.5 hover:bg-blue-50"
                                >
                                    <Plus className="size-4" /> Luncurkan
                                    website
                                </button>
                            </DialogTrigger>
                            <a
                                href="#templates"
                                className="luncur-focus ml-4 inline-flex rounded-xl px-3 py-3 text-sm font-semibold text-white underline underline-offset-4"
                            >
                                Pilih template
                            </a>
                            <label
                                className={`luncur-focus ml-4 inline-flex cursor-pointer items-center gap-2 rounded-xl border border-white/30 px-4 py-3 text-sm font-semibold text-white transition hover:bg-white/10 ${importing ? 'opacity-60' : ''}`}
                            >
                                <UploadCloud className="size-4" />
                                {importing ? 'Mengimpor…' : 'Impor cadangan'}
                                <input
                                    type="file"
                                    accept=".zip,application/zip"
                                    disabled={importing}
                                    aria-label="Impor cadangan portabel"
                                    className="sr-only"
                                    onChange={(
                                        event: ChangeEvent<HTMLInputElement>,
                                    ) => {
                                        const file =
                                            event.target.files?.[0] ?? null;
                                        // Cleared so picking the same archive
                                        // twice still fires a change event.
                                        event.target.value = '';

                                        if (file) importBackup(file);
                                    }}
                                />
                            </label>
                            <p className="mt-4 max-w-xl text-xs leading-5 text-blue-50/85">
                                Cadangan portabel (.zip) dari revisi mana pun
                                dapat diimpor di sini: nama proyek dan
                                pengaturan penyajiannya dibaca dari arsip, lalu
                                hasilnya menjadi draft baru milik Anda.
                                {importError !== null && (
                                    <span className="mt-1 block font-semibold text-white">
                                        {importError}
                                    </span>
                                )}
                            </p>
                        </div>
                        <dl className="grid grid-cols-2 gap-3 text-blue-950 lg:grid-cols-2">
                            {[
                                ['Proyek', stats.projects],
                                ['Publik', stats.published],
                                ['Draf', stats.draft],
                                ['Deployment', stats.deployments],
                            ].map(([label, value]) => (
                                <div
                                    key={label as string}
                                    className="rounded-2xl border border-white/25 bg-white/90 p-4 backdrop-blur"
                                >
                                    <dt className="text-[11px] font-semibold tracking-wide uppercase">
                                        {label}
                                    </dt>
                                    <dd className="font-display mt-1 text-2xl font-extrabold">
                                        {value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                </motion.section>

                <section className="grid gap-4 sm:grid-cols-3">
                    <Link
                        href={plansIndex()}
                        className="luncur-card rounded-2xl p-4"
                    >
                        <h2 className="text-xs font-bold">
                            Paket {stats.planLabel}
                        </h2>
                        <p className="mt-2 text-sm font-bold">
                            {stats.projects} / {stats.projectLimit} proyek
                        </p>
                        <p className="text-muted-foreground mt-1 text-[10px]">
                            Batas diterapkan server-side
                        </p>
                    </Link>
                    <Link
                        href={storageIndex()}
                        className="luncur-card luncur-focus rounded-2xl p-4"
                    >
                        <h2 className="flex items-center gap-2 text-xs font-bold">
                            <HardDrive className="size-3.5 text-blue-600" />{' '}
                            Penyimpanan
                        </h2>
                        <p className="mt-2 text-sm font-bold">
                            {formatBytes(stats.storageBytes)} dari{' '}
                            {formatBytes(stats.storageLimit)}
                        </p>
                        <div
                            className="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-800"
                            role="progressbar"
                            aria-valuenow={storagePercent}
                            aria-valuemin={0}
                            aria-valuemax={100}
                        >
                            <div
                                className={`h-full ${storagePercent > 90 ? 'bg-red-500' : 'bg-blue-600'}`}
                                style={{ width: `${storagePercent}%` }}
                            />
                        </div>
                        <p className="text-muted-foreground mt-1 text-[10px]">
                            Seluruh revisi tersimpan, bukan hanya yang aktif.
                        </p>
                    </Link>
                    <Link
                        href={activityIndex()}
                        className="luncur-card luncur-focus rounded-2xl p-4"
                    >
                        <h2 className="flex items-center gap-2 text-xs font-bold">
                            <Activity className="size-3.5 text-blue-600" />{' '}
                            Pusat aktivitas
                        </h2>
                        <p className="text-muted-foreground mt-2 text-xs">
                            Hasil publikasi, pemulihan, berbagi, dan domain
                            tercatat agar tidak hilang bersama notifikasi.
                        </p>
                    </Link>
                    <Link
                        href={trashIndex()}
                        className="luncur-card luncur-focus rounded-2xl p-4"
                    >
                        <h2 className="flex items-center gap-2 text-xs font-bold">
                            <Trash2 className="size-3.5 text-blue-600" /> Sampah
                        </h2>
                        <p className="mt-2 text-sm font-bold">
                            {stats.trashed} proyek
                        </p>
                        <p className="text-muted-foreground mt-1 text-[10px]">
                            Proyek di sampah tidak dilayani publik dan dapat
                            dipulihkan.
                        </p>
                    </Link>
                </section>

                <section aria-labelledby="projects-title">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2
                            id="projects-title"
                            className="font-display text-xl font-bold"
                        >
                            Proyek
                        </h2>
                        <div className="flex flex-wrap items-center gap-2">
                            <form
                                onSubmit={search}
                                className="text-muted-foreground flex items-center gap-2 rounded-lg border bg-white px-2.5 py-1.5 text-xs dark:bg-slate-900"
                            >
                                <Search className="size-3.5" />
                                <input
                                    value={query}
                                    onChange={(event) =>
                                        setQuery(event.target.value)
                                    }
                                    placeholder="Cari nama atau alamat"
                                    aria-label="Cari proyek"
                                    className="w-40 bg-transparent outline-none sm:w-56"
                                />
                            </form>
                            <select
                                value={filters.status}
                                onChange={(event) =>
                                    applyFilters({ status: event.target.value })
                                }
                                aria-label="Filter status"
                                className="rounded-lg border px-2 py-1.5 text-xs"
                            >
                                <option value="all">Semua status</option>
                                <option value="published">Publik</option>
                                <option value="draft">Draf</option>
                                <option value="suspended">Ditangguhkan</option>
                            </select>
                            <select
                                value={filters.sort}
                                onChange={(event) =>
                                    applyFilters({ sort: event.target.value })
                                }
                                aria-label="Urutkan"
                                className="rounded-lg border px-2 py-1.5 text-xs"
                            >
                                <option value="updated">Terbaru diubah</option>
                                <option value="created">Terbaru dibuat</option>
                                <option value="name">Nama A–Z</option>
                                <option value="deployments">
                                    Deployment terbanyak
                                </option>
                            </select>
                            <select
                                value={String(filters.per_page)}
                                onChange={(event) =>
                                    applyFilters({
                                        per_page: Number(event.target.value),
                                    })
                                }
                                aria-label="Jumlah per halaman"
                                className="rounded-lg border px-2 py-1.5 text-xs"
                            >
                                <option value="12">12 / halaman</option>
                                <option value="24">24 / halaman</option>
                                <option value="48">48 / halaman</option>
                            </select>
                            <div
                                className="flex gap-1"
                                role="group"
                                aria-label="Tampilan"
                            >
                                <button
                                    type="button"
                                    aria-pressed={view === 'grid'}
                                    onClick={() => setView('grid')}
                                    className={`rounded-lg p-1.5 ${view === 'grid' ? 'bg-blue-600 text-white' : 'hover:bg-muted border'}`}
                                    aria-label="Tampilan grid"
                                >
                                    <Grid2X2 className="size-3.5" />
                                </button>
                                <button
                                    type="button"
                                    aria-pressed={view === 'list'}
                                    onClick={() => setView('list')}
                                    className={`rounded-lg p-1.5 ${view === 'list' ? 'bg-blue-600 text-white' : 'hover:bg-muted border'}`}
                                    aria-label="Tampilan daftar"
                                >
                                    <LayoutList className="size-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>

                    <p className="text-muted-foreground mt-2 text-xs">
                        {projects.total} proyek cocok dengan filter ini.
                    </p>

                    <div
                        ref={listRef}
                        className={
                            view === 'grid'
                                ? 'mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3'
                                : 'mt-4 flex flex-col gap-3'
                        }
                    >
                        {projects.data.length === 0 ? (
                            <div className="luncur-card col-span-full rounded-2xl p-10 text-center">
                                <FolderOpen className="mx-auto size-8 text-blue-600" />
                                <p className="mt-3 text-sm font-semibold">
                                    Belum ada proyek yang cocok.
                                </p>
                                <p className="text-muted-foreground mt-1 text-xs">
                                    Ubah filter, atau luncurkan website baru
                                    dari HTML atau ZIP.
                                </p>
                            </div>
                        ) : (
                            projects.data.map((project) => (
                                <div
                                    key={project.id}
                                    className={`luncur-card group overflow-hidden rounded-2xl transition hover:-translate-y-1 hover:border-blue-300 ${view === 'list' ? 'flex items-center' : ''}`}
                                >
                                    <Link
                                        href={projectShow(project.id)}
                                        className="luncur-focus block min-w-0 flex-1 p-5"
                                    >
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="min-w-0">
                                                <h3 className="truncate font-bold">
                                                    {project.name}
                                                </h3>
                                                <p className="text-muted-foreground mt-0.5 truncate font-mono text-[11px]">
                                                    /s/{project.slug}/
                                                </p>
                                            </div>
                                            <span
                                                className={`inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-1 text-[10px] font-bold ${project.isPublished ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : project.isSuspended ? 'bg-red-50 text-red-700 dark:bg-red-950 dark:text-red-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'}`}
                                            >
                                                <i
                                                    className={`size-1.5 rounded-full ${project.isPublished ? 'bg-emerald-500' : project.isSuspended ? 'bg-red-500' : 'bg-slate-400'}`}
                                                />
                                                {project.isPublished
                                                    ? 'PUBLIK'
                                                    : project.isSuspended
                                                      ? 'DITANGGUHKAN'
                                                      : 'DRAF'}
                                            </span>
                                        </div>
                                        <dl className="text-muted-foreground mt-4 grid grid-cols-3 gap-2 text-[11px]">
                                            <div>
                                                <dt>File</dt>
                                                <dd className="text-foreground font-bold">
                                                    {project.fileCount}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt>Revisi</dt>
                                                <dd className="text-foreground font-bold">
                                                    {project.deploymentsCount}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt>Ukuran</dt>
                                                <dd className="text-foreground font-bold">
                                                    {formatBytes(
                                                        project.totalSize,
                                                    )}
                                                </dd>
                                            </div>
                                        </dl>
                                        <p className="text-muted-foreground mt-3 text-[11px]">
                                            Diubah{' '}
                                            {formatDate(project.updatedAt)}
                                            {project.publishedAt
                                                ? ` · publik sejak ${formatDate(project.publishedAt)}`
                                                : ''}
                                        </p>
                                    </Link>
                                    <div className="flex shrink-0 flex-col gap-1.5 p-3">
                                        <a
                                            href={projectShow.url(project.id)}
                                            className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[10px] font-semibold"
                                        >
                                            Buka{' '}
                                            <ArrowUpRight className="size-3" />
                                        </a>
                                        <button
                                            type="button"
                                            onClick={() => duplicate(project)}
                                            className="hover:bg-muted rounded-lg border px-2 py-1 text-[10px] font-semibold"
                                        >
                                            Duplikat
                                        </button>
                                    </div>
                                </div>
                            ))
                        )}
                    </div>

                    {projects.last_page > 1 && (
                        <nav
                            className="mt-5 flex items-center justify-center gap-2 text-xs"
                            aria-label="Navigasi halaman proyek"
                        >
                            {projects.prev_page_url ? (
                                <Link
                                    href={projects.prev_page_url}
                                    preserveScroll
                                    className="hover:bg-muted rounded-lg border px-3 py-1.5 font-semibold"
                                >
                                    Sebelumnya
                                </Link>
                            ) : (
                                <span className="text-muted-foreground rounded-lg border px-3 py-1.5 opacity-50">
                                    Sebelumnya
                                </span>
                            )}
                            <span className="text-muted-foreground">
                                {projects.current_page} / {projects.last_page}
                            </span>
                            {projects.next_page_url ? (
                                <Link
                                    href={projects.next_page_url}
                                    preserveScroll
                                    className="hover:bg-muted rounded-lg border px-3 py-1.5 font-semibold"
                                >
                                    Berikutnya
                                </Link>
                            ) : (
                                <span className="text-muted-foreground rounded-lg border px-3 py-1.5 opacity-50">
                                    Berikutnya
                                </span>
                            )}
                        </nav>
                    )}
                </section>

                <TemplateGallery
                    onSelect={(file, name) => {
                        form.setData('name', name);
                        form.setData('upload', file);
                        setDialogOpen(true);
                    }}
                />

                <CiPanel apiBaseUrl={apiBaseUrl} projects={projectChoices} />

                <IntegrationGenerator />
            </div>

            <DialogContent className="max-h-[90dvh] overflow-y-auto rounded-3xl">
                <DialogHeader>
                    <DialogTitle className="font-display text-2xl">
                        Luncurkan website
                    </DialogTitle>
                    <DialogDescription>
                        Unggah satu file HTML atau ZIP berisi index.html.
                        Website dibuat sebagai draft; publikasikan setelah
                        diperiksa.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={deploy} className="space-y-4">
                    <div>
                        <label
                            htmlFor="new-project-name"
                            className="mb-1.5 block text-sm font-semibold"
                        >
                            Nama proyek
                        </label>
                        <input
                            id="new-project-name"
                            required
                            maxLength={100}
                            value={form.data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            className="w-full rounded-lg border px-3 py-2 text-sm"
                        />
                        {form.errors.name && (
                            <p className="mt-1 text-xs text-red-600">
                                {form.errors.name}
                            </p>
                        )}
                    </div>
                    <div>
                        <label
                            htmlFor="new-project-slug"
                            className="mb-1.5 block text-sm font-semibold"
                        >
                            Alamat publik (opsional)
                        </label>
                        <input
                            id="new-project-slug"
                            value={form.data.slug}
                            onChange={(event) =>
                                form.setData('slug', event.target.value)
                            }
                            placeholder="otomatis dari nama"
                            className="w-full rounded-lg border px-3 py-2 font-mono text-sm"
                        />
                        {form.errors.slug && (
                            <p className="mt-1 text-xs text-red-600">
                                {form.errors.slug}
                            </p>
                        )}
                    </div>
                    <div>
                        <label
                            htmlFor="new-project-upload"
                            className="mb-1.5 block text-sm font-semibold"
                        >
                            File HTML atau ZIP
                        </label>
                        {/*
                            Deliberately not `required`: a template fills this
                            from state, not from the input, so a native
                            requirement would silently block submission with no
                            visible control to focus. The check lives in the
                            submit handler instead.
                        */}
                        <input
                            id="new-project-upload"
                            type="file"
                            accept=".html,.htm,.zip"
                            onChange={(event) =>
                                form.setData(
                                    'upload',
                                    event.target.files?.[0] ?? null,
                                )
                            }
                            className="w-full text-xs"
                        />
                        {form.errors.upload && (
                            <p className="mt-1 text-xs text-red-600">
                                {form.errors.upload}
                            </p>
                        )}
                    </div>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="w-full rounded-xl bg-blue-600 px-4 py-3 text-sm font-bold text-white disabled:opacity-50"
                    >
                        {form.processing
                            ? 'Memproses…'
                            : 'Luncurkan sebagai draft'}
                    </button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Proyek', href: dashboardRoute() }],
};
