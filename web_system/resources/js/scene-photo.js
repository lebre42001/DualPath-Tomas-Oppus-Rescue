// Scene evidence only: never transform a selfie or its server-bound face proof.
const PHOTO_TYPES = new Set(['image/jpeg', 'image/png', 'image/webp']);
const EXTENSIONS = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' };

const decodePhoto = (file) => new Promise((resolve, reject) => {
    const image = new Image();
    const url = URL.createObjectURL(file);
    let timer;
    const close = () => {
        clearTimeout(timer);
        image.onload = image.onerror = null;
        image.src = '';
        URL.revokeObjectURL(url);
    };
    image.onload = () => {
        clearTimeout(timer);
        // Browser image decoding applies camera EXIF orientation before drawing.
        resolve({ image, width: image.naturalWidth, height: image.naturalHeight, close });
    };
    image.onerror = () => { close(); reject(new Error('Photo could not be decoded.')); };
    timer = setTimeout(() => { close(); reject(new Error('Photo preparation timed out.')); }, 10000);
    image.src = url;
});

const encodePhoto = (canvas, type, quality) => new Promise((resolve) => {
    const finish = blob => { clearTimeout(timer); resolve(blob); };
    const timer = setTimeout(() => finish(null), 3000);
    try { canvas.toBlob(finish, type, quality); } catch { finish(null); }
});

export async function prepareScenePhoto(file, {
    maxDimension = 1920, minimumBytes = 256 * 1024, quality = 0.84,
    decode = decodePhoto, createCanvas = () => document.createElement('canvas'),
    encode = encodePhoto,
} = {}) {
    if (!(file instanceof File) || !PHOTO_TYPES.has(file.type) || file.size <= minimumBytes) return file;
    let decoded, canvas;
    try {
        decoded = await decode(file);
        const { image, width, height } = decoded;
        if (!Number.isFinite(width) || !Number.isFinite(height) || width < 1 || height < 1
            || Math.max(width, height) <= maxDimension) return file;

        const scale = maxDimension / Math.max(width, height);
        canvas = createCanvas();
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        const context = canvas.getContext('2d', { alpha: file.type !== 'image/jpeg' });
        if (!context) return file;
        // The whole oriented image is drawn without cropping, stretching or upscaling.
        context.drawImage(image, 0, 0, canvas.width, canvas.height);
        // Keep PNG/WebP transparency rather than flattening evidence onto a new background.
        const blob = await encode(canvas, file.type, quality);
        if (!(blob instanceof Blob) || !PHOTO_TYPES.has(blob.type) || blob.size === 0 || blob.size >= file.size) return file;
        const stem = file.name.replace(/\.[^.]+$/, '') || 'scene';
        return new File([blob], `${stem}.${EXTENSIONS[blob.type]}`, { type: blob.type, lastModified: file.lastModified });
    } catch {
        // Unsupported decoders, formats and low-memory devices keep the selected original.
        return file;
    } finally {
        decoded?.close?.();
        if (canvas) { canvas.width = 0; canvas.height = 0; }
    }
}

const replaceInputFile = (input, file) => {
    try {
        if (typeof DataTransfer !== 'function') return false;
        const transfer = new DataTransfer();
        transfer.items.add(file);
        input.files = transfer.files;
        return input.files?.[0]?.size === file.size && input.files[0].name === file.name;
    } catch {
        return false;
    }
};

// One coordinator owns both capture/upload inputs. An older decode must never
// replace a newer choice, and a retry must keep the exact prepared File.
export function createScenePhotoPreparer({
    prepare = prepareScenePhoto, replace = replaceInputFile,
    onBusy = () => {}, onReady = () => {},
} = {}) {
    const prepared = new WeakSet();
    let generation = 0, pending = false;
    return {
        get pending() { return pending; },
        async select(input) {
            const token = ++generation;
            const original = input?.files?.[0] ?? null;
            if (!(original instanceof File) || prepared.has(original)) {
                pending = false; onBusy(false); onReady(original);
                return original;
            }
            pending = true; onBusy(true);
            let result;
            try { result = await prepare(original); } catch { result = original; }
            if (token !== generation) return null;
            if (input?.files?.[0] !== original) {
                pending = false; onBusy(false); onReady(input?.files?.[0] ?? null);
                return null;
            }
            let selected = original;
            if (result instanceof File && result !== original && replace(input, result)) {
                selected = input.files[0];
            }
            prepared.add(selected);
            pending = false; onBusy(false); onReady(selected);
            // Autosave, restored drafts and FormData must see this same payload.
            if (selected !== original) input.dispatchEvent(new Event('change', { bubbles: true }));
            return selected;
        },
        cancel() { generation++; pending = false; onBusy(false); },
    };
}
