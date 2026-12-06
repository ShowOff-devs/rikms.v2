# Phase 7C Manual Acceptance Evidence

Date recorded: 2026-11-19 (Asia/Shanghai)

## Result

The human-operated Phase 7C manual acceptance session completed successfully:

- Passed: 78
- Failed: 0
- Pending: 0
- Overall: 78/78 passed

These results were supplied by the human tester after operating Microsoft Edge. They were not replayed during environment cleanup.

## Test groups

1. PAR workflow
2. Terminal Report isolation
3. Three-way browser recovery and concurrency
4. PDF upload, malware scanning, submission, and file authorization
5. Agency and Super Admin analytics
6. Accessibility and responsive visual QA
7. Final regression and release checks

No unresolved acceptance defect was reported with the completed 78-test result. Permanent automated regression tests remain in the repository.

## Disposable environment inventory

- Application origin: `http://127.0.0.1:8765`
- PHP: 8.4.27
- Database server: MySQL 8.4.11
- Database: `rikms_phase7c_manual_test`
- Database container: `rikms-phase7c-manual-mysql`
- Database container ID: `7cc135be511b1a8d90a0db0f9d6a786b9ec7370bdb4cbd3849a16226be00b8db`
- Database listener: `127.0.0.1:33118`
- Disposable database volume: `9b311f9990dddf9264aa070b35e6fa36b56d26c9b1ce3a59f31c8c3459e7ac65`
- ClamAV container: `rikms-phase7c-manual-clamav`
- ClamAV container ID: `ef1bd80303f921609ee3dcc664997c0330bafda3b2c85b079a59bbe174041430`
- ClamAV listener: `127.0.0.1:33119`
- ClamAV engine observed during readiness verification: 1.5.4
- Isolated queue: `phase7c-manual`
- Isolated session driver: file
- Isolated cache driver: file
- Isolated mail driver: array

Database identity was positively checked before cleanup with `SELECT DATABASE(), CURRENT_USER(), @@hostname, @@port, @@version`. The disposable anonymous volume was attached only to the Phase 7C MySQL container and did not match the protected `rikmsv2_rikms_mysql_data` volume.

## Sanitized fixture inventory

- Three synthetic test accounts: two Agency Admins and one Super Admin
- Two synthetic agencies
- Two synthetic projects
- Four project report series
- Two synthetic reports
- Three audit records

Credentials, MFA material, session cookies, application keys, database passwords, API tokens, and temporary uploaded documents are intentionally excluded from this evidence.

## Cleanup scope

Cleanup is restricted to the disposable resources listed above and their two dedicated temporary directories. The regular `rikms-mysql` and `rikms-clamav` containers, the `rikmsv2_rikms_mysql_data` volume, official records, source code, migrations, regression tests, and existing uncommitted implementation changes are protected.
