# Phase 7B.1 findings remediation

## Scope and disposition

This phase verifies and remediates the Phase 7B PAR monitoring analytics and Phase 7A
recovery findings without changing report submission rules, database structures, or
the established PAR and Terminal Report workflow boundaries.

- Cumulative project snapshots now have a deterministic temporal order and stable-ID
  tie-break.
- Temporal ambiguity and the absence of an approved workflow-status precedence are
  disclosed in the API and UI instead of being hidden by an invented policy.
- The 100-project reporting-history presentation cap is explicit; aggregate totals are
  not capped.
- Aggregate reads use 500-row batches, reducing relationship-query overhead while
  retaining bounded memory use.
- Recovery regressions cover explicit server and local conflict choices. A restored
  recovery remains unsaved until the user explicitly saves it.
- A proposed financial-date index was benchmarked in the isolated test schema, found
  ineffective for the current join plan, and removed. No Phase 7B.1 migration remains.

## Cumulative financial selection contract

For each associated project, the selected cumulative PAR is ordered by:

1. reporting year;
2. normalized reporting-period rank (`Q1`, `Q2`, `Q3`, `Q4`, `Annual`);
3. reporting-period end date;
4. financial as-of date;
5. revision number; and
6. stable research ID.

Superseded rows are excluded. Archived rows are excluded by default and are considered
only when explicitly requested by the workflow filter. Workflow status is not ranked:
there is no approved status-precedence policy. An approved-only, published-only, or
other official view must therefore use the existing workflow-status filter. Records
with incomplete or inconsistent dates remain deterministically selectable and are
reported by the temporal-quality counters for human review.

Period financial totals sum the selected logical reports in the requested period.
Cumulative totals select one latest associated report per project. Unassociated legacy
reports are counted and disclosed but cannot contribute to project cumulative totals.
Missing values and numeric zero retain distinct semantics.

## Performance verification

The repeatable benchmark used local MySQL 8.4.11/InnoDB with synthetic PAR data in an
isolated test schema. Timings are development-machine observations, not production
capacity claims.

| Synthetic reports | Matching reports | Batch | Queries | Elapsed | DB query time | Peak-memory delta |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 100 | 75 | 100 | 10 | 102.08 ms | 13.11 ms | 4 MB |
| 1,000 | 750 | 100 | 80 | 804.56 ms | 96.57 ms | 6 MB |
| 5,000 | 3,750 | 100 | 380 | 4,263.38 ms | 570.49 ms | 14 MB |
| 100 | 75 | 500 | 10 | 103.51 ms | 12.37 ms | 4 MB |
| 1,000 | 750 | 500 | 20 | 750.44 ms | 36.06 ms | 10 MB |
| 5,000 | 3,750 | 500 | 80 | 4,011.45 ms | 194.92 ms | 18 MB |

At 5,000 rows the final batching reduced query count by about 79% and measured database
query time by about 66%, with a 4 MB higher measured peak-memory delta. End-to-end time
improved by about 6%. Query count grows per batch rather than per report, so no N+1
pattern was observed.

`EXPLAIN FORMAT=JSON` showed MySQL scanning the synthetic report-detail rows and using
`eq_ref` joins through the unique research relationship. The experimental date index
remained only a possible key and was not selected for the decisive join; the measured
5,000-row run remained effectively unchanged. The index was therefore rejected.

## Verification limits

Authenticated browser accessibility and responsive review was not executed. The prior
Edge surface could not provide a safely verifiable application origin; no credentials
were entered and no application data was touched. End-to-end create/save/recover/submit
browser verification remains Phase 7C work after a dedicated test origin is verified.

The remaining business decision is whether analytics needs a globally defined status
precedence for a single official cross-status cumulative figure. Until stakeholders
approve such a rule, the implementation requires an explicit status filter and exposes
the absence of automatic precedence.
