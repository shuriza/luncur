import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight, UsersRound } from 'lucide-react';
import { dashboard } from '@/routes';

type Props = {
    projectName: string;
    email: string;
    role: string;
    valid: boolean;
    acceptUrl: string;
};

export default function AcceptInvitation({
    projectName,
    email,
    role,
    valid,
    acceptUrl,
}: Props) {
    return (
        <>
            <Head title="Undangan kolaborasi" />
            <main className="flex flex-1 items-center justify-center px-4 py-12">
                <section className="luncur-card w-full max-w-md space-y-4 rounded-2xl p-6">
                    <UsersRound className="size-6 text-blue-600" />
                    <h1 className="font-display text-xl font-bold">
                        Undangan proyek
                    </h1>
                    <p className="text-sm">
                        Anda diundang bergabung ke{' '}
                        <strong>{projectName}</strong> sebagai{' '}
                        <strong>{role}</strong>.
                    </p>
                    <p className="text-muted-foreground text-xs">
                        Ditujukan untuk {email}. Anda harus masuk dengan alamat
                        email terverifikasi yang sama.
                    </p>
                    {valid ? (
                        <button
                            type="button"
                            onClick={() => router.post(acceptUrl)}
                            className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white"
                        >
                            Terima undangan <ArrowRight className="size-4" />
                        </button>
                    ) : (
                        <p role="alert" className="text-sm text-red-700">
                            Undangan ini sudah tidak berlaku.
                        </p>
                    )}
                    <Link
                        href={dashboard()}
                        className="text-muted-foreground block text-xs font-semibold"
                    >
                        Kembali ke dashboard
                    </Link>
                </section>
            </main>
        </>
    );
}
