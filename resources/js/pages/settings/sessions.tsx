import { Head, router } from '@inertiajs/react';
import { Laptop, LogOut, ShieldCheck } from 'lucide-react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { destroy, destroyOthers, edit } from '@/routes/sessions';

type Session = {
    id: string;
    isCurrent: boolean;
    ipAddress: string | null;
    device: string;
    lastActiveAt: string;
};

type Props = {
    sessions: Session[];
    supported: boolean;
};

export default function Sessions({ sessions, supported }: Props) {
    function endSession(session: Session) {
        router.delete(destroy(session.id).url, { preserveScroll: true });
    }

    function endOtherSessions() {
        router.delete(destroyOthers().url, { preserveScroll: true });
    }

    const others = sessions.filter((session) => !session.isCurrent).length;

    return (
        <>
            <Head title="Sesi aktif" />

            <h1 className="sr-only">Sesi aktif</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Sesi aktif"
                    description="Perangkat yang sedang masuk ke akun ini. Akhiri sesi yang tidak Anda kenali."
                />

                {!supported && (
                    <p
                        className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs dark:border-amber-800 dark:bg-amber-950/40"
                        data-testid="sessions-unsupported"
                    >
                        Daftar sesi hanya tersedia saat driver sesi diatur ke
                        <span className="font-mono"> database</span>.
                        Konfigurasi saat ini tidak menyimpan sesi di tabel, jadi
                        daftar ini tidak dapat ditampilkan.
                    </p>
                )}

                <ul className="space-y-2" data-testid="session-list">
                    {sessions.map((session) => (
                        <li
                            key={session.id}
                            className="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3"
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <Laptop className="text-muted-foreground size-4 shrink-0" />
                                <div className="min-w-0">
                                    <p className="flex items-center gap-2 text-sm font-semibold">
                                        {session.device}
                                        {session.isCurrent && (
                                            <span className="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">
                                                <ShieldCheck className="size-3" />
                                                Sesi ini
                                            </span>
                                        )}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        {session.ipAddress ??
                                            'IP tidak tercatat'}{' '}
                                        · Terakhir aktif{' '}
                                        {new Date(
                                            session.lastActiveAt,
                                        ).toLocaleString('id-ID')}
                                    </p>
                                </div>
                            </div>

                            {session.isCurrent ? (
                                <span className="text-muted-foreground text-xs">
                                    Gunakan tombol keluar untuk mengakhiri.
                                </span>
                            ) : (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => endSession(session)}
                                    className="gap-1.5"
                                >
                                    <LogOut className="size-3.5" />
                                    Akhiri
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>

                {supported && others > 0 && (
                    <Button
                        variant="destructive"
                        size="sm"
                        onClick={endOtherSessions}
                    >
                        Akhiri {others} sesi lain
                    </Button>
                )}

                {supported && (
                    <p className="text-muted-foreground text-xs">
                        Sesi berakhir saat barisnya dihapus. Perangkat yang
                        diakhiri akan diminta masuk kembali pada permintaan
                        berikutnya.
                    </p>
                )}
            </div>
        </>
    );
}

Sessions.layout = {
    breadcrumbs: [
        {
            title: 'Sesi aktif',
            href: edit(),
        },
    ],
};
