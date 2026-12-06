# Phase 7F.PAR.4B — PAR AI evidence and metadata versioning

The PAR wizard supports controlled manual continuation when AI is disabled, has failed or stalled, has produced no usable result, or has exceeded the configured AI wait threshold (30 minutes by default, five minutes minimum). The server evaluates eligibility for the current PDF. The admin supplies a reason and attests to checking the PDF. A versioned draft save records the attestation and mandatory audit event in the same transaction. A replacement PDF requires a new eligibility check and attestation. Manual continuation keeps the normal submission validation and moderation workflow, allows an empty abstract, and leaves optional public field selection to the admin.

## Verified AI state

For PAR, the authorized AI-results response issues metadata evidence only when the server recognizes a completed run and a completed MongoDB metadata result for the current authoritative PDF. The run ID, research ID, file ID, and file checksum must agree. The wizard displays the populated results as suggestions separately from saved values. It requires verification and retains the existing title, abstract and public-selection checks at the AI step. On draft resumption it fetches current evidence, and PDF replacement clears old-file suggestions. No processing success can be derived from a saved title, abstract, or visibility selection. The repository editor also checks the evidence before exposing PAR metadata suggestions.

A copied suggestion is editable text in the current draft. Only an explicit review/application recorded by the existing AI apply endpoint can display as accepted provenance. The accepted label requires matching official values and no later audited manual change to that field. Values whose source cannot be verified after refresh appear as previously saved. Manual edits and public-field selection are independent actions. The wizard does not add default public selections from AI output, and it passes through existing approved selections outside its field list.

## Version and audit

The agency PAR PATCH requests containing metadata now require `expected_draft_version`. The update rechecks agency and editability under research and detail locks. Material changes increment the version once, including changes confined to metadata. A metadata-only no-op with the current token leaves both version and audit unchanged. A stale token or draft carrying a different AI source file or checksum returns HTTP 409. Before the first upload, an ordinary draft may still save official metadata. The mandatory audit and relational mutations take effect in the same transaction. The separately accepted AI apply path takes the same locks and increments only for material PAR changes. A normal PAR wizard save continues to carry the confirmed server token through checkpoints and recovery.

## Acceptance cases considered before implementation

| Case | Current result | Conditional test after policy approval |
| --- | --- | --- |
| Provider disabled, failed or unavailable | Step 3 stays gated if no current verified extraction exists. | Server verifies the state, file and actor, and accepts a reason and acknowledgement only when explicitly enabled. |
| Queued or processing | Step 3 stays gated. | Test immediately before and after the approved threshold using server timestamps, with an explicit rule for still-active processing. |
| Replaced PDF | Prior-file evidence cannot satisfy the gate. | Verify the replacement and record a new reason under an approved replacement policy. |
| Repeat, stale token or failed audit | Existing version conflicts and transactional audit apply to ordinary metadata writes. | Verify one audit per accepted fallback and rollback on required audit failure. |
| Manual text and visibility | Official draft values remain editable under authorized repository controls. The AI pipeline never marks those values accepted. | Verify the same mandatory submission rules, explicit consent and Super Admin publication workflow on the approved path. |

The table records the earlier decision points. The implemented behavior is summarized above, and the regression suite exercises a disabled-AI save and submission.
