import { z } from 'zod';
import {
    createReportDetailsSchema,
    sharedReportStepSchemas,
} from '@/lib/upload/validation';

export const terminalReportStepSchemas = {
    docType: z.object({
        documentType: z.literal('terminal-report'),
        selectedWorkflow: z.literal('terminal-report'),
    }),
    details: createReportDetailsSchema(
        z.literal('Final', {
            message: 'Choose Final for a terminal report.',
        }),
    ),
    ...sharedReportStepSchemas,
};
