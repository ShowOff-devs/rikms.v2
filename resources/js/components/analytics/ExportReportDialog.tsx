import { FileDown } from 'lucide-react';
import { useId, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type ExportFormat = 'pdf' | 'csv' | 'xlsx';

export function ExportReportDialog({
    open,
    filters,
    report = 'repository',
    error,
    isExporting,
    onOpenChange,
    onConfirm,
}: {
    open: boolean;
    filters: Record<string, string | undefined>;
    report?: 'repository' | 'project-reports';
    error?: string;
    isExporting: boolean;
    onOpenChange: (open: boolean) => void;
    onConfirm: (format: ExportFormat) => void;
}) {
    const [format, setFormat] = useState<ExportFormat>('pdf');
    const formatId = useId();
    const isProjectReport = report === 'project-reports';
    const projectFormatDescription = {
        pdf: 'Includes summary metrics, budget totals, and up to 500 matching report records.',
        csv: 'Includes all matching report records with workflow, completeness, budget, and accomplishment data.',
        xlsx: 'Includes a Summary sheet and a styled, filterable Report Data sheet.',
    };
    const activeFilters = Object.entries(filters).filter(
        ([key, value]) =>
            value &&
            value !== 'all' &&
            !(key === 'count_mode' && value === 'versions'),
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="rounded-[14px] border-[#e5e7eb] bg-white sm:max-w-[560px]">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 text-[#1e3a8a]">
                        <FileDown className="size-5" />
                        {isProjectReport
                            ? 'Export Project Report Analytics'
                            : 'Export Analytics Report'}
                    </DialogTitle>
                    <DialogDescription>
                        {isProjectReport
                            ? 'Generate a PDF, CSV, or Excel workbook using the active project report filters.'
                            : 'Generate a printable PDF report or CSV data file using the active agency analytics filters.'}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4 rounded-[12px] border border-[#e5e7eb] bg-[#f9fafb] p-4">
                    <div>
                        <label
                            htmlFor={formatId}
                            className="text-sm font-semibold text-[#1e2939]"
                        >
                            Export format
                        </label>
                        <select
                            id={formatId}
                            value={format}
                            disabled={isExporting}
                            onChange={(event) =>
                                setFormat(event.target.value as ExportFormat)
                            }
                            className="mt-2 h-10 w-full rounded-[10px] border border-[#d1d5dc] bg-white px-3 text-sm text-[#1e2939]"
                        >
                            <option value="pdf">PDF</option>
                            <option value="csv">CSV</option>
                            {isProjectReport ? (
                                <option value="xlsx">
                                    Excel Workbook (.xlsx)
                                </option>
                            ) : null}
                        </select>
                    </div>
                    {isProjectReport ? (
                        <p className="text-sm text-[#4a5565]">
                            {projectFormatDescription[format]}
                        </p>
                    ) : (
                        <div>
                            <p className="text-sm font-semibold text-[#1e2939]">
                                Included sections
                            </p>
                            <div className="mt-3 grid gap-2 sm:grid-cols-2">
                                {[
                                    'Summary metrics',
                                    'Publication charts',
                                    'SDG contribution',
                                    'Access requests',
                                    'Download activity',
                                    'Most accessed research',
                                ].map((section) => (
                                    <label
                                        key={section}
                                        className="flex items-center gap-2 text-sm text-[#4a5565]"
                                    >
                                        <input
                                            type="checkbox"
                                            checked
                                            readOnly
                                            className="size-4 rounded border-[#d1d5dc]"
                                        />
                                        {section}
                                    </label>
                                ))}
                            </div>
                        </div>
                    )}

                    <div>
                        <p className="text-sm font-semibold text-[#1e2939]">
                            Active filters
                        </p>
                        <div className="mt-2 flex flex-wrap gap-2">
                            {activeFilters.length === 0 ? (
                                <span className="rounded-full bg-white px-3 py-1 text-xs font-medium text-[#6a7282]">
                                    No filters applied
                                </span>
                            ) : (
                                activeFilters.map(([key, value]) => (
                                    <span
                                        key={key}
                                        className="rounded-full bg-white px-3 py-1 text-xs font-medium text-[#1e3a8a]"
                                    >
                                        {isProjectReport
                                            ? key.replaceAll('_', ' ')
                                            : key}
                                        : {value}
                                    </span>
                                ))
                            )}
                        </div>
                    </div>
                </div>

                {error && (
                    <p role="alert" className="text-sm text-red-700">
                        {error}
                    </p>
                )}
                <DialogFooter>
                    <button
                        type="button"
                        onClick={() => onOpenChange(false)}
                        disabled={isExporting}
                        className="h-10 rounded-[10px] border border-[#e5e7eb] bg-white px-4 text-sm font-medium text-[#4a5565]"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        onClick={() => onConfirm(format)}
                        disabled={isExporting}
                        className="inline-flex h-10 items-center justify-center gap-2 rounded-[10px] bg-[#1e3a8a] px-4 text-sm font-medium text-white disabled:opacity-70"
                    >
                        <FileDown className="size-4" />
                        {isExporting ? 'Exporting...' : 'Generate export'}
                    </button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
