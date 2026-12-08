export type ResearchStatus = 'draft' | 'published' | 'pending-review';

export type AccessPolicy = 'public' | 'request-access' | 'restricted';

export type BackupStatus = 'idle' | 'running' | 'completed' | 'failed';

export type BackupReadiness = {
    status: string;
    ready_for_test_backup: boolean;
    execution_enabled: boolean;
    destination: {
        configured: boolean;
        display: string;
        connected: boolean;
        writable: boolean;
        outside_application: boolean;
        separate_filesystem: boolean;
        separate_filesystem_required: boolean;
        free_space_mb: number | null;
        minimum_free_space_mb: number;
    };
    encryption_key_configured: boolean;
    checked_at: string;
};

export type PlatformSettings = {
    versions: Record<string, string | null>;
    general: {
        systemName: string;
        shortName: string;
        platformLogoUrl?: string;
        defaultLanguage: string;
        timezone: string;
    };
    repository: {
        maxUploadSizeMb: number;
        effectiveMaxUploadSizeMb: number;
        allowedFileTypes: string[];
        defaultResearchStatus: ResearchStatus;
        requireAuthors: boolean;
        requireAbstract: boolean;
        requireKeywords: boolean;
        requirePublicationYear: boolean;
    };
    accessControl: {
        accessRequestEnabled: boolean;
        effectiveAccessRequestEnabled?: boolean;
        defaultAccessPolicy: AccessPolicy;
        embargoOverrideEnabled: boolean;
        embargoDurationMonths?: number;
    };
    security: {
        requireMfaForSuperAdmins: boolean;
        effectiveRequireMfaForSuperAdmins?: boolean;
        loginAlertsEnabled: boolean;
        failedLoginThreshold: number;
        lockoutDurationMinutes: number;
        sessionTimeoutMinutes: number;
    };
    notifications: {
        systemNotificationsEnabled: boolean;
        emailNotificationsEnabled: boolean;
        securityAlertsEnabled: boolean;
        notifyAccessRequestSubmitted: boolean;
        notifyResearchPublished: boolean;
        notifyWeeklyActivityDigest: boolean;
    };
    maintenance: {
        maintenanceModeEnabled: boolean;
        maintenanceMessage: string;
    };
    ai: {
        processingEnabled: boolean;
    };
    backup: {
        lastBackupAt: string;
        backupFrequency: string;
        backupStatus: BackupStatus;
        destinationLabel: string;
        retentionDays: number;
    };
};

export type PlatformSettingsErrors = Record<string, string>;
