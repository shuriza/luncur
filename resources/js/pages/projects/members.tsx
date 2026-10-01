import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Trash2, UserPlus, UsersRound } from 'lucide-react';
import { toast } from 'sonner';

type Member = {
    id: number;
    userId: number;
    name: string;
    email: string;
    role: string;
};
type Invitation = {
    id: string;
    email: string;
    role: string;
    expiresAt: string;
};

type Props = {
    project: { id: string; name: string };
    canManage: boolean;
    members: Member[];
    invitations: Invitation[];
    ownerId: number;
    currentUserId: number;
};

const roles = [
    { id: 'viewer', label: 'Viewer — hanya membaca' },
    { id: 'editor', label: 'Editor — mengubah ruang kerja' },
    { id: 'admin', label: 'Admin — menerbitkan dan mengelola akses' },
];

export default function Members({
    project,
    canManage,
    members,
    invitations,
    ownerId,
    currentUserId,
}: Props) {
    const form = useForm({ email: '', role: 'editor' });

    function invite(event: React.FormEvent) {
        event.preventDefault();
        form.post(`/projects/${project.id}/members/invitations`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('email');
            },
            onError: (errors) => toast.error(Object.values(errors)[0]),
        });
    }

    return (
        <>
            <Head title={`Anggota — ${project.name}`} />
            <main className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-5 px-4 py-6 sm:px-6 lg:py-8">
                <Link
                    href={`/projects/${project.id}`}
                    className="text-muted-foreground inline-flex items-center gap-2 text-xs font-semibold"
                >
                    <ArrowLeft className="size-4" /> Kembali ke proyek
                </Link>
                <header>
                    <h1 className="font-display flex items-center gap-2 text-2xl font-bold">
                        <UsersRound className="size-5 text-blue-600" /> Anggota
                        proyek
                    </h1>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {project.name} · hanya email terverifikasi yang dapat
                        menerima undangan.
                    </p>
                </header>

                {canManage && (
                    <form
                        onSubmit={invite}
                        className="luncur-card space-y-3 rounded-2xl p-5"
                    >
                        <label
                            className="block text-xs font-semibold"
                            htmlFor="member-email"
                        >
                            Email anggota
                        </label>
                        <div className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto]">
                            <input
                                id="member-email"
                                type="email"
                                required
                                value={form.data.email}
                                onChange={(event) =>
                                    form.setData('email', event.target.value)
                                }
                                className="min-w-0 rounded-lg border px-3 py-2 text-sm"
                                placeholder="nama@contoh.id"
                            />
                            <select
                                aria-label="Peran anggota"
                                value={form.data.role}
                                onChange={(event) =>
                                    form.setData('role', event.target.value)
                                }
                                className="rounded-lg border px-3 py-2 text-sm"
                            >
                                {roles.map((role) => (
                                    <option key={role.id} value={role.id}>
                                        {role.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {form.errors.email && (
                            <p className="text-xs text-red-600">
                                {form.errors.email}
                            </p>
                        )}
                        {form.errors.role && (
                            <p className="text-xs text-red-600">
                                {form.errors.role}
                            </p>
                        )}
                        <button
                            disabled={form.processing}
                            className="inline-flex items-center gap-2 rounded-xl bg-blue-600 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50"
                        >
                            <UserPlus className="size-4" /> Kirim undangan
                        </button>
                    </form>
                )}

                <section className="luncur-card rounded-2xl p-5">
                    <h2 className="text-sm font-bold">Pemilik dan anggota</h2>
                    <ul className="mt-3 divide-y">
                        <li className="flex flex-wrap items-center gap-3 py-3 text-xs">
                            <span className="min-w-0 flex-1">
                                <strong>Pemilik proyek</strong>
                                <span className="text-muted-foreground ml-2">
                                    Akses penuh
                                </span>
                            </span>
                        </li>
                        {members.map((member) => (
                            <li
                                key={member.id}
                                className="flex flex-wrap items-center gap-3 py-3 text-xs"
                            >
                                <span className="min-w-0 flex-1">
                                    <strong>{member.name}</strong>
                                    <span className="text-muted-foreground ml-2">
                                        {member.email}
                                    </span>
                                </span>
                                <span className="rounded-full bg-blue-50 px-2 py-1 text-[10px] font-semibold text-blue-800">
                                    {roles.find(
                                        (role) => role.id === member.role,
                                    )?.label ?? member.role}
                                </span>
                                {canManage &&
                                    member.userId !== ownerId &&
                                    (currentUserId === ownerId ||
                                        member.role !== 'admin') && (
                                        <button
                                            type="button"
                                            aria-label={`Cabut akses ${member.email}`}
                                            onClick={() =>
                                                router.delete(
                                                    `/projects/${project.id}/members/${member.id}`,
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="rounded-lg border border-red-300 p-2 text-red-700"
                                        >
                                            <Trash2 className="size-3.5" />
                                        </button>
                                    )}
                            </li>
                        ))}
                    </ul>
                </section>

                {canManage && invitations.length > 0 && (
                    <section className="luncur-card rounded-2xl p-5">
                        <h2 className="text-sm font-bold">Undangan tertunda</h2>
                        <p className="text-muted-foreground mt-1 text-xs">
                            Tautan penerimaan hanya dikirim melalui email dan
                            berlaku tujuh hari.
                        </p>
                        <ul className="mt-3 divide-y">
                            {invitations.map((invitation) => (
                                <li
                                    key={invitation.id}
                                    className="flex flex-wrap items-center gap-3 py-3 text-xs"
                                >
                                    <span className="min-w-0 flex-1">
                                        {invitation.email}
                                        <span className="text-muted-foreground ml-2">
                                            {roles.find(
                                                (role) =>
                                                    role.id === invitation.role,
                                            )?.label ?? invitation.role}
                                        </span>
                                    </span>
                                    <span className="text-muted-foreground">
                                        Berlaku s/d{' '}
                                        {new Date(
                                            invitation.expiresAt,
                                        ).toLocaleDateString('id-ID')}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.delete(
                                                `/projects/${project.id}/members/invitations/${invitation.id}`,
                                                { preserveScroll: true },
                                            )
                                        }
                                        className="rounded-lg border px-2 py-1 font-semibold"
                                    >
                                        Cabut
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </main>
        </>
    );
}
