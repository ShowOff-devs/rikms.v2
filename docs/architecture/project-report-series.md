# Project and report-series identity

Phase 3 adds stable project and logical report-series identities without backfilling existing research records or changing upload UI contracts.

## Foreign-key strategy

`research.project_report_series_id` is the only new relationship stored on a research version. The project is derived through `project_report_series.project_id`. A separate `research.project_id` would duplicate ownership state and could disagree with the series, so it is intentionally omitted.

```mermaid
erDiagram
    AGENCIES ||--o{ PROJECTS : owns
    PROJECTS ||--o{ PROJECT_REPORT_SERIES : contains
    PROJECT_REPORT_SERIES ||--o{ RESEARCH : versions
    RESEARCH ||--o{ RESEARCH : revisions

    PROJECTS {
        bigint id PK
        bigint agency_id FK
        string project_code "nullable, agency-scoped unique"
        string title
        text description "nullable"
        date start_date "nullable"
        date end_date "nullable"
    }

    PROJECT_REPORT_SERIES {
        bigint id PK
        bigint project_id FK
        string document_type
        smallint reporting_year "nullable"
        string reporting_period
        date period_start_date "nullable"
        date period_end_date "nullable"
    }

    RESEARCH {
        bigint id PK
        bigint agency_id FK
        bigint project_report_series_id FK "nullable"
        bigint revision_parent_id FK "nullable"
        string document_type "nullable for legacy"
    }
```

## Invariants

- Project codes are trimmed, uppercased, and unique within an agency. Multiple null codes remain valid under MySQL semantics.
- PAR series use `Q1`, `Q2`, `Q3`, `Q4`, or `Annual` and require a reporting year.
- Terminal Report series use `Final`. Their reporting year may be null when the authoritative value is unavailable.
- Optional period dates must be ordered and stay within authoritative project dates when those project dates exist.
- Project, series, and research agency ownership must match.
- Research document classification must match the series document type.
- Existing series identity is immutable, and a new research revision inherits its parent's series.
- Existing research records remain valid with a null series relationship.
- No uniqueness constraint is imposed on project/year/period series identities in this phase. Duplicate profiling and revision reconciliation must precede that decision.

The service accepts canonical period codes, not display labels. Future monthly, semiannual, fiscal-year, or custom schedules should extend a dedicated period policy rather than reinterpret the existing codes or infer historical boundaries.

## Legacy migration posture

`rikms:project-series-audit --json` is read-only and works before or after the Phase 3 schema is installed. It never groups by title, creates projects, or associates research. Records without an independently established project identifier require manual review. A revision whose parent already has a series can be reported as deterministically eligible, but the audit still performs no write.
