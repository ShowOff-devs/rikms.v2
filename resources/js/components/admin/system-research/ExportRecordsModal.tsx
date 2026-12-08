import { FileDown, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { systemResearchStatusLabels } from '@/data/system-research-options';
import type {
    SystemResearchExportOptions,
    SystemResearchStatus,
} from '@/types/system-research';

type ExportFormState = {
    format: SystemResearchExportOptions['format'] | '';
    dateRange: SystemResearchExportOptions['dateRange'] | '';
    startDate: string;
    endDate: string;
    statuses: SystemResearchStatus[];
    includeBasicInfo: boolean;
    includeAuthors: boolean;
    includeAgencyInfo: boolean;
    includeMetadata: boolean;
    includeSDGs: boolean;
    includeUsageStats: boolean;
    includeAccessType: boolean;
    includeDates: boolean;
    includeCurrentFilters: boolean;
};

type ExportFormErrors = Partial<
    Record<keyof ExportFormState | 'statuses' | 'sections', string>
>;

type ExportRecordsModalProps = {
    open: boolean;
    isExporting: boolean;
    currentStatus?: string;
    error: string | null;
    onOpenChange: (open: boolean) => void;
    onExport: (options: SystemResearchExportOptions) => Promise<void>;
};

const initialExportState: ExportFormState = {
    format: 'csv',
    dateRange: 'last-30-days',
    startDate: '',
    endDate: '',
    statuses: [
        'published',
        'submitted',
        'under-review',
        'approved',
        'rejected',
        'draft',
        'superseded',
    ],
    includeBasicInfo: true,
    includeAuthors: true,
    includeAgencyInfo: true,
    includeMetadata: true,
    includeSDGs: true,
    includeUsageStats: true,
    includeAccessType: true,
    includeDates: true,
    includeCurrentFilters: true,
};

const statusOptions = Object.entries(systemResearchStatusLabels) as [
    SystemResearchStatus,
    string,
][];

const sectionOptions: Array<{ key: keyof ExportFormState; label: string }> = [
    { key: 'includeBasicInfo', label: 'Basic Research Information' },
    { key: 'includeAuthors', label: 'Authors and Contributors' },
    { key: 'includeAgencyInfo', label: 'Agency Information' },
    { key: 'includeMetadata', label: 'Abstract and Metadata' },
    { key: 'includeSDGs', label: 'SDG Tags' },
    { key: 'includeUsageStats', label: 'Views and Downloads' },
    { key: 'includeAccessType', label: 'Access Type' },
    { key: 'includeDates', label: 'Upload/Publication Dates' },
];

export function ExportRecordsModal({
    open,
    isExporting,
    currentStatus,
    error,
    onOpenChange,
    onExport,
}: ExportRecordsModalProps) {
    const [form, setForm] = useState<ExportFormState>(initialExportState);
    const [errors, setErrors] = useState<ExportFormErrors>({});
    const selectedStatus =
        form.includeCurrentFilters && currentStatus !== 'all'
            ? currentStatus
            : undefined;

    const updateForm = <Key extends keyof ExportFormState>(
        key: Key,
        value: ExportFormState[Key],
    ) => {
        setForm((current) => ({ ...current, [key]: value }));
        setErrors((current) => ({
            ...current,
            [key]: undefined,
            statuses: undefined,
            sections: undefined,
        }));
    };

    const validate = () => {
        const nextErrors: ExportFormErrors = {};

        if (!form.format) {
            nextErrors.format = 'Export format is required.';
        }

        if (!form.dateRange) {
            nextErrors.dateRange = 'Date range is required.';
        }

        if (form.dateRange === 'custom') {
            if (!form.startDate) {
                nextErrors.startDate = 'Start date is required.';
            }

            if (!form.endDate) {
                nextErrors.endDate = 'End date is required.';
            }

            if (
                form.startDate &&
                form.endDate &&
                new Date(form.endDate).getTime() <
                    new Date(form.startDate).getTime()
            ) {
                nextErrors.endDate =
                    'End date must not be earlier than start date.';
            }
        }

        if (!selectedStatus && form.statuses.length === 0) {
            nextErrors.statuses = 'Select at least one record status.';
        }

        if (!sectionOptions.some((option) => form[option.key] === true)) {
            nextErrors.sections = 'Select at least one section to export.';
        }

        setErrors(nextErrors);

        return Object.keys(nextErrors).length === 0;
    };

    const handleExport = async () => {
        if (!validate() || !form.format || !form.dateRange) {
            return;
        }

        await onExport({
            format: form.format,
            dateRange: form.dateRange,
            startDate: form.dateRange === 'custom' ? form.startDate : undefined,
            endDate: form.dateRange === 'custom' ? form.endDate : undefined,
            statuses: form.statuses,
            includeBasicInfo: form.includeBasicInfo,
            includeAuthors: form.includeAuthors,
            includeAgencyInfo: form.includeAgencyInfo,
            includeMetadata: form.includeMetadata,
            includeSDGs: form.includeSDGs,
            includeUsageStats: form.includeUsageStats,
            includeAccessType: form.includeAccessType,
            includeDates: form.includeDates,
            includeCurrentFilters: form.includeCurrentFilters,
        });
    };

    const handleOpenChange = (nextOpen: boolean) => {
        if (isExporting) {
            return;
        }

        onOpenChange(nextOpen);

        if (!nextOpen) {
            setForm(initialExportState);
            setErrors({});
        }
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent className="rounded-[14px] border-[#e5e7eb] bg-white sm:max-w-[760px]">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 text-xl text-[#111827]">
                        <FileDown
                            className="size-5 text-[#1e3a8a]"
                            aria-hidden="true"
                        />
                        Export Research Records
                    </DialogTitle>
                    <DialogDescription className="text-[#6a7282]">
                        Choose the date range and research data sections to
                        include. Pilot exports are generated as CSV files.
                    </DialogDescription>
                </DialogHeader>

                <div className="grid max-h-[70vh] gap-4 overflow-y-auto pr-1">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label
                                htmlFor="system-research-export-format"
                                className="text-sm font-semibold text-[#1e2939]"
                            >
                                Export Format
                            </label>
                            <Select
                                value={form.format}
                                onValueChange={(value) =>
                                    updateForm(
                                        'format',
                                        value as ExportFormState['format'],
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="system-research-export-format"
                                    className="mt-2 h-10 w-full rounded-[10px] border-[#e5e7eb]"
                                >
                                    <SelectValue placeholder="Select format" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="csv">CSV</SelectItem>
                                </SelectContent>
                            </Select>
                            {errors.format ? (
                                <p className="mt-1 text-xs text-[#dc2626]">
                                    {errors.format}
                                </p>
                            ) : null}
                        </div>

                        <div>
                            <label
                                htmlFor="system-research-export-range"
                                className="text-sm font-semibold text-[#1e2939]"
                            >
                                Date Range
                            </label>
                            <Select
                                value={form.dateRange}
                                onValueChange={(value) =>
                                    updateForm(
                                        'dateRange',
                                        value as ExportFormState['dateRange'],
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="system-research-export-range"
                                    className="mt-2 h-10 w-full rounded-[10px] border-[#e5e7eb]"
                                >
                                    <SelectValue placeholder="Select range" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all-time">
                                        All Time
                                    </SelectItem>
                                    <SelectItem value="last-7-days">
                                        Last 7 days
                                    </SelectItem>
                                    <SelectItem value="last-30-days">
                                        Last 30 days
                                    </SelectItem>
                                    <SelectItem value="this-month">
                                        This Month
                                    </SelectItem>
                                    <SelectItem value="this-year">
                                        This Year
                                    </SelectItem>
                                    <SelectItem value="custom">
                                        Custom Range
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            {errors.dateRange ? (
                                <p className="mt-1 text-xs text-[#dc2626]">
                                    {errors.dateRange}
                                </p>
                            ) : null}
                        </div>
                    </div>

                    {form.dateRange === 'custom' ? (
                        <div className="grid gap-4 rounded-[12px] border border-[#e5e7eb] bg-[#f9fafb] p-4 sm:grid-cols-2">
                            <div>
                                <label
                                    htmlFor="system-research-export-start-date"
                                    className="text-sm font-semibold text-[#1e2939]"
                                >
                                    Custom Start Date
                                </label>
                                <input
                                    id="system-research-export-start-date"
                                    type="date"
                                    value={form.startDate}
                                    onChange={(event) =>
                                        updateForm(
                                            'startDate',
                                            event.target.value,
                                        )
                                    }
                                    className="mt-2 h-10 w-full rounded-[10px] border border-[#e5e7eb] bg-white px-3 text-sm text-[#111827] outline-none focus:border-[#1e3a8a]/40 focus:ring-2 focus:ring-[#1e3a8a]/10"
                                />
                                {errors.startDate ? (
                                    <p className="mt-1 text-xs text-[#dc2626]">
                                        {errors.startDate}
                                    </p>
                                ) : null}
                            </div>

                            <div>
                                <label
                                    htmlFor="system-research-export-end-date"
                                    className="text-sm font-semibold text-[#1e2939]"
                                >
                                    Custom End Date
                                </label>
                                <input
                                    id="system-research-export-end-date"
                                    type="date"
                                    value={form.endDate}
                                    onChange={(event) =>
                                        updateForm(
                                            'endDate',
                                            event.target.value,
                                        )
                                    }
                                    className="mt-2 h-10 w-full rounded-[10px] border border-[#e5e7eb] bg-white px-3 text-sm text-[#111827] outline-none focus:border-[#1e3a8a]/40 focus:ring-2 focus:ring-[#1e3a8a]/10"
                                />
                                {errors.endDate ? (
                                    <p className="mt-1 text-xs text-[#dc2626]">
                                        {errors.endDate}
                                    </p>
                                ) : null}
                            </div>
                        </div>
                    ) : null}

                    <div className="rounded-[12px] border border-[#e5e7eb] bg-[#f9fafb] p-4">
                        <p className="text-sm font-semibold text-[#1e2939]">
                            Include Record Status
                        </p>
                        {selectedStatus ? (
                            <p className="mt-2 text-sm text-[#4a5565]">
                                Using the current repository status filter:{' '}
                                {systemResearchStatusLabels[
                                    selectedStatus as SystemResearchStatus
                                ] ?? selectedStatus}
                                .
                            </p>
                        ) : (
                            <div className="mt-3 grid gap-3 sm:grid-cols-2">
                                {statusOptions.map(([status, label]) => (
                                    <label
                                        key={status}
                                        className="flex items-center gap-2 text-sm text-[#4a5565]"
                                    >
                                        <Checkbox
                                            checked={form.statuses.includes(
                                                status,
                                            )}
                                            onCheckedChange={(checked) =>
                                                updateForm(
                                                    'statuses',
                                                    checked === true
                                                        ? [
                                                              ...form.statuses,
                                                              status,
                                                          ]
                                                        : form.statuses.filter(
                                                              (value) =>
                                                                  value !==
                                                                  status,
                                                          ),
                                                )
                                            }
                                            className="border-[#d1d5dc] data-[state=checked]:border-[#1e3a8a] data-[state=checked]:bg-[#1e3a8a]"
                                        />
                                        {label}
                                    </label>
                                ))}
                            </div>
                        )}
                        {errors.statuses ? (
                            <p className="mt-2 text-xs text-[#dc2626]">
                                {errors.statuses}
                            </p>
                        ) : null}
                    </div>

                    <div className="rounded-[12px] border border-[#e5e7eb] bg-[#f9fafb] p-4">
                        <p className="text-sm font-semibold text-[#1e2939]">
                            Include Sections
                        </p>
                        <p className="mt-1 text-xs leading-5 text-[#6a7282]">
                            Section customization is not available during the
                            pilot. The CSV uses the fixed implemented research
                            record columns.
                        </p>
                        <div className="mt-3 grid gap-3 sm:grid-cols-2">
                            {sectionOptions.map((option) => (
                                <label
                                    key={option.key}
                                    className="flex items-center gap-2 text-sm text-[#4a5565]"
                                >
                                    <Checkbox
                                        disabled
                                        checked={form[option.key] as boolean}
                                        onCheckedChange={(checked) =>
                                            updateForm(
                                                option.key,
                                                Boolean(checked) as never,
                                            )
                                        }
                                        className="border-[#d1d5dc] data-[state=checked]:border-[#1e3a8a] data-[state=checked]:bg-[#1e3a8a]"
                                    />
                                    {option.label}
                                </label>
                            ))}
                        </div>
                        {errors.sections ? (
                            <p className="mt-2 text-xs text-[#dc2626]">
                                {errors.sections}
                            </p>
                        ) : null}
                    </div>

                    <label className="flex items-center gap-2 rounded-[12px] border border-[#e5e7eb] bg-white p-4 text-sm text-[#4a5565]">
                        <Checkbox
                            checked={form.includeCurrentFilters}
                            onCheckedChange={(checked) =>
                                updateForm(
                                    'includeCurrentFilters',
                                    Boolean(checked),
                                )
                            }
                            className="border-[#d1d5dc] data-[state=checked]:border-[#1e3a8a] data-[state=checked]:bg-[#1e3a8a]"
                        />
                        Include current filter selection in export
                    </label>
                    {error && (
                        <p role="alert" className="text-sm text-[#b91c1c]">
                            {error}
                        </p>
                    )}
                </div>

                <DialogFooter>
                    <button
                        type="button"
                        onClick={() => handleOpenChange(false)}
                        disabled={isExporting}
                        className="h-10 rounded-[10px] border border-[#e5e7eb] bg-white px-4 text-sm font-medium text-[#4a5565] transition hover:bg-[#f9fafb] disabled:opacity-60"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        onClick={handleExport}
                        disabled={isExporting}
                        className="inline-flex h-10 items-center justify-center gap-2 rounded-[10px] bg-[#1e3a8a] px-4 text-sm font-medium text-white transition hover:bg-[#172554] disabled:opacity-70"
                    >
                        {isExporting ? (
                            <Loader2
                                className="size-4 animate-spin"
                                aria-hidden="true"
                            />
                        ) : (
                            <FileDown className="size-4" aria-hidden="true" />
                        )}
                        {isExporting ? 'Exporting...' : 'Export Records'}
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
