# Appendix C - Actual Inputs Outputs and Report Evidence

Appendix C presents controlled local interface demonstrations captured on November 16, 2026, with synthetic reports. The source snapshot is commit afecd1801480a0c420fb368c8323ed51e45b010e. These demonstrations establish only the states identified below and do not establish field performance or deployed-system parity.

The actual Laravel application ran at http://127.0.0.1:8891 with separate SQLite and private file storage. Broadcasts, outbound mail, routing and AI inference were disabled for this session. Generic civilian and is_admin responder accounts were used; their setup verification state does not certify an actual identity or face-verification run.

Setup called the actual IncidentReportIngestor to persist two records: DEMO-ONLINE-20261116-001 and DEMO-LORA-20261116-001. A repeated online ingest key returned the existing row with created=false and total report count two. This limited persistence check is separate from full form submission and physical radio intake.

Current-source scope differs from older Ver27 procedures: online reporting preserves six incident categories, report-purpose verification checks face presence, and account verification retains blink checks. Local LoRa remains Road Accident. The exact evaluated pilot build is NOT VERIFIED; Chapters I–V and Appendix D are retained for a separate alignment review.

## C.1 Civilian Online Report Input

Status: OBSERVED — input interface only.

The civilian opens /reports/create and enters a clearly fictional road incident and landmark. The sequential captures show photo, GPS and description requirements without bypassing them. Only Road Accident was exercised; current source supports six online categories.

Figure C.1. Civilian Road Accident Input Interface

The actual local form displays Road Accident selection, scene-photo and device-GPS controls, and a fictional landmark. Photo and GPS remain pending; this image does not demonstrate a completed submission.

File: appendix_c/screenshots/C01a_civilian_input_overview.png. Capture: 2026-11-16T08:41:29+08:00. Route/screen: /reports/create. Role: civilian. Test ID: DEMO-DRAFT-20261116. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

Figure C.2. Required Input State Before Submission

The fictional description and landmark are visible while required inputs remain incomplete and Send Report is disabled. No civilian form acceptance, live proof, photo screening or device coordinate capture was completed.

File: appendix_c/screenshots/C01b_civilian_input_validation.png. Capture: 2026-11-16T08:40:55+08:00. Route/screen: /reports/create. Role: civilian. Test ID: DEMO-DRAFT-20261116. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

## C.2 Persisted Record and Submission Boundary

Status: OBSERVED — fixture readback; complete form submission NOT TESTED.

The ingestor created DEMO-ONLINE-20261116-001 during setup and the civilian retrieved it through the normal details interface. Required scene-photo, GPS and report-proof completion were not exercised, so this record cannot be reported as an accepted civilian form submission.

Figure C.3. Persisted Demonstration Record Readback

The civilian details interface retrieves the saved synthetic reference DEMO-ONLINE-20261116-001 and its Pending state. Setup created this record through the actual ingestor; the image is readback evidence and is not a successful end-to-end form submission receipt.

File: appendix_c/screenshots/C02_persisted_demo_readback.png. Capture: 2026-11-16T08:46:33+08:00. Route/screen: /reports/1/civilian-details. Role: civilian. Test ID: DEMO-ONLINE-20261116-001. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

## C.3 Owned History and Draft Recovery

Status: OBSERVED — displayed history controls and browser draft.

The civilian history displays its own persisted synthetic record. A separate local draft is marked unsent and can be recovered through the implemented draft interface. Filter controls were displayed; exhaustive filtering and cross-account access tests were not performed.

Figure C.4. Civilian Owned Report History and Filters

The civilian history interface displays the owned synthetic report and search, status, date and sorting controls. The record was created during isolated setup; this capture does not test every filter combination or another civilian account.

File: appendix_c/screenshots/C03a_owned_history_filters.png. Capture: 2026-11-16T08:45:45+08:00. Route/screen: /reports. Role: civilian. Test ID: DEMO-ONLINE-20261116-001. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

Figure C.5. Browser Local Draft Recovery

The actual device-draft view displays one draft marked DRAFT NOT SENT and states that a scene photo is still required. It demonstrates browser-local recovery only and does not establish server delivery or automatic radio fallback.

File: appendix_c/screenshots/C03b_actual_device_draft.png. Capture: 2026-11-16T08:43:39+08:00. Route/screen: /reports/drafts. Role: civilian. Test ID: DEMO-DRAFT-20261116. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

## C.4 Human Severity Review

Status: OBSERVED — one saved human assessment.

The operator reviewed the synthetic online description, chose Serious, entered a demonstration reason and saved without approving AI training. The same record changed from null severity and manual_only provenance to Serious and human_responder; status remained received. The coordination log preserves previous values and identifies DEMO Officer. No model suggestion existed in this manual-only test profile.

Figure C.6. Record Before Human Severity Review

The operator opens the synthetic online report with no confirmed automated assessment and a request for human review. AI inference is disabled in this controlled profile, so no original model prediction is being compared.

File: appendix_c/screenshots/C04a_before_human_review.png. Capture: 2026-11-16T08:55:51+08:00. Route/screen: /reports?review=1. Role: is_admin responder. Test ID: DEMO-ONLINE-20261116-001. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

Figure C.7. Saved Human Severity Assessment

The same synthetic online reference displays Serious and identifies the admin assessment as its current category. A read-only database check records human_responder provenance and the DEMO Officer review; the label is a demonstration decision and is excluded from training approval.

File: appendix_c/screenshots/C04b_saved_human_assessment.png. Capture: 2026-11-16T08:56:58+08:00. Route/screen: /reports?review=1. Role: is_admin responder. Test ID: DEMO-ONLINE-20261116-001. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

## C.5 Local ESP32 Portal Input

Status: ARCHIVED interface evidence; current session NOT TESTED — HARDWARE NOT AVAILABLE.

The existing researcher asset provides a confirmation-screen example for the local node path. Current FieldNode source validates Road Accident, description and landmark before using a single-use confirmation token. No accessible physical node portal or serial radio device was observed in this session; the archived screen is not a fresh firmware test.

Figure C.8. Archived Field Node Confirmation Interface

This unaltered archived image shows the previously supplied NODE_2 confirmation interface. Its capture time and flashed firmware commit are not verified, and it supplies no new radio-delivery result for the November 16 controlled session.

File: appendix_c/screenshots/C05_archived_node_confirmation.png. Capture: NOT VERIFIED; supplied in November 10 asset package. Route/screen: Archived NODE_2 local confirmation screen. Role: local node user. Test ID: Historical illustrative node input; not linked to current DEMO IDs. Commit: NOT VERIFIED for archived capture. Masks: none.

## C.6 Queue Transmission and Return States

Status: NOT TESTED — HARDWARE NOT AVAILABLE.

No newly observed source-node queued, transmitted, server-received or human-replied screen is available. Appendix A shows durable queue and gateway receipt logic as source evidence. A local draft, a send attempt, a gateway broadcast, a server receipt and an origin-node reply are separate events; none is substituted for an unobserved radio stage.

## C.7 End to End Message Trace

Status: NOT TESTED — HARDWARE NOT AVAILABLE.

No single synthetic identity was observed across source node, relay, gateway, server and return path. DEMO20261116 is a setup fixture identity rather than an over-the-air trace. Range, hops, loss, latency, battery runtime and origin receipt have no measured result in this package.

## C.8 Operator Queue and Source Provenance

Status: OBSERVED — operator retrieval of synthetic records.

The operator dashboard distinguishes online and LoRa-source records. LoRa details display NODE_2, gateway NODE_1 and message identity, while location is fictional written input and no accident GPS is certified. The original node timestamp, route and radio telemetry were not supplied by hardware.

Figure C.9. LoRa Source Record in the Operator Review Interface

The actual operator interface displays NODE_2, the synthetic LoRa reference, Unverified status and the fictional description. The record was inserted through the real ingestor during setup; no physical radio transmission or gateway intake is certified.

File: appendix_c/screenshots/C08a_lora_review_source.png. Capture: 2026-11-16T08:57:32+08:00. Route/screen: /lora-reports?review=2. Role: is_admin responder. Test ID: DEMO-LORA-20261116-001. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

Figure C.10. Synthetic Node and Gateway Identity Readback

The local record displays message ID DEMO20261116, origin NODE_2, gateway NODE_1 and website receipt time. These stored fixture fields establish readback only; they do not prove a traced radio path, GPS origin or gateway-to-node acknowledgment.

File: appendix_c/screenshots/C08b_lora_metadata_limits.png. Capture: 2026-11-16T08:58:05+08:00. Route/screen: /lora-reports?review=2. Role: is_admin responder. Test ID: DEMO-LORA-20261116-001. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

## C.9 Saved Review and Coordination Boundary

Status: OBSERVED — severity editor and saved review; response and dispatch NOT TESTED.

Figures C.6 and C.7 show the actual before-and-after human severity review. The read-only database snapshot records one incident audit and the description-only review reason with original AI suggestion null. No rescue unit was dispatched and no response, cancellation, arrival or resolved state was manufactured for evidence.

## C.10 Aggregate Dashboard Output

Status: OBSERVED — dashboard aggregate only.

The overview page summarizes exactly two synthetic records from the isolated database. Its captured counts precede the later human assessment. This is the implemented operational overview, not an exported research report; aggregate export and printed report layout were not tested.

Figure C.11. Dashboard Aggregate of Two Demonstration Records

The actual dashboard displays two unassigned active demonstration records, zero Critical/Fatal records and zero resolved today at capture time. The counts summarize the isolated fixture database before human review and are not pilot results, service-health measurements or field performance.

File: appendix_c/screenshots/C10_aggregate_demo_dashboard.png. Capture: 2026-11-16T08:49:09+08:00. Route/screen: /admin/dashboard. Role: is_admin responder. Test ID: DEMO-ONLINE-20261116-001; DEMO-LORA-20261116-001. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.

## C.11 Personal Administrative History

Status: OBSERVED where illustrated — account activity; duty and printing NOT TESTED.

The authorized personal-history route scopes activity to the signed-in admin account and provides search, date and print controls. The demonstration account activity is separate from the incident review history retained on the report. No duty duration or print-output result is claimed.

Figure C.12. Personal Administrative Activity History

The personal log interface displays DEMO Officer activity with search and date controls. Entries belong to the isolated account and support attribution of observed demonstration actions; printing and duty start/end were not exercised.

File: appendix_c/screenshots/C11_personal_admin_logs.png. Capture: 2026-11-16T09:03:48+08:00. Route/screen: /profile/admin-logs. Role: is_admin responder. Test ID: DEMO Officer synthetic account. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Masks: none.
