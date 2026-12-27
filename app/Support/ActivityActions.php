<?php

namespace App\Support;

/**
 * The vocabulary of the activity log.
 *
 * Every action written to `activity_events` is named here, together with a
 * human label and whether it is a user-facing action or an internal/platform
 * one. That single source is what the activity feed and the operator audit
 * render, so an action cannot be written by a service and then show up in the
 * UI as a raw identifier.
 *
 * Before this, the label maps lived in two frontend files and had already
 * drifted: each was missing a different subset, and actions like `revision`,
 * `renamed`, `member_invited`, `account_plan_changed`, and
 * `plan_change_requested` appeared as `snake_case` in the UI.
 */
final class ActivityActions
{
    // Project lifecycle.
    public const PROJECT_CREATED = 'project_created';

    public const RENAMED = 'renamed';

    public const SLUG_CHANGED = 'slug_changed';

    public const TRASHED = 'trashed';

    public const REVISION = 'revision';

    // Releases.
    public const PUBLISH = 'publish';

    public const UNPUBLISH = 'unpublish';

    public const RECONFIGURE = 'reconfigure';

    public const RESTORE_SNAPSHOT = 'restore_snapshot';

    public const RELEASE_APPROVAL_REQUESTED = 'release_approval_requested';

    public const RELEASE_APPROVED = 'release_approved';

    public const RELEASE_REJECTED = 'release_rejected';

    public const RELEASE_APPROVAL_GATE_CHANGED = 'release_approval_gate_changed';

    public const SCHEDULE_CREATED = 'schedule_created';

    public const SCHEDULE_CANCELLED = 'schedule_cancelled';

    public const RESTORE_FILES = 'restore_files';

    // Sharing and access.
    public const SITE_PASSWORD_ENABLED = 'site_password_enabled';

    public const SITE_PASSWORD_REPLACED = 'site_password_replaced';

    public const SITE_PASSWORD_CLEARED = 'site_password_cleared';

    public const SHARE_CREATED = 'share_created';

    public const SHARE_REVOKED = 'share_revoked';

    public const DOMAIN_ADDED = 'domain_added';

    public const DOMAIN_VERIFIED = 'domain_verified';

    public const DOMAIN_REMOVED = 'domain_removed';

    public const API_TOKEN_CREATED = 'api_token_created';

    // Collaboration.
    public const MEMBER_INVITED = 'member_invited';

    public const MEMBER_JOINED = 'member_joined';

    public const MEMBER_REMOVED = 'member_removed';

    public const MEMBER_INVITATION_REVOKED = 'member_invitation_revoked';

    // Platform operations.
    public const SUSPEND = 'suspend';

    public const RESUME = 'resume';

    public const OPERATOR_PURGED = 'operator_purged';

    // Account and entitlement.
    public const ACCOUNT_PLAN_CHANGED = 'account_plan_changed';

    public const ENTITLEMENT_OVERRIDE_SET = 'entitlement_override_set';

    public const ENTITLEMENT_OVERRIDE_CLEARED = 'entitlement_override_cleared';

    public const PLAN_CHANGE_REQUESTED = 'plan_change_requested';

    public const SUBSCRIPTION_UPDATED = 'subscription_updated';

    /**
     * User-facing project actions.
     *
     * @var array<string, string>
     */
    private const PROJECT_ACTIONS = [
        self::PROJECT_CREATED => 'Proyek dibuat',
        self::RENAMED => 'Nama proyek diubah',
        self::SLUG_CHANGED => 'Alamat publik diubah',
        self::TRASHED => 'Proyek dipindahkan ke sampah',
        self::REVISION => 'Revisi dibuat',
        self::PUBLISH => 'Rilis dipublikasikan',
        self::UNPUBLISH => 'Website dinonaktifkan',
        self::RECONFIGURE => 'Pengaturan rilis diubah',
        self::RESTORE_SNAPSHOT => 'Snapshot dipulihkan ke ruang kerja',
        self::RESTORE_FILES => 'File terpilih dipulihkan',
        self::RELEASE_APPROVAL_REQUESTED => 'Permintaan rilis diajukan',
        self::RELEASE_APPROVED => 'Permintaan rilis disetujui',
        self::RELEASE_REJECTED => 'Permintaan rilis ditolak',
        self::RELEASE_APPROVAL_GATE_CHANGED => 'Gerbang peninjauan rilis diubah',
        self::SCHEDULE_CREATED => 'Publikasi terjadwal dibuat',
        self::SCHEDULE_CANCELLED => 'Publikasi terjadwal dibatalkan',
        self::SITE_PASSWORD_ENABLED => 'Kata sandi situs dipasang',
        self::SITE_PASSWORD_REPLACED => 'Kata sandi situs diganti',
        self::SITE_PASSWORD_CLEARED => 'Kata sandi situs dilepas',
        self::SHARE_CREATED => 'Link pratinjau dibuat',
        self::SHARE_REVOKED => 'Link pratinjau dicabut',
        self::DOMAIN_ADDED => 'Domain ditambahkan',
        self::DOMAIN_VERIFIED => 'Domain diverifikasi',
        self::DOMAIN_REMOVED => 'Domain dilepas',
        self::API_TOKEN_CREATED => 'Token API dibuat',
        self::MEMBER_INVITED => 'Anggota diundang',
        self::MEMBER_JOINED => 'Anggota bergabung',
        self::MEMBER_REMOVED => 'Akses anggota dicabut',
        self::MEMBER_INVITATION_REVOKED => 'Undangan dicabut',
        self::SUSPEND => 'Proyek ditangguhkan operator',
        self::RESUME => 'Penangguhan dibuka operator',
        self::OPERATOR_PURGED => 'Proyek dihapus permanen oleh operator',
    ];

    /**
     * Internal/platform actions: account and entitlement changes, and the
     * background billing ledger. These are shown in the operator audit and are
     * not part of a project's own history.
     *
     * @var array<string, string>
     */
    private const PLATFORM_ACTIONS = [
        self::ACCOUNT_PLAN_CHANGED => 'Paket akun diubah',
        self::ENTITLEMENT_OVERRIDE_SET => 'Override entitlement diterapkan',
        self::ENTITLEMENT_OVERRIDE_CLEARED => 'Override entitlement dibatalkan',
        self::PLAN_CHANGE_REQUESTED => 'Permintaan perubahan paket',
        self::SUBSCRIPTION_UPDATED => 'Langganan diperbarui',
    ];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [...self::PROJECT_ACTIONS, ...self::PLATFORM_ACTIONS];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::labels());
    }

    /**
     * Whether the action describes a platform/account change rather than a
     * project action.
     */
    public static function isPlatform(string $action): bool
    {
        return array_key_exists($action, self::PLATFORM_ACTIONS);
    }

    /**
     * The label for an action, falling back to the raw identifier so a newly
     * introduced action is visible rather than blank.
     */
    public static function label(string $action): string
    {
        return self::labels()[$action] ?? $action;
    }
}
