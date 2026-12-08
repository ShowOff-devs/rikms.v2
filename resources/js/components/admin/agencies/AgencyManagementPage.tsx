import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { AgencyDetailsModal } from '@/components/admin/agencies/AgencyDetailsModal';
import { AgencyFilters } from '@/components/admin/agencies/AgencyFilters';
import { AgencyManagementHeader } from '@/components/admin/agencies/AgencyManagementHeader';
import { AgencyPagination } from '@/components/admin/agencies/AgencyPagination';
import { AgencyStats } from '@/components/admin/agencies/AgencyStats';
import { AgencyStatusConfirmModal } from '@/components/admin/agencies/AgencyStatusConfirmModal';
import { AgencyTable } from '@/components/admin/agencies/AgencyTable';
import { ArchiveAgencyModal } from '@/components/admin/agencies/ArchiveAgencyModal';
import { AssignAgencyAdminModal } from '@/components/admin/agencies/AssignAgencyAdminModal';
import { CreateAgencyModal } from '@/components/admin/agencies/CreateAgencyModal';
import { EditAgencyModal } from '@/components/admin/agencies/EditAgencyModal';
import { AdminLayout } from '@/components/admin/layout/AdminLayout';
import { useResetPageOnFilterChange } from '@/hooks/use-reset-page-on-filter-change';
import {
    activateAgency,
    archiveAgency,
    assignAgencyAdmin,
    createAgency,
    deactivateAgency,
    getAgencies,
    getAgencyAdminOptions,
    updateAgency,
} from '@/lib/admin/agencies-service';
import { ApiError, apiMessage } from '@/lib/api-client';
import { toast } from '@/lib/toast';
import type {
    AgencyAdminOption,
    CreateAgencyPayload,
    ManagedAgency,
    UpdateAgencyPayload,
} from '@/types/admin-agencies';

const rowsPerPage = 9;

export function AgencyManagementPage() {
    const permissions = usePage().props.auth.adminPermissions ?? [];
    const isSuperAdmin = permissions.includes('*');
    const canManage = isSuperAdmin || permissions.includes('agencies.manage');
    const canViewResearch =
        isSuperAdmin || permissions.includes('research_moderation.view');
    const [topbarSearch, setTopbarSearch] = useState('');
    const [agencies, setAgencies] = useState<ManagedAgency[]>([]);
    const [adminOptions, setAdminOptions] = useState<AgencyAdminOption[]>([]);
    const [isLoading, setIsLoading] = useState(true);
    const [isSaving, setIsSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [adminOptionsError, setAdminOptionsError] = useState<string | null>(
        null,
    );
    const [archiveError, setArchiveError] = useState<string | null>(null);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [assignmentError, setAssignmentError] = useState<string | null>(null);
    const [loadedAdminOptionsVersion, setLoadedAdminOptionsVersion] =
        useState(-1);
    const setFeedback = (message: string) =>
        toast.success('Agency updated', message);
    const [createError, setCreateError] = useState<string | null>(null);
    const [editError, setEditError] = useState<string | null>(null);
    const [searchQuery, setSearchQuery] = useState('');
    const [selectedType, setSelectedType] = useState('all');
    const [selectedStatus, setSelectedStatus] = useState('all');
    const [selectedUpdated, setSelectedUpdated] = useState('all');
    const [currentPage, setCurrentPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);
    const [totalResults, setTotalResults] = useState(0);
    const [reloadVersion, setReloadVersion] = useState(0);
    const [stats, setStats] = useState({
        totalAgencies: 0,
        activeAgencies: 0,
        inactiveAgencies: 0,
        totalResearchRecords: 0,
    });
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [detailsAgency, setDetailsAgency] = useState<ManagedAgency | null>(
        null,
    );
    const [editAgency, setEditAgency] = useState<ManagedAgency | null>(null);
    const [statusAgency, setStatusAgency] = useState<ManagedAgency | null>(
        null,
    );
    const [assignAgency, setAssignAgency] = useState<ManagedAgency | null>(
        null,
    );
    const [archiveTarget, setArchiveTarget] = useState<ManagedAgency | null>(
        null,
    );

    useEffect(() => {
        if (!canManage) {
            return;
        }

        let isCurrent = true;

        getAgencyAdminOptions()
            .then((loadedAdminOptions) => {
                if (isCurrent) {
                    setAdminOptions(loadedAdminOptions);
                    setAdminOptionsError(null);
                    setLoadedAdminOptionsVersion(reloadVersion);
                }
            })
            .catch((error) => {
                if (isCurrent) {
                    setAdminOptions([]);
                    setLoadedAdminOptionsVersion(reloadVersion);
                    setAdminOptionsError(
                        apiMessage(
                            error,
                            'Unable to load agency administrator options.',
                        ),
                    );
                }
            });

        return () => {
            isCurrent = false;
        };
    }, [canManage, reloadVersion]);

    useEffect(() => {
        let isCurrent = true;
        const timerId = window.setTimeout(() => {
            setIsLoading(true);

            getAgencies({
                page: currentPage,
                perPage: rowsPerPage,
                keyword: [searchQuery, topbarSearch]
                    .map((value) => value.trim())
                    .filter(Boolean)
                    .join(' '),
                type: selectedType,
                status: selectedStatus,
                updatedDays: selectedUpdated,
            })
                .then((result) => {
                    if (!isCurrent) {
                        return;
                    }

                    const lastPage = Math.max(1, result.pagination.last_page);

                    if (currentPage > lastPage) {
                        isCurrent = false;
                        setCurrentPage(lastPage);

                        return;
                    }

                    setAgencies(result.agencies);
                    setTotalPages(lastPage);
                    setTotalResults(result.pagination.total);
                    setStats(result.summary);
                    setError(null);
                })
                .catch((error) => {
                    if (isCurrent) {
                        setError(apiMessage(error, 'Unable to load agencies.'));
                    }
                })
                .finally(() => {
                    if (isCurrent) {
                        setIsLoading(false);
                    }
                });
        }, 250);

        return () => {
            isCurrent = false;
            window.clearTimeout(timerId);
        };
    }, [
        currentPage,
        reloadVersion,
        searchQuery,
        selectedStatus,
        selectedType,
        selectedUpdated,
        topbarSearch,
    ]);

    useResetPageOnFilterChange(setCurrentPage, [
        searchQuery,
        selectedType,
        selectedStatus,
        selectedUpdated,
        topbarSearch,
    ]);

    const isNameTaken = (name: string, currentAgencyId?: string) =>
        agencies.some(
            (agency) =>
                agency.name.toLowerCase() === name.trim().toLowerCase() &&
                agency.id !== currentAgencyId,
        );

    const isShortNameTaken = (shortName: string, currentAgencyId?: string) =>
        agencies.some(
            (agency) =>
                agency.shortName.toLowerCase() ===
                    shortName.trim().toLowerCase() &&
                agency.id !== currentAgencyId,
        );

    const handleResetFilters = () => {
        setSearchQuery('');
        setSelectedType('all');
        setSelectedStatus('all');
        setSelectedUpdated('all');
    };

    const handleCreateAgency = async (payload: CreateAgencyPayload) => {
        setIsSaving(true);
        setCreateError(null);
        setError(null);

        try {
            const createdAgency = await createAgency(payload);
            setCurrentPage(1);
            setReloadVersion((version) => version + 1);
            setIsCreateOpen(false);
            setFeedback(`${createdAgency.shortName} has been created.`);
        } catch (error) {
            setCreateError(apiMessage(error, 'Unable to create agency.'));
        } finally {
            setIsSaving(false);
        }
    };

    const handleUpdateAgency = async (
        id: string,
        payload: UpdateAgencyPayload,
    ) => {
        setIsSaving(true);
        setEditError(null);
        setError(null);

        try {
            const updatedAgency = await updateAgency(id, payload);
            setReloadVersion((version) => version + 1);
            setEditAgency(null);
            setFeedback(`${updatedAgency.shortName} has been updated.`);
        } catch (error) {
            setEditError(apiMessage(error, 'Unable to update agency.'));

            if (error instanceof ApiError && error.status === 409) {
                setIsLoading(true);
                setReloadVersion((version) => version + 1);
            }
        } finally {
            setIsSaving(false);
        }
    };

    const handleConfirmStatusChange = async () => {
        if (!statusAgency || isSaving) {
            return;
        }

        setIsSaving(true);
        setStatusError(null);

        try {
            const updatedAgency =
                statusAgency.status === 'active'
                    ? await deactivateAgency(statusAgency.id)
                    : await activateAgency(statusAgency.id);
            setAgencies((currentAgencies) =>
                currentAgencies.map((agency) =>
                    agency.id === updatedAgency.id ? updatedAgency : agency,
                ),
            );
            setReloadVersion((version) => version + 1);
            setStatusAgency(null);
            setFeedback(
                `${updatedAgency.shortName} is now ${updatedAgency.status}.`,
            );
        } catch (error) {
            setStatusError(
                apiMessage(error, 'Unable to update agency status.'),
            );
        } finally {
            setIsSaving(false);
        }
    };

    const handleAssignAgencyAdmin = async (
        agencyId: string,
        adminUserId: string,
    ) => {
        setIsSaving(true);
        setAssignmentError(null);

        try {
            const updatedAgency = await assignAgencyAdmin(
                agencyId,
                adminUserId,
            );
            setAgencies((currentAgencies) =>
                currentAgencies.map((agency) =>
                    agency.id === updatedAgency.id ? updatedAgency : agency,
                ),
            );
            setReloadVersion((version) => version + 1);
            setAssignAgency(null);
            setFeedback(
                `${updatedAgency.shortName} agency admin has been updated.`,
            );
        } catch (error) {
            setAssignmentError(
                apiMessage(error, 'Unable to assign agency admin.'),
            );
            setReloadVersion((version) => version + 1);
        } finally {
            setIsSaving(false);
        }
    };

    const handleArchiveAgency = async (reason: string) => {
        if (!archiveTarget || isSaving) {
            return;
        }

        const target = archiveTarget;

        setIsSaving(true);
        setArchiveError(null);

        try {
            await archiveAgency(target.id, reason);

            setReloadVersion((version) => version + 1);
            setArchiveTarget(null);
            setFeedback(`${target.shortName} has been archived.`);
        } catch (error) {
            setArchiveError(apiMessage(error, 'Unable to archive agency.'));
        } finally {
            setIsSaving(false);
        }
    };

    return (
        <AdminLayout search={topbarSearch} onSearchChange={setTopbarSearch}>
            <main className="px-4 py-8 lg:px-8">
                <AgencyManagementHeader
                    canManage={canManage}
                    onCreate={() => {
                        setCreateError(null);
                        setIsCreateOpen(true);
                    }}
                />

                {error && (
                    <div className="mt-5 rounded-[10px] border border-[#fecaca] bg-[#fef2f2] px-4 py-3 text-sm text-[#b91c1c]">
                        {error}
                    </div>
                )}
                {canManage && adminOptionsError && (
                    <div
                        role="alert"
                        className="mt-5 rounded-[10px] border border-[#fecaca] bg-[#fef2f2] px-4 py-3 text-sm text-[#b91c1c]"
                    >
                        {adminOptionsError}
                    </div>
                )}

                <AgencyStats {...stats} />

                <section className="mt-5 overflow-hidden rounded-[10px] border border-[#e5e7eb] bg-white shadow-[0_1px_3px_rgba(0,0,0,0.1),0_1px_2px_-1px_rgba(0,0,0,0.1)]">
                    <AgencyFilters
                        searchQuery={searchQuery}
                        selectedType={selectedType}
                        selectedStatus={selectedStatus}
                        selectedUpdated={selectedUpdated}
                        onSearchChange={setSearchQuery}
                        onTypeChange={setSelectedType}
                        onStatusChange={setSelectedStatus}
                        onUpdatedChange={setSelectedUpdated}
                        onReset={handleResetFilters}
                    />

                    <AgencyTable
                        canManage={canManage}
                        canViewResearch={canViewResearch}
                        agencies={agencies}
                        isLoading={isLoading}
                        onView={setDetailsAgency}
                        onEdit={setEditAgency}
                        onToggleStatus={(agency) => {
                            setStatusError(null);
                            setStatusAgency(agency);
                        }}
                        onAssignAdmin={(agency) => {
                            setAssignmentError(null);
                            setAssignAgency(agency);
                        }}
                        onArchive={(agency) => {
                            setArchiveError(null);
                            setArchiveTarget(agency);
                        }}
                    />

                    <AgencyPagination
                        currentPage={currentPage}
                        totalPages={totalPages}
                        totalResults={totalResults}
                        rowsPerPage={rowsPerPage}
                        onPageChange={(page) =>
                            setCurrentPage(
                                Math.min(Math.max(page, 1), totalPages),
                            )
                        }
                    />
                </section>
            </main>

            <CreateAgencyModal
                key={isCreateOpen ? 'create-open' : 'create-closed'}
                open={isCreateOpen}
                adminOptions={adminOptions}
                isSaving={isSaving}
                serverError={createError}
                isNameTaken={isNameTaken}
                isShortNameTaken={isShortNameTaken}
                onOpenChange={(open) => {
                    if (!open) {
                        setCreateError(null);
                    }

                    setIsCreateOpen(open);
                }}
                onSubmit={handleCreateAgency}
            />
            <EditAgencyModal
                agency={editAgency}
                adminOptions={adminOptions}
                isSaving={isSaving}
                serverError={editError}
                isNameTaken={isNameTaken}
                isShortNameTaken={isShortNameTaken}
                onOpenChange={(open) => {
                    if (!open) {
                        setEditError(null);
                        setEditAgency(null);
                    }
                }}
                onSubmit={handleUpdateAgency}
            />
            <AgencyDetailsModal
                agency={detailsAgency}
                onOpenChange={(open) => {
                    if (!open) {
                        setDetailsAgency(null);
                    }
                }}
            />
            <AgencyStatusConfirmModal
                agency={statusAgency}
                isSaving={isSaving}
                serverError={statusError}
                onOpenChange={(open) => {
                    if (!open) {
                        setStatusAgency(null);
                    }
                }}
                onConfirm={handleConfirmStatusChange}
            />
            <AssignAgencyAdminModal
                agency={assignAgency}
                adminOptions={adminOptions}
                optionsLoading={loadedAdminOptionsVersion !== reloadVersion}
                optionsError={adminOptionsError}
                isSaving={isSaving}
                serverError={assignmentError}
                onOpenChange={(open) => {
                    if (!open) {
                        setAssignAgency(null);
                    }
                }}
                onSubmit={handleAssignAgencyAdmin}
            />
            <ArchiveAgencyModal
                key={archiveTarget?.id ?? 'closed'}
                agency={archiveTarget}
                isSaving={isSaving}
                serverError={archiveError}
                onOpenChange={(open) => {
                    if (!open) {
                        setArchiveTarget(null);
                    }
                }}
                onConfirm={handleArchiveAgency}
            />
        </AdminLayout>
    );
}
