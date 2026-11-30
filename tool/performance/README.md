# AksyRes performance checks

## Current changes

- Civilian web/API and LoRa intake save the report before advisory text inference.
- A dedicated `database` / `ai-text` worker processes at most one advisory job at a time. Each job has three attempts, bounded backoff, a 20-second timeout and input snapshots; a late result cannot replace an officer's assessment.
- Report receipt and its queue insertion are transactional. If queue insertion fails, receipt survives and the report explicitly needs admin review. Face proof validation remains synchronous and mandatory.
- Compose starts one private `text-worker` container, recycles it periodically, and restarts it automatically. Local start/status/stop helpers also manage this worker. Run migrations before starting a local worker.
- `/admin/processing-status` is available to authenticated admins only. It returns worker heartbeat, outstanding/failed advisory-job counts and the age of the oldest pending analysis. A status request cannot invent a worker heartbeat. No report data, host details or credentials are returned.
- Inactive admin tabs poll every 15 seconds instead of five; visible tabs keep five seconds. Reverb remains unchanged. Hidden-tab alarms remain enabled, subject to browser audio permissions and background throttling. Offline/failure backoff is bounded, and returning online/visible catches up immediately.
- New oversized scene photos are resized to a 1920px longest edge when the browser can safely produce a smaller supported file. The whole frame/aspect ratio/transparency are preserved. Preview, draft, retry and upload use the same prepared file. Existing stored photos and selfie/proof files are unchanged.
- Production startup compiles Blade views alongside existing configuration caching and OPcache. Existing pagination, lazy image loading and database indexes remain in place.

## Repeatable isolated HTTP benchmark

The Windows Laragon runner accepts only a Laravel tree inside this repository and binds only loopback addresses. It creates a **new** database, isolated storage/caches, ephemeral accounts and synthetic report/face-proof fixtures under ignored `tool/runtime/performance/`. It never targets the public website or reads production account files. It stops only its own child processes when finished. Runtime files contain temporary credentials and must remain private and uncommitted.

Dependencies: Python standard library, the Laragon PHP 8.3 CLI/CGI with GD and SQLite, Nginx, Composer dependencies and a completed Vite build in the selected application tree. Default executable paths can be overridden with `--php` and `--nginx`.

From `C:\laragon\www\TomasOppusRescue-main`:

```powershell
python tool/performance/http_benchmark.py --app web_system --label updated --seconds 30
```

For a baseline, use an isolated worktree of the desired committed revision inside `tool/runtime/`, install its dependencies, and build/copy its public assets. Then pass that worktree's `web_system` path with `--label baseline`. The 2026-11-30 baseline used commit `1a6f666602e3d39763378ba3037057dd63ae3b8e`.

The workload uses 5 independent admin sessions and 50 civilian sessions, 600 synthetic stored reports, four PHP CGI workers, cached configuration/Blade and SQLite WAL. After login setup, each civilian alternates form/history reads with a one-second pause; each admin is configured to cycle report lists/feed/dashboard with a two-second pause. Responses are fully read. The 30-second scheduling window allows in-flight responses to finish afterward. The recorded runs reached report lists/feed but did not reach the dashboard; dashboard access is checked separately as a smoke test. Five additional guarded synthetic photo-report submissions run sequentially after the read workload, followed by a real database queue drain on the updated version. The inference endpoint is a **500ms timing stub**, not the production model. Face proofs are synthetic preverified workflow fixtures; this is not a camera/security benchmark.

## Recorded local results — 2026-11-30

| Measurement | Baseline | Updated |
| --- | ---: | ---: |
| Concurrent synthetic sessions | 55 | 55 |
| Read-workload requests / failures | 177 / 0 | 178 / 0 |
| Read-workload p95 | 14.22s | 13.66s |
| Five photo-report submissions / failures | 5 / 0 | 5 / 0 |
| Submission median, with 500ms AI stub | 1.107s | 0.490s |
| Submission p95 | 1.234s | 0.606s |
| Inference calls before receipt returned | 5 | 0 |
| Outstanding advisory jobs before / after drain | 0 / 0 | 5 / 0 |
| Completed synthetic analyses | 5 | 5 |

The supported conclusion is that receipt no longer waits on advisory inference, and all five queued analyses completed. The read workload still has high latency in this four-worker Windows fixture; **it does not establish that 55 active users are fast on KVM 2**. The small read-time difference is not treated as a demonstrated throughput improvement. JavaScript cadence/compression improvements are separately covered by browser-API fixture tests; this HTTP runner does not execute JavaScript or render a phone UI.

Sanitized raw measurements are in `results/20261130-baseline.json` and `results/20261130-updated.json`. No maximum user count, real model/face throughput, VPS CPU/RAM utilization, real mobile upload timing or physical LoRa range is established here. A production-like Linux/MariaDB staging test on the actual VPS, including resource monitoring and real model traffic, is required before making that capacity claim. Do not run an unbounded stress test against the live emergency service.

## Deployment verification

After the Git deployment, verify the public login, an authenticated report route, the new frontend asset, and authenticated `/admin/processing-status`. The latter must show a recent real worker heartbeat when advisory AI is enabled. A `queued` count includes reserved/running jobs; a `healthy` heartbeat alone does not prove every old pending report was analyzed. Restart existing local workers after code updates so their loaded PHP classes match the latest code.

No hardware firmware, active model, dataset labels or training checkpoint changes are needed for this update.
