# Appendix A - Relevant Source Code

Inspected 2026-11-16T08:55:04+08:00. Repository: C:\laragon\www\TomasOppusRescue-main. Commit: afecd1801480a0c420fb368c8323ed51e45b010e. Working tree was clean at initial inspection; requested documentation is now untracked under docs/manuscript.

Component versions: Laravel v13.2.0, Reverb v1.9.0, Vite 8.0.3, Tailwind CSS 4.2.2, Leaflet 1.9.4, PHP runtime 8.3.30.

This snapshot postdates the earlier 59610b178d452b4c5cddb4f8376a23396c67ca7a excerpt package. The exact evaluated pilot commit has not been matched.

Excerpts preserve exact contiguous source lines and syntax. Their surrounding context and limits are explained individually. No source code or runtime secrets were changed or published.

## A.1 Database Connection

Laravel supports separate MySQL and MariaDB connection profiles driven by environment-variable names. Public source defaults do not establish the active deployment database.

### MySQL connection profile

Purpose: MySQL connection profile

Source: web_system/config/database.php:47-65; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],
```

Behavior shown: Environment names and public defaults configure the connection.

Evidence limitation: No runtime .env values, credentials or database-reachability result are published.

### MariaDB connection profile

Purpose: MariaDB connection profile

Source: web_system/config/database.php:67-85; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                (PHP_VERSION_ID >= 80500 ? Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],
```

Behavior shown: MariaDB has its own supported driver profile.

Evidence limitation: Source support does not prove the active deployment engine.

## A.2 Add

Civilian input passes account, category, location, media and proof checks. The actual current category is retained rather than forcibly overwritten with Road Accident.

### Account gate and initial field validation

Purpose: Account gate and initial field validation

Source: web_system/app/Http/Controllers/Web/IncidentReportController.php:180-226; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
    public function store(Request $request, IncidentReportIngestor $ingestor): RedirectResponse|JsonResponse
    {
        $isCivilian = $request->user()?->isCivilian() ?? false;

        if ($redirect = $this->redirectUnverifiedCivilian($request->user())) {
            return $redirect;
        }

        $validator = Validator::make($request->all(), [
            'description' => ['required', 'string', 'max:1000'],
            'submission_id' => [$isCivilian ? 'required' : 'nullable', 'uuid'],
            'liveness_proof' => [$isCivilian ? 'required' : 'nullable', 'string', 'size:64'],
            'location_text' => ['required', 'string', 'max:180'],
            'latitude' => [Rule::requiredIf($isCivilian), 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => [Rule::requiredIf($isCivilian), 'nullable', 'numeric', 'between:-180,180'],
            'incident_type' => ['bail', $isCivilian ? 'required' : 'nullable', 'string', 'max:80',
                function ($attribute, $value, $fail) use ($isCivilian): void {
                    if ($isCivilian && IncidentCategory::normalize($value) === null) {
                        $fail('Choose a supported incident type.');
                    }
                }],
            'severity' => ['nullable', 'string', 'max:20'],
            'transmission_type' => ['nullable', 'in:auto,online,lora'],
            'evidence' => ['nullable', 'file', 'max:20480', 'mimes:jpg,jpeg,png,webp,mp4,mov,avi,3gp'],
            'evidence_photo_capture' => ['nullable', 'file', 'max:20480', 'mimes:jpg,jpeg,png,webp'],
            'evidence_video_capture' => ['nullable', 'file', 'max:20480', 'mimes:mp4,mov,avi,3gp'],
            'selfie' => [
                $isCivilian ? 'required_without:selfie_capture' : 'nullable',
                'file',
                'max:10240',
                'mimes:jpg,jpeg,png,webp',
            ],
            'selfie_capture' => [
                $isCivilian ? 'required_without:selfie' : 'nullable',
                'file',
                'max:10240',
                'mimes:jpg,jpeg,png,webp',
            ],
        ], [
            'location_text.required' => 'Enter the barangay, road, or nearby landmark so rescuers can find the incident. GPS is also required.',
            'liveness_proof.required' => 'Complete the face check before sending.',
            'latitude.required' => 'Enable device location, allow browser location access, and lock GPS before sending the emergency report.',
            'longitude.required' => 'Enable device location, allow browser location access, and lock GPS before sending the emergency report.',
            'description.required' => 'Describe the emergency before sending. The AI severity review uses this text as its main basis.',
            'selfie.required_without' => 'Capture or attach a verification selfie before sending the report.',
            'selfie_capture.required_without' => 'Capture or attach a verification selfie before sending the report.',
        ]);
```

Behavior shown: Unverified civilians are redirected; UUID, proof, coordinates and selected category are validated.

Evidence limitation: Media-specific and proof checks continue elsewhere; this fragment is not the whole security policy.

### Required scene photo

Purpose: Required scene photo

Source: web_system/app/Http/Controllers/Web/IncidentReportController.php:228-246; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
        $validator->after(function ($validator) use ($request, $isCivilian): void {
            if (! $isCivilian) {
                return;
            }

            $photoUpload = $request->file('evidence_photo_capture');
            $fallbackEvidence = $request->file('evidence');
            $videoUpload = $request->file('evidence_video_capture');
            $hasImageEvidence = $photoUpload !== null
                || ($fallbackEvidence !== null && Str::startsWith((string) $fallbackEvidence->getMimeType(), 'image/'));

            if (! $hasImageEvidence) {
                $validator->errors()->add('evidence', 'Capture or attach a scene photo before sending the emergency report.');
            }

            if ($videoUpload !== null && $photoUpload === null && ! $hasImageEvidence) {
                $validator->errors()->add('evidence_video_capture', 'A video alone is not enough. Capture a scene photo before sending the report.');
            }
        });
```

Behavior shown: Civilian input requires image evidence; a video alone is insufficient.

Evidence limitation: This callback does not establish successful image screening or live verification.

## A.3 Save

Saved fields retain initial state, source identity, private-file references and advisory provenance. Civilian persistence is linked to proof consumption, and repeated ingest identities retain the existing report.

### Saved attributes and initial state

Purpose: Saved attributes and initial state

Source: web_system/app/Http/Controllers/Web/IncidentReportController.php:327-364; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
            $attributes = [
                'report_code' => 'INC-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'reported_by' => Auth::id(),
                'reporter_name' => Auth::user()?->name ?? 'Web Operator',
                'reporter_contact' => Auth::user()?->responderProfile?->phone,
                'incident_type' => $incidentType,
                'severity' => $severity,
                'status' => 'received',
                'channel' => $channel,
                'transmission_type' => $transmissionType,
                'location_text' => $validated['location_text'],
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'description' => $descriptionForStorage,
                'reported_fatality_flag' => (bool) ($analysis['reported_fatality_flag'] ?? false),
                'ai_summary' => $analysis['summary'],
                'ai_confidence' => $analysis['confidence'],
                'ai_source' => $analysis['source'],
                'ai_status' => $analysis['status'],
                'ai_model_name' => $analysis['model_name'],
                'ai_model_version' => $analysis['model_version'],
                'ai_review_required' => $analysis['review_required'],
                'ai_probabilities' => $analysis['probabilities'],
                'ai_processed_at' => $analysis['source'] === 'manual_only' ? null : now(),
                'ai_error_message' => null,
                'photo_relevance_label' => $analysis['photo_relevance_label'] ?? null,
                'photo_relevance_confidence' => $analysis['photo_relevance_confidence'] ?? null,
                'photo_relevance_probabilities' => $analysis['photo_relevance_probabilities'] ?? null,
                'photo_relevance_overridden' => $analysis['photo_relevance_overridden'] ?? false,
                'evidence_type' => $evidenceType,
                'evidence_path' => $evidencePath,
                'evidence_original_name' => $evidenceOriginalName,
                'reporter_selfie_path' => $selfiePath,
                'reporter_selfie_original_name' => $selfieOriginalName,
                'reporter_selfie_captured_at' => $selfiePath ? now() : null,
                'transmitted_at' => now(),
                'status_updated_at' => now(),
            ];
```

Behavior shown: The received record retains category, source, location, description, AI provenance and private media metadata.

Evidence limitation: Earlier validated values do not certify incident truth or coordinate accuracy.

### Proof-linked persistence and duplicate cleanup

Purpose: Proof-linked persistence and duplicate cleanup

Source: web_system/app/Http/Controllers/Web/IncidentReportController.php:365-384; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
            $persist = fn (): array => $ingestor->persist($ingestKey, $attributes);
            $result = $isCivilian
                ? app(FaceLivenessProof::class)->storeReport($request->user(), $validated['liveness_proof'], $selfieUpload, $validated['submission_id'], $persist)
                : $persist();
        } catch (\Throwable $exception) {
            Storage::delete(array_filter([$evidencePath, $selfiePath]));
            throw $exception;
        }
        $report = $result['report'];

        if (! $result['created']) {
            Storage::delete(array_filter([$evidencePath, $selfiePath]));

            return $this->submissionResponse($request, $report, true);
        }

        IncidentFeedBroadcaster::dispatch($report, 'created');

        return $this->submissionResponse($request, $report);
    }
```

Behavior shown: Civilian storeReport coordinates persistence and proof consumption; duplicate uploads are removed and the existing receipt is returned.

Evidence limitation: A receiver-feed broadcast is not evidence of officer acknowledgment or dispatch.

### Identity-based persistence method

Purpose: Identity-based persistence method

Source: web_system/app/Support/IncidentReportIngestor.php:77-95; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
    public function persist(?string $ingestKey, array $attributes): array
    {
        if ($ingestKey === null) {
            return [
                'report' => IncidentReport::query()->create($attributes),
                'created' => true,
            ];
        }

        $report = IncidentReport::query()->firstOrCreate(
            ['ingest_key' => $ingestKey],
            $attributes,
        );

        return [
            'report' => $report,
            'created' => $report->wasRecentlyCreated,
        ];
    }
```

Behavior shown: firstOrCreate retains an existing ingest key and exposes wasRecentlyCreated.

Evidence limitation: An absent key creates a new row; uniqueness and caller-specific key construction are separate safeguards.

## A.4 Edit and Update

Authorized is_admin accounts review severity and coordinate the shared report pool. Dedicated description review locks the record and records human provenance; ordinary coordination has a separate concurrency limitation.

### Severity authorization validation and row lock

Purpose: Severity authorization validation and row lock

Source: web_system/app/Http/Controllers/Web/IncidentSeverityReviewController.php:17-39; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
    public function __invoke(Request $request, IncidentReport $incidentReport): RedirectResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $validated = $request->validate([
            'severity_review_label' => ['required', Rule::in(['minor', 'serious', 'critical', 'needs_review'])],
            'severity_review_notes' => ['required', 'string', 'max:1000'],
            'severity_public_note' => ['nullable', 'string', 'max:500'],
            'approve_ai_training' => ['sometimes', 'boolean'],
            'training_language' => [Rule::requiredIf($request->boolean('approve_ai_training')), 'nullable', Rule::in(['en', 'tl', 'ceb', 'mixed'])],
            'training_description_sha256' => [Rule::requiredIf($request->boolean('approve_ai_training')), 'nullable', 'string', 'size:64'],
            'training_incident_type' => [Rule::requiredIf($request->boolean('approve_ai_training')), 'nullable', 'string', 'max:80'],
        ], [
            'severity_review_label.required' => 'Choose a severity or Needs review after reading the description.',
            'severity_review_notes.required' => 'Explain what in the description supports your review, or what information is missing.',
        ]);

        $report = DB::transaction(function () use ($request, $incidentReport, $validated): IncidentReport {
            $report = IncidentReport::query()->lockForUpdate()->findOrFail($incidentReport->id);
            if ($request->boolean('approve_ai_training')) {
                abort_if(! hash_equals(hash('sha256', (string) $report->description), $validated['training_description_sha256'])
                    || (string) $report->incident_type !== $validated['training_incident_type'],
                    409, 'The description or category changed. Refresh and review the current report before approving training.');
```

Behavior shown: is_admin and a review reason are required; training approval checks current text/category and the transaction locks the row.

Evidence limitation: Feedback approval does not itself train or release a model.

### Human decision persistence

Purpose: Human decision persistence

Source: web_system/app/Http/Controllers/Web/IncidentSeverityReviewController.php:77-104; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
            app(AiTrainingFeedbackRecorder::class)->record(
                $report, $request->user(), $log[array_key_last($log)],
                $request->boolean('approve_ai_training'), $validated['training_language'] ?? null,
            );

            $report->update([
                'severity' => $severity,
                'ai_source' => 'human_responder',
                'ai_status' => $needsReview ? 'needs_review' : 'complete',
                'ai_review_required' => $needsReview,
                'ai_summary' => $needsReview
                    ? 'An admin reviewed the description but could not assign a supported severity. More information is required.'
                    : 'An admin reviewed the submitted description and assigned severity: '.$severity.'.',
                'ai_confidence' => null,
                'ai_probabilities' => null,
                'ai_model_name' => null,
                'ai_model_version' => null,
                'ai_processed_at' => null,
                'ai_error_message' => null,
                'coordination_log' => $log,
            ]);

            return $report;
        });

        IncidentFeedBroadcaster::dispatch($report, 'severity_reviewed');

        return back()->with('status', 'Description severity review saved.')->with('ai_review_report_id', $report->id);
```

Behavior shown: Human source, severity or Needs review, and coordination history are saved.

Evidence limitation: Preceding history construction retains advisory provenance; a human decision does not validate AI accuracy.

### Coordination input validation

Purpose: Coordination input validation

Source: web_system/app/Http/Controllers/Web/IncidentReportController.php:547-570; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
    public function updateCoordination(Request $request, IncidentReport $incidentReport): RedirectResponse
    {
        abort_if($request->user()?->isCivilian(), 403);

        $requestedAssignedResponderId = blank($request->input('assigned_responder_id'))
            ? null
            : (int) $request->input('assigned_responder_id');
        $requestedStatus = (string) $request->input('status', $incidentReport->status);
        $previewStatus = $this->normalizeQueueStatus($requestedStatus, $requestedAssignedResponderId);
        $requiresDecisionMessage = in_array($previewStatus, ['responding', 'rejected'], true)
            && $previewStatus !== $incidentReport->status;

        $validated = $request->validate([
            'assigned_responder_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_admin', true)],
            'status' => ['required', 'in:received,acknowledged,dispatched,responding,resolved,rejected,open,done,reject'],
            'reviewed_severity' => ['nullable', Rule::prohibitedIf(
                ! in_array($incidentReport->ai_source, ['manual_only', 'human_responder'], true)
                    && ! str_starts_with((string) $incidentReport->ai_source, 'text_')
            ), Rule::in(['Minor', 'Serious', 'Critical', 'Fatal'])],
            'response_notes' => [$requiresDecisionMessage ? 'required' : 'nullable', 'string', 'max:1000'],
            'severity_public_note' => ['nullable', 'string', 'max:500'],
        ], [
            'response_notes.required' => 'Add a message before responding to or cancelling this incident report.',
        ]);
```

Behavior shown: Assignment requires an is_admin account; permitted status and required response notes are validated.

Evidence limitation: The route middleware supplies the receiver gate. Ordinary coordination has no explicit stale-version comparison or row lock.

## A.5 Delete

IncidentReport does not use SoftDeletes. The controller deletes the report row and requests media cleanup. Independent audit records and a hashed LoRa identity tombstone can remain.

### Report deletion and associated media cleanup

Purpose: Report deletion and associated media cleanup

Source: web_system/app/Http/Controllers/Web/IncidentReportController.php:711-732; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
    public function destroy(Request $request, IncidentReport $incidentReport): RedirectResponse
    {
        $this->ensureReportAccess($request->user(), $incidentReport);

        $paths = array_filter([
            $incidentReport->evidence_path,
            $incidentReport->reporter_selfie_path,
        ]);

        DB::transaction(fn () => $incidentReport->delete());
        Storage::delete($paths);

        $redirectRoute = match ($request->input('return_to')) {
            'monitoring' => 'monitoring',
            'lora-reports' => 'lora-reports.index',
            default => 'reports.index',
        };

        return redirect()
            ->route($redirectRoute)
            ->with('status', 'Report deleted successfully.');
    }
```

Behavior shown: Access is checked, deletion commits, and the associated evidence/selfie paths are passed to Storage::delete.

Evidence limitation: Media cleanup follows the database transaction and is not atomic with it. No operational record was deleted for evidence.

### Deletion observer and audit

Purpose: Deletion observer and audit

Source: web_system/app/Observers/IncidentReportObserver.php:33-43; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php

    public function deleting(IncidentReport $report): void
    {
        app(IncidentReportIngestor::class)->rememberLoraDeletion($report);
        app(AiTrainingFeedbackRecorder::class)->supersede($report);
        if ($actor = Auth::user()) {
            if ($actor->is_admin) {
                app(IncidentReportAuditRecorder::class)->deleted($report, $actor);
            }
        }
    }
```

Behavior shown: The observer remembers LoRa deletion, supersedes feedback and records an admin-attributed audit.

Evidence limitation: Retained derived records and backups are outside a complete-erasure guarantee.

### LoRa deletion tombstone

Purpose: LoRa deletion tombstone

Source: web_system/app/Support/IncidentReportIngestor.php:45-62; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
    public function rememberLoraDeletion(IncidentReport $report): void
    {
        if (strtolower(trim((string) $report->transmission_type)) !== 'lora') {
            return;
        }

        $ingestKey = filled($report->lora_sender_id) && filled($report->lora_sequence)
            ? $this->loraKey($report->lora_sender_id, $report->lora_sequence)
            : $report->ingest_key;
        if (! is_string($ingestKey) || preg_match('/^lora:[a-f0-9]{64}$/D', $ingestKey) !== 1) {
            return;
        }

        $this->withLoraReceipt($ingestKey, function () use ($ingestKey): void {
            DB::table('lora_report_receipts')->where('ingest_key', $ingestKey)
                ->whereNull('deleted_at')->update(['deleted_at' => now()]);
        });
    }
```

Behavior shown: A normalized hashed ingest identity is marked deleted in lora_report_receipts.

Evidence limitation: This prevents late retries from recreating an incident; the marker is not report text.

## A.6 Supporting LoRa and AI Evidence

ESP32 firmware, gateway upload and text inference are distinct components. Local LoRa remains Road Accident; current online code and category-specific advisory support additional categories. Source inspection does not establish physical delivery or independent AI accuracy.

### Local report validation and confirmation

Purpose: Local report validation and confirmation

Source: Arduino/Arduino/FieldNode/FieldNode.ino:1091-1116; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```cpp
  if (!radioInitialized) {
    localServer.send(503, "text/plain", "LoRa radio unavailable. Check hardware and restart this node before reporting."); return;
  }
  String message = localServer.arg("message"), landmark = localServer.arg("landmark");
  String type = localServer.arg("type"), createdAt = localServer.arg("created_at");
  message.trim(); landmark.trim(); createdAt.trim();
  if (!meshSecurityReady || localServer.arg("confirmed") != "1" || type != "ROAD_ACCIDENT" ||
      !message.length() || message.length() > 70 || !landmark.length() || landmark.length() > 32 ||
      message.indexOf('|') >= 0 || landmark.indexOf('|') >= 0 || message.indexOf('\n') >= 0 ||
      landmark.indexOf('\n') >= 0 || message.indexOf('\r') >= 0 || landmark.indexOf('\r') >= 0 ||
      message.indexOf('\t') >= 0 || landmark.indexOf('\t') >= 0 || createdAt.length() != 10) {
    localServer.send(400, "text/plain", "Confirm a Road Accident report with description and actual location/landmark. Limits: 70 and 32 UTF-8 bytes."); return;
  }
  for (size_t i = 0; i < createdAt.length(); ++i) if (!isDigit(createdAt[i])) {
    localServer.send(400, "text/plain", "Invalid report time."); return;
  }
  if (!meshReportFits(message, landmark, measuredBatteryVoltage())) {
    localServer.send(400, "text/plain", "Shorten the description or landmark so the complete report fits the radio route."); return;
  }
  const uint32_t clientAddress = (uint32_t)localServer.client().remoteIP();
  if (localOutbox.full()) {
    reportRecordBlocked(); localServer.send(503, "text/plain", "Local report storage is full. Saved reports are kept. Contact the emergency team or use another available node."); return;
  }
  if (!reportConsumeConfirmation(clientAddress, reportConfirmationBody(message, landmark, type, createdAt), localServer.arg("confirmation"))) {
    localServer.send(400, "text/plain", "Confirmation expired, already used, or report details changed. Review the report again."); return;
  }
```

Behavior shown: The handler enforces radio/security readiness, Road Accident limits and single-use confirmation.

Evidence limitation: Description/landmark limits count UTF-8 bytes. No physical local submission was observed from this source extract.

### Source message identity and durable queue

Purpose: Source message identity and durable queue

Source: Arduino/Arduino/FieldNode/FieldNode.ino:1117-1144; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```cpp
  if (prefs.getUInt("seq", 0) == UINT32_MAX) {
    localServer.send(503, "text/plain", "Report ID capacity reached. Contact the emergency team."); return;
  }
  uint32_t sequence = prefs.getUInt("seq", 0) + 1;
  if (prefs.putUInt("seq", sequence) != 4) {
    localServer.send(503, "text/plain", "Could not save the report ID. Report was not submitted."); return;
  }

  const String msgId = NODE_ID + "-" + String(sequence);
  String packet = "SOS|" + msgId + "|" + NODE_ID + "|" + createdAt + "|R|" + message +
    "|" + measuredBatteryVoltage() + "|0|12|" + NODE_ID + "|" + landmark;
  packet = meshSignOrigin(packet, false, NODE_NUMBER);
  if (!localOutbox.add(prefs, packet)) {
    localServer.send(503, "text/plain", "Could not save this report. Existing reports were kept. Try again or contact the emergency team."); return;
  }
  latestMsgId = msgId; latestCreatedAt = createdAt;
  latestAckMessage = ""; latestAckAt = "";
  latestStatus = serverRouteAvailable() ? "READY TO SEND" : "QUEUED - WAITING FOR ROUTE";
  pendingPacket = packet; pendingMsgId = msgId; serverReceiptMsgId = "";
  prefs.remove("receipt_msg"); savePendingState();

  if (serverRouteAvailable()) {
    trySendPending();
    localServer.send(200, "text/plain", "Report saved. Radio delivery is pending; this node will retry automatically. Wait for the server receipt in Latest report.");
  } else {
    localServer.send(200, "text/plain", "No confirmed server route. Report saved on this node and will auto-send when a route becomes available.");
  }
}
```

Behavior shown: Sequence persistence produces a node/message identity; a signed SOS enters the durable outbox before sending.

Evidence limitation: Queue insertion and a send attempt do not establish server receipt or human response.

### Gateway HTTP upload and server receipt frame

Purpose: Gateway HTTP upload and server receipt frame

Source: Arduino/Arduino/GatewayNode1/GatewayNode1.ino:906-939; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```cpp
  if (msgId.length() == 0 || senderId.length() == 0 || message.length() == 0) {
    Serial.println("[SOS] Rejected malformed SOS packet.");
    return false;
  }

  String body = "{";
  body += "\"sender_id\":\"" + jsonEscape(senderId) + "\",";
  body += "\"sequence\":\"" + jsonEscape(msgId) + "\",";
  body += "\"gateway_id\":\"NODE_1\",";
  body += "\"created_at\":\"" + jsonEscape(createdAt) + "\",";
  body += "\"incident_type\":\"" + jsonEscape(normalizedType(type)) + "\",";
  body += "\"description\":\"" + jsonEscape(message) + "\",";
  body += "\"incident_landmark\":\"" + jsonEscape(getField(packet, 10)) + "\",";
  body += "\"radio_auth\":\"hmac-sha256-v2\",";
  body += "\"battery\":\"" + jsonEscape(battery.length() ? battery : "NA") + "\",";
  body += "\"hop\":" + String(hop.toInt()) + ",";
  body += "\"ttl\":" + String(ttl.toInt()) + ",";
  body += "\"route\":\"" + jsonEscape(route) + "\",";
  body += "\"rssi\":" + String(rssi);
  body += ",\"snr\":" + String(snr, 2);
  body += "}";

  String response;
  bool accepted = requestApi("POST", "/alerts", body, response);
  if (accepted) {
    if (!meshAcceptSos(packet, true)) return false;
    lastForwardedMessage = msgId + " from " + senderId;
    Serial.println("[SOS] Laravel accepted " + lastForwardedMessage);
    const String receipt = "ACK|" + msgId + "|" + senderId + "|NODE_1|RECEIVED|" +
      utcTimestamp() + "|12|NODE_1|Report received by server.|SERVER";
    sendLoRaPacket(meshSignOrigin(receipt, true, meshNodeNumber(senderId)));
  }
  return accepted;
}
```

Behavior shown: NODE_1 uploads source identity text landmark and telemetry; successful server acceptance precedes the signed SERVER receipt.

Evidence limitation: Gateway transmission does not prove the source node received the return frame.

### Backend source identity and deletion guard

Purpose: Backend source identity and deletion guard

Source: web_system/app/Http/Controllers/Api/LoRaAlertIngestController.php:69-98; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```php
        $senderId = strtoupper(trim((string) $validated['sender_id']));
        $sequence = trim((string) $validated['sequence']);
        $reporterName = trim((string) ($validated['reporter_name'] ?? ''));
        $gatewayId = strtoupper(trim((string) ($validated['gateway_id'] ?? 'NODE_1')));
        abort_unless(
            preg_match('/^NODE_([1-9]|10)$/', $senderId) === 1 && isset(config('lora_nodes')[$senderId]),
            422,
            'Unknown registered LoRa node.'
        );
        $node = app(LoraNodeRegistry::class)->all()[$senderId] ?? [];
        $reporterName = $reporterName !== '' ? $reporterName : (string) ($node['node_name'] ?? $senderId);

        $ingestKey = $ingestor->loraKey($senderId, $sequence);

        $result = $ingestor->withLoraReceipt($ingestKey, function (bool $deleted) use ($ingestor, $validated, $node, $senderId, $sequence, $reporterName, $gatewayId, $ingestKey): array {
            if ($deleted) {
                $this->recordNodeSeen($senderId, $gatewayId, $validated, 'SOS');

                // A transport receipt is not an admin review or radio response.
                // Do not resurrect the deleted incident, alarm, or AI job.
                return ['response' => response()->json([
                    'message' => 'LoRa alert was previously deleted by an administrator.',
                    'duplicate' => true,
                    'deleted' => true,
                    'data' => null,
                ])];
            }

            return $this->ingestAlert($ingestor, $validated, $node, $senderId, $sequence, $reporterName, $gatewayId, $ingestKey);
        });
```

Behavior shown: Registered node/message identity enters withLoraReceipt for duplicate/deletion handling.

Evidence limitation: Gateway authorization occurs earlier. A direct HTTP request is not a radio trial.

### Character TF-IDF and Logistic Regression

Purpose: Character TF-IDF and Logistic Regression

Source: ai_service/src/ai_service/text_training.py:457-477; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```python
def run_baseline(args: argparse.Namespace) -> dict:
    rows = select_rows(load_dataset(args.data), args.allow_draft)
    splits = experiment_splits(rows, args)
    from sklearn.feature_extraction.text import TfidfVectorizer
    from sklearn.linear_model import LogisticRegression

    output = _prepare_output(args.output)
    vectorizer = TfidfVectorizer(analyzer="char_wb", ngram_range=(3, 5), sublinear_tf=True, max_features=20000)
    features = vectorizer.fit_transform([model_input(row["text"], row.get("incident_type")) for row in splits["train"]])
    regularization_c = getattr(args, "regularization_c", 1.0)
    if not math.isfinite(regularization_c) or regularization_c <= 0:
        raise ValueError("Regularization C must be finite and positive")
    classifier = LogisticRegression(C=regularization_c, max_iter=1000, class_weight="balanced", random_state=args.seed)
    classifier.fit(features, [LABELS.index(row["label"]) for row in splits["train"]])
    payload = {"schema_version": 1, "labels": list(LABELS), "vocabulary": {key: int(value) for key, value in vectorizer.vocabulary_.items()},
               "idf": vectorizer.idf_.tolist(), "coefficients": classifier.coef_.tolist(), "intercept": classifier.intercept_.tolist()}
    _write_json(output / "baseline.json", payload)
    metadata = _metadata(rows, args, "tfidf_logistic", splits["train"])
    metadata.update({"regularization_c": regularization_c, "analyzer": "char_wb", "ngram_range": [3, 5],
                     "artifact_sha256": hashlib.sha256((output / "baseline.json").read_bytes()).hexdigest()})
    return _save_reports(output, splits, metadata, _baseline_predictor(payload, metadata["input_format"]))
```

Behavior shown: Training uses char_wb 3-5-gram TF-IDF and balanced Logistic Regression with numeric artifact output.

Evidence limitation: No training was run for this appendix; this function does not identify the active artifact or its accuracy.

### Category-specific advisory selection

Purpose: Category-specific advisory selection

Source: ai_service/src/ai_service/text_inference.py:338-354; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```python
    def predict(self, description: str, incident_type: str = 'road_accident') -> dict:
        category = normalize_incident_type(incident_type)
        if category not in self.experts:
            return category_review_payload(self.metadata, category)
        metadata_path, expected = self.bindings[category]
        try:
            if hashlib.sha256(metadata_path.read_bytes()).hexdigest() != expected:
                raise ValueError('Selected category metadata changed after loading')
        except (OSError, ValueError) as exc:
            raise TextModelUnavailable('Selected category text model needs verification.') from exc
        expert = self.experts[category]
        result = expert.predict(description, category)
        return {**result, 'model_name': self.metadata['display_name'],
                'model_version': self.metadata['version'],
                'deployment_status': self.metadata['deployment_status'],
                'responder_review_required': True,
                'category_expert': category, 'category_model_version': expert.metadata['version']}
```

Behavior shown: The normalized category selects its configured expert and retains mandatory responder review.

Evidence limitation: The current category-experts-20261112-v1 selection is experimental; no independent 80 percent field result is established.

### SOS decode and bounded relay

Purpose: SOS decode and bounded relay

Source: Arduino/Arduino/FieldNode/FieldNode.ino:819-852; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```cpp
void handleSos(String packet) {
  String msgId = getField(packet, 1);
  String origin = getField(packet, 2);
  String createdAt = getField(packet, 3);
  String type = getField(packet, 4);
  String message = getField(packet, 5);
  String battery = getField(packet, 6);
  int hop = getField(packet, 7).toInt();
  int ttl = getField(packet, 8).toInt();
  String route = getField(packet, 9);

  if (msgId.length() == 0 || origin.length() == 0 || ttl <= 0) return;

  // Own packet may return through flooding; do not relay it back into the mesh.
  if (origin == NODE_ID) return;
  if (routeHasNode(route, NODE_ID)) return;

  String key = "SOS:" + msgId;
  if (recentlySeen(key)) return;

  String forwarded =
    "SOS|" + msgId +
    "|" + origin +
    "|" + createdAt +
    "|" + type +
    "|" + message +
    "|" + (battery.length() ? battery : "NA") +
    "|" + String(hop + 1) +
    "|" + String(ttl - 1) +
    "|" + appendRoute(route, NODE_ID) +
    "|" + getField(packet, 10) + "|" + getField(packet, 11);

  sendLoRaPacket(forwarded);
}
```

Behavior shown: The relay decodes source identity, rejects expired, returning or recently seen packets, then increments hop and decrements TTL.

Evidence limitation: Source inspection establishes relay logic only; no physical forwarding or measured delivery is certified.

### Scoped rule profile and model combination

Purpose: Scoped rule profile and model combination

Source: ai_service/src/ai_service/text_inference.py:440-456; commit afecd1801480a0c420fb368c8323ed51e45b010e.

```python
def apply_text_rule_profile(description: str, incident_type: str, model_result: dict,
                            metadata: dict, *, rules_enabled: bool) -> dict:
    """Shared serving/evaluation dispatch; never broaden the checkpoint scope."""
    category = normalize_incident_type(incident_type)
    _, supported = metadata_contract(metadata)
    if category not in supported:
        return category_review_payload(metadata, category)
    profile, scope = text_rule_contract(metadata)
    if not rules_enabled or category not in scope:
        return model_result
    if profile == MULTIINCIDENT_RULE_PROFILE:
        from .multiincident_cues import analyze_multiincident_cues
        rules = analyze_multiincident_cues(description, category)
    else:
        from .text_cues import analyze_cues
        rules = analyze_cues(description)
    return {**combine_assessments(model_result, rules), "incident_type": category}
```

Behavior shown: Serving and evaluation dispatch rules within supported category scope and combine the resulting assessment.

Evidence limitation: Vocabulary rules and combined scores do not establish independent accuracy or automatic model retraining.
