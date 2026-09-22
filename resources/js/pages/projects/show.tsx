import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Check,
    Clock3,
    Code2,
    Copy,
    Download,
    ExternalLink,
    File,
    FileArchive,
    Files,
    Globe2,
    GitCompareArrows,
    History,
    Image,
    Monitor,
    RefreshCcw,
    Rocket,
    Save,
    Settings,
    Trash2,
    UploadCloud,
} from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

type Project = {
    id: string;
    name: string;
    slug: string;
    isPublished: boolean;
    publicUrl: string;
    previewUrl: string;
    currentDeploymentId: string;
    updatedAt: string | null;
};

type SiteFile = {
    id: number;
    path: string;
    mimeType: string;
    size: number;
    editable: boolean;
};

type SelectedFile = {
    id: number;
    path: string;
    content: string | null;
    editable: boolean;
} | null;

type Deployment = {
    id: string;
    source: string;
    originalName: string | null;
    fileCount: number;
    totalSize: number;
    publishedAt: string;
    actor: string | null;
    isCurrent: boolean;
};

type Props = {
    project: Project;
    files: SiteFile[];
    selectedFile: SelectedFile;
    deployments: Deployment[];
};

type Tab = 'preview' | 'files' | 'history' | 'settings';

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

function fileIcon(file: SiteFile) {
    if (file.mimeType.startsWith('image/')) return Image;
    if (file.editable) return Code2;
    return File;
}

export default function ProjectShow({
    project,
    files,
    selectedFile,
    deployments,
}: Props) {
    const { flash } = usePage().props;
    const [tab, setTab] = useState<Tab>('preview');
    const revisionInput = useRef<HTMLInputElement>(null);
    const editor = useForm({ content: selectedFile?.content ?? '' });
    const revision = useForm<{ upload: File | null }>({ upload: null });
    const settings = useForm({
        name: project.name,
        slug: project.slug,
        is_published: project.isPublished,
    });

    useEffect(() => {
        const content = selectedFile?.content ?? '';
        editor.setData('content', content);
        editor.setDefaults('content', content);
        editor.clearErrors();
    }, [selectedFile?.id, selectedFile?.content, project.currentDeploymentId]);

    useEffect(() => {
        if (flash.success) toast.success(flash.success);
    }, [flash.success]);

    function saveFile(event: FormEvent) {
        event.preventDefault();
        if (!selectedFile) return;
        editor.put(`/projects/${project.slug}/files/${selectedFile.id}`, {
            preserveScroll: true,
        });
    }

    function uploadRevision(event: FormEvent) {
        event.preventDefault();
        revision.post(`/projects/${project.slug}/deployments`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => revision.reset(),
        });
    }

    function saveSettings(event: FormEvent) {
        event.preventDefault();
        settings.patch(`/projects/${project.slug}`, { preserveScroll: true });
    }

    function selectFile(file: SiteFile) {
        setTab('files');
        router.get(
            `/projects/${project.slug}`,
            { file: file.id },
            { preserveScroll: true, preserveState: true },
        );
    }

    async function copyUrl() {
        await navigator.clipboard.writeText(project.publicUrl);
        toast.success('URL publik disalin.');
    }

    function destroyProject() {
        if (
            window.confirm(
                `Hapus “${project.name}” beserta semua deployment? Tindakan ini tidak dapat dibatalkan.`,
            )
        ) {
            router.delete(`/projects/${project.slug}`);
        }
    }

    const tabs: Array<{ id: Tab; label: string; icon: typeof Monitor }> = [
        { id: 'preview', label: 'Preview', icon: Monitor },
        { id: 'files', label: 'File & editor', icon: Files },
        { id: 'history', label: 'Riwayat', icon: History },
        { id: 'settings', label: 'Pengaturan', icon: Settings },
    ];

    return (
        <>
            <Head title={project.name} />
            <div className="mx-auto flex w-full max-w-[1500px] flex-1 flex-col px-4 py-5 sm:px-6 lg:px-8 lg:py-8">
                <div className="mb-5 flex flex-col justify-between gap-4 xl:flex-row xl:items-center">
                    <div className="flex min-w-0 items-start gap-3">
                        <Link
                            href="/dashboard"
                            aria-label="Kembali ke proyek"
                            className="text-muted-foreground dark:bg-card mt-1 rounded-xl border bg-white p-2 shadow-sm hover:bg-blue-50 hover:text-blue-600"
                        >
                            <ArrowLeft className="size-4" />
                        </Link>
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="font-display truncate text-2xl font-extrabold sm:text-3xl">
                                    {project.name}
                                </h1>
                                <span
                                    className={`inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[10px] font-bold ${project.isPublished ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800'}`}
                                >
                                    <i
                                        className={`size-1.5 rounded-full ${project.isPublished ? 'bg-emerald-500' : 'bg-slate-400'}`}
                                    />
                                    {project.isPublished ? 'AKTIF' : 'DRAF'}
                                </span>
                            </div>
                            <p className="text-muted-foreground mt-1 truncate text-sm">
                                /s/{project.slug}
                            </p>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {project.currentDeploymentId && (
                            <a
                                href={`/projects/${project.slug}/deployments/${project.currentDeploymentId}/download`}
                                download
                                className="hover:bg-muted dark:bg-card inline-flex items-center gap-2 rounded-xl border bg-white px-3.5 py-2.5 text-xs font-semibold shadow-sm"
                            >
                                <Download className="size-3.5" /> Unduh ZIP
                                aktif
                            </a>
                        )}
                        <button
                            type="button"
                            onClick={copyUrl}
                            className="hover:bg-muted dark:bg-card inline-flex items-center gap-2 rounded-xl border bg-white px-3.5 py-2.5 text-xs font-semibold shadow-sm"
                        >
                            <Copy className="size-3.5" /> Salin URL
                        </button>
                        <a
                            href={project.publicUrl}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-xs font-bold text-white shadow-sm hover:bg-blue-700"
                        >
                            Buka website <ExternalLink className="size-3.5" />
                        </a>
                    </div>
                </div>

                <div className="dark:bg-card/80 mb-5 flex gap-1 overflow-x-auto rounded-2xl border bg-white/80 p-1.5 shadow-sm">
                    {tabs.map(({ id, label, icon: Icon }) => (
                        <button
                            key={id}
                            type="button"
                            onClick={() => setTab(id)}
                            className={`inline-flex shrink-0 items-center gap-2 rounded-xl px-3.5 py-2.5 text-xs font-semibold transition ${tab === id ? 'bg-blue-600 text-white shadow-sm' : 'text-muted-foreground hover:bg-blue-50 hover:text-blue-700 dark:hover:bg-blue-950'}`}
                        >
                            <Icon className="size-3.5" />
                            {label}
                        </button>
                    ))}
                </div>

                {tab === 'preview' && (
                    <section className="grid min-h-[650px] gap-4 xl:grid-cols-[1fr_320px]">
                        <div className="luncur-card overflow-hidden rounded-3xl">
                            <div className="flex items-center justify-between border-b bg-slate-50/80 px-4 py-3 dark:bg-slate-950/40">
                                <div className="flex items-center gap-1.5">
                                    <i className="size-2.5 rounded-full bg-blue-400" />
                                    <i className="size-2.5 rounded-full bg-amber-300" />
                                    <i className="size-2.5 rounded-full bg-emerald-400" />
                                </div>
                                <div className="text-muted-foreground dark:bg-card mx-4 flex max-w-xl min-w-0 flex-1 items-center justify-center gap-2 rounded-lg border bg-white px-3 py-1.5 text-[11px]">
                                    <Globe2 className="size-3" />
                                    <span className="truncate">
                                        {project.publicUrl}
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    onClick={() =>
                                        router.reload({ only: ['project'] })
                                    }
                                    className="text-muted-foreground hover:bg-muted rounded-lg p-1.5"
                                    aria-label="Muat ulang"
                                >
                                    <RefreshCcw className="size-3.5" />
                                </button>
                            </div>
                            <iframe
                                key={project.currentDeploymentId}
                                title={`Preview ${project.name}`}
                                src={project.previewUrl}
                                className="h-[calc(100%-49px)] min-h-[600px] w-full bg-white"
                                sandbox="allow-scripts allow-forms allow-popups"
                            />
                        </div>
                        <aside className="space-y-4">
                            <form
                                onSubmit={uploadRevision}
                                className="luncur-card rounded-3xl p-5"
                            >
                                <span className="luncur-kicker">
                                    Revisi baru
                                </span>
                                <h2 className="font-display mt-3 text-lg font-bold">
                                    Perbarui website
                                </h2>
                                <p className="text-muted-foreground mt-2 text-xs leading-5">
                                    Unggah HTML atau ZIP. Deployment saat ini
                                    tetap tersimpan dan bisa dipulihkan.
                                </p>
                                <button
                                    type="button"
                                    onClick={() =>
                                        revisionInput.current?.click()
                                    }
                                    className="mt-4 flex w-full flex-col items-center rounded-2xl border-2 border-dashed border-blue-200 bg-blue-50/60 p-5 text-center hover:border-blue-400 dark:border-blue-900 dark:bg-blue-950/30"
                                >
                                    <UploadCloud className="size-6 text-blue-600" />
                                    <span className="mt-2 max-w-full truncate text-xs font-bold">
                                        {revision.data.upload?.name ??
                                            'Pilih file revisi'}
                                    </span>
                                </button>
                                <input
                                    ref={revisionInput}
                                    type="file"
                                    accept=".html,.htm,.zip"
                                    className="sr-only"
                                    onChange={(event) =>
                                        revision.setData(
                                            'upload',
                                            event.target.files?.[0] ?? null,
                                        )
                                    }
                                />
                                {revision.errors.upload && (
                                    <p className="mt-2 text-xs text-red-600">
                                        {revision.errors.upload}
                                    </p>
                                )}
                                <button
                                    disabled={
                                        !revision.data.upload ||
                                        revision.processing
                                    }
                                    className="mt-3 w-full rounded-xl bg-blue-600 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50"
                                >
                                    {revision.processing
                                        ? 'Mengunggah…'
                                        : 'Publikasikan revisi'}
                                </button>
                            </form>
                            <div className="luncur-card rounded-3xl p-5">
                                <span className="luncur-kicker">Ringkasan</span>
                                <dl className="mt-4 space-y-3 text-xs">
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-muted-foreground">
                                            File aktif
                                        </dt>
                                        <dd className="font-bold">
                                            {files.length}
                                        </dd>
                                    </div>
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-muted-foreground">
                                            Deployment
                                        </dt>
                                        <dd className="font-bold">
                                            {deployments.length}
                                        </dd>
                                    </div>
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-muted-foreground">
                                            Terakhir terbit
                                        </dt>
                                        <dd className="text-right font-bold">
                                            {deployments[0]
                                                ? new Intl.DateTimeFormat(
                                                      'id-ID',
                                                      {
                                                          dateStyle: 'medium',
                                                      },
                                                  ).format(
                                                      new Date(
                                                          deployments[0]
                                                              .publishedAt,
                                                      ),
                                                  )
                                                : '—'}
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </aside>
                    </section>
                )}

                {tab === 'files' && (
                    <section className="luncur-card grid min-h-[680px] overflow-hidden rounded-3xl lg:grid-cols-[280px_1fr]">
                        <aside className="border-b bg-slate-50/65 p-4 lg:border-r lg:border-b-0 dark:bg-slate-950/30">
                            <div className="mb-3 flex items-center justify-between">
                                <h2 className="text-muted-foreground text-xs font-bold tracking-[.08em] uppercase">
                                    File deployment
                                </h2>
                                <span className="rounded-full bg-blue-100 px-2 py-0.5 text-[10px] font-bold text-blue-700 dark:bg-blue-950 dark:text-blue-300">
                                    {files.length}
                                </span>
                            </div>
                            <div className="max-h-64 space-y-1 overflow-auto lg:max-h-[610px]">
                                {files.map((file) => {
                                    const Icon = fileIcon(file);
                                    return (
                                        <button
                                            key={file.id}
                                            type="button"
                                            onClick={() => selectFile(file)}
                                            className={`flex w-full items-center gap-2 rounded-xl px-3 py-2.5 text-left text-xs transition ${selectedFile?.id === file.id ? 'bg-blue-600 text-white shadow-sm' : 'hover:bg-blue-50 dark:hover:bg-blue-950/50'}`}
                                        >
                                            <Icon className="size-3.5 shrink-0" />
                                            <span className="min-w-0 flex-1 truncate">
                                                {file.path}
                                            </span>
                                            <small
                                                className={`shrink-0 text-[9px] ${selectedFile?.id === file.id ? 'text-blue-100' : 'text-muted-foreground'}`}
                                            >
                                                {formatBytes(file.size)}
                                            </small>
                                        </button>
                                    );
                                })}
                            </div>
                        </aside>
                        <div className="flex min-w-0 flex-col">
                            {selectedFile ? (
                                <>
                                    <div className="flex items-center justify-between gap-3 border-b px-4 py-3">
                                        <div className="min-w-0">
                                            <p className="truncate font-mono text-xs font-bold">
                                                {selectedFile.path}
                                            </p>
                                            <p className="text-muted-foreground mt-0.5 text-[10px]">
                                                {selectedFile.editable
                                                    ? 'Dapat diedit · simpan membuat deployment baru'
                                                    : 'Pratinjau teks tidak tersedia'}
                                            </p>
                                        </div>
                                        {selectedFile.editable && (
                                            <button
                                                form="file-editor"
                                                disabled={
                                                    editor.processing ||
                                                    editor.data.content ===
                                                        selectedFile.content
                                                }
                                                className="inline-flex shrink-0 items-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-45"
                                            >
                                                <Save className="size-3.5" />
                                                {editor.processing
                                                    ? 'Menyimpan…'
                                                    : 'Simpan revisi'}
                                            </button>
                                        )}
                                    </div>
                                    {selectedFile.editable ? (
                                        <form
                                            id="file-editor"
                                            onSubmit={saveFile}
                                            className="flex min-h-0 flex-1 flex-col"
                                        >
                                            <textarea
                                                aria-label={`Isi file ${selectedFile.path}`}
                                                value={editor.data.content}
                                                onChange={(event) =>
                                                    editor.setData(
                                                        'content',
                                                        event.target.value,
                                                    )
                                                }
                                                spellCheck={false}
                                                className="min-h-[610px] flex-1 resize-none bg-[#091226] p-5 font-mono text-xs leading-6 text-blue-50 outline-none sm:p-7"
                                            />
                                            {editor.errors.content && (
                                                <p className="border-t bg-red-50 px-4 py-2 text-xs text-red-700">
                                                    {editor.errors.content}
                                                </p>
                                            )}
                                        </form>
                                    ) : (
                                        <div className="grid flex-1 place-items-center p-8 text-center">
                                            <div>
                                                <FileArchive className="mx-auto size-10 text-blue-300" />
                                                <h3 className="mt-3 font-bold">
                                                    File biner
                                                </h3>
                                                <p className="text-muted-foreground mt-1 text-xs">
                                                    File ini disajikan apa
                                                    adanya dan tidak dapat
                                                    diedit di browser.
                                                </p>
                                            </div>
                                        </div>
                                    )}
                                </>
                            ) : (
                                <div className="text-muted-foreground grid flex-1 place-items-center p-8 text-sm">
                                    Pilih file untuk mulai.
                                </div>
                            )}
                        </div>
                    </section>
                )}

                {tab === 'history' && (
                    <section className="luncur-card rounded-3xl p-5 sm:p-7">
                        <div className="flex items-start justify-between gap-4">
                            <div>
                                <span className="luncur-kicker">
                                    Immutable deployment
                                </span>
                                <h2 className="font-display mt-3 text-2xl font-bold">
                                    Riwayat publikasi
                                </h2>
                                <p className="text-muted-foreground mt-2 text-sm">
                                    Setiap upload dan penyimpanan editor membuat
                                    revisi baru. Unduh ZIP revisi mana pun tanpa
                                    mengubah website aktif.
                                </p>
                            </div>
                            <History className="size-7 text-blue-500" />
                        </div>
                        <div className="mt-7 space-y-3">
                            {deployments.map((deployment, index) => (
                                <div
                                    key={deployment.id}
                                    className={`flex flex-col gap-4 rounded-2xl border p-4 sm:flex-row sm:items-center sm:justify-between ${deployment.isCurrent ? 'border-blue-300 bg-blue-50/60 dark:bg-blue-950/30' : 'bg-background/55'}`}
                                >
                                    <div className="flex min-w-0 gap-3">
                                        <span
                                            className={`flex size-10 shrink-0 items-center justify-center rounded-xl ${deployment.isCurrent ? 'bg-blue-600 text-white' : 'bg-muted text-muted-foreground'}`}
                                        >
                                            {deployment.source === 'editor' ? (
                                                <Code2 className="size-4" />
                                            ) : (
                                                <Rocket className="size-4" />
                                            )}
                                        </span>
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="text-sm font-bold">
                                                    Deployment{' '}
                                                    {deployments.length - index}
                                                </p>
                                                {deployment.isCurrent && (
                                                    <span className="rounded-full bg-blue-600 px-2 py-0.5 text-[9px] font-bold text-white">
                                                        AKTIF
                                                    </span>
                                                )}
                                            </div>
                                            <p className="text-muted-foreground mt-1 truncate text-xs">
                                                {deployment.originalName ??
                                                    'Deployment'}{' '}
                                                · {deployment.fileCount} file ·{' '}
                                                {formatBytes(
                                                    deployment.totalSize,
                                                )}
                                            </p>
                                            <p className="text-muted-foreground mt-1 flex items-center gap-1 text-[10px]">
                                                <Clock3 className="size-3" />
                                                {new Intl.DateTimeFormat(
                                                    'id-ID',
                                                    {
                                                        dateStyle: 'medium',
                                                        timeStyle: 'short',
                                                    },
                                                ).format(
                                                    new Date(
                                                        deployment.publishedAt,
                                                    ),
                                                )}
                                                {deployment.actor
                                                    ? ` · ${deployment.actor}`
                                                    : ''}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 flex-wrap gap-2">
                                        {deployments.length > 1 && (
                                            <Link
                                                href={`/projects/${project.slug}/deployments/${deployment.id}/compare?base=${deployments[index + 1]?.id ?? deployments[index - 1].id}`}
                                                aria-label={`Bandingkan deployment ${deployments.length - index}`}
                                                className="dark:bg-card inline-flex items-center justify-center gap-2 rounded-xl border bg-white px-3.5 py-2 text-xs font-semibold hover:border-blue-300 hover:text-blue-700"
                                            >
                                                <GitCompareArrows className="size-3.5" />
                                                Bandingkan
                                            </Link>
                                        )}
                                        <a
                                            href={`/projects/${project.slug}/deployments/${deployment.id}/download`}
                                            download
                                            aria-label={`Unduh ZIP deployment ${deployments.length - index}`}
                                            className="dark:bg-card inline-flex items-center justify-center gap-2 rounded-xl border bg-white px-3.5 py-2 text-xs font-semibold hover:border-blue-300 hover:text-blue-700"
                                        >
                                            <Download className="size-3.5" />
                                            Unduh ZIP
                                        </a>
                                        {!deployment.isCurrent && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(
                                                        `/projects/${project.slug}/deployments/${deployment.id}/rollback`,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                                className="dark:bg-card inline-flex items-center justify-center gap-2 rounded-xl border bg-white px-3.5 py-2 text-xs font-semibold hover:border-blue-300 hover:text-blue-700"
                                            >
                                                <RefreshCcw className="size-3.5" />
                                                Aktifkan lagi
                                            </button>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                )}

                {tab === 'settings' && (
                    <section className="grid gap-4 xl:grid-cols-[1fr_360px]">
                        <form
                            onSubmit={saveSettings}
                            className="luncur-card rounded-3xl p-5 sm:p-7"
                        >
                            <span className="luncur-kicker">
                                Identitas website
                            </span>
                            <h2 className="font-display mt-3 text-2xl font-bold">
                                Pengaturan proyek
                            </h2>
                            <div className="mt-6 grid gap-5 sm:grid-cols-2">
                                <label className="grid gap-2 text-xs font-bold">
                                    Nama proyek
                                    <input
                                        value={settings.data.name}
                                        onChange={(event) =>
                                            settings.setData(
                                                'name',
                                                event.target.value,
                                            )
                                        }
                                        className="bg-background h-11 rounded-xl border px-3 text-sm font-normal outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                                    />
                                    {settings.errors.name && (
                                        <span className="font-normal text-red-600">
                                            {settings.errors.name}
                                        </span>
                                    )}
                                </label>
                                <label className="grid gap-2 text-xs font-bold">
                                    Slug URL
                                    <div className="bg-background flex h-11 items-center rounded-xl border focus-within:border-blue-500 focus-within:ring-2 focus-within:ring-blue-100">
                                        <span className="text-muted-foreground pl-3 text-xs font-normal">
                                            /s/
                                        </span>
                                        <input
                                            value={settings.data.slug}
                                            onChange={(event) =>
                                                settings.setData(
                                                    'slug',
                                                    event.target.value,
                                                )
                                            }
                                            className="min-w-0 flex-1 bg-transparent px-1 pr-3 text-sm font-normal outline-none"
                                        />
                                    </div>
                                    {settings.errors.slug && (
                                        <span className="font-normal text-red-600">
                                            {settings.errors.slug}
                                        </span>
                                    )}
                                </label>
                            </div>
                            <label className="bg-background/60 mt-6 flex items-center justify-between gap-4 rounded-2xl border p-4">
                                <span>
                                    <strong className="block text-sm">
                                        Website publik
                                    </strong>
                                    <small className="text-muted-foreground mt-1 block text-xs">
                                        Jika dimatikan, URL publik akan
                                        menampilkan 404. Preview tetap tersedia.
                                    </small>
                                </span>
                                <button
                                    type="button"
                                    role="switch"
                                    aria-checked={settings.data.is_published}
                                    onClick={() =>
                                        settings.setData(
                                            'is_published',
                                            !settings.data.is_published,
                                        )
                                    }
                                    className={`relative h-7 w-12 shrink-0 rounded-full transition ${settings.data.is_published ? 'bg-blue-600' : 'bg-slate-300 dark:bg-slate-700'}`}
                                >
                                    <span
                                        className={`absolute top-1 size-5 rounded-full bg-white shadow transition ${settings.data.is_published ? 'left-6' : 'left-1'}`}
                                    />
                                </button>
                            </label>
                            <button
                                disabled={settings.processing}
                                className="mt-6 inline-flex items-center gap-2 rounded-xl bg-blue-600 px-5 py-2.5 text-xs font-bold text-white hover:bg-blue-700"
                            >
                                <Check className="size-3.5" />
                                Simpan pengaturan
                            </button>
                        </form>
                        <aside className="luncur-card rounded-3xl border-amber-200 p-5 sm:p-7 dark:border-amber-900">
                            <span className="inline-flex rounded-full bg-amber-50 px-3 py-1 text-[10px] font-bold tracking-[.08em] text-amber-800 uppercase dark:bg-amber-950 dark:text-amber-300">
                                Zona berbahaya
                            </span>
                            <h2 className="font-display mt-4 text-xl font-bold">
                                Hapus proyek
                            </h2>
                            <p className="text-muted-foreground mt-2 text-xs leading-5">
                                Semua deployment, metadata, dan file proyek akan
                                dihapus permanen.
                            </p>
                            <button
                                type="button"
                                onClick={destroyProject}
                                className="mt-6 inline-flex items-center gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-xs font-bold text-amber-900 hover:bg-amber-100 dark:bg-amber-950 dark:text-amber-100"
                            >
                                <Trash2 className="size-3.5" />
                                Hapus proyek
                            </button>
                        </aside>
                    </section>
                )}
            </div>
        </>
    );
}

ProjectShow.layout = {
    breadcrumbs: [
        { title: 'Proyek', href: '/dashboard' },
        { title: 'Detail', href: '#' },
    ],
};
