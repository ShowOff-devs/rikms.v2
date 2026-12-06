# Phase 7F.PAR.4C — PAR processing and draft integrity

## AI dispatch and recovery

The initial upload and main-PDF replacement commit the scanned file before calling `AiPipelineDispatcher::startPAR`. The Agency Admin analysis endpoint and the PAR maintenance requeue command use the same dispatcher. Non-PAR uploads and manual processing retain their established paths.

A PAR run has a stable logical ID derived from its research ID, file ID and checksum. Each retry creates a UUID identifying one execution attempt. The file's relational metadata stores the run and its stages. Only a sanitized summary is returned through the AI endpoints. The root job is inserted into the same database transaction as the run and mandatory audit, on the `ai-processing` queue. The configured Laravel database queue must use the same relational connection as the report and a retry reservation longer than the 120-second job timeout. A queue failure preserves the already committed PDF and records a retryable dispatch failure.

| State | Meaning |
| --- | --- |
| Queued | The attempt was accepted and is waiting for a worker. |
| Processing | A worker has started a stage. Remaining stages still use Laravel's bounded retries and backoff. |
| Completed | All stages finished. The wizard separately checks that current-file metadata evidence is available. |
| Failed | Dispatch failed or a job reported a terminal failure. A fresh explicit trigger can retry. |
| Stalled | The grace window expired and no matching queue job remains. A pending, delayed, retriable or reserved queue row blocks reconciliation, including when workers are offline. |
| Stale | The source PDF was replaced or the run no longer matches the authoritative file. |

Reconciliation locks the file before marking a run stalled. A late attempt cannot update the new attempt's state or publish MongoDB results. Provider calls occur without a relational lock. Completed same-file results can be reused at individual stages. Redis and database queues on an independent connection are outside the atomic PAR contract in this phase. Historical jobs lack attempt markers, so reconciliation conservatively waits while the dedicated queue still contains work. Complete runs whose MongoDB result later disappears require investigation, since automatically rerunning during a transient result-store outage risks duplicate provider usage.

## Draft versions and final PDF

PAR PATCH locks the parent and report detail before checking `expected_draft_version`. It compares persisted normalized sections before and after the write. An existing row's ID and sort order are part of its identity. Child additions, removals, edits and reorderings advance the token once. A normalized no-op with the current token retains the token. The required audit records which sections changed and commits with the update. An omitted issue/action status retains the existing value or the database default on insert.

Main and supporting file additions and file removal use the same token. The first main upload carries an operation ID so the wizard can reconcile a lost response without adopting another session's upload. Replacement retains its existing operation ID and atomic audit. Final PAR validation uses the locked authoritative main-PDF selector inside the submission transaction and retains the existing upload, scan, and file-verification controls.

## Step 3 and policy

Step 3 resumes the tracked run and shows queued, processing, retryable and completed status. It displays verified suggestions for the current PDF and preserves manual text until the user explicitly copies a suggestion. It also shows Save Draft, the last server-confirmed save time, and a warning that browser recovery excludes unsaved metadata text. Server persistence and browser recovery remain separate. The AI-required wizard gate remains in force. Manual fallback still requires policy approval.

No schema migration is required. Deploy the existing queue worker code with the web application so workers recognize attempt markers before new tracked jobs are issued.

## Changed files

- API and requests — `AgencyResearchWriteController.php`, `AiResultController.php`, `StoreResearchFileRequest.php`, `StoreReportHighlightFileRequest.php`, `DeleteResearchFileRequest.php`.
- Processing — `AiPipelineDispatcher.php`, `AiPipelineRunManager.php`, `AiPipelineResultWriter.php`, `FencesAiPipelineAttempt.php`, `ParsePdfDocumentJob.php`, `ExtractResearchMetadataJob.php`, `ClassifyResearchSdgJob.php`, `RequeueAiProcessing.php`.
- Drafts and submission — `ResearchUploadCommitService.php`, `ReportDraftPersistence.php`, `PARDraftService.php`, `PARMonitoringPersistence.php`, `AbstractReportSubmissionValidator.php`, `PARSubmissionValidator.php`.
- Frontend — `UploadWizard.tsx`, `ReportRecoveryPrompt.tsx`, `ReportMetadataStep.tsx`, `ReportHighlightsStep.tsx`, `ReportEditPage.tsx`, `agency-ai-results-service.ts`, `agency-research-service.ts`, `report-upload-service.ts`, `uploadWizard.ts`.
- Tests — `AsyncAiProcessingTest.php`, `UploadSubmissionIntegrityTest.php`, `TerminalReportWizardWorkflowTest.php`, `Phase2VerificationFollowUpTest.php`, `ResearchWriteMySqlConcurrencyTest.php`, `run_research_write_operation.php`, `ReportMetadataStep.test.tsx`, `ReportRecoveryPrompt.test.tsx`.

## Follow-up verification

The previously skipped live storage checks passed against disposable ClamAV and LocalStack S3 with SQLite in memory. Three tests passed with 16 assertions and no failures or skips. They covered PAR replacement with exact-byte promotion, quarantine cleanup, rejection of the standard antivirus test sample, and scanning an agency logo before publication. Both disposable containers were removed.

Edge mobile and keyboard checks remain unverified. The loopback component fixture and its JavaScript resolved successfully, but the browser tool stopped before interaction because it could not verify Edge's current URL. The fixture server and temporary files were removed. The rendered Step 3 regression remains part of the passing Vitest suite.
