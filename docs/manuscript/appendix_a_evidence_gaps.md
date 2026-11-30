# Appendix A Evidence Gaps

Inspection 2026-11-16T08:55:04+08:00; commit afecd1801480a0c420fb368c8323ed51e45b010e.

NOT VERIFIED: exact release/commit used by each pilot evaluator; flashed firmware build; active production database engine/connection.

NOT TESTED: destructive deletion/media cleanup, physical radio forwarding, origin receipt, independent AI accuracy, battery/range or dispatch outcomes.

Current-source mismatch: Ver27 contains road-only and report-blink procedures from November 10. Current online code preserves six selected categories; report verification uses face presence while account verification retains blink checks. Category-expert activation remains experimental. Local LoRa remains Road Accident.

Dedicated description review uses lockForUpdate; ordinary updateCoordination has no explicit stale-version or row-lock protection.

IncidentReport has no SoftDeletes trait. Row deletion and media cleanup do not erase audit snapshots, hashed LoRa receipt tombstones or backups.

No secret values were copied or redacted. Published environment-variable names and public defaults are source configuration.

Outputs: 3 documentation files; 21 excerpts from 10 distinct source files.
