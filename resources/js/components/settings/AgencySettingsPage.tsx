import { Head, Link, router } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { z } from 'zod';
import AgencyAdminLayout from '@/components/agency/AgencyAdminLayout';
import { AccountSettingsPanel } from '@/components/settings/AccountSettingsPanel';
import { DeactivateAccountModal } from '@/components/settings/DeactivateAccountModal';
import { NotificationSettingsPanel } from '@/components/settings/NotificationSettingsPanel';
import { SecuritySettingsPanel } from '@/components/settings/SecuritySettingsPanel';
import { SettingsSaveButton } from '@/components/settings/SettingsSaveButton';
import { SettingsTabs } from '@/components/settings/SettingsTabs';
import { ApiError } from '@/lib/api-client';
import { useAgencySession } from '@/lib/auth/agency-auth';
import {
    changePassword,
    getAgencySettings,
    removeProfilePhoto,
    requestAccountDeactivation,
    revokeAgencySession,
    updateAccountSettings,
    updateNotificationSettings,
    updateSecuritySettings,
    uploadProfilePhoto,
} from '@/lib/settings/settings-service';
import {
    agencyImageSelectionError,
    agencyImageUploadError,
    useAgencyImageLimits,
} from '@/lib/upload/upload-limits';
import type {
    AccountSettings,
    AgencySettings,
    DeactivationRequestStatus,
    NotificationSettings,
    PasswordChangePayload,
    SecuritySettings,
    SettingsTab,
} from '@/types/settings';

const emptyAccount: AccountSettings = {
    fullName: '',
    emailAddress: '',
    role: '',
    agency: '',
};

const emptyNotifications: NotificationSettings = {
    notifyNewAccessRequests: false,
    notifyRequestApprovalsDenials: false,
    notifyNewResearchUploads: false,
    weeklyDigest: false,
    monthlyAnalyticsReport: false,
};

const emptySecurity: SecuritySettings = {
    twoFactorEnabled: false,
    sessionTimeout: 30,
    activeSessions: [],
};

const emptyPassword: PasswordChangePayload = {
    currentPassword: '',
    newPassword: '',
    confirmNewPassword: '',
};

const accountSchema = z.object({
    fullName: z.string().trim().min(1, 'Full Name is required.').max(255),
    emailAddress: z
        .string()
        .trim()
        .min(1, 'Email Address is required.')
        .max(255)
        .email('Enter a valid email address.'),
});

const passwordSchema = (strongPasswordRequired: boolean) =>
    z
        .object({
            currentPassword: z
                .string()
                .trim()
                .min(1, 'Current password is required.'),
            newPassword: z
                .string()
                .min(strongPasswordRequired ? 12 : 8)
                .refine(
                    (value) =>
                        !strongPasswordRequired ||
                        (/\p{Ll}/u.test(value) &&
                            /\p{Lu}/u.test(value) &&
                            /\p{N}/u.test(value) &&
                            /[\p{Z}\p{S}\p{P}]/u.test(value)),
                    'Use uppercase and lowercase letters, a number, and a symbol.',
                ),
            confirmNewPassword: z.string(),
        })
        .refine((value) => value.newPassword === value.confirmNewPassword, {
            path: ['confirmNewPassword'],
            message: 'Confirm password must match the new password.',
        });

const securitySchema = z.object({
    twoFactorEnabled: z.boolean(),
    sessionTimeout: z
        .number()
        .int('Session timeout must be a whole number.')
        .min(5, 'Session timeout must be at least 5 minutes.')
        .max(240, 'Session timeout must be 240 minutes or fewer.'),
    activeSessions: z.array(z.unknown()),
});

const fieldLabels: Record<string, string> = {
    fullName: 'Full Name',
    emailAddress: 'Email Address',
    currentPassword: 'Current Password',
    newPassword: 'New Password',
    confirmNewPassword: 'Confirm New Password',
    profilePhoto: 'Profile Photo',
    sessionTimeout: 'Session Timeout',
};

const passwordFieldOrder: Array<keyof PasswordChangePayload> = [
    'currentPassword',
    'newPassword',
    'confirmNewPassword',
];

const accountFieldOrder = [
    'fullName',
    'emailAddress',
    'profileCurrentPassword',
];

function errorLabelsFor(fields: string[]) {
    return fields.map((field) => fieldLabels[field] ?? field).join(', ');
}

function focusFirstError(errors: Record<string, string>, fieldOrder: string[]) {
    window.setTimeout(() => {
        const firstField = fieldOrder.find((field) => errors[field]);

        if (!firstField) {
            return;
        }

        const element = document.querySelector<HTMLElement>(
            `[data-field="${firstField}"]`,
        );

        element?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        element?.focus({ preventScroll: true });
    }, 0);
}

export function AgencySettingsPage({
    strongPasswordRequired,
}: {
    strongPasswordRequired: boolean;
}) {
    const imageLimits = useAgencyImageLimits();
    const accountActionBusy = useRef(false);
    const session = useAgencySession();
    const userId = session?.userId;
    const [search, setSearch] = useState('');
    const [activeTab, setActiveTab] = useState<SettingsTab>('account');
    const [settings, setSettings] = useState<AgencySettings | null>(null);
    const [account, setAccount] = useState<AccountSettings>(emptyAccount);
    const [password, setPassword] =
        useState<PasswordChangePayload>(emptyPassword);
    const [notifications, setNotifications] =
        useState<NotificationSettings>(emptyNotifications);
    const [security, setSecurity] = useState<SecuritySettings>(emptySecurity);
    const [profilePhotoFile, setProfilePhotoFile] = useState<File | null>(null);
    const [profilePhotoPreviewUrl, setProfilePhotoPreviewUrl] = useState<
        string | undefined
    >();
    const [profileCurrentPassword, setProfileCurrentPassword] = useState('');
    const [accountAction, setAccountAction] = useState<
        'profile' | 'photo' | 'password' | null
    >(null);
    const [isLoading, setIsLoading] = useState(true);
    const [isSaving, setIsSaving] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [feedback, setFeedback] = useState('');
    const [saveError, setSaveError] = useState('');
    const [loadError, setLoadError] = useState('');
    const [revokingSessionId, setRevokingSessionId] = useState<string | null>(
        null,
    );
    const [deactivationModalOpen, setDeactivationModalOpen] = useState(false);
    const [deactivationStatus, setDeactivationStatus] =
        useState<DeactivationRequestStatus>('idle');

    useEffect(() => {
        if (!session) {
            router.visit('/agency/login');
        }
    }, [session]);

    useEffect(() => {
        if (userId == null) {
            return;
        }

        let isCurrent = true;

        getAgencySettings()
            .then((loadedSettings) => {
                if (!isCurrent) {
                    return;
                }

                setSettings(loadedSettings);
                setAccount(loadedSettings.account);
                setNotifications(loadedSettings.notifications);
                setSecurity(loadedSettings.security);
                setDeactivationStatus(
                    loadedSettings.security.deactivationRequested
                        ? 'submitted'
                        : 'idle',
                );
                setLoadError('');
            })
            .catch((error) => {
                if (!isCurrent) {
                    return;
                }

                setLoadError(
                    error instanceof Error
                        ? error.message
                        : 'Unable to load agency settings.',
                );
            })
            .finally(() => {
                if (isCurrent) {
                    setIsLoading(false);
                }
            });

        return () => {
            isCurrent = false;
        };
    }, [userId]);

    const hasPasswordChange = Object.values(password).some(Boolean);
    const dirtyTabs = useMemo(
        () => ({
            account:
                Boolean(settings) &&
                (JSON.stringify(account) !==
                    JSON.stringify(settings?.account) ||
                    Boolean(profilePhotoFile) ||
                    hasPasswordChange),
            notifications:
                Boolean(settings) &&
                JSON.stringify(notifications) !==
                    JSON.stringify(settings?.notifications),
            security:
                Boolean(settings) &&
                JSON.stringify(security) !== JSON.stringify(settings?.security),
        }),
        [
            account,
            hasPasswordChange,
            notifications,
            profilePhotoFile,
            security,
            settings,
        ],
    );
    const canSave =
        activeTab !== 'account' &&
        Boolean(dirtyTabs[activeTab]) &&
        !isSaving &&
        !isLoading;
    const emailChanged = Boolean(
        settings &&
        account.emailAddress.trim().toLowerCase() !==
            settings.account.emailAddress.toLowerCase(),
    );

    if (!session) {
        return (
            <div className="flex min-h-screen items-center justify-center bg-[#f3f4f6] text-[#6a7282]">
                Preparing your agency workspace...
            </div>
        );
    }

    const handleAccountChange = (
        field: keyof AccountSettings,
        value: string,
    ) => {
        clearFieldError(field);
        setFeedback('');
        setSaveError('');
        setAccount((current) => ({
            ...current,
            [field]: value,
        }));
    };

    const handlePasswordChange = (
        field: keyof PasswordChangePayload,
        value: string,
    ) => {
        clearFieldError(field);
        setFeedback('');
        setSaveError('');
        setPassword((current) => ({
            ...current,
            [field]: value,
        }));
    };

    const handlePhotoSelected = async (file: File) => {
        setFeedback('');
        setSaveError('');
        clearFieldError('profilePhoto');

        const validationError = agencyImageSelectionError(file, imageLimits);

        if (validationError) {
            const nextErrors = {
                ...errors,
                profilePhoto: validationError,
            };
            setErrors(nextErrors);
            focusFirstError(nextErrors, ['profilePhoto']);
            setProfilePhotoFile(null);
            setProfilePhotoPreviewUrl(undefined);

            return;
        }

        setProfilePhotoFile(file);
        setProfilePhotoPreviewUrl(await readFilePreview(file));
    };

    const handleNotificationChange = (
        field: keyof NotificationSettings,
        value: boolean,
    ) => {
        setFeedback('');
        setSaveError('');

        setNotifications((current) => ({
            ...current,
            [field]: value,
        }));
    };

    const handleSecurityChange = (
        field: keyof SecuritySettings,
        value: boolean | number | undefined,
    ) => {
        clearFieldError(String(field));
        setFeedback('');
        setSaveError('');
        setSecurity((current) => ({
            ...current,
            [field]: value,
        }));
    };

    const handleSave = async () => {
        if (!settings || !dirtyTabs[activeTab]) {
            return;
        }

        setIsSaving(true);
        setFeedback('');
        setSaveError('');

        try {
            if (activeTab === 'notifications') {
                const updatedNotifications =
                    await updateNotificationSettings(notifications);

                setSettings((current) =>
                    current
                        ? {
                              ...current,
                              notifications: updatedNotifications,
                          }
                        : current,
                );
                setNotifications(updatedNotifications);
                setErrors({});
                setFeedback('Notification preferences have been saved.');
            } else {
                await saveSecuritySettings();
            }
        } catch (error) {
            showServerFieldErrors(error, ['sessionTimeout']);
            setSaveError(
                error instanceof Error
                    ? error.message
                    : 'Unable to save settings.',
            );
        } finally {
            setIsSaving(false);
        }
    };

    const saveAccountSettings = async () => {
        const accountResult = accountSchema.safeParse(account);

        if (!accountResult.success) {
            const nextErrors = zodErrorsToRecord(accountResult.error);
            setErrors(nextErrors);
            focusFirstError(nextErrors, accountFieldOrder);

            throw new Error(
                `Please fix the highlighted account fields: ${errorLabelsFor(
                    Object.keys(nextErrors),
                )}.`,
            );
        }

        if (emailChanged && !profileCurrentPassword) {
            const nextErrors = {
                profileCurrentPassword: 'Current password is required.',
            };
            setErrors(nextErrors);
            focusFirstError(nextErrors, accountFieldOrder);

            throw new Error(
                'Enter your current password to change your email.',
            );
        }

        const updatedAccount = await updateAccountSettings({
            ...account,
            ...accountResult.data,
            currentPassword: emailChanged ? profileCurrentPassword : undefined,
        });

        setAccount(updatedAccount);
        setSettings((current) =>
            current
                ? {
                      ...current,
                      account: updatedAccount,
                  }
                : current,
        );
        setProfileCurrentPassword('');
        setErrors({});
        setFeedback(
            emailChanged
                ? 'Profile updated successfully. Please verify your new email address before continuing.'
                : 'Profile updated successfully.',
        );
    };

    const runAccountAction = async (
        action: 'profile' | 'photo' | 'password',
        callback: () => Promise<void>,
    ) => {
        if (accountActionBusy.current) {
            return;
        }

        accountActionBusy.current = true;
        setAccountAction(action);
        setFeedback('');
        setSaveError('');

        try {
            await callback();
        } catch (error) {
            if (action === 'profile') {
                showServerFieldErrors(error, accountFieldOrder, {
                    currentPassword: 'profileCurrentPassword',
                });
            } else if (action === 'password') {
                showServerFieldErrors(error, passwordFieldOrder, {
                    newPassword_confirmation: 'confirmNewPassword',
                });
            }

            setSaveError(
                error instanceof Error
                    ? error.message
                    : 'Unable to save changes.',
            );
        } finally {
            accountActionBusy.current = false;
            setAccountAction(null);
        }
    };

    const saveProfilePhoto = () =>
        runAccountAction('photo', async () => {
            if (!profilePhotoFile) {
                throw new Error('Select a photo to upload.');
            }

            const result = await uploadProfilePhoto(profilePhotoFile).catch(
                (error: unknown) => {
                    const message = agencyImageUploadError(error);
                    setProfilePhotoFile(null);
                    setProfilePhotoPreviewUrl(undefined);
                    setErrors((current) => ({
                        ...current,
                        profilePhoto: message,
                    }));

                    throw new Error(message);
                },
            );
            const updatedAccount = {
                ...account,
                profilePhotoUrl: result.profilePhotoUrl,
            };
            setAccount(updatedAccount);
            setSettings((current) =>
                current ? { ...current, account: updatedAccount } : current,
            );
            setProfilePhotoFile(null);
            setProfilePhotoPreviewUrl(undefined);
            setFeedback('Profile photo updated successfully.');
        });

    const removePhoto = () =>
        runAccountAction('photo', async () => {
            await removeProfilePhoto();
            const updatedAccount = { ...account, profilePhotoUrl: null };
            setAccount(updatedAccount);
            setSettings((current) =>
                current ? { ...current, account: updatedAccount } : current,
            );
            setFeedback('Profile photo removed successfully.');
        });

    const savePassword = () =>
        runAccountAction('password', async () => {
            const result = passwordSchema(strongPasswordRequired).safeParse(
                password,
            );

            if (!result.success) {
                const nextErrors = zodErrorsToRecord(result.error);
                setErrors(nextErrors);
                focusFirstError(nextErrors, passwordFieldOrder);

                throw new Error('Please fix the highlighted password fields.');
            }

            await changePassword(password);
            setPassword(emptyPassword);
            setErrors({});
            setFeedback(
                'Password updated successfully. Other active sessions have been signed out.',
            );
        });

    const saveSecuritySettings = async () => {
        const securityResult = securitySchema.safeParse(security);

        if (!securityResult.success) {
            const nextErrors = zodErrorsToRecord(securityResult.error);
            setErrors(nextErrors);
            focusFirstError(nextErrors, ['sessionTimeout']);

            throw new Error(
                `Please fix the highlighted security fields: ${errorLabelsFor(
                    Object.keys(nextErrors),
                )}.`,
            );
        }

        const updatedSecurity = await updateSecuritySettings(security);

        setSettings((current) =>
            current
                ? {
                      ...current,
                      security: updatedSecurity,
                  }
                : current,
        );
        setSecurity(updatedSecurity);
        setErrors({});
        setFeedback('Security settings have been saved.');
    };

    const handleConfirmDeactivationRequest = async () => {
        setDeactivationStatus('pending');
        setFeedback('');
        setSaveError('');

        try {
            const result = await requestAccountDeactivation();
            setDeactivationStatus('submitted');
            setSecurity((current) => ({
                ...current,
                deactivationRequested: true,
                deactivationRequestedAt: result.requestedAt,
            }));
            setSettings((current) =>
                current
                    ? {
                          ...current,
                          security: {
                              ...current.security,
                              deactivationRequested: true,
                              deactivationRequestedAt: result.requestedAt,
                          },
                      }
                    : current,
            );
            setDeactivationModalOpen(false);
            setFeedback(
                'Account deactivation request has been submitted for Super Admin review.',
            );
        } catch (error) {
            setDeactivationStatus('failed');
            setSaveError(
                error instanceof Error
                    ? error.message
                    : 'Unable to submit deactivation request.',
            );
        }
    };

    const handleRevokeSession = async (sessionId: string) => {
        setRevokingSessionId(sessionId);
        setFeedback('');
        setSaveError('');

        try {
            await revokeAgencySession(sessionId);
            setSecurity((current) => ({
                ...current,
                activeSessions: current.activeSessions.filter(
                    (sessionItem) => sessionItem.id !== sessionId,
                ),
            }));
            setSettings((current) =>
                current
                    ? {
                          ...current,
                          security: {
                              ...current.security,
                              activeSessions:
                                  current.security.activeSessions.filter(
                                      (sessionItem) =>
                                          sessionItem.id !== sessionId,
                                  ),
                          },
                      }
                    : current,
            );
            setFeedback('Session has been revoked.');
        } catch (error) {
            setSaveError(
                error instanceof Error
                    ? error.message
                    : 'Unable to revoke session.',
            );
        } finally {
            setRevokingSessionId(null);
        }
    };

    return (
        <>
            <Head title="Agency Settings" />

            <AgencyAdminLayout
                session={session}
                search={search}
                onSearchChange={setSearch}
            >
                <main className="px-4 py-8 lg:px-14">
                    <div className="mx-auto max-w-[1200px]">
                        <nav className="flex h-5 items-center gap-1.5 text-sm leading-5">
                            <Link
                                href="/agency/dashboard"
                                className="text-[#6a7282] hover:text-[#1e3a8a]"
                            >
                                Agency
                            </Link>
                            <ChevronRight className="size-3.5 text-[#6a7282]" />
                            <span className="font-medium text-[#1e3a8a]">
                                Settings
                            </span>
                        </nav>

                        <header className="mt-5 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h1 className="text-2xl leading-9 font-bold text-[#1e3a8a]">
                                    Settings
                                </h1>
                                <p className="mt-1 text-sm leading-5 text-[#6b7280]">
                                    Manage your account preferences,
                                    notifications, and security settings.
                                </p>
                            </div>
                            {activeTab !== 'account' && (
                                <SettingsSaveButton
                                    isSaving={isSaving}
                                    disabled={!canSave}
                                    onClick={handleSave}
                                />
                            )}
                        </header>

                        {feedback ? (
                            <div
                                role="status"
                                className="mt-5 rounded-[10px] border border-[#b9f8cf] bg-[#f0fdf4] px-4 py-3 text-sm font-medium text-[#008236]"
                            >
                                {feedback}
                            </div>
                        ) : null}

                        {saveError ? (
                            <div
                                role="alert"
                                className="mt-5 rounded-[10px] border border-[#ffc9c9] bg-[#fef2f2] px-4 py-3 text-sm font-medium text-[#e7000b]"
                            >
                                {saveError}
                            </div>
                        ) : null}

                        {loadError ? (
                            <div
                                role="alert"
                                className="mt-5 rounded-[10px] border border-[#ffc9c9] bg-[#fef2f2] px-4 py-3 text-sm font-medium text-[#e7000b]"
                            >
                                {loadError}
                            </div>
                        ) : null}

                        {isLoading ? (
                            <SettingsLoadingState />
                        ) : !loadError ? (
                            <section className="mt-5 grid items-start gap-6 lg:grid-cols-[260px_minmax(0,1fr)]">
                                <SettingsTabs
                                    activeTab={activeTab}
                                    dirtyTabs={dirtyTabs}
                                    onTabChange={(tab) => {
                                        setActiveTab(tab);
                                        setFeedback('');
                                        setSaveError('');
                                    }}
                                />

                                <div>
                                    {activeTab === 'account' ? (
                                        <AccountSettingsPanel
                                            account={account}
                                            password={password}
                                            profilePhotoPreviewUrl={
                                                profilePhotoPreviewUrl
                                            }
                                            errors={errors}
                                            onAccountChange={
                                                handleAccountChange
                                            }
                                            onPasswordChange={
                                                handlePasswordChange
                                            }
                                            onPhotoSelected={
                                                handlePhotoSelected
                                            }
                                            currentPassword={
                                                profileCurrentPassword
                                            }
                                            emailChanged={emailChanged}
                                            isSavingProfile={
                                                accountAction === 'profile'
                                            }
                                            isSavingPhoto={
                                                accountAction === 'photo'
                                            }
                                            isSavingPassword={
                                                accountAction === 'password'
                                            }
                                            onCurrentPasswordChange={(
                                                value,
                                            ) => {
                                                clearFieldError(
                                                    'profileCurrentPassword',
                                                );
                                                setProfileCurrentPassword(
                                                    value,
                                                );
                                            }}
                                            onSaveProfile={() =>
                                                runAccountAction(
                                                    'profile',
                                                    saveAccountSettings,
                                                )
                                            }
                                            onUploadPhoto={saveProfilePhoto}
                                            onRemovePhoto={removePhoto}
                                            onSavePassword={savePassword}
                                        />
                                    ) : null}

                                    {activeTab === 'notifications' ? (
                                        <NotificationSettingsPanel
                                            notifications={notifications}
                                            onNotificationChange={
                                                handleNotificationChange
                                            }
                                        />
                                    ) : null}

                                    {activeTab === 'security' ? (
                                        <SecuritySettingsPanel
                                            security={security}
                                            errors={errors}
                                            deactivationRequested={
                                                deactivationStatus ===
                                                    'submitted' ||
                                                Boolean(
                                                    security.deactivationRequested,
                                                )
                                            }
                                            revokingSessionId={
                                                revokingSessionId
                                            }
                                            onSecurityChange={
                                                handleSecurityChange
                                            }
                                            onRevokeSession={
                                                handleRevokeSession
                                            }
                                            onRequestDeactivation={() =>
                                                setDeactivationModalOpen(true)
                                            }
                                        />
                                    ) : null}
                                </div>
                            </section>
                        ) : null}
                    </div>
                </main>
            </AgencyAdminLayout>

            <DeactivateAccountModal
                open={deactivationModalOpen}
                isSubmitting={deactivationStatus === 'pending'}
                onOpenChange={(open) => {
                    if (deactivationStatus !== 'pending') {
                        setDeactivationModalOpen(open);
                    }
                }}
                onConfirm={handleConfirmDeactivationRequest}
            />
        </>
    );

    function clearFieldError(field: string) {
        setErrors((current) => {
            if (!current[field]) {
                return current;
            }

            const next = { ...current };
            delete next[field];

            return next;
        });
    }

    function showServerFieldErrors(
        error: unknown,
        fieldOrder: string[],
        aliases: Record<string, string> = {},
    ) {
        if (!(error instanceof ApiError) || error.status !== 422) {
            return;
        }

        const nextErrors: Record<string, string> = {};

        for (const [key, value] of Object.entries(error.errors)) {
            const field = aliases[key] ?? key;
            const message = Array.isArray(value) ? value[0] : value;

            if (message && fieldOrder.includes(field)) {
                nextErrors[field] = message;
            }
        }

        setErrors(nextErrors);
        focusFirstError(nextErrors, fieldOrder);
    }
}

function zodErrorsToRecord(error: z.ZodError) {
    return error.issues.reduce<Record<string, string>>((messages, issue) => {
        const key = String(issue.path[0] ?? 'form');

        if (!messages[key]) {
            messages[key] = issue.message;
        }

        return messages;
    }, {});
}

function readFilePreview(file: File) {
    return new Promise<string>((resolve, reject) => {
        const reader = new FileReader();

        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(new Error('Unable to preview photo.'));
        reader.readAsDataURL(file);
    });
}

function SettingsLoadingState() {
    return (
        <section className="mt-5 grid items-start gap-6 lg:grid-cols-[260px_minmax(0,1fr)]">
            <div className="h-[216px] animate-pulse rounded-[14px] bg-white" />
            <div className="space-y-6">
                <div className="h-[360px] animate-pulse rounded-[14px] bg-white" />
                <div className="h-[244px] animate-pulse rounded-[14px] bg-white" />
            </div>
        </section>
    );
}
