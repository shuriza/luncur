import { Head, Link } from '@inertiajs/react';
import { index as activityIndex } from '@/routes/activity';
import { show as projectShow } from '@/routes/projects';
import { Activity } from 'lucide-react';

type Event = {
    id: number;
    action: string;
    details: Record<string, unknown>;
    actor: string | null;
    project: { id: string; name: string; slug: string } | null;
    createdAt: string | null;
};

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

const labels: Record<string, string> = {
    project_created: 'Proyek dibuat',
    slug_changed: 'Alamat publik diubah',
    publish: 'Rilis dipublikasikan',
    unpublish: 'Website dinonaktifkan',
    reconfigure: 'Pengaturan rilis diubah',
    restore_snapshot: 'Snapshot dipulihkan ke ruang kerja',
    restore_files: 'File terpilih dipulihkan',
    trashed: 'Proyek dipindahkan ke sampah',
    share_created: 'Link pratinjau dibuat',
    share_revoked: 'Link pratinjau dicabut',
    domain_added: 'Domain ditambahkan',
    domain_verified: 'Domain diverifikasi',
    domain_removed: 'Domain dilepas',
    api_token_created: 'Token API dibuat',
    suspend: 'Proyek ditangguhkan',
    resume: 'Penangguhan dibuka',
};

export default function ActivityIndex({
    events,
}: {
    events: Paginated<Event>;
}) {
    return (
        <>
            <Head title="Aktivitas" />
            <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-5 px-4 py-5 sm:px-6 lg:py-8">
                <div>
                    <h1 className="font-display flex items-center gap-2 text-2xl font-bold">
                        <Activity className="size-5 text-blue-600" /> Pusat
                        aktivitas
                    </h1>
                    <p className="text-muted-foreground mt-1 text-sm">
                        Catatan tindakan yang mengubah keadaan proyek.
                        Notifikasi sesaat bisa hilang; daftar ini tidak.
                    </p>
                </div>

                {events.data.length === 0 ? (
                    <p className="luncur-card rounded-2xl p-8 text-center text-sm">
                        Belum ada aktivitas tercatat.
                    </p>
                ) : (
                    <ol className="space-y-2">
                        {events.data.map((event) => (
                            <li
                                key={event.id}
                                className="luncur-card rounded-2xl p-4"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="text-sm font-bold">
                                        {labels[event.action] ?? event.action}
                                    </span>
                                    {event.project && (
                                        <Link
                                            href={projectShow(event.project.id)}
                                            className="text-xs font-semibold text-blue-700 underline underline-offset-2 dark:text-blue-300"
                                        >
                                            {event.project.name}
                                        </Link>
                                    )}
                                </div>
                                <p className="text-muted-foreground mt-1 text-xs">
                                    {event.createdAt
                                        ? new Date(
                                              event.createdAt,
                                          ).toLocaleString('id-ID')
                                        : ''}
                                    {event.actor ? ` · ${event.actor}` : ''}
                                </p>
                            </li>
                        ))}
                    </ol>
                )}

                {events.last_page > 1 && (
                    <nav
                        className="flex items-center justify-center gap-2 text-xs"
                        aria-label="Navigasi aktivitas"
                    >
                        {events.prev_page_url ? (
                            <Link
                                href={events.prev_page_url}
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
                            {events.current_page} / {events.last_page}
                        </span>
                        {events.next_page_url ? (
                            <Link
                                href={events.next_page_url}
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
            </div>
        </>
    );
}

ActivityIndex.layout = {
    breadcrumbs: [{ title: 'Aktivitas', href: activityIndex() }],
};
