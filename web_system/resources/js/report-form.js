import { onDomReady } from './dom-ready';
import { captureLiveness, applyLiveness, clearLiveness, hasLiveness } from './face-liveness';
import { watchFaceGuide, showVerifiedFace } from './face-guide';
import { createReportLocationAccess } from './report-location-access.js';
import { initializeReportCameraPermission } from './report-camera-permission.js';
import { createScenePhotoPreparer } from './scene-photo.js';
const createPreviewUrl = (file) => {
    if (!(file instanceof File)) {
        return null;
    }

    try {
        return URL.createObjectURL(file);
    } catch {
        return null;
    }
};

onDomReady( () => {
    const root = document.querySelector('[data-report-form-root]');

    if (!root) {
        return;
    }

    const form = root.querySelector('[data-report-draft-form]');
    const isCivilian = form?.dataset.reportRole === 'civilian';
    const picker = root.querySelector('[data-incident-picker]');
    const updateIncidentPicker = (close = false) => {
        const selected = picker?.querySelector('input[name="incident_type"]:checked');
        if (!selected) return;
        const summary = picker.querySelector('[data-incident-summary]');
        if (summary) summary.textContent = selected.value;
        picker.querySelectorAll('[data-incident-option]').forEach(input => {
            const option = input.closest('label');
            option?.classList.toggle('is-selected', input.checked);
            const status = option?.querySelector('[data-incident-option-status]');
            if (status) status.textContent = input.checked ? 'Selected' : 'Choose';
        });
        if (close) {
            picker.open = false;
            picker.querySelector('summary')?.focus({ preventScroll: true });
        }
    };
    picker?.addEventListener('change', event => updateIncidentPicker(event.isTrusted));
    picker?.querySelectorAll('[data-incident-option]').forEach(input => input.addEventListener('click', () => updateIncidentPicker(true)));
    form?.addEventListener('stitch:report-draft-restored', () => updateIncidentPicker());
    updateIncidentPicker();
    const geoButton = root.querySelector('[data-geo-fill-button]');
    const latitudeInput = root.querySelector('[data-geo-latitude]');
    const longitudeInput = root.querySelector('[data-geo-longitude]');
    const locationInput = root.querySelector('#location_text');
    const descriptionInput = root.querySelector('[data-required-description]');
    const geoStatus = root.querySelector('[data-geo-status]');
    const submitButton = root.querySelector('[data-report-submit]');
    const submitStatus = root.querySelector('[data-capture-submit-status]');
    const evidenceInput = root.querySelector('input[name="evidence"]');
    const selfieInput = root.querySelector('input[name="selfie"]');
    const photoCaptureInput = root.querySelector('[data-capture-photo-input]');
    const selfieCaptureInput = root.querySelector('[data-capture-selfie-input]');
    const evidencePreviewImage = root.querySelector('[data-evidence-preview-image]');
    const evidencePreviewVideo = root.querySelector('[data-evidence-preview-video]');
    const evidencePreviewName = root.querySelector('[data-evidence-preview-name]');
    const evidenceWarningCard = root.querySelector('[data-evidence-preview-warning-card]');
    const evidenceWarningTag = root.querySelector('[data-evidence-preview-warning-tag]');
    const evidenceWarningTitle = root.querySelector('[data-evidence-preview-warning-title]');
    const evidenceWarningBody = root.querySelector('[data-evidence-preview-warning-body]');
    const evidenceWarningList = root.querySelector('[data-evidence-preview-warning-list]');
    const evidenceReplaceTrigger = root.querySelector('[data-evidence-replace-trigger]');
    const warningDismissTrigger = root.querySelector('[data-warning-dismiss-trigger]');
    const selfiePreviewImage = root.querySelector('[data-selfie-preview-image]');
    const selfiePreviewName = root.querySelector('[data-selfie-preview-name]');
    const selfieCameraModal = root.querySelector('[data-selfie-camera-modal]');
    const selfieCameraPreview = root.querySelector('[data-selfie-camera-preview]');
    const selfieCameraCanvas = root.querySelector('[data-selfie-camera-canvas]');
    const selfieCameraStatus = root.querySelector('[data-selfie-camera-status]');
    const selfieCameraCaptureButton = root.querySelector('[data-selfie-camera-capture]');
    const selfieCameraRetryButton = root.querySelector('[data-selfie-camera-retry]');
    const selfieCameraFallbackButton = root.querySelector('[data-selfie-camera-fallback]');
    const selfieCameraCancelButton = root.querySelector('[data-selfie-camera-cancel]');
    const evidenceBadge = root.querySelector('[data-capture-badge="evidence"]');
    const selfieBadge = root.querySelector('[data-capture-badge="selfie"]');
    const gpsBadge = root.querySelector('[data-capture-badge="gps"]');
    const uploadBadge = root.querySelector('[data-capture-badge="upload"]');
    const photoActionCard = root.querySelector('[data-capture-card="photo"]');
    const uploadActionCard = root.querySelector('[data-capture-card="upload"]');
    const gpsActionCard = root.querySelector('[data-capture-card="gps"]');
    const gpsPanel = root.querySelector('[data-report-gps]');
    const manualLocationInput = root.querySelector('[data-manual-location-input]');
    const photoRequirement = root.querySelector('[data-requirement-status="photo"]');
    const selfieRequirement = root.querySelector('[data-requirement-status="selfie"]');
    const gpsRequirement = root.querySelector('[data-requirement-status="gps"]');
    const descriptionRequirement = root.querySelector('[data-requirement-status="description"]');
    const locationRequirement = root.querySelector('[data-requirement-status="location"]');
    const touchedFields = new WeakSet();
    const triggerButtons = root.querySelectorAll('[data-capture-trigger]');
    const gpsFocusButton = root.querySelector('[data-capture-trigger="gps"]');

    let evidencePreviewUrl = null;
    let selfiePreviewUrl = null;
    let selfieCameraStream = null;
    let selfieCameraRequest = 0;
    let evidenceInspectionToken = 0;
    let pendingSubmitAfterSelfie = false;
    let livenessController = null;
    let livenessBusy = false;
    let selfieFaceGuide = null;
    const selfieGuideFrame = selfieCameraPreview?.closest('[data-face-guide]');
    let gpsLocked = false;
    let gpsRequestPending = false;
    let gpsError = false;
    let allowVerifiedGpsSubmit = false;
    let evidencePhotoPending = false;

    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    // Filters/transforms on the report panel create a fixed-position containing
    // block. Keep the camera overlay attached to the viewport, even after scroll.
    if (selfieCameraModal instanceof HTMLElement) document.body.append(selfieCameraModal);

    const setGeoStatus = (message) => {
        if (geoStatus) {
            geoStatus.textContent = message;
        }
    };

    const setBadgeState = (badge, tone, label) => {
        if (!badge) {
            return;
        }

        badge.className = `tag ${tone}`;
        badge.textContent = label;
    };

    const setCaptureActionState = (card, state) => {
        if (!(card instanceof HTMLElement)) {
            return;
        }

        card.dataset.captureState = state;
        card.setAttribute('aria-pressed', state === 'ready' ? 'true' : 'false');
    };

    const userAgent = navigator.userAgent || '';
    const isEmbeddedBrowser = /FBAN|FBAV|FBIOS|FB_IAB|Messenger|Instagram|Line|Twitter|TikTok/i.test(userAgent);

    const clearInputFile = (input) => {
        if (input instanceof HTMLInputElement) {
            input.value = '';
        }
    };

    const getActiveEvidenceFile = () =>
        photoCaptureInput?.files?.[0]
        ?? evidenceInput?.files?.[0]
        ?? null;

    const getActiveSelfieFile = () =>
        selfieCaptureInput?.files?.[0]
        ?? selfieInput?.files?.[0]
        ?? null;

    const hasRequiredPhoto = () => {
        const activeEvidence = getActiveEvidenceFile();

        return activeEvidence instanceof File && activeEvidence.type.startsWith('image/');
    };

    const getActiveEvidenceSource = () => {
        if (photoCaptureInput?.files?.[0] instanceof File) {
            return 'capture';
        }

        if (evidenceInput?.files?.[0] instanceof File) {
            return 'upload';
        }

        return null;
    };

    const updateEvidenceActionCards = (file) => {
        const source = getActiveEvidenceSource();
        const photoReady = file instanceof File && file.type.startsWith('image/');

        if (!photoReady) {
            setCaptureActionState(photoActionCard, 'pending');
            setCaptureActionState(uploadActionCard, 'pending');
            setBadgeState(evidenceBadge, 'neutral', 'Take photo');
            setBadgeState(uploadBadge, 'neutral', 'Choose photo');
            return;
        }

        if (source === 'upload') {
            setCaptureActionState(photoActionCard, 'idle');
            setCaptureActionState(uploadActionCard, 'ready');
            setBadgeState(evidenceBadge, 'neutral', 'Camera optional');
            setBadgeState(uploadBadge, 'green', 'Upload ready');
            return;
        }

        setCaptureActionState(photoActionCard, 'ready');
        setCaptureActionState(uploadActionCard, 'idle');
        setBadgeState(evidenceBadge, 'green', 'Captured');
        setBadgeState(uploadBadge, 'neutral', 'Upload optional');
    };

    const hasRequiredSelfie = () => getActiveSelfieFile() instanceof File && (!isCivilian || hasLiveness(form));

    const hasExactGps = () =>
        latitudeInput instanceof HTMLInputElement
        && longitudeInput instanceof HTMLInputElement
        && latitudeInput.value.trim() !== ''
        && longitudeInput.value.trim() !== ''
        && (!isCivilian || gpsLocked);

    const updateGpsActionCard = () => {
        if (hasExactGps()) {
            setCaptureActionState(gpsActionCard, 'ready');
            setBadgeState(gpsBadge, 'green', 'GPS ready');
            if (gpsPanel) gpsPanel.dataset.gpsState = 'ready';
            return;
        }

        setCaptureActionState(gpsActionCard, gpsRequestPending ? 'working' : 'pending');
        setBadgeState(gpsBadge, gpsRequestPending ? 'amber' : 'red', gpsRequestPending ? 'Checking...' : 'Location needed');
        if (gpsPanel) gpsPanel.dataset.gpsState = gpsRequestPending ? 'working' : gpsError ? 'error' : 'pending';
    };

    const clearGps = () => {
        gpsLocked = false;
        gpsError = false;
        allowVerifiedGpsSubmit = false;
        if (latitudeInput instanceof HTMLInputElement) latitudeInput.value = '';
        if (longitudeInput instanceof HTMLInputElement) longitudeInput.value = '';
    };

    const hasRequiredDescription = () =>
        descriptionInput instanceof HTMLTextAreaElement
        && descriptionInput.value.trim().length > 0;

    const hasRequiredLocation = () =>
        locationInput instanceof HTMLInputElement
        && locationInput.value.trim().length > 0;

    const revokePreviewUrl = (value) => {
        if (value) {
            URL.revokeObjectURL(value);
        }
    };

    const hideEvidenceWarning = () => {
        if (!(evidenceWarningCard instanceof HTMLElement)) {
            return;
        }

        evidenceWarningCard.hidden = true;
        evidenceWarningCard.dataset.warningTone = 'amber';

        if (evidenceWarningTag) {
            evidenceWarningTag.className = 'tag amber';
            evidenceWarningTag.textContent = 'Preview check';
        }

        if (evidenceWarningTitle) {
            evidenceWarningTitle.textContent = 'Review the selected evidence photo.';
        }

        if (evidenceWarningBody) {
            evidenceWarningBody.textContent = 'The selected file may not look like a real accident or emergency scene photo. Replace it now if it seems unrelated.';
        }

        if (evidenceWarningList) {
            evidenceWarningList.innerHTML = '';
        }
    };

    const showEvidenceWarning = (tone, tagLabel, title, body, reasons = []) => {
        if (!(evidenceWarningCard instanceof HTMLElement)) {
            return;
        }

        evidenceWarningCard.hidden = false;
        evidenceWarningCard.dataset.warningTone = tone;

        if (evidenceWarningTag) {
            evidenceWarningTag.className = `tag ${tone}`;
            evidenceWarningTag.textContent = tagLabel;
        }

        if (evidenceWarningTitle) {
            evidenceWarningTitle.textContent = title;
        }

        if (evidenceWarningBody) {
            evidenceWarningBody.textContent = body;
        }

        if (evidenceWarningList) {
            evidenceWarningList.innerHTML = reasons
                .map((reason) => `<li>${reason}</li>`)
                .join('');
        }
    };

    const suspiciousEvidenceTokens = [
        'screen',
        'screenshot',
        'icon',
        'logo',
        'mockup',
        'welcome',
        'login',
        'register',
        'profile',
        'dashboard',
        'settings',
        'selfie',
        'portrait',
        'avatar',
    ];

    const getImageDimensions = (file) => new Promise((resolve) => {
        if (!(file instanceof File) || !file.type.startsWith('image/')) {
            resolve(null);
            return;
        }

        const probeUrl = createPreviewUrl(file);
        if (!probeUrl) {
            resolve(null);
            return;
        }

        const image = new Image();
        image.onload = () => {
            resolve({
                width: image.naturalWidth,
                height: image.naturalHeight,
            });
            URL.revokeObjectURL(probeUrl);
        };
        image.onerror = () => {
            resolve(null);
            URL.revokeObjectURL(probeUrl);
        };
        image.src = probeUrl;
    });

    const inspectEvidenceFile = async (file) => {
        evidenceInspectionToken += 1;
        const currentToken = evidenceInspectionToken;

        if (!isCivilian || !(file instanceof File)) {
            hideEvidenceWarning();
            return;
        }

        if (file.type.startsWith('video/')) {
            showEvidenceWarning(
                'amber',
                'Video selected',
                'Add a real scene photo too.',
                'Video can help admins, but the civilian flow still requires one clear accident or emergency scene photo.',
                [
                    'A video alone does not satisfy the required photo evidence step.',
                    'Capture one still image of the actual scene before you send the report.',
                ],
            );
            return;
        }

        if (!file.type.startsWith('image/')) {
            showEvidenceWarning(
                'red',
                'Invalid file',
                'Use a real photo file only.',
                'The selected file does not look like a normal camera photo. Replace it with a real accident or emergency image.',
                ['Use JPG, JPEG, PNG, or WEBP camera photos for the scene evidence step.'],
            );
            return;
        }

        const reasons = [];
        const lowerName = file.name.toLowerCase();
        if (suspiciousEvidenceTokens.some((token) => lowerName.includes(token))) {
            reasons.push('The file name looks similar to a screenshot, icon, profile image, or app asset.');
        }

        const dimensions = await getImageDimensions(file);
        if (currentToken !== evidenceInspectionToken) {
            return;
        }

        if (dimensions) {
            const shortestSide = Math.min(dimensions.width, dimensions.height);
            const longestSide = Math.max(dimensions.width, dimensions.height);
            const aspectRatio = longestSide / Math.max(shortestSide, 1);

            if (shortestSide < 320) {
                reasons.push(`The image is very small (${dimensions.width}x${dimensions.height}), which often means it is an icon, screenshot, or low-detail file.`);
            }

            if (aspectRatio > 2.15) {
                reasons.push(`The image shape is unusually tall or wide (${dimensions.width}x${dimensions.height}), which often happens with screenshots instead of camera scene photos.`);
            }
        }

        if (reasons.length === 0) {
            hideEvidenceWarning();
            return;
        }

        const strongWarning = reasons.length >= 2;
        showEvidenceWarning(
            strongWarning ? 'red' : 'amber',
            strongWarning ? 'Replace this photo' : 'Check this photo',
            strongWarning ? 'This image may be rejected as invalid evidence.' : 'This image may not be a strong emergency-scene photo.',
            strongWarning
                ? 'Please replace it with a clearer real accident or emergency scene photo before sending.'
                : 'You can continue, but it is safer to replace this with a clearer camera photo of the actual scene.',
            reasons,
        );
    };

    evidenceReplaceTrigger?.addEventListener('click', () => {
        if (evidenceInput instanceof HTMLInputElement) {
            evidenceInput.click();
            return;
        }

        photoCaptureInput?.click();
    });

    warningDismissTrigger?.addEventListener('click', () => {
        hideEvidenceWarning();
    });

    const updateCivilianReadiness = () => {
        if (form?.dataset.reportSending === 'true') return false;
        if (!isCivilian) {
            return true;
        }

        const photoReady = hasRequiredPhoto();
        const gpsReady = hasExactGps();
        const locationReady = hasRequiredLocation();
        const descriptionReady = hasRequiredDescription();
        const selfieReady = hasRequiredSelfie();
        const readyForSelfieGate = photoReady && gpsReady && locationReady && descriptionReady && !evidencePhotoPending;
        const allReady = readyForSelfieGate && selfieReady;

        setBadgeState(photoRequirement, evidencePhotoPending ? 'blue' : photoReady ? 'green' : 'red', evidencePhotoPending ? 'Preparing...' : photoReady ? 'Ready' : 'Required');
        setBadgeState(selfieRequirement, selfieReady ? 'green' : 'blue', selfieReady ? 'Ready' : 'Opens on send');
        setBadgeState(gpsRequirement, gpsReady ? 'green' : 'red', gpsReady ? 'Ready' : 'Required');
        setBadgeState(descriptionRequirement, descriptionReady ? 'green' : 'red', descriptionReady ? 'Ready' : 'Required');
        setBadgeState(locationRequirement, locationReady ? 'green' : 'red', locationReady ? 'Ready' : 'Required');
        for (const [input, name, ready] of [[locationInput, 'location', locationReady], [descriptionInput, 'description', descriptionReady]]) {
            if (!input) continue;
            const invalid = !ready && (touchedFields.has(input) || input.getAttribute('aria-invalid') === 'true');
            input.setAttribute('aria-invalid', String(invalid));
            const error = root.querySelector(`[data-required-field-error="${name}"]`);
            if (error) error.hidden = !invalid;
        }
        for (const [name, ready] of [['photo', photoReady], ['gps', gpsReady]]) {
            const error = root.querySelector(`[data-required-field-error="${name}"]`);
            if (ready && error) error.hidden = true;
        }

        updateGpsActionCard();

        if (submitButton instanceof HTMLButtonElement) {
            submitButton.disabled = !readyForSelfieGate || gpsRequestPending;
            submitButton.setAttribute('aria-disabled', submitButton.disabled ? 'true' : 'false');
        }

        if (submitStatus) {
            submitStatus.textContent = evidencePhotoPending
                ? 'Preparing photo...'
                : gpsRequestPending ? 'Checking GPS before sending...'
                    : !gpsReady ? 'Get GPS to continue.'
                        : !photoReady ? 'Add a scene photo.'
                            : !locationReady ? 'Enter a barangay, road or landmark.'
                                : !descriptionReady ? 'Add a short description.'
                                    : allReady ? 'Ready to send.' : 'Ready for your face check.';
        }

        return readyForSelfieGate;
    };

    const setSelfieCameraStatus = (message) => {
        if (selfieCameraStatus) {
            selfieCameraStatus.textContent = message;
        }
    };

    const showSelfieCameraModal = () => {
        if (selfieCameraModal instanceof HTMLElement) {
            selfieCameraModal.hidden = false;
        }
    };

    const hideSelfieCameraModal = () => {
        if (selfieCameraModal instanceof HTMLElement) {
            selfieCameraModal.hidden = true;
        }
    };

    const stopSelfieCamera = () => {
        selfieCameraRequest += 1;
        selfieFaceGuide?.stop();
        selfieFaceGuide = null;
        if (selfieCameraStream) {
            selfieCameraStream.getTracks().forEach((track) => track.stop());
            selfieCameraStream = null;
        }

        if (selfieCameraPreview instanceof HTMLVideoElement) {
            selfieCameraPreview.pause();
            selfieCameraPreview.srcObject = null;
        }
    };

    const canUseDirectCamera = () => {
        const host = window.location.hostname;
        const isLocalhost = ['localhost', '127.0.0.1'].includes(host);

        return Boolean(navigator.mediaDevices?.getUserMedia) && (window.isSecureContext || isLocalhost);
    };

    const requestFrontCameraStream = async () => {
        const preferredConstraints = {
            audio: false,
            video: {
                facingMode: { exact: 'user' },
                width: { ideal: 720 },
                height: { ideal: 960 },
            },
        };

        try {
            return await navigator.mediaDevices.getUserMedia(preferredConstraints);
        } catch {
            return navigator.mediaDevices.getUserMedia({
                audio: false,
                video: {
                    facingMode: { ideal: 'user' },
                    width: { ideal: 720 },
                    height: { ideal: 960 },
                },
            });
        }
    };

    const waitForVideoReady = (video, timeoutMs = 2600) => new Promise((resolve) => {
        if (!(video instanceof HTMLVideoElement)) {
            resolve(false);
            return;
        }

        if (video.videoWidth > 0 && video.videoHeight > 0) {
            resolve(true);
            return;
        }

        let settled = false;
        let timeoutId = null;
        const cleanup = () => {
            video.removeEventListener('loadedmetadata', check);
            video.removeEventListener('canplay', check);
            video.removeEventListener('playing', check);
            if (timeoutId !== null) {
                window.clearTimeout(timeoutId);
            }
        };
        const finish = (value) => {
            if (settled) {
                return;
            }

            settled = true;
            cleanup();
            resolve(value);
        };
        const check = () => {
            if (video.videoWidth > 0 && video.videoHeight > 0) {
                finish(true);
            }
        };

        video.addEventListener('loadedmetadata', check);
        video.addEventListener('canplay', check);
        video.addEventListener('playing', check);
        timeoutId = window.setTimeout(() => finish(video.videoWidth > 0 && video.videoHeight > 0), timeoutMs);
        check();
    });

    const assignSelfieFile = (file) => {
        if (!(selfieCaptureInput instanceof HTMLInputElement) || !(file instanceof File) || typeof DataTransfer === 'undefined') {
            return false;
        }

        try {
            const transfer = new DataTransfer();
            transfer.items.add(file);
            selfieCaptureInput.files = transfer.files;
            clearInputFile(selfieInput);
            return true;
        } catch {
            return false;
        }
    };

    const showSelfieCameraHelp = () => {
        const message = 'Face detection requires camera access. Open this page in an updated Chrome or Safari browser and allow camera permission, then retry.';
        setSelfieCameraStatus(message);
        if (submitStatus) submitStatus.textContent = message;
    };

    const startFrontSelfieCamera = async () => {
        if (!(selfieCameraPreview instanceof HTMLVideoElement) || !(selfieCameraModal instanceof HTMLElement)) {
            return false;
        }

        if (!canUseDirectCamera()) {
            setSelfieCameraStatus('Live camera access requires HTTPS. Open the secure site in Chrome or Safari and allow the camera.');
            return false;
        }

        showSelfieCameraModal();
        stopSelfieCamera();
        const cameraRequest = ++selfieCameraRequest;
        setSelfieCameraStatus('Requesting the front camera. Please allow camera access if the browser asks.');

        if (selfieCameraCaptureButton instanceof HTMLButtonElement) {
            selfieCameraCaptureButton.disabled = true;
        }

        if (selfieCameraRetryButton instanceof HTMLButtonElement) {
            selfieCameraRetryButton.hidden = true;
        }

        try {
            const openedStream = await requestFrontCameraStream();
            if (cameraRequest !== selfieCameraRequest) { openedStream.getTracks().forEach((track) => track.stop()); return true; }
            selfieCameraStream = openedStream;
            selfieCameraPreview.srcObject = selfieCameraStream;

            const playAttempt = selfieCameraPreview.play();
            if (playAttempt instanceof Promise) {
                await playAttempt;
            }

            const videoReady = await waitForVideoReady(selfieCameraPreview);
            if (cameraRequest !== selfieCameraRequest) return true;
            if (!videoReady) {
                throw new Error('front-camera-preview-not-ready');
            }

            selfieFaceGuide = watchFaceGuide({
                video: selfieCameraPreview, frame: selfieGuideFrame, report: true,
                onChange: (result) => {
                    selfieCameraCaptureButton.disabled = livenessBusy || !result.ready;
                    if (!livenessBusy) setSelfieCameraStatus(result.message);
                    if (selfieCameraRetryButton && !livenessBusy) selfieCameraRetryButton.hidden = result.kind !== 'unavailable';
                },
                onAutoCapture: () => {
                    if (livenessBusy || selfieCameraModal.hidden) return false;
                    void captureFrontSelfie();
                    return true;
                },
            });
            setSelfieCameraStatus('Look at the camera. Hold still until the guide turns green.');

            return true;
        } catch {
            if (cameraRequest !== selfieCameraRequest) return true;
            stopSelfieCamera();
            setSelfieCameraStatus('The camera could not be opened. Allow camera permission in Chrome or Safari, then retry.');

            if (selfieCameraRetryButton instanceof HTMLButtonElement) {
                selfieCameraRetryButton.hidden = false;
            }

            if (selfieCameraCaptureButton instanceof HTMLButtonElement) {
                selfieCameraCaptureButton.disabled = true;
            }

            return true;
        }
    };

    const captureFrontSelfie = async () => {
        if (livenessBusy || !selfieCameraStream?.active || !selfieFaceGuide?.ready) return;
        selfieFaceGuide.markAttempted();
        livenessBusy = true;
        clearLiveness(form);
        livenessController = new AbortController();
        const controller = livenessController;
        selfieCameraCaptureButton.disabled = true;
        selfieCameraCaptureButton.textContent = 'Checking...';
        if (selfieCameraRetryButton) selfieCameraRetryButton.disabled = true;
        if (selfieCameraFallbackButton) selfieCameraFallbackButton.disabled = true;
        try {
            const result = await captureLiveness({ video: selfieCameraPreview, form, purpose: 'report', onStatus: setSelfieCameraStatus, signal: controller.signal });
            if (controller.signal.aborted) return;
            if (!assignSelfieFile(result.file)) throw new Error('This browser could not prepare the verified selfie. Try an updated Chrome or Safari browser.');
            applyLiveness(form, result);
            updateSelfiePreview(getActiveSelfieFile());
            stopSelfieCamera();
            showVerifiedFace(selfieGuideFrame, 'Face check passed');
            hideSelfieCameraModal();
            submitAfterSelfieVerification();
        } catch (error) {
            if (!controller.signal.aborted) setSelfieCameraStatus(error.message || 'The live check failed. Please retry.');
        } finally {
            livenessBusy = false;
            selfieCameraCaptureButton.disabled = !selfieCameraStream?.active || !selfieFaceGuide?.ready;
            selfieCameraCaptureButton.textContent = 'Check Face';
            if (selfieCameraRetryButton) { selfieCameraRetryButton.disabled = false; if (!selfieCameraStream?.active) selfieCameraRetryButton.hidden = false; }
            if (selfieCameraFallbackButton) selfieCameraFallbackButton.disabled = false;
        }
    };

    const openSelfieVerification = async () => {
        pendingSubmitAfterSelfie = true;
        clearLiveness(form);
        showSelfieCameraModal();
        if (submitStatus) submitStatus.textContent = 'Look at the camera. Your face is captured automatically when ready; no blink needed.';
        if (!await startFrontSelfieCamera()) showSelfieCameraHelp();
    };

    const submitAfterSelfieVerification = () => {
        pendingSubmitAfterSelfie = false;
        if (submitStatus) {
            submitStatus.textContent = 'Face check passed. Checking location before sending...';
        }

        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(submitButton instanceof HTMLButtonElement ? submitButton : undefined);
            return;
        }

        if (submitButton instanceof HTMLButtonElement) {
            submitButton.click();
            return;
        }

        // Direct form.submit() would skip the GPS and selfie gates.
    };

    const updateEvidencePreview = (file) => {
        evidenceInspectionToken += 1;
        revokePreviewUrl(evidencePreviewUrl);
        evidencePreviewUrl = null;

        if (!(file instanceof File)) {
            if (evidencePreviewImage) {
                evidencePreviewImage.hidden = true;
                evidencePreviewImage.removeAttribute('src');
            }

            if (evidencePreviewVideo) {
                evidencePreviewVideo.pause();
                evidencePreviewVideo.hidden = true;
                evidencePreviewVideo.removeAttribute('src');
                evidencePreviewVideo.load();
            }

            if (evidencePreviewName) {
                evidencePreviewName.textContent = 'No photo selected yet.';
            }

            updateEvidenceActionCards(null);
            hideEvidenceWarning();
            updateCivilianReadiness();
            return;
        }

        evidencePreviewUrl = createPreviewUrl(file);
        const isVideo = file.type.startsWith('video/');

        if (evidencePreviewName) {
            evidencePreviewName.textContent = file.name;
        }

        if (isVideo) {
            if (evidencePreviewImage) {
                evidencePreviewImage.hidden = true;
                evidencePreviewImage.removeAttribute('src');
            }

            if (evidencePreviewVideo && evidencePreviewUrl) {
                evidencePreviewVideo.src = evidencePreviewUrl;
                evidencePreviewVideo.hidden = false;
                evidencePreviewVideo.load();
            }

            const source = getActiveEvidenceSource();
            if (source === 'upload') {
                setCaptureActionState(photoActionCard, 'idle');
                setCaptureActionState(uploadActionCard, 'working');
                setBadgeState(evidenceBadge, 'neutral', 'Camera optional');
                setBadgeState(uploadBadge, 'blue', 'Video selected');
            } else {
                setCaptureActionState(photoActionCard, 'working');
                setCaptureActionState(uploadActionCard, 'idle');
                setBadgeState(evidenceBadge, 'blue', 'Video selected');
                setBadgeState(uploadBadge, 'neutral', 'Upload optional');
            }
            void inspectEvidenceFile(file);
            updateCivilianReadiness();
            return;
        }

        if (evidencePreviewVideo) {
            evidencePreviewVideo.pause();
            evidencePreviewVideo.hidden = true;
            evidencePreviewVideo.removeAttribute('src');
            evidencePreviewVideo.load();
        }

        if (evidencePreviewImage && evidencePreviewUrl) {
            evidencePreviewImage.src = evidencePreviewUrl;
            evidencePreviewImage.hidden = false;
        }

        updateEvidenceActionCards(file);
        void inspectEvidenceFile(file);
        updateCivilianReadiness();
    };

    const scenePhotoPreparer = createScenePhotoPreparer({
        onBusy: (busy) => {
            evidencePhotoPending = busy;
            if (busy) {
                updateEvidencePreview(null);
                const source = getActiveEvidenceSource();
                const card = source === 'capture' ? photoActionCard : uploadActionCard;
                const badge = source === 'capture' ? evidenceBadge : uploadBadge;
                setCaptureActionState(card, 'working');
                setBadgeState(badge, 'blue', 'Preparing photo');
                if (evidencePreviewName) evidencePreviewName.textContent = 'Preparing scene photo...';
            }
            updateCivilianReadiness();
        },
        onReady: updateEvidencePreview,
    });

    const updateSelfiePreview = (file) => {
        revokePreviewUrl(selfiePreviewUrl);
        selfiePreviewUrl = null;

        if (!(file instanceof File)) {
            if (selfiePreviewImage) {
                selfiePreviewImage.hidden = true;
                selfiePreviewImage.removeAttribute('src');
            }

            if (selfiePreviewName) {
                selfiePreviewName.textContent = 'No verification selfie selected yet.';
            }

            setBadgeState(selfieBadge, 'neutral', 'Selfie pending');
            updateCivilianReadiness();
            return;
        }

        selfiePreviewUrl = createPreviewUrl(file);

        if (selfiePreviewImage && selfiePreviewUrl) {
            selfiePreviewImage.src = selfiePreviewUrl;
            selfiePreviewImage.hidden = false;
        }

        if (selfiePreviewName) {
            selfiePreviewName.textContent = file.name;
        }

        setBadgeState(selfieBadge, hasRequiredSelfie() ? 'green' : 'amber', hasRequiredSelfie() ? 'Face checked' : 'Face check required');
        updateCivilianReadiness();
    };

    // A saved browser grant allows automatic fresh readings, never reuse of a
    // previous report's coordinates. Sending still requests a new reading.
    const gpsAccess = createReportLocationAccess({ automatic: isCivilian,
        onClear: () => { clearGps(); updateCivilianReadiness(); },
        onBusy: (busy) => {
            gpsRequestPending = busy;
            updateCivilianReadiness();
            if (geoButton instanceof HTMLButtonElement) geoButton.disabled = busy;
            if (gpsFocusButton instanceof HTMLButtonElement) gpsFocusButton.disabled = busy;
            if (busy) {
                setGeoStatus('Getting your location...');
                setBadgeState(gpsBadge, 'amber', 'Checking...');
                setCaptureActionState(gpsActionCard, 'working');
            }
        },
        onPosition: (position) => {
            const { latitude, longitude } = position.coords;
            latitudeInput.value = latitude.toFixed(6);
            longitudeInput.value = longitude.toFixed(6);
            gpsLocked = true;
            if (!isCivilian && locationInput instanceof HTMLInputElement
                && (!locationInput.value.trim() || /^GPS [-\d., ]+$/.test(locationInput.value))) {
                locationInput.value = `GPS ${latitudeInput.value}, ${longitudeInput.value}`;
            }
            [latitudeInput, longitudeInput, locationInput].forEach((input) => {
                input?.dispatchEvent(new Event('input', { bubbles: true }));
                input?.dispatchEvent(new Event('change', { bubbles: true }));
            });
            setGeoStatus('Location ready. Checked again before sending.');
        },
        onError: (error) => {
            gpsError = true;
            const messageMap = {
                1: isEmbeddedBrowser
                    ? 'Open in Chrome or Safari and allow location, then tap Get GPS.'
                    : 'Allow location in browser settings, then tap Get GPS.',
                2: 'Turn on Location in your phone settings, then tap Get GPS.',
                3: 'GPS timed out. Move to an open area and tap Get GPS again.',
            };
            setGeoStatus(messageMap[error.code] ?? error.message ?? 'Turn on Location and tap Get GPS again.');
        },
        onPermission: (state) => {
            if (gpsLocked) return;
            gpsError = state === 'denied';
            updateGpsActionCard();
            setGeoStatus(state === 'denied'
                ? 'Allow location in browser settings, then tap Get GPS.'
                : state === 'granted' ? 'Getting your location...'
                    : 'Turn on Location, then tap Get GPS and allow access.');
        },
    });
    const lockCurrentGps = () => gpsAccess.request();

    geoButton?.addEventListener('click', () => { void lockCurrentGps(); });

    if (isCivilian) {
        // Never trust restored hidden values or old offline drafts as a current GPS lock.
        clearGps();
        form.addEventListener('stitch:report-draft-restored', () => {
            gpsAccess.reset();
            setGeoStatus('Draft restored. Get a fresh GPS location.');
            void gpsAccess.refresh();
        });
        initializeReportCameraPermission(root);
    }

    triggerButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const trigger = button.getAttribute('data-capture-trigger');

            if (trigger === 'photo') {
                photoCaptureInput?.click();
            } else if (trigger === 'upload') {
                evidenceInput?.click();
            } else if (trigger === 'selfie') {
                void openSelfieVerification();
            } else if (trigger === 'gps') {
                gpsFocusButton?.blur();
                geoButton?.click();
            }
        });
    });

    selfieCameraCaptureButton?.addEventListener('click', () => {
        void captureFrontSelfie();
    });

    selfieCameraRetryButton?.addEventListener('click', () => {
        void startFrontSelfieCamera();
    });

    selfieCameraFallbackButton?.addEventListener('click', () => {
        showSelfieCameraHelp();
    });

    selfieCameraCancelButton?.addEventListener('click', () => {
        livenessController?.abort();
        clearLiveness(form);
        pendingSubmitAfterSelfie = false;
        stopSelfieCamera();
        hideSelfieCameraModal();

        if (submitStatus) {
            submitStatus.textContent = 'Selfie verification was cancelled. Tap Send Report when you are ready to verify.';
        }
    });

    photoCaptureInput?.addEventListener('change', () => {
        clearInputFile(evidenceInput);
        void scenePhotoPreparer.select(photoCaptureInput);
    });

    selfieCaptureInput?.addEventListener('change', () => {
        if (isCivilian) clearLiveness(form);
        clearInputFile(selfieInput);
        updateSelfiePreview(getActiveSelfieFile());

        if (pendingSubmitAfterSelfie && hasRequiredSelfie()) {
            submitAfterSelfieVerification();
        }
    });

    evidenceInput?.addEventListener('change', () => {
        clearInputFile(photoCaptureInput);
        void scenePhotoPreparer.select(evidenceInput);
    });

    selfieInput?.addEventListener('change', () => {
        if (isCivilian) clearLiveness(form);
        clearInputFile(selfieCaptureInput);
        updateSelfiePreview(getActiveSelfieFile());

        if (pendingSubmitAfterSelfie && hasRequiredSelfie()) {
            submitAfterSelfieVerification();
        }
    });

    void scenePhotoPreparer.select(photoCaptureInput?.files?.[0] ? photoCaptureInput : evidenceInput);
    updateSelfiePreview(getActiveSelfieFile());

    updateGpsActionCard();

    [latitudeInput, longitudeInput, descriptionInput, manualLocationInput].forEach((element) => {
        element?.addEventListener('input', () => {
            updateGpsActionCard();
            updateCivilianReadiness();
        });
    });
    if (isCivilian) {
        [locationInput, descriptionInput].forEach(input => {
            for (const event of ['blur', 'invalid']) input?.addEventListener(event, () => {
                touchedFields.add(input);
                updateCivilianReadiness();
            });
        });
    }

    form.addEventListener('submit', (event) => {
        if (evidencePhotoPending) {
            event.preventDefault();
            if (submitStatus) submitStatus.textContent = 'Preparing the scene photo for a faster upload. Please wait a moment, then send.';
            return;
        }
        if (!isCivilian) {
            return;
        }

        if (!updateCivilianReadiness()) {
            event.preventDefault();
            // Keep the specific GPS help visible; the send hint names the missing field.
            return;
        }

        if (!hasRequiredSelfie()) {
            event.preventDefault();
            void openSelfieVerification();
            return;
        }

        if (allowVerifiedGpsSubmit) {
            allowVerifiedGpsSubmit = false;
            return;
        }

        event.preventDefault();
        if (!navigator.onLine) return; // Offline submissions stay in the local draft queue.
        void lockCurrentGps().then((locked) => {
            if (!locked || !updateCivilianReadiness() || !hasRequiredSelfie()) return;
            allowVerifiedGpsSubmit = true;
            try {
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitButton instanceof HTMLButtonElement ? submitButton : undefined);
                } else {
                    submitButton?.click();
                }
            } finally {
                allowVerifiedGpsSubmit = false;
            }
        });
    });

    updateCivilianReadiness();

    if (isCivilian) void gpsAccess.start();

    document.addEventListener('visibilitychange', () => {
        if (!isCivilian || !document.hidden) return;
        livenessController?.abort();
        // A completed check stays with this draft while replacing its scene photo.
        // In-progress camera capture is cancelled when this page is hidden.
        pendingSubmitAfterSelfie = false;
        stopSelfieCamera();
        hideSelfieCameraModal();
        updateCivilianReadiness();
    });

    form.addEventListener('liveness:expired', () => {
        updateCivilianReadiness();
        if (submitStatus) submitStatus.textContent = 'The face check expired. Tap Send Report for a new face check.';
    });
    form.addEventListener('stitch:report-draft-restored', () => {
        clearLiveness(form);
        updateCivilianReadiness();
    });
    form.addEventListener('stitch:report-delivery-failed', () => updateCivilianReadiness());
    window.addEventListener('pagehide', () => {
        scenePhotoPreparer.cancel();
        livenessController?.abort();
        clearLiveness(form);
        pendingSubmitAfterSelfie = false;
        stopSelfieCamera();
        hideSelfieCameraModal();
        revokePreviewUrl(evidencePreviewUrl);
        revokePreviewUrl(selfiePreviewUrl);
        evidencePreviewUrl = selfiePreviewUrl = null;
    });

    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        void scenePhotoPreparer.select(photoCaptureInput?.files?.[0] ? photoCaptureInput : evidenceInput);
        updateSelfiePreview(getActiveSelfieFile());
    });

    window.addEventListener('beforeunload', () => {
        stopSelfieCamera();
        revokePreviewUrl(evidencePreviewUrl);
        revokePreviewUrl(selfiePreviewUrl);
    });
});
