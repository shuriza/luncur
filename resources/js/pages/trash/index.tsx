import { Head, Link, router } from '@inertiajs/react';
import { RotateCcw, Trash2 } from 'lucide-react';
import {
    destroy as purgeProject,
    restore as restoreProject,
} from '@/routes/projects';
import { index as trashIndex } from '@/routes/trash';

type TrashedProject = {
    id: string;
    name: string;
    slug: string;
    fileCount: number;
    totalSize: number;
    deletedAt: string | null;
    purgeAfter: string | null;
};

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

export default function TrashIndex({
    projects,
}: {
    projects: Paginated<TrashedProject>;
}) {
    function purge(project: TrashedProject) {
        if (
            !window.confirm(
                `Hapus permanen “${project.name}”? Seluruh file dan riwayatnya ikut terhapus dan tidak dapat dipulihkan.`,
            )
        )
            return;

        router.delete(purgeProject.url(project.id), { preserveScroll: true });
    }

    return (
        <>
            <Head title="Sampah" />
            <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-5 px-4 py-5 sm:px-6 lg:py-8">
                <div>
                    <h1 className="font-display flex items-center gap-2 text-2xl font-bold">
                        <Trash2 className="size-5 text-blue-600" /> Sampah
                    </h1>
                    <p className="text-muted-foreground mt-1 text-sm">
                        Proyek di sini tidak dilayani publik. File tetap
                        tersimpan sehingga dapat dipulihkan, dan masih dihitung
                        sebagai pemakaian penyimpanan.
                    </p>
                </div>

                {projects.data.length === 0 ? (
                    <p className="luncur-card rounded-2xl p-8 text-center text-sm">
                        Sampah kosong.
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {projects.data.map((project) => (
                            <li
                                key={project.id}
                                className="luncur-card flex flex-wrap items-center gap-3 rounded-2xl p-4"
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-bold">
                                        {project.name}
                                    </p>
                                    <p className="text-muted-foreground mt-0.5 text-xs">
                                        {project.fileCount} file ·{' '}
                                        {formatBytes(project.totalSize)} ·
                                        dihapus{' '}
                                        {project.deletedAt
                                            ? new Date(
                                                  project.deletedAt,
                                              ).toLocaleDateString('id-ID')
                                            : '—'}
                                    </p>
                                    {project.purgeAfter && (
                                        <p className="text-muted-foreground mt-0.5 text-[10px]">
                                            Pemilik dapat memulihkan sampai{' '}
                                            {new Date(
                                                project.purgeAfter,
                                            ).toLocaleDateString('id-ID')}
                                            . Penghapusan permanen tetap
                                            dilakukan manual.
                                        </p>
                                    )}
                                </div>
                                <button
                                    type="button"
                                    onClick={() =>
                                        router.post(
                                            restoreProject.url(project.id),
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                    className="hover:bg-muted inline-flex items-center gap-1 rounded-lg border px-3 py-1.5 text-xs font-semibold"
                                >
                                    <RotateCcw className="size-3.5" /> Pulihkan
                                </button>
                                <button
                                    type="button"
                                    onClick={() => purge(project)}
                                    className="inline-flex items-center gap-1 rounded-lg border border-red-300 px-3 py-1.5 text-xs font-bold text-red-700"
                                >
                                    <Trash2 className="size-3.5" /> Hapus
                                    permanen
                                </button>
                            </li>
                        ))}
                    </ul>
                )}

                {projects.last_page > 1 && (
                    <nav
                        className="flex items-center justify-center gap-2 text-xs"
                        aria-label="Navigasi sampah"
                    >
                        {projects.prev_page_url ? (
                            <Link
                                href={projects.prev_page_url}
                                preserveScroll
                                className="hover:bg-muted rounded-lg border px-3 py-1.5 font-semibold"
                            >
                                Sebelumnya
                            </Link>
                        ) : null}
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
                        ) : null}
                    </nav>
                )}
            </div>
        </>
    );
}

TrashIndex.layout = {
    breadcrumbs: [{ title: 'Sampah', href: trashIndex() }],
};
