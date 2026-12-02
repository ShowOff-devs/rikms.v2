# Agency API limits and safe image uploads

## Rate limits

Each value is a maximum per minute unless specified otherwise. All requests to a protected operation consume its bucket, including failed validation. User and resource buckets are scoped to the authenticated agency. Change the environment values on every web instance and rebuild Laravel's configuration cache together.

| Operation | User | Agency | Resource | Environment prefix |
| --- | ---: | ---: | ---: | --- |
| Main PDF and highlight files | 12 | 40 | 15 per research | `AGENCY_DOCUMENT_UPLOAD_` |
| Agency logo and profile photo | 6 | 20 | — | `AGENCY_IMAGE_UPLOAD_` |
| Agency analytics reads, including project reports | 60 | 180 | — | `AGENCY_ANALYTICS_` |
| Agency analytics exports, including PDF | 6 | 24 | — | `AGENCY_EXPORT_` |
| Approve and deny access requests | 20 | 60 | 8 per request | `AGENCY_ACCESS_DECISION_` |
| Trigger AI processing | 3 | 10 | 6 per research per hour | `AI_PROCESSING_TRIGGER_PER_` |

For the first five rows, append `USER_PER_MINUTE` or `AGENCY_PER_MINUTE` to the prefix. The document and decision limits also use `AGENCY_DOCUMENT_UPLOAD_RESEARCH_PER_MINUTE` and `AGENCY_ACCESS_DECISION_REQUEST_PER_MINUTE`. The AI settings retain their original names and behavior.

Use a shared `CACHE_STORE=database` with the existing cache tables or `CACHE_STORE=redis` with a shared Redis instance. All hosts serving the same application must share the cache prefix and store. Database-backed throttling adds SQL counter operations to API requests. Redis keeps those operations off MySQL for higher-volume analytics traffic. A local or fallback array cache cannot enforce a deployment-wide rate limit.

## Concurrent uploads

The document and image routes share `AGENCY_UPLOAD_IN_FLIGHT_GLOBAL=8` and `AGENCY_UPLOAD_IN_FLIGHT_PER_AGENCY=2`. A busy request receives HTTP `429` with `Retry-After` in seconds, controlled by `AGENCY_UPLOAD_IN_FLIGHT_RETRY_AFTER=10`. A failed or lost admission session returns `503`. Duplicate file checks, database row locks, version conflicts, and quotas still apply.

Admission uses MySQL session locks on the application's primary write connection. All web instances must use the same writer and cache prefix, with nonpersistent, session-pinned PDO connections. Do not use transaction pooling or distribute these calls across independent writers. The permit has no expiring lease. Laravel releases it when the request completes and MySQL releases it when the session ends. Publication and commit check ownership on the original session, so a reconnect cannot turn a stale upload into an active file. Use row-based replication and a server-enforced PHP-FPM request lifetime. Configure the database and any connection proxy to keep these sessions available for the full request budget. [MySQL locking functions](https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html)

## Image processing

- JPEG, PNG, and single-frame WebP inputs are accepted. Default limits are `AGENCY_IMAGE_MAX_KIB=2048`, `AGENCY_IMAGE_MAX_DIMENSION=2048`, and `AGENCY_IMAGE_MAX_PIXELS=3000000`. Code ceilings are 8192 KiB, 4096 pixels per side, and 4 million pixels.
- Install PHP GD with JPEG, PNG, and WebP support. Confirm these capabilities in the PHP serving Herd or PHP-FPM. Size the PHP worker memory budget for decoder buffers, Laravel, and simultaneous uploads. Measure peak usage before raising limits.
- Configure active ClamAV in Herd as well as deployed environments. Set `MALWARE_SCANNER=clamav`, a private `CLAMAV_HOST` and `CLAMAV_PORT`, and a scan timeout and `CLAMAV_STREAM_MAX_LENGTH_MB` consistent with clamd. Keep signatures current and size clamd stream capacity to the admitted upload count.
- Keep `UPLOAD_QUARANTINE_DISK` and `UPLOAD_SCAN_TEMP_DIRECTORY` outside served roots and aliases. Block public access to any S3 quarantine bucket. The public disk exposes normalized PNGs with the PNG MIME type. Keep `X-Content-Type-Options: nosniff` on the static image location, and forbid script execution there.
- Monitor `413` body rejections, `415` unsupported formats, `422` image or malware rejection, `429` saturation, `503` scanner and admission failures, cleanup warnings, and scan latency. Investigate abandoned quarantine files after crashes using the existing read-only storage reconciliation first.

## Request bodies at the edge

Laravel admission starts after the server receives the request body. Configure Nginx `client_max_body_size` or Apache `LimitRequestBody` with multipart overhead included. Use a smaller body cap for the two image routes and retain the supported PDF limit for research uploads. Add edge connection limits and body-read timeouts appropriate to the proxy. Align PHP `upload_max_filesize` with the largest allowed file and keep `post_max_size` higher to cover multipart overhead. Check PHP's temporary upload volume, worker memory, and request termination settings independently. [Nginx request body limits](https://nginx.org/en/docs/http/ngx_http_core_module.html#client_max_body_size) · [Apache request body limits](https://httpd.apache.org/docs/2.4/en/mod/core.html#limitrequestbody) · [PHP file upload settings](https://www.php.net/manual/en/ini.core.php#ini.upload-max-filesize)
