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
import type { ModerationReportExportOptions } from '@/types/research-moderation';

type ExportFormat = ModerationReportExportOptions['format'];
type ExportDateRange = ModerationReportExportOptions['dateRange'];

type ExportFormState = {
    format: ExportFormat | '';
    dateRange: ExportDateRange | '';
    startDate: string;
    endDate: string;
    includeSummaryMetrics: boolean;
    includeFlaggedRecords: boolean;
    includePendingReview: boolean;
    includeResolvedIssues: boolean;
    includeDuplicateAlerts: boolean;
    includePolicyViolations: boolean;
    includeActivityLog: boolean;
    includeCurrentFilters: boolean;
};

type ExportFormErrors = Partial<
    Record<keyof ExportFormState | 'sections', string>
>;

const initialExportState: ExportFormState = {
    format: 'csv',
    dateRange: 'last-30-days',
    startDate: '',
    endDate: '',
    includeSummaryMetrics: true,
    includeFlaggedRecords: true,
    includePendingReview: true,
    includeResolvedIssues: true,
    includeDuplicateAlerts: true,
    includePolicyViolations: true,
    includeActivityLog: true,
    includeCurrentFilters: true,
};

const sectionOptions: Array<{ key: keyof ExportFormState; label: string }> = [
    { key: 'includeSummaryMetrics', label: 'Summary Metrics' },
    { key: 'includeFlaggedRecords', label: 'Flagged Research Records' },
    { key: 'includePendingReview', label: 'Pending Review Items' },
    { key: 'includeResolvedIssues', label: 'Resolved Issues' },
    { key: 'includeDuplicateAlerts', label: 'Duplicate Research Alerts' },
    { key: 'includePolicyViolations', label: 'Policy Violations' },
    { key: 'includeActivityLog', label: 'Moderation Activity Log' },
];

export function ExportModerationReportModal({
    open,
    isExporting,
    onOpenChange,
    onExport,
}: {
    open: boolean;
    isExporting: boolean;
    onOpenChange: (open: boolean) => void;
    onExport: (options: ModerationReportExportOptions) => Promise<void>;
}) {
    const [form, setForm] = useState<ExportFormState>(initialExportState);
    const [errors, setErrors] = useState<ExportFormErrors>({});

    const updateForm = <Key extends keyof ExportFormState>(
        key: Key,
        value: ExportFormState[Key],
    ) => {
        setForm((current) => ({ ...current, [key]: value }));
        setErrors((current) => ({
            ...current,
            [key]: undefined,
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
            includeSummaryMetrics: form.includeSummaryMetrics,
            includeFlaggedRecords: form.includeFlaggedRecords,
            includePendingReview: form.includePendingReview,
            includeResolvedIssues: form.includeResolvedIssues,
            includeDuplicateAlerts: form.includeDuplicateAlerts,
            includePolicyViolations: form.includePolicyViolations,
            includeActivityLog: form.includeActivityLog,
            includeCurrentFilters: form.includeCurrentFilters,
        });
    };

    const handleOpenChange = (nextOpen: boolean) => {
        onOpenChange(nextOpen);

        if (!nextOpen) {
            setForm(initialExportState);
            setErrors({});
        }
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent className="rounded-[14px] border-[#e5e7eb] bg-white sm:max-w-[680px]">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 text-xl text-[#111827]">
                        <FileDown
                            className="size-5 text-[#1e3a8a]"
                            aria-hidden="true"
                        />
                        Export Moderation Report
                    </DialogTitle>
                    <DialogDescription className="text-[#6a7282]">
                        Choose the date range and moderation sections to
                        include. Pilot exports are generated as CSV files.
                    </DialogDescription>
                </DialogHeader>

                <div className="grid max-h-[70vh] gap-4 overflow-y-auto pr-1">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label
                                htmlFor="moderation-export-format"
                                className="text-sm font-semibold text-[#1e2939]"
                            >
                                Export Format
                            </label>
                            <Select
                                value={form.format}
                                onValueChange={(value) =>
                                    updateForm('format', value as ExportFormat)
                                }
                            >
                                <SelectTrigger
                                    id="moderation-export-format"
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
                                htmlFor="moderation-export-range"
                                className="text-sm font-semibold text-[#1e2939]"
                            >
                                Record creation date range
                            </label>
                            <Select
                                value={form.dateRange}
                                onValueChange={(value) =>
                                    updateForm(
                                        'dateRange',
                                        value as ExportDateRange,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="moderation-export-range"
                                    className="mt-2 h-10 w-full rounded-[10px] border-[#e5e7eb]"
                                >
                                    <SelectValue placeholder="Select range" />
                                </SelectTrigger>
                                <SelectContent>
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
                                    htmlFor="moderation-export-start-date"
                                    className="text-sm font-semibold text-[#1e2939]"
                                >
                                    Custom Start Date
                                </label>
                                <input
                                    id="moderation-export-start-date"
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
                                    htmlFor="moderation-export-end-date"
                                    className="text-sm font-semibold text-[#1e2939]"
                                >
                                    Custom End Date
                                </label>
                                <input
                                    id="moderation-export-end-date"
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
                            Include Sections
                        </p>
                        <p className="mt-1 text-xs leading-5 text-[#6a7282]">
                            Section customization is not available during the
                            pilot. The CSV uses the fixed implemented moderation
                            export columns.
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
                        Include current filter selection in report
                    </label>
                </div>

                <DialogFooter>
                    <button
                        type="button"
                        onClick={() => onOpenChange(false)}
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
                        {isExporting ? 'Exporting...' : 'Export Report'}
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
