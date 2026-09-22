import { useAutoAnimate } from '@formkit/auto-animate/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowUpRight,
    Check,
    Code2,
    FileArchive,
    FolderOpen,
    HardDrive,
    Grid2X2,
    LayoutList,
    MessageCircle,
    Plus,
    Rocket,
    Search,
    Table2,
    UploadCloud,
} from 'lucide-react';
import { motion, useReducedMotion } from 'motion/react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import TemplateGallery from '@/components/template-gallery';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

type Project = {
    id: string;
    name: string;
    slug: string;
    isPublished: boolean;
    publicUrl: string;
    deploymentsCount: number;
    fileCount: number;
    totalSize: number;
    updatedAt: string | null;
};

type DashboardProps = {
    projects: Project[];
    filters: { q: string };
    stats: { projects: number; published: number; deployments: number };
};

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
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
}: DashboardProps) {
    const { flash } = usePage().props;
    const reduceMotion = useReducedMotion();
    const [dialogOpen, setDialogOpen] = useState(false);
    const [view, setView] = useState<'grid' | 'list'>('grid');
    const [query, setQuery] = useState(filters.q);
    const [listRef, enableListAnimation] = useAutoAnimate<HTMLDivElement>({
        duration: 220,
    });
    const fileInput = useRef<HTMLInputElement>(null);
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

    function search(event: FormEvent) {
        event.preventDefault();
        router.get('/dashboard', query ? { q: query } : {}, {
            preserveState: true,
            replace: true,
        });
    }

    function deploy(event: FormEvent) {
        event.preventDefault();
        form.post('/projects', {
            forceFormData: true,
            onSuccess: () => {
                setDialogOpen(false);
                form.reset();
            },
        });
    }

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
                                publik, riwayat revisi, preview, dan editor
                                dalam satu alur.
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
                        </div>
                        <div
                            className="relative hidden min-h-56 lg:block"
                            aria-hidden="true"
                        >
                            <div className="luncur-float absolute top-2 right-4 w-[340px] rotate-[-2deg] rounded-2xl border border-white/20 bg-[#091632]/88 p-4 shadow-2xl backdrop-blur">
                                <div className="flex items-center gap-1.5 border-b border-white/10 pb-3">
                                    <i className="size-2.5 rounded-full bg-blue-300" />
                                    <i className="size-2.5 rounded-full bg-amber-300" />
                                    <i className="size-2.5 rounded-full bg-emerald-400" />
                                    <span className="ml-2 text-[10px] text-blue-100/60">
                                        index.html
                                    </span>
                                </div>
                                <div className="mt-4 space-y-2 font-mono text-[11px] text-blue-100/75">
                                    <p>
                                        <span className="text-pink-300">
                                            &lt;main
                                        </span>{' '}
                                        class=
                                        <span className="text-amber-200">
                                            &quot;launch&quot;
                                        </span>
                                        <span className="text-pink-300">
                                            &gt;
                                        </span>
                                    </p>
                                    <p className="pl-4">
                                        <span className="text-pink-300">
                                            &lt;h1&gt;
                                        </span>
                                        Hello, web!
                                        <span className="text-pink-300">
                                            &lt;/h1&gt;
                                        </span>
                                    </p>
                                    <p className="pl-4">
                                        <span className="text-pink-300">
                                            &lt;button&gt;
                                        </span>
                                        Mulai
                                        <span className="text-pink-300">
                                            &lt;/button&gt;
                                        </span>
                                    </p>
                                    <p>
                                        <span className="text-pink-300">
                                            &lt;/main&gt;
                                        </span>
                                    </p>
                                </div>
                                <div className="relative mt-5 h-1 overflow-hidden rounded-full bg-white/10">
                                    <span className="luncur-route absolute inset-y-0 w-1/3 rounded-full bg-blue-300" />
                                </div>
                            </div>
                            <div className="absolute bottom-0 left-5 rounded-2xl border border-white/25 bg-white/13 p-4 backdrop-blur-md">
                                <div className="flex items-center gap-3">
                                    <div className="flex size-10 items-center justify-center rounded-xl bg-emerald-400/20 text-emerald-200">
                                        <Check className="size-5" />
                                    </div>
                                    <div>
                                        <p className="text-xs text-blue-100/60">
                                            Status
                                        </p>
                                        <p className="text-sm font-bold">
                                            Website aktif
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </motion.section>

                <section className="grid gap-3 sm:grid-cols-3">
                    {[
                        {
                            label: 'Proyek',
                            value: stats.projects,
                            Icon: FolderOpen,
                        },
                        {
                            label: 'Website aktif',
                            value: stats.published,
                            Icon: Rocket,
                        },
                        {
                            label: 'Total deployment',
                            value: stats.deployments,
                            Icon: FileArchive,
                        },
                    ].map(({ label, value, Icon }, index) => (
                        <motion.div
                            key={label}
                            initial={
                                reduceMotion ? false : { opacity: 0, y: 10 }
                            }
                            animate={{ opacity: 1, y: 0 }}
                            transition={{ delay: 0.08 * index }}
                            className="luncur-card flex items-center gap-4 rounded-2xl p-4 sm:p-5"
                        >
                            <span className="flex size-11 items-center justify-center rounded-xl bg-blue-50 text-blue-600 dark:bg-blue-950">
                                <Icon className="size-5" />
                            </span>
                            <div>
                                <p className="text-2xl font-extrabold tracking-tight">
                                    {value}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {label}
                                </p>
                            </div>
                        </motion.div>
                    ))}
                </section>

                <section>
                    <div className="mb-4 flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
                        <div>
                            <span className="luncur-kicker">Ruang kerja</span>
                            <h2 className="font-display mt-2 text-2xl font-bold">
                                Website kamu
                            </h2>
                        </div>
                        <div className="flex gap-2">
                            <form
                                onSubmit={search}
                                className="relative min-w-0 flex-1 sm:w-72"
                            >
                                <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                                <input
                                    value={query}
                                    onChange={(event) =>
                                        setQuery(event.target.value)
                                    }
                                    placeholder="Cari nama atau slug…"
                                    className="luncur-focus dark:bg-card h-10 w-full rounded-xl border bg-white/80 pr-3 pl-9 text-sm shadow-sm"
                                />
                            </form>
                            <div className="dark:bg-card flex rounded-xl border bg-white/80 p-1">
                                <button
                                    type="button"
                                    aria-label="Tampilan grid"
                                    onClick={() => setView('grid')}
                                    className={`rounded-lg p-2 ${view === 'grid' ? 'bg-blue-600 text-white' : 'text-muted-foreground'}`}
                                >
                                    <Grid2X2 className="size-4" />
                                </button>
                                <button
                                    type="button"
                                    aria-label="Tampilan daftar"
                                    onClick={() => setView('list')}
                                    className={`rounded-lg p-2 ${view === 'list' ? 'bg-blue-600 text-white' : 'text-muted-foreground'}`}
                                >
                                    <LayoutList className="size-4" />
                                </button>
                            </div>
                        </div>
                    </div>

                    {projects.length === 0 ? (
                        <div className="luncur-card flex min-h-72 flex-col items-center justify-center rounded-3xl border-dashed p-8 text-center">
                            <span className="flex size-14 items-center justify-center rounded-2xl bg-blue-50 text-blue-600 dark:bg-blue-950">
                                <UploadCloud className="size-7" />
                            </span>
                            <h3 className="font-display mt-4 text-xl font-bold">
                                {filters.q
                                    ? 'Proyek tidak ditemukan'
                                    : 'Belum ada website'}
                            </h3>
                            <p className="text-muted-foreground mt-2 max-w-sm text-sm leading-6">
                                {filters.q
                                    ? 'Coba kata pencarian lain.'
                                    : 'Mulai dari satu file HTML atau arsip ZIP yang memiliki index.html.'}
                            </p>
                            {!filters.q && (
                                <DialogTrigger asChild>
                                    <button
                                        type="button"
                                        className="mt-5 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-blue-700"
                                    >
                                        Luncurkan pertama
                                    </button>
                                </DialogTrigger>
                            )}
                        </div>
                    ) : (
                        <div
                            ref={listRef}
                            className={
                                view === 'grid'
                                    ? 'grid gap-4 md:grid-cols-2 xl:grid-cols-3'
                                    : 'grid gap-3'
                            }
                        >
                            {projects.map((project) => (
                                <Link
                                    key={project.id}
                                    href={`/projects/${project.slug}`}
                                    className={`luncur-card luncur-focus group overflow-hidden rounded-2xl transition hover:-translate-y-1 hover:border-blue-300 hover:shadow-[0_24px_60px_rgba(21,94,239,.12)] ${view === 'list' ? 'flex items-center' : 'block'}`}
                                >
                                    <div
                                        className={`luncur-grid relative overflow-hidden bg-gradient-to-br from-blue-50 to-white dark:from-blue-950 dark:to-slate-950 ${view === 'list' ? 'm-3 h-20 w-28 shrink-0 rounded-xl' : 'h-36 border-b'}`}
                                    >
                                        <div className="absolute inset-x-5 top-5 rounded-xl border bg-white/90 p-3 shadow-sm dark:bg-slate-900/90">
                                            <div className="flex gap-1">
                                                <i className="size-1.5 rounded-full bg-blue-300" />
                                                <i className="size-1.5 rounded-full bg-amber-300" />
                                                <i className="size-1.5 rounded-full bg-emerald-300" />
                                            </div>
                                            <div className="mt-3 h-2 w-3/4 rounded bg-blue-100" />
                                            <div className="mt-2 h-1.5 w-1/2 rounded bg-slate-100" />
                                        </div>
                                        <span className="absolute top-3 right-3 rounded-full bg-white/90 p-1.5 text-blue-600 opacity-0 shadow transition group-hover:opacity-100">
                                            <ArrowUpRight className="size-3.5" />
                                        </span>
                                    </div>
                                    <div className="min-w-0 flex-1 p-5">
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="min-w-0">
                                                <h3 className="font-display truncate text-base font-bold">
                                                    {project.name}
                                                </h3>
                                                <p className="mt-1 truncate text-xs text-blue-600">
                                                    /s/{project.slug}
                                                </p>
                                            </div>
                                            <span
                                                className={`mt-0.5 inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-1 text-[10px] font-bold ${project.isPublished ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'}`}
                                            >
                                                <i
                                                    className={`size-1.5 rounded-full ${project.isPublished ? 'bg-emerald-500' : 'bg-slate-400'}`}
                                                />
                                                {project.isPublished
                                                    ? 'AKTIF'
                                                    : 'DRAF'}
                                            </span>
                                        </div>
                                        <div className="text-muted-foreground mt-4 flex flex-wrap gap-x-4 gap-y-1 text-[11px]">
                                            <span>
                                                {project.fileCount} file
                                            </span>
                                            <span>
                                                {formatBytes(project.totalSize)}
                                            </span>
                                            <span>
                                                {project.deploymentsCount}{' '}
                                                revisi
                                            </span>
                                        </div>
                                        <p className="text-muted-foreground mt-3 text-[11px]">
                                            Diperbarui{' '}
                                            {formatDate(project.updatedAt)}
                                        </p>
                                    </div>
                                </Link>
                            ))}
                        </div>
                    )}
                </section>

                <TemplateGallery
                    onSelect={(upload, name) => {
                        form.clearErrors();
                        form.setData({ name, slug: '', upload });
                        setDialogOpen(true);
                    }}
                />
                <section
                    id="integrations"
                    className="luncur-card scroll-mt-6 rounded-3xl p-6 sm:p-8"
                >
                    <div className="grid gap-6 lg:grid-cols-[.8fr_1.2fr] lg:items-center">
                        <div>
                            <span className="luncur-kicker">
                                Integrasi ringan
                            </span>
                            <h2 className="font-display mt-3 text-2xl font-bold">
                                Hubungkan tanpa backend rumit.
                            </h2>
                            <p className="text-muted-foreground mt-3 text-sm leading-6">
                                Tambahkan tautan kontak atau formulir langsung
                                dari HTML. Data tetap dikelola oleh layanan yang
                                sudah kamu gunakan.
                            </p>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {[
                                [
                                    'WhatsApp',
                                    'https://wa.me/',
                                    MessageCircle,
                                    'Tombol chat langsung',
                                ],
                                [
                                    'Google Forms',
                                    'https://forms.google.com/',
                                    Code2,
                                    'Formulir dan RSVP',
                                ],
                                [
                                    'Google Sheets',
                                    'https://sheets.google.com/',
                                    Table2,
                                    'Data dan katalog',
                                ],
                                [
                                    'Google Drive',
                                    'https://drive.google.com/',
                                    HardDrive,
                                    'File dan katalog',
                                ],
                            ].map(([title, href, Icon, description]) => (
                                <a
                                    key={title as string}
                                    href={href as string}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="group bg-background/60 rounded-2xl border p-4 transition hover:border-blue-300 hover:bg-blue-50/70 dark:hover:bg-blue-950/40"
                                >
                                    <Icon className="size-5 text-blue-600" />
                                    <h3 className="mt-3 text-sm font-bold">
                                        {title as string}
                                    </h3>
                                    <p className="text-muted-foreground mt-1 text-xs">
                                        {description as string}
                                    </p>
                                    <ArrowUpRight className="text-muted-foreground mt-3 size-3.5 transition group-hover:translate-x-0.5 group-hover:-translate-y-0.5" />
                                </a>
                            ))}
                        </div>
                    </div>
                </section>
            </div>

            <DialogContent className="luncur-card max-h-[90dvh] overflow-y-auto rounded-3xl p-6 sm:p-7">
                <form onSubmit={deploy}>
                    <div className="flex items-start justify-between gap-4">
                        <div>
                            <span className="luncur-kicker">
                                Deployment baru
                            </span>
                            <DialogTitle className="font-display mt-2 text-2xl font-bold">
                                Luncurkan website
                            </DialogTitle>
                            <DialogDescription className="text-muted-foreground mt-1 text-sm">
                                Unggah satu file HTML atau ZIP maksimal 15 MB.
                            </DialogDescription>
                        </div>
                    </div>
                    <div className="mt-6 grid gap-4 sm:grid-cols-2">
                        <label className="grid gap-1.5 text-sm font-semibold">
                            Nama website
                            <input
                                autoFocus
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                                className="bg-background h-11 rounded-xl border px-3 font-normal outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                                placeholder="Katalog Kopi"
                            />
                            {form.errors.name && (
                                <span className="text-xs text-red-600">
                                    {form.errors.name}
                                </span>
                            )}
                        </label>
                        <label className="grid gap-1.5 text-sm font-semibold">
                            Slug{' '}
                            <span className="text-muted-foreground font-normal">
                                opsional
                            </span>
                            <input
                                value={form.data.slug}
                                onChange={(event) =>
                                    form.setData('slug', event.target.value)
                                }
                                className="bg-background h-11 rounded-xl border px-3 font-normal outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                                placeholder="katalog-kopi"
                            />
                            {form.errors.slug && (
                                <span className="text-xs text-red-600">
                                    {form.errors.slug}
                                </span>
                            )}
                        </label>
                    </div>
                    <button
                        type="button"
                        onClick={() => fileInput.current?.click()}
                        className="mt-4 flex min-h-36 w-full flex-col items-center justify-center rounded-2xl border-2 border-dashed border-blue-200 bg-blue-50/60 p-5 text-center transition hover:border-blue-400 hover:bg-blue-50 dark:border-blue-900 dark:bg-blue-950/40"
                    >
                        <span className="flex size-11 items-center justify-center rounded-xl bg-white text-blue-600 shadow-sm dark:bg-slate-900">
                            <UploadCloud className="size-5" />
                        </span>
                        <span className="mt-3 text-sm font-bold">
                            {form.data.upload?.name ??
                                'Pilih file HTML atau ZIP'}
                        </span>
                        <span className="text-muted-foreground mt-1 text-xs">
                            index.html wajib tersedia
                        </span>
                    </button>
                    <input
                        ref={fileInput}
                        type="file"
                        aria-label="File website"
                        accept=".html,.htm,.zip"
                        className="sr-only"
                        onChange={(event) =>
                            form.setData(
                                'upload',
                                event.target.files?.[0] ?? null,
                            )
                        }
                    />
                    {form.errors.upload && (
                        <p className="mt-2 text-xs text-red-600">
                            {form.errors.upload}
                        </p>
                    )}
                    {form.progress && (
                        <div className="mt-4 h-1.5 overflow-hidden rounded-full bg-blue-100">
                            <div
                                className="h-full rounded-full bg-blue-600 transition-all"
                                style={{
                                    width: `${form.progress.percentage}%`,
                                }}
                            />
                        </div>
                    )}
                    <div className="mt-6 flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={() => setDialogOpen(false)}
                            className="hover:bg-muted rounded-xl border px-4 py-2.5 text-sm font-semibold"
                        >
                            Batal
                        </button>
                        <button
                            disabled={form.processing}
                            className="rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-blue-700 disabled:opacity-60"
                        >
                            {form.processing ? 'Meluncurkan…' : 'Luncurkan'}
                        </button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Proyek', href: '/dashboard' }],
};
