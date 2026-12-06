import { Globe2, Sparkles } from 'lucide-react';
import { Button } from '@/components/ui/button';
import ReportStepLayout from '@/components/upload/reports/ReportStepLayout';
import {
    InlineFieldError,
    RequiredIndicator,
} from '@/components/upload/shared/ReportFieldFeedback';
import SDGGrid from '@/components/upload/shared/SDGGrid';
import type { ReportSDGTaggingData } from '@/types/upload/reportWorkflow';
import type { UploadWizardStepProps } from '@/types/uploadWizard';

export default function ReportSDGStep(props: UploadWizardStepProps) {
    const { stepData, setStepData, errors } = props;
    const data = stepData as ReportSDGTaggingData;

    const updateSDGTagging = (updates: Partial<ReportSDGTaggingData>) => {
        setStepData({
            ...data,
            ...updates,
            sdgSelectionValidated:
                (updates.selectedSDGs ?? data.selectedSDGs).length > 0,
        } satisfies ReportSDGTaggingData);
    };

    return (
        <ReportStepLayout
            {...props}
            icon={<Globe2 className="size-5" />}
            title="SDG Tagging"
            description="Assign Sustainable Development Goals for repository classification, analytics, and public filtering."
            tone="green"
        >
            <div className="space-y-5">
                {data.aiSuggestedSDGs.length > 0 ? (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-[14px] border border-[#ddd6fe] bg-[#f5f3ff] p-4">
                        <div>
                            <p className="flex items-center gap-2 text-sm font-bold text-[#7c3aed]">
                                <Sparkles className="size-4" />
                                AI suggested SDG{' '}
                                {data.aiSuggestedSDGs.join(', SDG ')}
                            </p>
                            <p className="mt-1 text-xs text-[#6a7282]">
                                These are pre-selected recommendations. You can
                                add or remove goals before review.
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            className="rounded-[14px] border-[#ddd6fe] text-[#7c3aed]"
                            onClick={() =>
                                updateSDGTagging({
                                    selectedSDGs: data.aiSuggestedSDGs,
                                    aiSuggestionsApplied: true,
                                })
                            }
                        >
                            Apply Suggestions
                        </Button>
                    </div>
                ) : (
                    <div className="rounded-[14px] border border-[#e5e7eb] bg-[#f9fafb] p-4 text-xs text-[#6a7282]">
                        No AI-generated SDG suggestions are available. Select
                        the applicable goals manually.
                    </div>
                )}

                <section
                    data-validation-field="selectedSDGs"
                    tabIndex={-1}
                    aria-invalid={Boolean(errors.selectedSDGs) || undefined}
                    aria-describedby={
                        errors.selectedSDGs ? 'selected-sdgs-error' : undefined
                    }
                >
                    <h3 className="mb-3 text-sm font-bold text-[#101828]">
                        Select at least one SDG
                        <RequiredIndicator />
                    </h3>
                    <SDGGrid
                        selectedSDGs={data.selectedSDGs}
                        suggestedSDGs={data.aiSuggestedSDGs}
                        onChange={(selectedSDGs) =>
                            updateSDGTagging({ selectedSDGs })
                        }
                    />
                    <InlineFieldError
                        id="selected-sdgs-error"
                        message={errors.selectedSDGs?.message?.toString()}
                    />
                </section>

                <div className="rounded-[14px] border border-[#bfdbfe] bg-[#eff6ff] p-4 text-sm text-[#1e3a8a]">
                    Selected SDGs will feed repository filters, regional
                    analytics, public categorization, and reporting dashboards.
                </div>
            </div>
        </ReportStepLayout>
    );
}
