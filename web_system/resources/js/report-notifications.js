// Use a fresh report review URL, independent of the page, filters or pagination
// which happened to receive the notification. No payload URL can leave this app.
export function reportNotificationUrl(report, origin) {
    const id = Number(report?.id);
    if (!Number.isSafeInteger(id) || id <= 0) return new URL('/monitoring', origin).href;

    const url = new URL(report.transmission_type === 'lora' ? '/lora-reports' : '/reports', origin);
    url.searchParams.set('review', String(id));
    url.hash = `incident-report-${id}`;
    return url.href;
}

export async function maybeShowBrowserNotification(message, report, { win = window, nav = navigator } = {}) {
    // Browser notifications are optional; failures must not stop feed updates.
    try {
        if (!win.Notification || win.Notification.permission !== 'granted') return;

        const url = reportNotificationUrl(report, win.location.origin);
        const title = report.incident_type ?? 'New Incident';
        const options = {
            body: message,
            tag: `incident-${report.id ?? Date.now()}`,
            data: { url, reportId: Number(report.id) },
        };

        try {
            if (nav.serviceWorker && typeof nav.serviceWorker.getRegistration === 'function') {
                // A missing worker must not leave delivery waiting on ready.
                const registration = await nav.serviceWorker.getRegistration();
                if (registration && typeof registration.showNotification === 'function') {
                    await registration.showNotification(title, options);
                    return;
                }
            }
        } catch (_) {
            // Keep the desktop constructor fallback if worker delivery fails.
        }

        const notification = new win.Notification(title, options);
        notification.onclick = (event) => {
            event?.preventDefault?.();
            try { notification.close(); } catch (_) { /* Navigation still works. */ }
            try { win.focus(); } catch (_) { /* Focusing may be restricted. */ }
            // Reload even the same URL so a previously closed review reopens.
            win.location.assign(url);
        };
    } catch (_) {
        // In-page alerts, the alarm and incident updates remain available.
    }
}
