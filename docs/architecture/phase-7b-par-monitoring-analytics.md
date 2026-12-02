# Phase 7B PAR monitoring analytics

## Counting contract

- **Research version**: one matching `research` row after authorization, report-type,
  workflow, date, and analytics filters. Superseded rows are excluded. Archived rows
  are excluded unless `workflow_status=archived` is requested.
- **Logical report**: one `ProjectReportSeries` when a series exists. A legacy report
  without a series remains one logical, unassociated report. No title matching or
  inferred project identity is used.
- **Logical report series**: a distinct persisted series represented by the matching
  data. Legacy reports are not counted as series.
- **Logical project**: a distinct persisted project reached through a matching series.
  Legacy reports are not counted as projects.
- **PAR reporting period**: the series reporting year/period when associated, otherwise
  the legacy report publication year and persisted report-detail period.
- **Count mode**: `versions` preserves the existing research-row count; `logical`
  exposes the deduplicated logical report count in the additive `counted_reports`
  field. Existing summary fields remain unchanged for API compatibility.
- **Scope**: Agency Admin queries are always constrained to the authenticated agency.
  Super Admin queries are system-wide unless an agency filter is supplied.

Draft, submitted, under-review, approved, rejected, published, and archived records
are counted only when they match the requested workflow filter. The default excludes
archived and superseded records. A superseded-only request intentionally returns no
records because historical superseded versions are outside the active analytics set.

## Aggregation contract

- Revision candidates in one series are reduced to the greatest revision number, then
  greatest research ID. Their matching row count remains available as the version
  count.
- Period financial values are summed only across the selected logical PARs.
- Cumulative financial values use only the latest selected PAR period per associated
  project. Unassociated legacy reports are visible but excluded from this cumulative
  project total.
- The cumulative candidate order is reporting year, normalized reporting-period rank,
  period end date, financial as-of date, revision number, then stable research ID. This
  makes ties deterministic without treating a mutable title or array position as identity.
- Workflow status is **not** an ordering dimension. No approved business precedence
  between draft, submitted, under-review, approved, rejected, published, and archived
  has been established. Consumers that need an approved-only or published-only result
  must use the workflow-status filter. The response discloses this policy and the statuses
  represented by the selected cumulative snapshots.
- Missing financial as-of dates, as-of dates outside their declared reporting period,
  and multiple candidates for one project/reporting period remain included under the
  deterministic policy but are counted in `monitoring.cumulative_selection` for review.
- Financial utilization is `utilized / released`; a missing value remains missing and
  numeric zero remains reported zero.
- Physical targets, actuals, and variances are aggregated only inside the same normalized
  unit. Percentages are not capped at 100%.
- Corrective actions are overdue when incomplete and their due date is before the
  application date. Actions due on the application date are reported separately.
- Project reporting history presentation is bounded to 100 projects in the overview
  response. Aggregate project counts and financial totals are computed before that cap.
  `project_reporting_history_meta` reports the total, returned count, limit, and whether
  the presentation is truncated.

## Compatibility and performance

The existing overview endpoint receives additive `summary.counting`,
`summary.count_mode`, `summary.counted_reports`, and `monitoring` fields. The existing
record list and export contracts are unchanged. Detail responses receive additive
project context and PAR-only monitoring fields; Terminal Report detail returns
`par_monitoring: null`.

Aggregate reads use the existing filtered query and chunk matching rows in batches of
500 with eager-loaded monitoring relationships. Record lists remain paginated and do
not load monitoring relationships. Existing foreign-key indexes support series and
project association filters. No Phase 7B index migration was added; reporting-period
date filters should be observed with production-scale data before adding a justified
composite or date index.
