@extends('layouts.app')

@php
    $isCivilian = auth()->user()?->isCivilian() ?? false;
    $evidenceUploadError = $errors->first('evidence');
    $incidentLabels = \App\Support\IncidentCategory::LABELS;
    $oldIncidentType = old('incident_type', 'Road Accident');
    $selectedIncidentKey = is_string($oldIncidentType) ? (\App\Support\IncidentCategory::normalize($oldIncidentType) ?? 'road_accident') : 'road_accident';
@endphp

@section('title', $isCivilian ? 'Send Emergency Report' : 'Create Report')
@section('page_label', $isCivilian ? 'Send Report' : 'Manual Report Entry')
@section('page_heading', $isCivilian ? 'Civilian Emergency Report' : 'Create an Incident from the Web Dashboard')
@section('page_subheading', $isCivilian ? 'Add a photo, get GPS, and describe the emergency.' : 'Use this admin-side form for manual incident entry while preserving the standard Laravel incident workflow.')
@section('hide_topbar', $isCivilian ? 'true' : 'false')

@section('hero')
    @unless ($isCivilian)
        <section class="hero-card">
            <div class="hero-grid">
                <div class="hero-copy">
                    <p class="eyebrow">Manual Report Entry</p>
                    <h2>Create an incident from the web dashboard.</h2>
                    <p>
                        Describe the emergency for a proposed severity assessment. Include the location and attach photos or video
                        as evidence for responder review.
                    </p>
                    <div class="hero-actions">
                        <a href="#report-form" class="btn btn-primary">Open Incident Form</a>
                        <a href="{{ route('reports.index') }}" class="btn btn-secondary">Back To Feed</a>
                        <a href="{{ route('settings.readiness') }}" class="btn btn-secondary">Check Device Readiness</a>
                    </div>
                </div>
                <div class="hero-metrics">
                    <article class="metric-card"><span>Workflow</span><strong>Manual</strong><p>Direct dashboard submission for admin-side entry.</p></article>
                    <article class="metric-card"><span>Severity review</span><strong>Description</strong><p>Text AI may suggest severity when available. Responders review the report.</p></article>
                    <article class="metric-card"><span>Transport</span><strong>Online / LoRa</strong><p>Choose the delivery channel that matches the scenario.</p></article>
                    <article class="metric-card"><span>Evidence</span><strong>Optional</strong><p>Photo or video uploads remain available in the same form.</p></article>
                </div>
            </div>
        </section>
    @endunless
@endsection

@section('content')
    <section id="report-form" class="panel stack {{ $isCivilian ? 'civilian-report-form' : '' }}" data-report-form-root>
        <div class="panel-head">
            <div class="panel-heading">
                <p class="panel-kicker">{{ $isCivilian ? 'Emergency Form' : 'Incident Form' }}</p>
                <h2 class="panel-title">{{ $isCivilian ? 'Report emergency' : 'Emergency details' }}</h2>
                @if ($isCivilian)<p class="section-copy">Complete the fields marked Required.</p>@endif
                @unless ($isCivilian)
                    <p class="section-copy">Provide a description for severity review. When available, text AI can suggest severity; otherwise a responder assesses it. Photos and video remain supporting evidence.</p>
                @endunless
            </div>
        </div>

        @if ($errors->any())
            <div class="flash error {{ $isCivilian ? 'report-form-alert' : '' }}" role="alert">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('reports.store') }}" enctype="multipart/form-data" class="stack" data-report-draft-form data-report-role="{{ $isCivilian ? 'civilian' : 'admin' }}" data-liveness-challenge-url="{{ route('face-liveness.challenge') }}" data-liveness-verify-url="{{ route('face-liveness.verify') }}">
            @csrf
            <input type="hidden" name="submission_id" value="{{ old('submission_id', $submissionId) }}">

            @if ($isCivilian)
                <p class="legal-small">Authorized reviewers receive your photos, location and description. Incident details support severity review. <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.</p>
                <details class="civilian-compact-details civilian-device-access">
                    <summary>Camera &amp; location help</summary>
                    <div class="civilian-device-access-body">
                        <p data-report-camera-permission-status role="status" aria-live="polite">Allow camera access for photos and your face check.</p>
                        <div class="button-row">
                            <button type="button" class="btn btn-secondary" data-report-camera-permission>Allow camera</button>
                            <a href="{{ route('settings.readiness') }}" class="btn btn-secondary">Device permissions</a>
                        </div>
                        <p><strong>Upload Photo</strong> uses only the photo you choose.</p>
                        <p>Allow location for automatic GPS checks. If Location is off, turn it on in your phone settings, then tap <strong>Get GPS</strong>.</p>
                    </div>
                </details>
                <div class="civilian-report-mobile-flow">
                    <section class="form-step-card civilian-capture-panel">
                        <details class="civilian-report-type" data-incident-picker>
                            <summary>
                                <span class="civilian-incident-summary-copy">
                                    <span>Type of incident</span>
                                    <strong data-incident-summary>{{ $incidentLabels[$selectedIncidentKey] }}</strong>
                                    <small>Change type</small>
                                </span>
                                <svg class="civilian-incident-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </summary>
                            <div class="civilian-incident-options" role="group" aria-label="Type of incident">
                                @foreach ($incidentLabels as $incidentKey => $incidentType)
                                    <label class="civilian-incident-option {{ $selectedIncidentKey === $incidentKey ? 'is-selected' : '' }}">
                                        <input type="radio" name="incident_type" value="{{ $incidentType }}" @checked($selectedIncidentKey === $incidentKey) data-incident-option required>
                                        <span>{{ $incidentType }}</span><small data-incident-option-status>{{ $selectedIncidentKey === $incidentKey ? 'Selected' : 'Choose' }}</small>
                                    </label>
                                @endforeach
                                <p>Choose the emergency type.</p>
                            </div>
                        </details>
                        <span class="form-step-label">1. Photo &amp; location</span>

                        <input type="file" name="evidence_photo_capture" accept="image/*" capture="environment" hidden data-capture-photo-input>
                        <input type="file" name="selfie_capture" accept="image/jpeg" hidden data-capture-selfie-input>
                        <input type="hidden" name="liveness_proof" value="" data-liveness-proof>
                        <input id="evidence" type="file" name="evidence" accept=".jpg,.jpeg,.png,.webp" hidden>
                        <input id="selfie" type="file" name="selfie" accept=".jpg,.jpeg,.png,.webp" hidden>
                        <input id="latitude" type="hidden" name="latitude" value="" data-geo-latitude>
                        <input id="longitude" type="hidden" name="longitude" value="" data-geo-longitude>
                        <button type="button" class="visually-hidden-control" data-geo-fill-button>Get Current Latitude and Longitude</button>

                        <div class="report-field-heading"><strong id="report-scene-photo-label">Scene photo</strong><span class="tag red" data-requirement-status="photo">Required</span></div>
                        <div class="capture-action-grid civilian-photo-actions" role="group" aria-labelledby="report-scene-photo-label" aria-describedby="report-photo-error">
                            <button type="button" class="setting-card capture-action-card" data-capture-trigger="photo" data-capture-card="photo" data-capture-state="pending" aria-pressed="false">
                                <strong>Capture Photo</strong>
                                <span class="tag neutral" data-capture-badge="evidence" aria-live="polite">Take photo</span>
                            </button>
                            <button type="button" class="setting-card capture-action-card" data-capture-trigger="upload" data-capture-card="upload" data-capture-state="pending" aria-pressed="false">
                                <strong>Upload Photo</strong>
                                <span class="tag neutral" data-capture-badge="upload" aria-live="polite">Choose photo</span>
                            </button>
                        </div>
                        <small id="report-photo-error" class="report-field-error" data-required-field-error="photo" @if (! $evidenceUploadError && ! $errors->has('evidence_photo_capture')) hidden @endif>{{ $evidenceUploadError ?: $errors->first('evidence_photo_capture') }}</small>

                        <section class="civilian-report-gps" data-report-gps data-gps-state="pending" aria-labelledby="report-gps-title" aria-describedby="report-gps-help">
                            <div class="report-field-heading">
                                <h3 id="report-gps-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>GPS location</h3>
                                <span class="report-required-label">Required</span>
                            </div>
                            <p id="report-gps-help">Turn on Location to send your report.</p>
                            <button type="button" class="btn btn-primary civilian-gps-button" data-capture-trigger="gps" data-capture-card="gps" data-capture-state="pending" aria-pressed="false" aria-describedby="report-gps-help report-gps-status">
                                <strong>Get GPS</strong><span class="tag" data-capture-badge="gps">Location needed</span>
                            </button>
                            <p id="report-gps-status" data-geo-status role="status" aria-live="polite">Turn on Location, then tap Get GPS.</p>
                            <small class="report-field-error" data-required-field-error="gps" @if (! $errors->hasAny(['latitude', 'longitude'])) hidden @endif>Get your GPS location before sending.</small>
                        </section>
                        <div class="visually-hidden-control" aria-hidden="true">
                            <span data-requirement-status="selfie">Selfie opens on send</span>
                            <span data-requirement-status="gps">Required</span>
                        </div>

                        <div class="civilian-gps-fallback-panel">
                            <div class="field">
                                <label for="location_text" class="report-field-label">Barangay / road / landmark <span class="tag red" data-requirement-status="location">Required</span></label>
                                <input id="location_text" class="input" type="text" name="location_text" value="{{ old('location_text') }}" placeholder="Example: Near the public market" maxlength="180" required aria-invalid="{{ $errors->has('location_text') ? 'true' : 'false' }}" aria-describedby="location-text-help location-text-error" data-manual-location-input>
                                <small id="location-text-help">Helps rescuers find you.</small>
                                <small id="location-text-error" class="report-field-error" data-required-field-error="location" @if (! $errors->has('location_text')) hidden @endif>Enter a barangay, road or landmark.</small>
                            </div>
                        </div>

                        <details class="civilian-compact-details">
                            <summary>Photo preview &amp; help</summary>
                            <div class="civilian-report-help">
                                <p>Use a real scene photo. A responder reviews your report.</p>
                                <p>If access is blocked, open in Android Chrome or iPhone Safari and allow camera and location.</p>
                            </div>
                            <div class="preview-grid">
                                <article class="preview-card">
                                    <strong>Scene photo preview</strong>
                                    <img class="preview-thumb" data-evidence-preview-image alt="Evidence preview" hidden>
                                    <p data-evidence-preview-name>No photo selected yet.</p>
                                </article>
                                <article class="preview-card">
                                    <strong>Verification selfie preview</strong>
                                    <img class="preview-thumb" data-selfie-preview-image alt="Selfie preview" hidden>
                                    <p data-selfie-preview-name>No verification selfie selected yet.</p>
                                </article>
                            </div>
                        </details>

                        <div class="selfie-camera-modal" data-selfie-camera-modal role="dialog" aria-modal="true" aria-labelledby="selfieVerificationTitle" hidden>
                            <div class="selfie-camera-sheet">
                                <div class="selfie-camera-copy">
                                    <span class="tag blue">Live face check</span>
                                    <h3 id="selfieVerificationTitle">Face check</h3>
                                    <p data-selfie-camera-status>Look at the camera and hold still for automatic capture.</p>
                                </div>
                                <div class="selfie-camera-frame" data-face-guide>
                                    <video data-selfie-camera-preview autoplay muted playsinline></video>
                                    <canvas data-selfie-camera-canvas hidden></canvas>
                                    <span class="live-face-outline" hidden aria-hidden="true"></span>
                                    <span class="live-face-label" data-face-guide-label hidden aria-hidden="true"></span>
                                </div>
                                <div class="button-row selfie-camera-actions">
                                    <button type="button" class="btn btn-primary" data-selfie-camera-capture>Check Face</button>
                                    <button type="button" class="btn btn-secondary" data-selfie-camera-retry hidden>Retry Front Camera</button>
                                    <button type="button" class="btn btn-secondary" data-selfie-camera-fallback>Camera help</button>
                                    <button type="button" class="btn btn-danger" data-selfie-camera-cancel>Cancel</button>
                                </div>
                            </div>
                        </div>

                        <div class="detail-card inline-warning-card" data-evidence-preview-warning-card hidden data-warning-tone="amber">
                            <div class="tag-row">
                                <span class="tag amber" data-evidence-preview-warning-tag>Preview check</span>
                                <span class="tag neutral">Photo review</span>
                            </div>
                            <strong data-evidence-preview-warning-title>Review the selected evidence photo.</strong>
                            <p data-evidence-preview-warning-body>The selected file may not look like a real accident or emergency scene photo. Replace it now if it seems unrelated.</p>
                            <ul class="section-copy warning-reason-list" data-evidence-preview-warning-list></ul>
                            <div class="button-row warning-actions">
                                <button type="button" class="btn btn-primary" data-evidence-replace-trigger>Replace Photo</button>
                                <button type="button" class="btn btn-secondary" data-warning-dismiss-trigger>Keep Current File</button>
                            </div>
                        </div>
                    </section>

                    <section class="form-step-card civilian-description-panel">
                        <span class="form-step-label">2. Short Description</span>
                        <div class="field">
                            <label for="description" class="report-field-label">Short description <span class="tag red" data-requirement-status="description">Required</span></label>
                            <textarea id="description" class="textarea" name="description" required maxlength="1000" aria-invalid="{{ $errors->has('description') ? 'true' : 'false' }}" aria-describedby="description-error" placeholder="What happened? Is anyone injured?" data-required-description>{{ old('description') }}</textarea>
                            <small id="description-error" class="report-field-error" data-required-field-error="description" @if (! $errors->has('description')) hidden @endif>Add a short description.</small>
                        </div>
                    </section>

                    <section class="form-step-card report-submit-card civilian-send-card">
                        <p data-capture-submit-status role="status" aria-live="polite">Complete the required fields to send.</p>
                        <button class="btn btn-primary" type="submit" data-draft-submit data-report-submit disabled aria-disabled="true">Send Report</button>
                        <p class="civilian-selfie-note">A quick face check opens before sending.</p>
                        <button class="btn btn-secondary" type="button" data-civilian-draft-save>Save draft</button>
                        <p class="civilian-draft-feedback" data-civilian-draft-feedback role="status" aria-live="polite">Drafts stay on this device until sent.</p>
                    </section>
                </div>
            @else
                <div class="report-form-shell">
                    <div class="report-form-main">
                        <div class="form-step-card">
                            <span class="form-step-label">Step 1 - Describe</span>
                            <strong>Emergency details</strong>
                            <p>Fill out the operational fields below to submit a new incident from the web dashboard.</p>
                            <div class="form-grid">
                                <div class="field">
                                    <label for="incident_type">Incident type</label>
                                    <select id="incident_type" name="incident_type" required>
                                        @foreach ($incidentLabels as $incidentKey => $incidentType)
                                            <option value="{{ $incidentType }}" @selected($selectedIncidentKey === $incidentKey)>{{ $incidentType }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="transmission_type">Transmission</label>
                                    <select id="transmission_type" name="transmission_type">
                                        <option value="online" @selected(old('transmission_type', 'online') === 'online')>Online</option>
                                        <option value="lora" @selected(old('transmission_type') === 'lora')>LoRa</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="severity">Severity override</label>
                                    <select id="severity" name="severity">
                                        <option value="">Description assessment (AI when available)</option>
                                        @foreach (['Minor', 'Serious', 'Fatal'] as $severity)
                                            <option value="{{ $severity }}" @selected(old('severity') === $severity)>{{ $severity }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            <div class="field">
                                <label for="description">Description</label>
                                <textarea id="description" class="textarea" name="description" required placeholder="Describe the incident, injuries, hazards, road condition, or what admins should expect." data-required-description>{{ old('description') }}</textarea>
                                <p>When available, AI uses only this description to propose severity. Otherwise a responder assesses the report.</p>
                            </div>
                        </div>

                        <div class="form-step-card">
                            <span class="form-step-label">Step 2 - Locate</span>
                            <strong>Location and GPS</strong>
                            <p>Use your browser location to quickly populate the GPS coordinates for this manual report.</p>
                            <div class="field">
                                <label for="location_text">Location description</label>
                                <input id="location_text" class="input" type="text" name="location_text" value="{{ old('location_text') }}" placeholder="Barangay, road, landmark, or GPS text" required>
                            </div>
                            <div class="form-grid">
                                <div class="field">
                                    <label for="latitude">Latitude</label>
                                    <input id="latitude" class="input" type="text" name="latitude" value="{{ old('latitude') }}" placeholder="17.089400" data-geo-latitude>
                                </div>
                                <div class="field">
                                    <label for="longitude">Longitude</label>
                                    <input id="longitude" class="input" type="text" name="longitude" value="{{ old('longitude') }}" placeholder="120.977000" data-geo-longitude>
                                </div>
                            </div>
                            <div class="button-row">
                                <button type="button" class="btn btn-secondary" data-geo-fill-button>Get Current Latitude and Longitude</button>
                            </div>
                            <p class="section-copy" data-geo-status>Waiting for manual entry or browser GPS request.</p>
                        </div>

                        <div class="form-step-card">
                            <span class="form-step-label">Step 3 - Save Backup</span>
                            <strong>Offline draft queue</strong>
                            <p>Keep a local backup of the current manual report so command staff do not lose encoded details during connectivity interruptions.</p>
                            <div class="tag-row">
                                <span class="tag blue" data-draft-queue-count>0 queued</span>
                                <span class="tag neutral" data-draft-autosave-state>Autosave ready</span>
                            </div>
                            <div class="button-row">
                                <button type="button" class="btn btn-secondary" data-draft-save>Save Draft Now</button>
                                <button type="button" class="btn btn-secondary" data-draft-restore>Restore Latest Draft</button>
                                <button type="button" class="btn btn-danger" data-draft-clear>Clear Draft Queue</button>
                            </div>
                            <p class="section-copy" data-draft-status>Current form changes will stay on this device as a local draft.</p>
                        </div>
                    </div>

                    <div class="report-form-side">
                        <div class="form-step-card">
                            <strong>Evidence upload</strong>
                            <p>Attach photos or video as supporting evidence for responders. {{ \App\Models\IncidentReport::manualOnlyMode() ? 'A responder assesses severity from the emergency description.' : 'Any AI severity suggestion uses the description only.' }}</p>
                            <div class="field">
                                <label for="evidence">Photo or video file</label>
                                <input id="evidence" class="input" type="file" name="evidence" accept=".jpg,.jpeg,.png,.webp,.mp4,.mov,.avi,.3gp">
                            </div>
                            <div class="field">
                                <label for="selfie">Verification selfie (optional)</label>
                                <input id="selfie" class="input" type="file" name="selfie" accept=".jpg,.jpeg,.png,.webp">
                            </div>
                        </div>

                        <div class="form-step-card">
                            <strong>Dispatch notes</strong>
                            <p>Use the description assessment, or choose a manual severity after responder review has confirmed the level.</p>
                            <div class="tag-row">
                                <span class="tag blue">Online</span>
                                <span class="tag green">LoRa</span>
                                <span class="tag neutral">GPS Ready</span>
                            </div>
                            <div class="button-row">
                                <a href="{{ route('settings.readiness') }}" class="btn btn-secondary">Open Device Readiness Check</a>
                            </div>
                        </div>

                        <div class="form-step-card report-submit-card">
                            <strong>Command action</strong>
                            <p>Submit the incident now or return to the main incident feed.</p>
                            <div class="button-row">
                                <button class="btn btn-primary" type="submit" data-draft-submit data-report-submit>Submit Report</button>
                                <a href="{{ route('reports.index') }}" class="btn btn-secondary">Cancel</a>
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        </form>
    </section>
    @if ($isCivilian)
        @include('partials.report-delivery-result')
    @endif
@endsection
