import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    BarChart3,
    CalendarClock,
    Copy,
    Download,
    ExternalLink,
    Files,
    Globe2,
    History,
    Monitor,
    Plus,
    Rocket,
    Settings,
    Trash2,
    UploadCloud,
    UsersRound,
} from 'lucide-react';
import {
    FormEvent,
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { toast } from 'sonner';
import EditorPanel from '@/components/editor-panel';
import FileExplorer, { type ExplorerFile } from '@/components/file-explorer';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import ProjectAccessPanel, {
    type Domain,
    type Share,
} from '@/components/project-access-panel';
import RevisionHistory, { type Revision } from '@/components/revision-history';
import SitePreview from '@/components/site-preview';
import SiteReadiness, { type Readiness } from '@/components/site-readiness';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { dashboard as dashboardRoute } from '@/routes';
import {
    download as downloadDeployment,
    publish as publishDeployment,
    restore as restoreDeployment,
    schedule as scheduleDeployment,
    store as storeDeployment,
    unpublish as unpublishDeployments,
} from '@/routes/deployments';
import {
    destroy as destroyDomain,
    store as storeDomain,
    verify as verifyDomain,
} from '@/routes/domains';
import {
    assets as uploadAssetsRoute,
    batch as batchFiles,
    batchUpdate as batchUpdateFiles,
    store as storeFile,
} from '@/routes/files';
import {
    destroy as deleteProject,
    show as projectShow,
    update as updateProject,
    webhook as projectWebhook,
} from '@/routes/projects';
import {
    destroy as clearSitePassword,
    update as updateSitePassword,
} from '@/routes/projects/site-password';
import { rotate as rotateWebhook } from '@/routes/projects/webhook';
import { retry as webhookRetry } from '@/routes/projects/webhook/deliveries';
import { download as downloadAnalytics } from '@/routes/projects/analytics';
import { configuration as projectConfiguration } from '@/routes/projects';
import {
    invite as inviteMember,
    remove as removeMember,
    revoke as revokeInvitation,
} from '@/routes/projects/members';
import { destroy as destroyShare, store as storeShare } from '@/routes/shares';
import releases from '@/routes/releases';
import { destroy as destroySchedule } from '@/routes/schedules';

/**
 * Surface the first message of a failed Inertia visit.
 *
 * Used by the requests that are fired directly through `router`, because those
 * have no form of their own to render an error next to.
 */
function notifyFailure(messages: Record<string, string>): void {
    const [message] = Object.values(messages);

    if (message !== undefined) toast.error(message);
}

type RedirectRule = { from: string; to: string; status: 301 | 302 };

type Configuration = {
    routing: string;
    not_found: string | null;
    redirects?: RedirectRule[];
};

type Project = {
    id: string;
    name: string;
    slug: string;
    lockVersion: number;
    isPublished: boolean;
    isSuspended: boolean;
    suspensionReason: string | null;
    publicUrl: string;
    /** Preferred address when a verified custom host exists, else null. */
    customPublicUrl: string | null;
    previewUrl: string;
    workingDeploymentId: string | null;
    publishedRelease: {
        id: string;
        deploymentId: string;
        action: string;
        note: string | null;
        configuration: Configuration;
        publishedAt: string | null;
    } | null;
    configuration: Configuration;
    updatedAt: string | null;
    canManageMembers: boolean;
    canUpdate: boolean;
    canPublish: boolean;
    isOwner: boolean;
    canManageSettings: boolean;
    hasSitePassword: boolean;
    webhookUrl: string | null;
    hasWebhookSecret: boolean;
    requiresReleaseApproval: boolean;
    canReviewReleases: boolean;
    /** Recent outbound webhook attempts; empty for a member who cannot manage settings. */
    webhookDeliveries: WebhookDelivery[];
    pendingApprovals: PendingApproval[];
    pendingSchedules: PendingSchedule[];
};

type PendingApproval = {
    id: string;
    deploymentId: string;
    requestedBy: string | null;
    createdAt: string;
    note: string | null;
};

type PendingSchedule = {
    id: string;
    deploymentId: string;
    publishAt: string;
    note: string | null;
    lastError: string | null;
};

type WebhookDelivery = {
    id: string;
    event: string;
    status: 'pending' | 'delivered' | 'failed';
    attempts: number;
    responseStatus: number | null;
    lastError: string | null;
    deploymentId: string;
    deploymentStatus: string | null;
    createdAt: string | null;
    lastAttemptAt: string | null;
    deliveredAt: string | null;
};

type SelectedFile = {
    id: number;
    path: string;
    content: string | null;
    editable: boolean;
} | null;

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

type ActivityEvent = {
    id: number;
    action: string;
    /** Human label supplied by the server. */
    label: string;
    details: Record<string, unknown>;
    actor: string | null;
    createdAt: string | null;
};

type Analytics = {
    days: number;
    totalViews: number;
    daily: Array<{ date: string; views: number }>;
    topPages: Array<{ path: string; views: number }>;
};

type TeamMember = {
    id: number;
    userId: number;
    name: string;
    email: string;
    role: string;
};
type TeamInvitation = {
    id: string;
    email: string;
    role: string;
    expiresAt: string;
};

type Props = {
    project: Project;
    analytics: Analytics;
    analyticsDays: 7 | 30 | 90;
    team: {
        members: TeamMember[];
        invitations: TeamInvitation[];
        ownerId: number;
        currentUserId: number;
        plan: { label: string; projects: number; storage_bytes: number };
    };
    files: ExplorerFile[];
    selectedFile: SelectedFile;
    deployments: Paginated<Revision>;
    activity: ActivityEvent[];
    shares: Share[];
    domains: Domain[];
    readiness: Readiness | null;
};

type Tab =
    | 'preview'
    | 'files'
    | 'history'
    | 'analytics'
    | 'members'
    | 'access'
    | 'settings';

const TABS: readonly Tab[] = [
    'preview',
    'files',
    'history',
    'analytics',
    'members',
    'access',
    'settings',
];

function isTab(value: string | null): value is Tab {
    return value !== null && (TABS as readonly string[]).includes(value);
}

export default function ProjectShow({
    project,
    analytics,
    analyticsDays,
    team,
    files,
    selectedFile,
    deployments,
    activity,
    shares,
    domains,
    readiness,
}: Props) {
    const { flash, auth, errors } = usePage().props;
    /**
     * Every tab is addressable through `?tab=`, not only the statistics tab.
     * A tab that lives only in component state cannot be linked to, which made
     * the members view reachable only by clicking and led to a second page
     * duplicating it just to have an address.
     */
    const [tab, setTab] = useState<Tab>(() => {
        if (typeof window === 'undefined') {
            return 'preview';
        }

        const requested = new URLSearchParams(window.location.search).get(
            'tab',
        );

        return isTab(requested) ? requested : 'preview';
    });
    // Bumped on every accepted editor save, so the editor can drop the local
    // copies it no longer needs.
    const [savedTick, setSavedTick] = useState(0);
    const [fileAction, setFileAction] = useState<
        'create' | 'rename' | 'delete' | null
    >(null);
    const [actionFile, setActionFile] = useState<ExplorerFile | null>(null);
    const [batchAction, setBatchAction] = useState<{
        kind: 'move' | 'delete';
        files: ExplorerFile[];
    } | null>(null);
    const [targetDirectory, setTargetDirectory] = useState('');
    const [draftPaths, setDraftPaths] = useState<string[]>([]);
    // The access panel fires its requests directly, so it needs its own busy
    // signal: `useForm` is only created for the forms on this page.
    const [busy, setBusy] = useState(false);
    const [retryingDeliveryId, setRetryingDeliveryId] = useState<string | null>(
        null,
    );
    const [refreshingWebhooks, setRefreshingWebhooks] = useState(false);
    const revisionInput = useRef<HTMLInputElement>(null);
    const assetInput = useRef<HTMLInputElement>(null);

    /*
     * The tree offers a "changed" filter, which had nothing to filter on: no
     * code ever set the flag. The editor owns the unsaved edits, so it reports
     * them and the tree is derived from that.
     */
    const explorerFiles = useMemo(() => {
        const edited = new Set(draftPaths);

        return files.map((file) => ({
            ...file,
            changed: edited.has(file.path),
        }));
    }, [files, draftPaths]);

    const handleDraftPathsChange = useCallback((paths: string[]) => {
        setDraftPaths(paths);
    }, []);

    /*
     * Keys that a visible control already reports next to itself. Anything else
     * — a failure raised by a request no form owns — has no other surface, and
     * used to be written into `errors` and never shown.
     */
    const inlineErrorKeys = new Set([
        // Rendered by the file dialog, the editor panel, the revision form, the
        // settings form, the publish panel, and the access panel respectively.
        'path',
        'content',
        'upload',
        'files',
        'assets',
        'operations',
        'name',
        'slug',
        'not_found',
        'routing',
        'deployment_id',
        'host',
        'domain',
        'base_version',
        // Rendered inside the publish panel, next to the button that failed.
        'approval',
    ]);
    const pageErrors = Object.entries(errors).filter(
        ([key]) => !inlineErrorKeys.has(key),
    );
    const operation = useForm({
        path: '',
        content: '',
        base_version: project.lockVersion,
    });
    const publish = useForm<{ base_version: number; note: string }>({
        base_version: project.lockVersion,
        note: '',
    });
    const schedule = useForm<{ publish_at: string; note: string }>({
        publish_at: '',
        note: '',
    });
    const batch = useForm({ path: '', base_version: project.lockVersion });
    const editorSave = useForm<{
        files: Array<{ path: string; content: string }>;
        base_version: number;
    }>({ files: [], base_version: project.lockVersion });
    const revision = useForm<{ upload: File | null }>({ upload: null });
    const settings = useForm({
        name: project.name,
        slug: project.slug,
        requires_release_approval: project.requiresReleaseApproval,
        base_version: project.lockVersion,
    });
    const configure = useForm({
        routing: project.configuration.routing,
        not_found: project.configuration.not_found ?? '',
        redirects: project.configuration.redirects ?? [],
        base_version: project.lockVersion,
    });
    const webhook = useForm({
        webhook_url: project.webhookUrl ?? '',
    });
    const sitePassword = useForm({
        password: '',
        password_confirmation: '',
    });
    const memberInvite = useForm({
        email: '',
        role: 'editor' as 'viewer' | 'editor' | 'admin',
    });
    const redirectErrors = Object.entries(configure.errors).filter(
        ([key]) =>
            key === 'redirects' ||
            key.startsWith('redirects.') ||
            key === 'configuration.redirects' ||
            key.startsWith('configuration.redirects.'),
    );

    function updateRedirect(index: number, changes: Partial<RedirectRule>) {
        configure.setData(
            'redirects',
            configure.data.redirects.map((rule, ruleIndex) =>
                ruleIndex === index ? { ...rule, ...changes } : rule,
            ),
        );
    }

    useEffect(() => {
        if (flash.success) toast.success(flash.success);
    }, [flash.success]);

    useEffect(() => {
        if (flash.error) toast.error(flash.error);
    }, [flash.error]);

    useEffect(() => {
        if (flash.shareUrl) {
            void navigator.clipboard
                .writeText(flash.shareUrl)
                .then(() => toast.success('Link disalin ke papan klip.'))
                .catch(() => undefined);
        }
    }, [flash.shareUrl]);

    useEffect(() => {
        if (!deployments.data.some((item) => item.status === 'processing')) {
            return;
        }

        const timer = window.setInterval(() => {
            router.reload({ only: ['project', 'deployments', 'activity'] });
        }, 5000);

        return () => window.clearInterval(timer);
    }, [deployments.data]);

    function selectFile(file: ExplorerFile) {
        setTab('files');
        router.get(
            projectShow.url(project.id),
            { file: file.id },
            { preserveScroll: true, preserveState: true },
        );
    }

    function openFileAction(
        action: 'create' | 'rename' | 'delete',
        file: ExplorerFile | null,
        directory = '',
    ) {
        operation.clearErrors();
        operation.setData({
            path:
                action === 'create'
                    ? directory === ''
                        ? ''
                        : `${directory}/`
                    : (file?.path ?? ''),
            content: '',
            base_version: project.lockVersion,
        });
        setActionFile(file);
        setFileAction(action);
    }

    function submitFileAction(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setFileAction(null);
                setActionFile(null);
                setTab('files');
            },
        };
        const url = storeFile.url(project.id);

        /*
         * `useForm` captures its initial data once, so `base_version` stayed at
         * whatever the version was when the page loaded. Any other write in the
         * meantime — another tab, an upload, a save — would then make this
         * request look stale and be rejected. Read the version at submit time.
         */
        operation.transform((data) => ({
            ...data,
            base_version: project.lockVersion,
        }));

        if (fileAction === 'create') operation.post(url, options);
        else if (fileAction === 'rename' && actionFile)
            operation.patch(`${url}/${actionFile.id}`, options);
        else if (fileAction === 'delete' && actionFile)
            operation.delete(`${url}/${actionFile.id}`, options);
    }

    function submitBatch(event: FormEvent) {
        event.preventDefault();
        if (batchAction === null) return;

        const operations =
            batchAction.kind === 'delete'
                ? batchAction.files.map((file) => ({
                      type: 'delete' as const,
                      path: file.path,
                  }))
                : batchAction.files.map((file) => ({
                      type: 'rename' as const,
                      path: file.path,
                      target: `${batch.data.path.replace(/\/+$/, '')}/${file.path.split('/').pop()}`,
                  }));

        router.post(
            batchFiles.url(project.id),
            { base_version: project.lockVersion, operations },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setBatchAction(null),
                onError: notifyFailure,
            },
        );
    }

    function saveEditorChanges(
        changes: Record<string, { content: string; baseVersion: string }>,
    ) {
        const versions = new Set(
            Object.values(changes).map((draft) => draft.baseVersion),
        );
        if (versions.size !== 1 || !versions.has(String(project.lockVersion))) {
            editorSave.setError(
                'base_version',
                'Draft dibuat terhadap revisi yang berbeda atau sudah usang. Muat ulang dan tinjau perbedaan sebelum menyimpan.',
            );
            return;
        }
        editorSave.transform(() => ({
            base_version: project.lockVersion,
            files: Object.entries(changes).map(([path, draft]) => ({
                path,
                content: draft.content,
            })),
        }));
        editorSave.post(batchUpdateFiles.url(project.id), {
            preserveScroll: true,
            onSuccess: () => {
                setSavedTick((tick) => tick + 1);
                toast.success('Revisi kerja disimpan.');
            },
        });
    }

    function uploadRevision(event: FormEvent) {
        event.preventDefault();
        revision.transform((data) => ({
            ...data,
            base_version: project.lockVersion,
        }));
        revision.post(storeDeployment.url(project.id), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => revision.reset(),
        });
    }

    function uploadAssets(event: FormEvent) {
        event.preventDefault();
        const input = assetInput.current;
        if (!input?.files?.length) return;

        const selected = Array.from(input.files);
        const payload = new FormData();
        payload.append('base_version', String(project.lockVersion));
        payload.append('directory', targetDirectory);
        selected.forEach((file) => payload.append('assets[]', file));

        router.post(uploadAssetsRoute.url(project.id), payload, {
            forceFormData: true,
            preserveScroll: true,
            onError: notifyFailure,
            onSuccess: () => {
                input.value = '';
                toast.success('Aset disimpan sebagai revisi kerja baru.');
            },
        });
    }

    function publishRevision(deploymentId: string, note = '') {
        publish.transform(() => ({
            base_version: project.lockVersion,
            note,
        }));
        publish.post(publishDeployment.url([project.id, deploymentId]), {
            preserveScroll: true,
        });
    }

    /**
     * Publish the working revision.
     *
     * The page already knows which revision that is, so it must not be looked
     * up in `deployments` — that list is one page of a paginated history, and a
     * project with more revisions than fit on a page would leave the button
     * silently doing nothing.
     */
    function publishWorkingRevision() {
        if (project.workingDeploymentId === null) return;

        publishRevision(project.workingDeploymentId, publish.data.note);
    }

    /**
     * Schedule the working revision for later.
     *
     * `datetime-local` needs a local, minute-precision string; sending an
     * ISO instant would be rejected by the `Y-m-d\TH:i` rule, and the server
     * interprets what it receives in the application timezone.
     */
    function scheduleWorkingRevision() {
        if (project.workingDeploymentId === null) return;

        schedule.post(
            scheduleDeployment.url([project.id, project.workingDeploymentId]),
            { preserveScroll: true },
        );
    }

    function cancelSchedule(id: string) {
        router.delete(
            destroySchedule.url({ project: project.id, schedule: id }),
            {
                preserveScroll: true,
                onError: notifyFailure,
            },
        );
    }
    function restoreRevision(revisionToRestore: Revision) {
        router.post(
            restoreDeployment.url([project.id, revisionToRestore.id]),
            { base_version: project.lockVersion },
            { preserveScroll: true, onError: notifyFailure },
        );
    }

    function unpublish() {
        if (
            !window.confirm(
                'Nonaktifkan website dari publik? File dan riwayat tetap tersimpan.',
            )
        )
            return;

        router.post(
            unpublishDeployments.url(project.id),
            { base_version: project.lockVersion },
            { preserveScroll: true, onError: notifyFailure },
        );
    }

    function saveSettings(event: FormEvent) {
        event.preventDefault();
        settings.transform((data) => ({
            ...data,
            base_version: project.lockVersion,
        }));
        settings.patch(updateProject.url(project.id), { preserveScroll: true });
    }

    function saveConfiguration(event: FormEvent) {
        event.preventDefault();
        configure.transform((data) => ({
            ...data,
            base_version: project.lockVersion,
        }));
        configure.post(projectConfiguration.url(project.id), {
            preserveScroll: true,
        });
    }

    function saveSitePassword(event: FormEvent) {
        event.preventDefault();
        sitePassword.post(updateSitePassword.url(project.id), {
            preserveScroll: true,
            onSuccess: () => sitePassword.reset(),
        });
    }

    function removeSitePassword() {
        if (
            !window.confirm(
                'Lepas kata sandi? Pengunjung bisa membuka situs tanpa kata sandi.',
            )
        ) {
            return;
        }
        router.delete(clearSitePassword.url(project.id), {
            preserveScroll: true,
            onSuccess: () => sitePassword.resetAndClearErrors(),
            onError: notifyFailure,
        });
    }

    function saveWebhook(event: FormEvent) {
        event.preventDefault();
        webhook.post(projectWebhook.url(project.id), { preserveScroll: true });
    }

    function rotateWebhookSecret() {
        if (
            window.confirm(
                'Membuat secret baru akan menghentikan verifikasi konsumen sampai mereka memakai secret baru. Lanjutkan?',
            )
        ) {
            router.post(
                rotateWebhook.url(project.id),
                {},
                { preserveScroll: true, onError: notifyFailure },
            );
        }
    }

    function retryWebhookDelivery(deliveryId: string) {
        const delivery = project.webhookDeliveries.find(
            (item) => item.id === deliveryId,
        );
        if (
            !project.canManageSettings ||
            !project.webhookUrl ||
            !project.hasWebhookSecret ||
            delivery?.status !== 'failed' ||
            retryingDeliveryId !== null
        )
            return;
        setRetryingDeliveryId(deliveryId);
        router.post(
            webhookRetry.url({
                project: project.id,
                webhookDelivery: deliveryId,
            }),
            {},
            {
                preserveScroll: true,
                onError: notifyFailure,
                onFinish: () => setRetryingDeliveryId(null),
            },
        );
    }

    async function copyUrl() {
        try {
            await navigator.clipboard.writeText(project.publicUrl);
            toast.success('URL publik disalin.');
        } catch {
            toast.error('Peramban menolak akses papan klip.');
        }
    }

    function destroyProject() {
        if (
            window.confirm(
                `Pindahkan “${project.name}” ke sampah? Website langsung tidak dilayani publik.`,
            )
        ) {
            router.delete(deleteProject.url(project.id));
        }
    }

    const tabs: Array<{ id: Tab; label: string; icon: typeof Monitor }> = [
        { id: 'preview', label: 'Preview', icon: Monitor },
        ...(project.canUpdate
            ? [{ id: 'files' as const, label: 'File & editor', icon: Files }]
            : []),
        { id: 'history', label: 'Riwayat', icon: History },
        { id: 'analytics', label: 'Statistik', icon: BarChart3 },
        ...(project.canManageMembers
            ? [{ id: 'members' as const, label: 'Anggota', icon: UsersRound }]
            : []),
        ...(project.canManageMembers
            ? [{ id: 'access' as const, label: 'Bagikan', icon: Globe2 }]
            : []),
        ...(project.canUpdate
            ? [{ id: 'settings' as const, label: 'Pengaturan', icon: Settings }]
            : []),
    ];

    /**
     * Switch tab instantly and record the choice in the address bar.
     *
     * The address is updated with `history.replaceState` rather than a router
     * visit: the tab is pure client state, so re-requesting the page just to
     * change the query string would refetch every prop for no new data.
     */
    function selectTab(next: Tab) {
        setTab(next);

        if (typeof window === 'undefined') {
            return;
        }

        const url = new URL(window.location.href);
        url.searchParams.set('tab', next);
        window.history.replaceState(window.history.state, '', url);
    }

    const revisionOptions = deployments.data
        .filter((item) => item.status === 'ready')
        .map((item) => ({
            id: item.id,
            label: `${item.publishedAt ? new Date(item.publishedAt).toLocaleString('id-ID') : 'Waktu belum tersedia'} · ${item.source}${
                item.isWorking ? ' · ruang kerja' : ''
            }`,
        }));
    const peakDailyViews = Math.max(
        1,
        ...analytics.daily.map((day) => day.views),
    );

    return (
        <>
            <Head title={project.name} />

            {pageErrors.length > 0 && (
                <div
                    role="alert"
                    className="mb-4 rounded-xl border border-red-300 bg-red-50 p-3 text-xs text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300"
                >
                    <p className="font-bold">
                        Permintaan terakhir tidak dapat diproses.
                    </p>
                    <ul className="mt-1 space-y-0.5">
                        {pageErrors.map(([key, message]) => (
                            <li key={key}>{message}</li>
                        ))}
                    </ul>
                </div>
            )}

            <Dialog
                open={fileAction !== null}
                onOpenChange={(open) => {
                    if (!open && !operation.processing) setFileAction(null);
                }}
            >
                <DialogContent className="max-h-[90dvh] overflow-y-auto rounded-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {fileAction === 'create'
                                ? 'Tambah file teks'
                                : fileAction === 'rename'
                                  ? 'Ubah nama atau pindahkan file'
                                  : 'Hapus file'}
                        </DialogTitle>
                        <DialogDescription>
                            {fileAction === 'delete'
                                ? 'File dihapus dari revisi kerja baru. Rilis publik tidak berubah sampai Anda mempublikasikan.'
                                : 'Operasi membuat revisi kerja baru. Gunakan / untuk folder. Referensi di dalam HTML/CSS tidak diperbarui otomatis.'}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitFileAction} className="space-y-4">
                        {fileAction === 'delete' ? (
                            <p className="font-mono text-sm break-all">
                                {actionFile?.path}
                            </p>
                        ) : (
                            <div>
                                <label
                                    htmlFor="operation-path"
                                    className="mb-2 block text-sm font-semibold"
                                >
                                    Path file
                                </label>
                                <input
                                    id="operation-path"
                                    required
                                    maxLength={512}
                                    value={operation.data.path}
                                    onChange={(event) =>
                                        operation.setData(
                                            'path',
                                            event.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border px-3 py-2 font-mono text-sm"
                                />
                                {operation.errors.path && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {operation.errors.path}
                                    </p>
                                )}
                            </div>
                        )}
                        {fileAction === 'create' && (
                            <div>
                                <label
                                    htmlFor="operation-content"
                                    className="mb-2 block text-sm font-semibold"
                                >
                                    Isi awal
                                </label>
                                <textarea
                                    id="operation-content"
                                    rows={6}
                                    value={operation.data.content}
                                    onChange={(event) =>
                                        operation.setData(
                                            'content',
                                            event.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border px-3 py-2 font-mono text-xs"
                                />
                                {operation.errors.content && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {operation.errors.content}
                                    </p>
                                )}
                            </div>
                        )}
                        {operation.errors.base_version && (
                            <p className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                                {operation.errors.base_version}
                            </p>
                        )}
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setFileAction(null)}
                                className="hover:bg-muted rounded-lg border px-4 py-2 text-sm font-semibold"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={operation.processing}
                                className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                            >
                                {operation.processing ? 'Memproses…' : 'Simpan'}
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={batchAction !== null}
                onOpenChange={(open) => {
                    if (!open) setBatchAction(null);
                }}
            >
                <DialogContent className="max-w-lg rounded-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {batchAction?.kind === 'delete'
                                ? `Hapus ${batchAction.files.length} file`
                                : `Pindahkan ${batchAction?.files.length ?? 0} file`}
                        </DialogTitle>
                        <DialogDescription>
                            Seluruh perubahan diterapkan sebagai satu revisi
                            kerja. Jika satu path ditolak, tidak ada yang
                            berubah.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitBatch} className="space-y-4">
                        {batchAction?.kind === 'move' && (
                            <div>
                                <label
                                    htmlFor="batch-directory"
                                    className="mb-2 block text-sm font-semibold"
                                >
                                    Folder tujuan
                                </label>
                                <input
                                    id="batch-directory"
                                    required
                                    value={batch.data.path}
                                    onChange={(event) =>
                                        batch.setData(
                                            'path',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="assets/gambar"
                                    className="w-full rounded-lg border px-3 py-2 font-mono text-sm"
                                />
                            </div>
                        )}
                        <ul className="text-muted-foreground max-h-40 space-y-0.5 overflow-y-auto font-mono text-[11px]">
                            {batchAction?.files.map((file) => (
                                <li key={file.id} className="truncate">
                                    {file.path}
                                </li>
                            ))}
                        </ul>
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setBatchAction(null)}
                                className="hover:bg-muted rounded-lg border px-4 py-2 text-sm font-semibold"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-bold text-white"
                            >
                                Terapkan
                            </button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <div className="mx-auto flex w-full max-w-[1500px] flex-1 flex-col gap-5 px-4 py-5 sm:px-6 lg:px-8 lg:py-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <Link
                            href={dashboardRoute()}
                            className="text-muted-foreground inline-flex items-center gap-1.5 text-xs font-semibold"
                        >
                            <ArrowLeft className="size-3.5" /> Kembali ke proyek
                        </Link>
                        <h1 className="font-display mt-2 truncate text-2xl font-bold sm:text-3xl">
                            {project.name}
                        </h1>
                        <div className="mt-2 flex flex-wrap items-center gap-2 text-xs">
                            <span
                                className={`inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[10px] font-bold ${project.isPublished ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'}`}
                            >
                                <i
                                    className={`size-1.5 rounded-full ${project.isPublished ? 'bg-emerald-500' : 'bg-slate-400'}`}
                                />
                                {project.isPublished
                                    ? 'PUBLIK'
                                    : project.isSuspended
                                      ? 'DITANGGUHKAN'
                                      : 'DRAF'}
                            </span>
                            <span className="text-muted-foreground">
                                Revisi v{project.lockVersion}
                            </span>
                        </div>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        {/*
                            Only rendered once a working revision exists.
                            Without this guard the link pointed at
                            a deployment id of `null`, which is not a
                            revision and only ever produced a 404.
                        */}
                        {project.workingDeploymentId !== null && (
                            <a
                                href={downloadDeployment.url([
                                    project.id,
                                    project.workingDeploymentId,
                                ])}
                                className="hover:bg-muted inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold"
                            >
                                <Download className="size-3.5" /> Unduh ZIP
                            </a>
                        )}
                        <button
                            type="button"
                            onClick={() => void copyUrl()}
                            className="hover:bg-muted inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold"
                        >
                            <Copy className="size-3.5" /> Salin URL
                        </button>
                        <a
                            href={project.customPublicUrl ?? project.publicUrl}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold"
                        >
                            <ExternalLink className="size-3.5" /> Buka website
                        </a>
                    </div>
                </div>

                {project.isSuspended && (
                    <p className="rounded-xl border border-red-300 bg-red-50 p-3 text-xs text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300">
                        Website ditangguhkan operator
                        {project.suspensionReason
                            ? `: ${project.suspensionReason}`
                            : '.'}{' '}
                        Konten tidak dilayani untuk publik.
                    </p>
                )}

                <div className="dark:bg-card/80 flex gap-1 overflow-x-auto rounded-2xl border bg-white/80 p-1.5 shadow-sm">
                    {tabs.map(({ id, label, icon: Icon }) => (
                        <button
                            key={id}
                            type="button"
                            onClick={() => selectTab(id)}
                            aria-pressed={tab === id}
                            className={`inline-flex shrink-0 items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-bold ${tab === id ? 'bg-blue-600 text-white' : 'text-muted-foreground hover:bg-blue-50 dark:hover:bg-blue-950'}`}
                        >
                            <Icon className="size-3.5" /> {label}
                        </button>
                    ))}
                </div>

                {tab === 'preview' && (
                    <section className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_340px]">
                        <SitePreview
                            name={project.name}
                            publicUrl={project.publicUrl}
                            previewUrl={project.previewUrl}
                            deploymentId={
                                project.workingDeploymentId ?? project.id
                            }
                        />
                        <aside className="space-y-4">
                            <form
                                onSubmit={uploadRevision}
                                className="luncur-card space-y-3 rounded-2xl p-4"
                            >
                                <h2 className="flex items-center gap-2 text-sm font-bold">
                                    <UploadCloud className="size-4 text-blue-600" />
                                    Revisi baru
                                </h2>
                                <p className="text-muted-foreground text-xs">
                                    Unggahan menjadi revisi kerja. Publikasi
                                    dilakukan terpisah.
                                </p>
                                <input
                                    ref={revisionInput}
                                    type="file"
                                    accept=".html,.htm,.zip"
                                    onChange={(event) =>
                                        revision.setData(
                                            'upload',
                                            event.target.files?.[0] ?? null,
                                        )
                                    }
                                    aria-label="Pilih file revisi"
                                    className="w-full text-xs"
                                />
                                {revision.errors.upload && (
                                    <p className="text-[11px] text-red-600">
                                        {revision.errors.upload}
                                    </p>
                                )}
                                <button
                                    type="submit"
                                    disabled={revision.processing}
                                    className="w-full rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                                >
                                    {revision.processing
                                        ? 'Memproses…'
                                        : 'Unggah sebagai revisi kerja'}
                                </button>
                            </form>

                            <div className="luncur-card space-y-3 rounded-2xl p-4">
                                <h2 className="flex items-center gap-2 text-sm font-bold">
                                    <Rocket className="size-4 text-blue-600" />
                                    Publikasi
                                </h2>
                                {project.workingDeploymentId !==
                                    project.publishedRelease?.deploymentId && (
                                    <label className="block space-y-1">
                                        <span className="text-xs font-semibold">
                                            Catatan rilis (opsional)
                                        </span>
                                        <input
                                            value={publish.data.note}
                                            onChange={(event) =>
                                                publish.setData(
                                                    'note',
                                                    event.target.value,
                                                )
                                            }
                                            maxLength={500}
                                            placeholder="Apa yang berubah di rilis ini?"
                                            className="w-full rounded-lg border px-2 py-1.5 text-xs"
                                        />
                                        <span className="text-muted-foreground text-[10px]">
                                            Tersimpan bersama rilis dan tampil
                                            di riwayat.
                                        </span>
                                    </label>
                                )}

                                {project.publishedRelease ? (
                                    <>
                                        <p className="text-muted-foreground text-xs">
                                            Publik sejak{' '}
                                            {project.publishedRelease
                                                .publishedAt
                                                ? new Date(
                                                      project.publishedRelease
                                                          .publishedAt,
                                                  ).toLocaleString('id-ID')
                                                : '—'}
                                        </p>
                                        <p className="text-muted-foreground font-mono text-[10px]">
                                            {project.publishedRelease.deploymentId.slice(
                                                0,
                                                12,
                                            )}
                                        </p>
                                        {project.publishedRelease.note && (
                                            <p className="text-xs">
                                                {project.publishedRelease.note}
                                            </p>
                                        )}
                                        {project.workingDeploymentId !==
                                            project.publishedRelease
                                                .deploymentId && (
                                            <button
                                                type="button"
                                                disabled={publish.processing}
                                                onClick={() =>
                                                    publishWorkingRevision()
                                                }
                                                className="w-full rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                                            >
                                                Publikasikan revisi kerja
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={unpublish}
                                            className="w-full rounded-xl border px-4 py-2 text-xs font-semibold"
                                        >
                                            Nonaktifkan dari publik
                                        </button>
                                    </>
                                ) : (
                                    <button
                                        type="button"
                                        disabled={publish.processing}
                                        onClick={() => publishWorkingRevision()}
                                        className="w-full rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                                    >
                                        Publikasikan sekarang
                                    </button>
                                )}
                                {publish.errors.base_version && (
                                    <p className="text-[11px] text-amber-700">
                                        {publish.errors.base_version}
                                    </p>
                                )}
                                {/*
                                 * The review gate is the one publish refusal
                                 * that is not about the form itself, so it has
                                 * no other surface: without this the button
                                 * looked like it did nothing.
                                 */}
                                {errors.approval && (
                                    <p
                                        role="alert"
                                        className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-[11px] text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                                    >
                                        {errors.approval}
                                    </p>
                                )}
                            </div>

                            {project.canPublish && (
                                <div className="luncur-card space-y-3 rounded-2xl p-4">
                                    <h2 className="flex items-center gap-2 text-sm font-bold">
                                        <CalendarClock className="size-4 text-blue-600" />
                                        Publikasi terjadwal
                                    </h2>
                                    <p className="text-muted-foreground text-xs">
                                        Revisi kerja dipublikasikan otomatis
                                        pada waktu yang dipilih. Revisi dikunci
                                        saat dijadwalkan, jadi perubahan
                                        setelahnya tidak ikut terbit.
                                    </p>
                                    <label className="block space-y-1">
                                        <span className="text-xs font-semibold">
                                            Waktu publikasi
                                        </span>
                                        <input
                                            type="datetime-local"
                                            value={schedule.data.publish_at}
                                            onChange={(event) =>
                                                schedule.setData(
                                                    'publish_at',
                                                    event.target.value,
                                                )
                                            }
                                            className="w-full rounded-lg border px-2 py-1.5 text-xs"
                                        />
                                        {schedule.errors.publish_at && (
                                            <span className="block text-[11px] text-red-600">
                                                {schedule.errors.publish_at}
                                            </span>
                                        )}
                                    </label>
                                    <button
                                        type="button"
                                        disabled={
                                            schedule.processing ||
                                            schedule.data.publish_at === '' ||
                                            project.workingDeploymentId === null
                                        }
                                        onClick={scheduleWorkingRevision}
                                        className="w-full rounded-xl border border-blue-300 bg-blue-50 px-4 py-2 text-xs font-bold text-blue-700 disabled:opacity-50"
                                    >
                                        {schedule.processing
                                            ? 'Menjadwalkan…'
                                            : 'Jadwalkan revisi kerja'}
                                    </button>

                                    {project.pendingSchedules.length > 0 && (
                                        <ul className="space-y-2">
                                            {project.pendingSchedules.map(
                                                (item) => (
                                                    <li
                                                        key={item.id}
                                                        className="space-y-1 rounded-xl border p-3"
                                                    >
                                                        <p className="text-xs">
                                                            <span className="font-semibold">
                                                                {new Date(
                                                                    item.publishAt,
                                                                ).toLocaleString(
                                                                    'id-ID',
                                                                )}
                                                            </span>{' '}
                                                            <span className="text-muted-foreground font-mono text-[10px]">
                                                                {item.deploymentId.slice(
                                                                    0,
                                                                    12,
                                                                )}
                                                            </span>
                                                        </p>
                                                        {item.note && (
                                                            <p className="text-muted-foreground text-[11px]">
                                                                {item.note}
                                                            </p>
                                                        )}
                                                        {/*
                                                         * A due schedule that
                                                         * could not publish is
                                                         * otherwise invisible,
                                                         * and the owner would
                                                         * believe it happened.
                                                         */}
                                                        {item.lastError && (
                                                            <p className="text-[11px] text-amber-700">
                                                                {item.lastError}
                                                            </p>
                                                        )}
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                cancelSchedule(
                                                                    item.id,
                                                                )
                                                            }
                                                            className="rounded-lg border px-3 py-1.5 text-[11px] font-semibold"
                                                        >
                                                            Batalkan
                                                        </button>
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </div>
                            )}

                            <div className="luncur-card space-y-3 rounded-2xl p-4">
                                <h2 className="text-sm font-bold">
                                    Kesiapan website
                                </h2>
                                <SiteReadiness readiness={readiness} />
                            </div>
                        </aside>
                    </section>
                )}

                {tab === 'files' && (
                    <section className="grid items-start gap-4 xl:grid-cols-[300px_minmax(0,1fr)]">
                        <div className="luncur-card flex max-h-[75vh] min-h-0 flex-col overflow-hidden rounded-2xl">
                            <FileExplorer
                                files={explorerFiles}
                                selectedId={selectedFile?.id ?? null}
                                onSelect={selectFile}
                                onCreate={(directory) =>
                                    openFileAction('create', null, directory)
                                }
                                onUpload={(directory) => {
                                    setTargetDirectory(directory);
                                    assetInput.current?.click();
                                }}
                                onRename={(file) =>
                                    openFileAction('rename', file)
                                }
                                onDelete={(file) =>
                                    openFileAction('delete', file)
                                }
                                onBatchMove={(selected) =>
                                    setBatchAction({
                                        kind: 'move',
                                        files: selected,
                                    })
                                }
                                onBatchDelete={(selected) =>
                                    setBatchAction({
                                        kind: 'delete',
                                        files: selected,
                                    })
                                }
                            />
                            <input
                                ref={assetInput}
                                type="file"
                                multiple
                                hidden
                                onChange={uploadAssets}
                            />
                        </div>

                        <div className="luncur-card min-w-0 rounded-2xl p-4">
                            <EditorPanel
                                accountId={auth?.user?.id ?? null}
                                projectId={project.id}
                                lockVersion={project.lockVersion}
                                files={files}
                                selectedFile={selectedFile}
                                onSave={saveEditorChanges}
                                processing={editorSave.processing}
                                savedTick={savedTick}
                                onDraftPathsChange={handleDraftPathsChange}
                                errors={{
                                    ...editorSave.errors,
                                    ...operation.errors,
                                }}
                            />
                        </div>
                    </section>
                )}

                {tab === 'history' && (
                    <section className="space-y-5">
                        <RevisionHistory
                            projectSlug={project.id}
                            projectId={project.id}
                            revisions={deployments.data}
                            pagination={{
                                currentPage: deployments.current_page,
                                lastPage: deployments.last_page,
                                prevUrl: deployments.prev_page_url,
                                nextUrl: deployments.next_page_url,
                                total: deployments.total,
                            }}
                            onPublish={(item) => publishRevision(item.id)}
                            onRestore={restoreRevision}
                            busy={publish.processing}
                            canPublish={!project.isSuspended}
                            canUpdate={project.canUpdate}
                        />

                        <div className="luncur-card rounded-2xl p-4">
                            <h2 className="text-sm font-bold">
                                Aktivitas terbaru
                            </h2>
                            {activity.length === 0 ? (
                                <p className="text-muted-foreground mt-2 text-xs">
                                    Belum ada aktivitas tercatat.
                                </p>
                            ) : (
                                <ul className="mt-3 space-y-2">
                                    {activity.map((event) => (
                                        <li
                                            key={event.id}
                                            className="flex flex-wrap items-center gap-2 text-xs"
                                        >
                                            <span className="font-semibold">
                                                {event.label}
                                            </span>
                                            {event.actor && (
                                                <span className="text-muted-foreground">
                                                    {event.actor}
                                                </span>
                                            )}
                                            <span className="text-muted-foreground">
                                                {event.createdAt
                                                    ? new Date(
                                                          event.createdAt,
                                                      ).toLocaleString('id-ID')
                                                    : ''}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </section>
                )}

                {tab === 'analytics' && (
                    <section className="space-y-4">
                        <div className="luncur-card rounded-2xl p-5">
                            <div className="flex flex-wrap items-start justify-between gap-4">
                                <div>
                                    <label
                                        htmlFor="analytics-days"
                                        className="text-sm font-bold"
                                    >
                                        Rentang statistik
                                    </label>
                                    <p className="text-muted-foreground mt-1 text-xs">
                                        Halaman HTML publik yang berhasil
                                        dilayani.
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <select
                                        id="analytics-days"
                                        aria-label="Rentang statistik"
                                        value={analyticsDays}
                                        onChange={(event) =>
                                            router.get(
                                                projectShow.url(project.id),
                                                {
                                                    tab: 'analytics',
                                                    analytics_days:
                                                        event.target.value,
                                                },
                                                {
                                                    preserveScroll: true,
                                                    preserveState: true,
                                                    replace: true,
                                                },
                                            )
                                        }
                                        className="rounded-lg border px-3 py-2 text-xs font-semibold"
                                    >
                                        <option value="7">7 hari</option>
                                        <option value="30">30 hari</option>
                                        <option value="90">90 hari</option>
                                    </select>
                                    <a
                                        href={downloadAnalytics.url(
                                            project.id,
                                            { query: { days: analyticsDays } },
                                        )}
                                        className="rounded-lg border px-3 py-2 text-xs font-semibold"
                                    >
                                        Unduh CSV
                                    </a>
                                </div>
                            </div>

                            <p className="text-3xl font-extrabold text-blue-600 tabular-nums">
                                {analytics.totalViews.toLocaleString('id-ID')}
                                <span className="text-muted-foreground ml-2 text-xs font-semibold">
                                    tampilan halaman
                                </span>
                            </p>

                            <div
                                role="group"
                                aria-label={`Grafik kunjungan harian selama ${analytics.days} hari`}
                                className="mt-6 grid h-36 items-end gap-1"
                                style={{
                                    gridTemplateColumns: `repeat(${analytics.days}, minmax(0, 1fr))`,
                                }}
                            >
                                {analytics.daily.map((day) => {
                                    const height =
                                        day.views === 0
                                            ? 2
                                            : Math.max(
                                                  8,
                                                  (day.views / peakDailyViews) *
                                                      100,
                                              );

                                    return (
                                        <div
                                            key={day.date}
                                            className="flex h-full min-w-0 flex-col justify-end"
                                            title={`${new Date(`${day.date}T12:00:00Z`).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', timeZone: 'UTC' })}: ${day.views.toLocaleString('id-ID')} tampilan`}
                                        >
                                            <span
                                                role="img"
                                                aria-label={`${day.date}: ${day.views.toLocaleString('id-ID')} tampilan`}
                                                className={`min-h-[2px] w-full rounded-t-sm ${day.views > 0 ? 'bg-blue-500' : 'bg-muted'}`}
                                                style={{ height: `${height}%` }}
                                            />
                                        </div>
                                    );
                                })}
                            </div>
                            <div className="text-muted-foreground mt-2 flex justify-between text-[10px]">
                                <span>
                                    {analytics.daily[0]?.date
                                        ? new Date(
                                              `${analytics.daily[0].date}T12:00:00Z`,
                                          ).toLocaleDateString('id-ID', {
                                              day: 'numeric',
                                              month: 'short',
                                              timeZone: 'UTC',
                                          })
                                        : '—'}
                                </span>
                                <span>Hari ini</span>
                            </div>
                        </div>

                        <div className="luncur-card min-w-0 rounded-2xl p-5">
                            <h2 className="text-sm font-bold">
                                Halaman teratas
                            </h2>
                            {analytics.topPages.length === 0 ? (
                                <p className="text-muted-foreground mt-3 text-xs">
                                    Belum ada kunjungan halaman publik yang
                                    berhasil selama {analytics.days} hari
                                    terakhir.
                                </p>
                            ) : (
                                <ol className="mt-3 divide-y">
                                    {analytics.topPages.map((page, index) => (
                                        <li
                                            key={page.path}
                                            className="flex min-w-0 items-center gap-3 py-2.5 text-xs"
                                        >
                                            <span className="text-muted-foreground w-5 shrink-0 text-right tabular-nums">
                                                {index + 1}
                                            </span>
                                            <code className="min-w-0 flex-1 truncate">
                                                {page.path}
                                            </code>
                                            <span className="shrink-0 font-semibold tabular-nums">
                                                {page.views.toLocaleString(
                                                    'id-ID',
                                                )}
                                            </span>
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </div>

                        <p className="text-muted-foreground px-1 text-xs leading-relaxed">
                            Statistik menghitung respons 200 untuk halaman HTML
                            pada URL publik saja. File aset, 404, preview,
                            tautan berbagi, dan URL revisi tidak dihitung. Tidak
                            ada alamat IP, cookie, referrer, atau data pengenal
                            pengunjung yang disimpan; satu orang dapat
                            menghasilkan beberapa tampilan.
                        </p>
                    </section>
                )}

                {tab === 'members' && project.canManageMembers && (
                    <section className="luncur-card rounded-2xl p-5">
                        <h2 className="flex items-center gap-2 text-sm font-bold">
                            <UsersRound className="size-4 text-blue-600" />{' '}
                            Anggota proyek
                        </h2>
                        <p className="text-muted-foreground mt-2 text-xs">
                            Paket {team.plan.label}: {team.members.length}{' '}
                            anggota aktif. Undangan hanya berlaku untuk alamat
                            email terverifikasi yang sama.
                        </p>
                        {team.plan.label === 'Studio' ? (
                            <form
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    memberInvite.post(
                                        inviteMember.url(project.id),
                                        {
                                            preserveScroll: true,
                                            onSuccess: () =>
                                                memberInvite.reset('email'),
                                            onError: notifyFailure,
                                        },
                                    );
                                }}
                                className="mt-4 grid gap-2 sm:grid-cols-[1fr_auto_auto]"
                            >
                                <input
                                    type="email"
                                    required
                                    aria-label="Email kolaborator"
                                    placeholder="nama@contoh.id"
                                    value={memberInvite.data.email}
                                    onChange={(event) =>
                                        memberInvite.setData(
                                            'email',
                                            event.target.value,
                                        )
                                    }
                                    className="rounded-lg border px-3 py-2 text-xs"
                                />
                                <select
                                    aria-label="Peran kolaborator"
                                    value={memberInvite.data.role}
                                    onChange={(event) =>
                                        memberInvite.setData(
                                            'role',
                                            event.target.value as
                                                | 'viewer'
                                                | 'editor'
                                                | 'admin',
                                        )
                                    }
                                    className="rounded-lg border px-3 py-2 text-xs"
                                >
                                    <option value="viewer">Viewer</option>
                                    <option value="editor">Editor</option>
                                    <option value="admin">Admin</option>
                                </select>
                                <button
                                    disabled={memberInvite.processing}
                                    className="rounded-lg bg-blue-600 px-3 py-2 text-xs font-bold text-white disabled:opacity-50"
                                >
                                    Kirim undangan
                                </button>
                            </form>
                        ) : (
                            <p className="mt-3 rounded-lg bg-blue-50 p-3 text-xs">
                                Kolaborasi memerlukan paket Studio. Penagihan
                                otomatis belum dikonfigurasi.
                            </p>
                        )}
                        <ul className="mt-4 divide-y">
                            {team.members.map((member) => (
                                <li
                                    key={member.id}
                                    className="flex flex-wrap items-center gap-2 py-2 text-xs"
                                >
                                    <strong className="min-w-0 flex-1">
                                        {member.name} · {member.email}
                                    </strong>
                                    <span className="rounded-full bg-blue-50 px-2 py-1">
                                        {member.role}
                                    </span>
                                    {team.currentUserId === team.ownerId && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.delete(
                                                    removeMember.url([
                                                        project.id,
                                                        member.id,
                                                    ]),
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="rounded border border-red-300 px-2 py-1 text-red-700"
                                        >
                                            Cabut akses
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                        {team.invitations.length > 0 && (
                            <ul className="mt-3 divide-y border-t">
                                {team.invitations.map((invitation) => (
                                    <li
                                        key={invitation.id}
                                        className="flex items-center gap-2 py-2 text-xs"
                                    >
                                        <span className="min-w-0 flex-1">
                                            {invitation.email} ·{' '}
                                            {invitation.role}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.delete(
                                                    revokeInvitation.url([
                                                        project.id,
                                                        invitation.id,
                                                    ]),
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="rounded border px-2 py-1"
                                        >
                                            Cabut undangan
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}

                {tab === 'access' && (
                    <section className="luncur-card rounded-2xl p-5">
                        <ProjectAccessPanel
                            shares={shares}
                            domains={domains}
                            revisions={revisionOptions}
                            shareUrl={flash.shareUrl ?? null}
                            processing={busy}
                            errors={errors}
                            onCreateShare={(payload) => {
                                router.post(
                                    storeShare.url(project.id),
                                    payload,
                                    {
                                        preserveScroll: true,
                                        onStart: () => setBusy(true),
                                        onFinish: () => setBusy(false),
                                        onError: notifyFailure,
                                    },
                                );
                            }}
                            onRevokeShare={(share) => {
                                router.delete(
                                    destroyShare.url([project.id, share.id]),
                                    {
                                        preserveScroll: true,
                                        onStart: () => setBusy(true),
                                        onFinish: () => setBusy(false),
                                        onError: notifyFailure,
                                    },
                                );
                            }}
                            onAddDomain={(host) => {
                                router.post(
                                    storeDomain.url(project.id),
                                    { host },
                                    {
                                        preserveScroll: true,
                                        onStart: () => setBusy(true),
                                        onFinish: () => setBusy(false),
                                        onError: notifyFailure,
                                    },
                                );
                            }}
                            onVerifyDomain={(domain) => {
                                router.post(
                                    verifyDomain.url([project.id, domain.id]),
                                    {},
                                    {
                                        preserveScroll: true,
                                        onStart: () => setBusy(true),
                                        onFinish: () => setBusy(false),
                                        onError: notifyFailure,
                                    },
                                );
                            }}
                            onRemoveDomain={(domain) => {
                                router.delete(
                                    destroyDomain.url([project.id, domain.id]),
                                    {
                                        preserveScroll: true,
                                        onStart: () => setBusy(true),
                                        onFinish: () => setBusy(false),
                                        onError: notifyFailure,
                                    },
                                );
                            }}
                        />
                    </section>
                )}

                {tab === 'settings' && (
                    <section className="grid gap-4 xl:grid-cols-2">
                        <form
                            onSubmit={saveSettings}
                            className="luncur-card space-y-4 rounded-2xl p-5"
                        >
                            <h2 className="text-sm font-bold">
                                Nama dan alamat
                            </h2>
                            <div>
                                <label
                                    htmlFor="project-name"
                                    className="mb-1.5 block text-xs font-semibold"
                                >
                                    Nama
                                </label>
                                <input
                                    id="project-name"
                                    value={settings.data.name}
                                    onChange={(event) =>
                                        settings.setData(
                                            'name',
                                            event.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border px-3 py-2 text-sm"
                                />
                                {settings.errors.name && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {settings.errors.name}
                                    </p>
                                )}
                            </div>
                            <div>
                                <label
                                    htmlFor="project-slug"
                                    className="mb-1.5 block text-xs font-semibold"
                                >
                                    Alamat publik
                                </label>
                                <input
                                    id="project-slug"
                                    value={settings.data.slug}
                                    onChange={(event) =>
                                        settings.setData(
                                            'slug',
                                            event.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border px-3 py-2 font-mono text-sm"
                                />
                                <p className="text-muted-foreground mt-1 text-[10px]">
                                    Alamat lama tetap dicadangkan untuk akun
                                    Anda, tetapi tidak lagi melayani konten.
                                </p>
                                {settings.errors.slug && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {settings.errors.slug}
                                    </p>
                                )}
                                {settings.errors.base_version && (
                                    <p className="mt-1 text-xs text-amber-700">
                                        {settings.errors.base_version}
                                    </p>
                                )}
                            </div>
                            <label className="flex items-start gap-2 rounded-xl border p-3">
                                <input
                                    type="checkbox"
                                    checked={
                                        settings.data.requires_release_approval
                                    }
                                    onChange={(event) =>
                                        settings.setData(
                                            'requires_release_approval',
                                            event.target.checked,
                                        )
                                    }
                                    className="mt-0.5"
                                />
                                <span>
                                    <span className="block text-xs font-semibold">
                                        Wajib peninjauan sebelum rilis
                                    </span>
                                    <span className="text-muted-foreground block text-[10px]">
                                        Editor hanya dapat mengajukan
                                        permintaan; pemilik atau admin harus
                                        menyetujuinya sebelum revisi bisa
                                        dipublikasikan.
                                    </span>
                                </span>
                            </label>
                            <button
                                type="submit"
                                disabled={settings.processing}
                                className="rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                            >
                                Simpan pengaturan
                            </button>
                        </form>

                        <form
                            onSubmit={saveConfiguration}
                            className="luncur-card space-y-4 rounded-2xl p-5"
                        >
                            <h2 className="text-sm font-bold">
                                Cara melayani halaman
                            </h2>
                            <p className="text-muted-foreground text-xs">
                                Pengaturan ini disimpan bersama rilis, sehingga
                                pemulihan mengembalikan perilaku yang sama.
                                Menyimpan langsung memublikasikan rilis baru,
                                bukan menyimpan draf.
                            </p>
                            <div>
                                <label
                                    htmlFor="routing-mode"
                                    className="mb-1.5 block text-xs font-semibold"
                                >
                                    Mode routing
                                </label>
                                <select
                                    id="routing-mode"
                                    value={configure.data.routing}
                                    onChange={(event) =>
                                        configure.setData(
                                            'routing',
                                            event.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border px-3 py-2 text-sm"
                                >
                                    <option value="static">
                                        Statis — halaman tidak dikenal
                                        menghasilkan 404
                                    </option>
                                    <option value="spa">
                                        SPA — rute tanpa ekstensi kembali ke
                                        index.html
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label
                                    htmlFor="not-found-doc"
                                    className="mb-1.5 block text-xs font-semibold"
                                >
                                    Halaman 404 khusus (opsional)
                                </label>
                                <input
                                    id="not-found-doc"
                                    value={configure.data.not_found}
                                    onChange={(event) =>
                                        configure.setData(
                                            'not_found',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="404.html"
                                    className="w-full rounded-lg border px-3 py-2 font-mono text-sm"
                                />
                                {(configure.errors.not_found ||
                                    configure.errors.routing) && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {configure.errors.not_found ??
                                            configure.errors.routing}
                                    </p>
                                )}
                            </div>
                            <fieldset
                                className="min-w-0 space-y-3 border-t pt-4"
                                aria-describedby="redirect-help redirect-count"
                                disabled={configure.processing}
                            >
                                <legend className="px-1 text-sm font-bold">
                                    Redirect URL
                                </legend>
                                <p
                                    id="redirect-help"
                                    className="text-muted-foreground text-xs leading-relaxed"
                                >
                                    Gunakan path internal seperti /lama ke
                                    /baru, tanpa domain, query, atau fragmen.
                                    Pencocokan harus persis; garis miring di
                                    akhir diabaikan. Redirect dijalankan sebelum
                                    file, SPA, dan halaman 404. Query pengunjung
                                    tetap diteruskan.
                                </p>
                                {configure.data.redirects.map((rule, index) => (
                                    <fieldset
                                        key={index}
                                        className="min-w-0 rounded-xl border p-3"
                                    >
                                        <legend className="px-1 text-xs font-semibold">
                                            Aturan {index + 1}
                                        </legend>
                                        <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                                            {(['from', 'to'] as const).map(
                                                (field) => {
                                                    const fieldId =
                                                        'redirect-' +
                                                        index +
                                                        '-' +
                                                        field;
                                                    const hasError =
                                                        redirectErrors.some(
                                                            ([key]) =>
                                                                key.endsWith(
                                                                    'redirects.' +
                                                                        index +
                                                                        '.' +
                                                                        field,
                                                                ),
                                                        );

                                                    return (
                                                        <div
                                                            key={field}
                                                            className="min-w-0"
                                                        >
                                                            <label
                                                                htmlFor={
                                                                    fieldId
                                                                }
                                                                className="mb-1.5 block text-xs font-semibold"
                                                            >
                                                                {field ===
                                                                'from'
                                                                    ? 'Dari path'
                                                                    : 'Ke path'}
                                                            </label>
                                                            <input
                                                                id={fieldId}
                                                                value={
                                                                    rule[field]
                                                                }
                                                                onChange={(
                                                                    event,
                                                                ) =>
                                                                    updateRedirect(
                                                                        index,
                                                                        {
                                                                            [field]:
                                                                                event
                                                                                    .target
                                                                                    .value,
                                                                        },
                                                                    )
                                                                }
                                                                placeholder={
                                                                    field ===
                                                                    'from'
                                                                        ? '/lama'
                                                                        : '/baru'
                                                                }
                                                                required
                                                                autoCapitalize="none"
                                                                spellCheck={
                                                                    false
                                                                }
                                                                aria-invalid={
                                                                    hasError
                                                                }
                                                                aria-describedby={
                                                                    hasError
                                                                        ? 'redirect-errors'
                                                                        : undefined
                                                                }
                                                                className="w-full min-w-0 rounded-lg border px-3 py-2 font-mono text-sm"
                                                            />
                                                        </div>
                                                    );
                                                },
                                            )}
                                            <div className="min-w-0">
                                                <label
                                                    htmlFor={
                                                        'redirect-' +
                                                        index +
                                                        '-status'
                                                    }
                                                    className="mb-1.5 block text-xs font-semibold"
                                                >
                                                    Status HTTP
                                                </label>
                                                <select
                                                    id={
                                                        'redirect-' +
                                                        index +
                                                        '-status'
                                                    }
                                                    value={rule.status}
                                                    onChange={(event) =>
                                                        updateRedirect(index, {
                                                            status:
                                                                event.target
                                                                    .value ===
                                                                '302'
                                                                    ? 302
                                                                    : 301,
                                                        })
                                                    }
                                                    className="w-full rounded-lg border px-3 py-2 text-sm"
                                                >
                                                    <option value="301">
                                                        301 — Permanen
                                                    </option>
                                                    <option value="302">
                                                        302 — Sementara
                                                    </option>
                                                </select>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    configure.setData(
                                                        'redirects',
                                                        configure.data.redirects.filter(
                                                            (_, ruleIndex) =>
                                                                ruleIndex !==
                                                                index,
                                                        ),
                                                    )
                                                }
                                                aria-label={
                                                    'Hapus aturan redirect ' +
                                                    (index + 1)
                                                }
                                                className="inline-flex items-center justify-center gap-1.5 self-end rounded-lg border px-3 py-2 text-xs font-semibold"
                                            >
                                                <Trash2
                                                    aria-hidden="true"
                                                    size={14}
                                                />
                                                Hapus aturan
                                            </button>
                                        </div>
                                    </fieldset>
                                ))}
                                {redirectErrors.length > 0 && (
                                    <ul
                                        id="redirect-errors"
                                        role="alert"
                                        className="space-y-1 text-xs text-red-600"
                                    >
                                        {redirectErrors.map(
                                            ([key, message]) => (
                                                <li key={key}>{message}</li>
                                            ),
                                        )}
                                    </ul>
                                )}
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p
                                        id="redirect-count"
                                        className="text-muted-foreground text-xs"
                                        aria-live="polite"
                                    >
                                        {configure.data.redirects.length}/50
                                        aturan
                                    </p>
                                    <button
                                        type="button"
                                        disabled={
                                            configure.data.redirects.length >=
                                            50
                                        }
                                        onClick={() =>
                                            configure.setData('redirects', [
                                                ...configure.data.redirects,
                                                {
                                                    from: '',
                                                    to: '',
                                                    status: 301,
                                                },
                                            ])
                                        }
                                        className="inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-xs font-semibold disabled:opacity-50"
                                    >
                                        <Plus aria-hidden="true" size={14} />
                                        Tambah redirect
                                    </button>
                                </div>
                                {configure.data.redirects.length === 0 && (
                                    <p className="text-muted-foreground text-xs">
                                        Belum ada redirect. Simpan tanpa aturan
                                        untuk menghapus semua redirect dari
                                        rilis.
                                    </p>
                                )}
                            </fieldset>
                            {configure.errors.base_version && (
                                <p
                                    role="alert"
                                    className="text-xs text-amber-700"
                                >
                                    {configure.errors.base_version}
                                </p>
                            )}
                            <button
                                type="submit"
                                disabled={
                                    configure.processing ||
                                    project.publishedRelease === null
                                }
                                className="rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                            >
                                {project.publishedRelease === null
                                    ? 'Publikasikan dulu'
                                    : 'Simpan pengaturan rilis'}
                            </button>
                        </form>

                        {project.requiresReleaseApproval &&
                            project.canReviewReleases && (
                                <section className="luncur-card space-y-3 rounded-2xl p-5">
                                    <h2 className="flex items-center gap-2 text-sm font-bold">
                                        Permintaan rilis
                                    </h2>
                                    <p className="text-muted-foreground text-xs">
                                        Setiap publikasi pada proyek ini harus
                                        disetujui. Persetujuan terikat pada satu
                                        revisi dan pengaturan penyajiannya, jadi
                                        revisi atau pengaturan baru memerlukan
                                        persetujuan baru.
                                    </p>
                                    {project.pendingApprovals.length === 0 ? (
                                        <p className="text-muted-foreground text-xs">
                                            Tidak ada permintaan yang menunggu.
                                        </p>
                                    ) : (
                                        <ul className="space-y-2">
                                            {project.pendingApprovals.map(
                                                (approval) => (
                                                    <li
                                                        key={approval.id}
                                                        className="space-y-2 rounded-xl border p-3"
                                                    >
                                                        <p className="text-xs">
                                                            <span className="font-semibold">
                                                                {approval.requestedBy ??
                                                                    'Seseorang'}
                                                            </span>{' '}
                                                            meminta revisi{' '}
                                                            <span className="font-mono text-[10px]">
                                                                {
                                                                    approval.deploymentId
                                                                }
                                                            </span>
                                                        </p>
                                                        {approval.note && (
                                                            <p className="text-muted-foreground text-[11px]">
                                                                {approval.note}
                                                            </p>
                                                        )}
                                                        <div className="flex gap-2">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    router.post(
                                                                        releases.approval.approve.url(
                                                                            {
                                                                                project:
                                                                                    project.id,
                                                                                approval:
                                                                                    approval.id,
                                                                            },
                                                                        ),
                                                                        {},
                                                                        {
                                                                            preserveScroll: true,
                                                                        },
                                                                    )
                                                                }
                                                                className="rounded-lg bg-blue-600 px-3 py-1.5 text-[11px] font-bold text-white"
                                                            >
                                                                Setujui
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    const reason =
                                                                        window.prompt(
                                                                            'Alasan penolakan:',
                                                                        );
                                                                    if (
                                                                        reason ===
                                                                            null ||
                                                                        reason.trim() ===
                                                                            ''
                                                                    ) {
                                                                        return;
                                                                    }
                                                                    router.post(
                                                                        releases.approval.reject.url(
                                                                            {
                                                                                project:
                                                                                    project.id,
                                                                                approval:
                                                                                    approval.id,
                                                                            },
                                                                        ),
                                                                        {
                                                                            rejection_reason:
                                                                                reason,
                                                                        },
                                                                        {
                                                                            preserveScroll: true,
                                                                        },
                                                                    );
                                                                }}
                                                                className="rounded-lg border border-red-300 px-3 py-1.5 text-[11px] font-bold text-red-700"
                                                            >
                                                                Tolak
                                                            </button>
                                                        </div>
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </section>
                            )}

                        {project.canManageSettings && (
                            <form
                                onSubmit={saveSitePassword}
                                className="luncur-card space-y-4 rounded-2xl p-5 xl:col-span-2"
                            >
                                <h2 className="text-sm font-bold">
                                    Kata sandi situs
                                </h2>
                                <p className="text-muted-foreground text-xs leading-relaxed">
                                    Kata sandi hanya berlaku untuk situs yang
                                    sudah terbit. Pratinjau dan tautan berbagi
                                    tetap bisa digunakan. Jika kata sandi
                                    diganti, pengunjung harus masuk lagi.
                                </p>
                                <p className="text-xs font-semibold">
                                    {project.hasSitePassword
                                        ? 'Kata sandi aktif.'
                                        : 'Belum ada kata sandi.'}
                                </p>
                                <div>
                                    <label
                                        htmlFor="site-password"
                                        className="mb-1.5 block text-xs font-semibold"
                                    >
                                        Kata sandi baru
                                    </label>
                                    <PasswordInput
                                        id="site-password"
                                        autoComplete="new-password"
                                        required
                                        aria-describedby="site-password-hint site-password-error"
                                        aria-invalid={
                                            !!sitePassword.errors.password
                                        }
                                        value={sitePassword.data.password}
                                        onChange={(event) =>
                                            sitePassword.setData(
                                                'password',
                                                event.target.value,
                                            )
                                        }
                                        minLength={8}
                                        maxLength={72}
                                        className="min-h-11 rounded-lg"
                                    />
                                    <p
                                        id="site-password-hint"
                                        className="text-muted-foreground mt-1 text-xs"
                                    >
                                        Minimal 8 karakter, maksimal 72 byte.
                                        Emoji bisa memakai beberapa byte.
                                    </p>
                                    <InputError
                                        id="site-password-error"
                                        className="mt-1 text-xs"
                                        role="alert"
                                        message={sitePassword.errors.password}
                                    />
                                </div>
                                <div>
                                    <label
                                        htmlFor="site-password-confirmation"
                                        className="mb-1.5 block text-xs font-semibold"
                                    >
                                        Ulangi kata sandi
                                    </label>
                                    <PasswordInput
                                        id="site-password-confirmation"
                                        required
                                        autoComplete="new-password"
                                        value={
                                            sitePassword.data
                                                .password_confirmation
                                        }
                                        onChange={(event) =>
                                            sitePassword.setData(
                                                'password_confirmation',
                                                event.target.value,
                                            )
                                        }
                                        minLength={8}
                                        maxLength={72}
                                        className="min-h-11 rounded-lg"
                                    />
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <button
                                        type="submit"
                                        disabled={sitePassword.processing}
                                        className="min-h-11 cursor-pointer rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {sitePassword.processing
                                            ? 'Menyimpan...'
                                            : project.hasSitePassword
                                              ? 'Ganti kata sandi'
                                              : 'Pasang kata sandi'}
                                    </button>
                                    {project.hasSitePassword && (
                                        <button
                                            type="button"
                                            onClick={removeSitePassword}
                                            disabled={sitePassword.processing}
                                            className="min-h-11 cursor-pointer rounded-xl border px-4 py-2.5 text-sm font-semibold"
                                        >
                                            Lepas kata sandi
                                        </button>
                                    )}
                                </div>
                            </form>
                        )}

                        {project.canManageSettings && (
                            <form
                                onSubmit={saveWebhook}
                                className="luncur-card space-y-4 rounded-2xl p-5 xl:col-span-2"
                            >
                                <h2 className="text-sm font-bold">
                                    Webhook deployment
                                </h2>
                                <p className="text-muted-foreground text-xs leading-relaxed">
                                    Luncur mengirim POST bertanda tangan ke URL
                                    ini saat revisi selesai disiapkan atau
                                    gagal, bukan saat dipublikasikan ke publik.
                                    Body ditandatangani dengan HMAC-SHA256 pada
                                    header{' '}
                                    <span className="font-mono">
                                        X-Luncur-Signature
                                    </span>{' '}
                                    (<span className="font-mono">sha256=…</span>
                                    ). Gunakan ini sebagai alternatif polling di
                                    pipeline CI. Kosongkan untuk mematikan.
                                </p>
                                <div>
                                    <label
                                        htmlFor="webhook-url"
                                        className="mb-1.5 block text-xs font-semibold"
                                    >
                                        URL callback
                                    </label>
                                    <input
                                        id="webhook-url"
                                        value={webhook.data.webhook_url}
                                        onChange={(event) =>
                                            webhook.setData(
                                                'webhook_url',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="https://ci.example.test/hooks/luncur"
                                        autoCapitalize="none"
                                        spellCheck={false}
                                        className="w-full rounded-lg border px-3 py-2 font-mono text-sm"
                                    />
                                    <p className="text-muted-foreground mt-1 text-[10px]">
                                        Harus http atau https, dan tidak boleh
                                        mengarah ke alamat internal atau lokal.
                                    </p>
                                    {webhook.errors.webhook_url && (
                                        <p className="mt-1 text-xs text-red-600">
                                            {webhook.errors.webhook_url}
                                        </p>
                                    )}
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <button
                                        type="submit"
                                        disabled={webhook.processing}
                                        className="rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-bold text-white disabled:opacity-50"
                                    >
                                        Simpan webhook
                                    </button>
                                    {project.hasWebhookSecret && (
                                        <button
                                            type="button"
                                            onClick={rotateWebhookSecret}
                                            className="rounded-xl border px-4 py-2.5 text-sm font-semibold"
                                        >
                                            Buat ulang secret
                                        </button>
                                    )}
                                </div>
                                {flash.webhookSecret && (
                                    <div className="rounded-xl border border-amber-300 bg-amber-50 p-3 dark:border-amber-800 dark:bg-amber-950/40">
                                        <p className="text-xs font-semibold">
                                            Secret baru — salin sekarang, tidak
                                            akan ditampilkan lagi.
                                        </p>
                                        <code className="mt-1 block font-mono text-xs break-all">
                                            {flash.webhookSecret}
                                        </code>
                                    </div>
                                )}
                            </form>
                        )}

                        {project.canManageSettings && (
                            <section
                                className="luncur-card min-w-0 space-y-3 rounded-2xl p-5 xl:col-span-2"
                                aria-busy={refreshingWebhooks}
                            >
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h2 className="text-sm font-bold">
                                        Riwayat pengiriman webhook
                                    </h2>
                                    <button
                                        type="button"
                                        disabled={
                                            refreshingWebhooks ||
                                            retryingDeliveryId !== null
                                        }
                                        onClick={() => {
                                            setRefreshingWebhooks(true);
                                            router.reload({
                                                only: ['project'],
                                                onError: notifyFailure,
                                                onFinish: () =>
                                                    setRefreshingWebhooks(
                                                        false,
                                                    ),
                                            });
                                        }}
                                        className="rounded-lg border px-3 py-1.5 text-xs font-semibold disabled:opacity-50"
                                    >
                                        {refreshingWebhooks
                                            ? 'Memuat…'
                                            : 'Perbarui riwayat'}
                                    </button>
                                </div>
                                <p className="text-muted-foreground text-xs leading-relaxed">
                                    Menampilkan 15 event terbaru. Hingga 100
                                    pengiriman selesai disimpan; pengiriman yang
                                    masih menunggu tidak dibersihkan. Kirim
                                    ulang hanya untuk kegagalan yang sudah
                                    berhenti dicoba otomatis. ID{' '}
                                    <span className="font-mono">
                                        X-Luncur-Delivery
                                    </span>{' '}
                                    tetap sama agar konsumen dapat menolak
                                    duplikat.
                                </p>
                                {project.webhookDeliveries.length === 0 && (
                                    <p className="text-muted-foreground rounded-xl border border-dashed p-4 text-sm">
                                        Belum ada pengiriman webhook. Setelah
                                        URL disimpan, revisi berikutnya yang
                                        selesai disiapkan atau gagal akan muncul
                                        di sini.
                                    </p>
                                )}
                                <ul className="space-y-2">
                                    {project.webhookDeliveries.map(
                                        (delivery) => (
                                            <li
                                                key={delivery.id}
                                                className="space-y-1 rounded-xl border p-3 text-xs"
                                            >
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span className="font-mono font-semibold">
                                                        {delivery.event}
                                                    </span>
                                                    <span className="text-muted-foreground">
                                                        {delivery.status ===
                                                        'delivered'
                                                            ? 'Terkirim'
                                                            : delivery.status ===
                                                                'failed'
                                                              ? 'Gagal'
                                                              : 'Menunggu'}
                                                        {delivery.responseStatus !==
                                                        null
                                                            ? ` · ${delivery.responseStatus}`
                                                            : ''}
                                                        {` · ${delivery.attempts} percobaan`}
                                                    </span>
                                                </div>
                                                <p className="text-muted-foreground break-all">
                                                    Revisi{' '}
                                                    <span className="font-mono">
                                                        {delivery.deploymentId}
                                                    </span>
                                                </p>
                                                <p className="text-muted-foreground break-all">
                                                    ID pengiriman{' '}
                                                    <span className="font-mono">
                                                        {delivery.id}
                                                    </span>
                                                </p>
                                                <p className="text-muted-foreground">
                                                    {delivery.lastAttemptAt
                                                        ? `Percobaan terakhir: ${new Date(delivery.lastAttemptAt).toLocaleString('id-ID')}`
                                                        : delivery.createdAt
                                                          ? `Diantrekan: ${new Date(delivery.createdAt).toLocaleString('id-ID')}`
                                                          : 'Belum dicoba'}
                                                </p>
                                                {delivery.lastError && (
                                                    <p className="break-words text-red-600 dark:text-red-400">
                                                        {delivery.lastError}
                                                    </p>
                                                )}
                                                {delivery.status ===
                                                    'failed' && (
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            retryingDeliveryId !==
                                                                null ||
                                                            !project.webhookUrl ||
                                                            !project.hasWebhookSecret
                                                        }
                                                        aria-label={`Kirim ulang pengiriman ${delivery.id}`}
                                                        onClick={() =>
                                                            retryWebhookDelivery(
                                                                delivery.id,
                                                            )
                                                        }
                                                        className="rounded-lg border px-3 py-1.5 text-[11px] font-bold disabled:opacity-50"
                                                    >
                                                        {retryingDeliveryId ===
                                                        delivery.id
                                                            ? 'Mengirim…'
                                                            : 'Kirim ulang'}
                                                    </button>
                                                )}
                                            </li>
                                        ),
                                    )}
                                </ul>
                            </section>
                        )}

                        <div className="luncur-card space-y-3 rounded-2xl border-red-200 p-5 xl:col-span-2 dark:border-red-900">
                            <h2 className="text-sm font-bold">
                                Pindahkan ke sampah
                            </h2>
                            <p className="text-muted-foreground text-xs">
                                Website berhenti dilayani publik dan tidak
                                dihitung sebagai proyek aktif. File tetap ada
                                sampai Anda menghapusnya permanen dari halaman
                                sampah.
                            </p>
                            <button
                                type="button"
                                onClick={destroyProject}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-red-300 px-4 py-2 text-xs font-bold text-red-700"
                            >
                                Pindahkan ke sampah
                            </button>
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}

ProjectShow.layout = {
    breadcrumbs: [{ title: 'Proyek', href: dashboardRoute() }],
};
