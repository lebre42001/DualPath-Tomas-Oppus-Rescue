import test from 'node:test';
import assert from 'node:assert/strict';
import { prepareScenePhoto, createScenePhotoPreparer } from '../../resources/js/scene-photo.js';

const photo = (name = 'scene.jpg', type = 'image/jpeg', size = 1024 * 1024) =>
    new File([new Uint8Array(size)], name, { type, lastModified: 1700000000000 });
const turn = () => new Promise(resolve => setImmediate(resolve));

function renderer({ width = 4032, height = 3024, type = 'image/jpeg', bytes = 120000 } = {}) {
    const calls = { drawings: [], encodings: [], contexts: [], closed: 0 };
    const image = {};
    const canvas = {
        width: 0, height: 0,
        getContext: (kind, options) => {
            calls.contexts.push({ kind, options });
            return { drawImage: (...args) => calls.drawings.push(args) };
        },
    };
    return {
        calls, canvas, image,
        options: {
            decode: async () => ({ image, width, height, close: () => calls.closed++ }),
            createCanvas: () => canvas,
            encode: async (target, mime, quality) => {
                calls.encodings.push({ width: target.width, height: target.height, mime, quality });
                return new Blob([new Uint8Array(bytes)], { type });
            },
        },
    };
}

test('a large scene JPEG is reduced to 1920px using the whole frame and a smaller upload', async () => {
    const original = photo(), f = renderer();
    const result = await prepareScenePhoto(original, f.options);
    assert.notEqual(result, original);
    assert.equal(result.size, 120000);
    assert.equal(result.type, 'image/jpeg');
    assert.equal(result.name, 'scene.jpg');
    assert.equal(result.lastModified, original.lastModified);
    assert.deepEqual(f.calls.encodings, [{ width: 1920, height: 1440, mime: 'image/jpeg', quality: 0.84 }]);
    assert.deepEqual(f.calls.drawings, [[f.image, 0, 0, 1920, 1440]], 'No crop rectangle or extra transform is used');
    assert.equal(f.calls.closed, 1);
    assert.equal(f.canvas.width, 0, 'Release the backing canvas after encoding');
    assert.equal(f.canvas.height, 0);
});

test('decoded portrait orientation and panoramic aspect ratios are retained without cropping', async () => {
    for (const [width, height, expected] of [[2250, 4000, [1080, 1920]], [8000, 1000, [1920, 240]]]) {
        const f = renderer({ width, height });
        await prepareScenePhoto(photo(), f.options);
        assert.deepEqual(f.calls.drawings[0], [f.image, 0, 0, ...expected]);
    }
});

test('already small uploads bypass decoding and already resized drafts are not repeatedly re-encoded', async () => {
    let decoded = 0;
    const small = photo('small.jpg', 'image/jpeg', 120000);
    assert.equal(await prepareScenePhoto(small, { decode: () => { decoded++; throw new Error(); } }), small);
    assert.equal(decoded, 0);
    const f = renderer({ width: 1920, height: 1440 });
    const resized = photo();
    assert.equal(await prepareScenePhoto(resized, f.options), resized);
    assert.equal(f.calls.encodings.length, 0);
    assert.equal(f.calls.closed, 1);
});

test('PNG transparency is retained and a supported browser fallback format has the correct extension', async () => {
    const png = renderer({ type: 'image/png' });
    const result = await prepareScenePhoto(photo('evidence.png', 'image/png'), png.options);
    assert.equal(result.type, 'image/png');
    assert.equal(result.name, 'evidence.png');
    assert.deepEqual(png.calls.contexts, [{ kind: '2d', options: { alpha: true } }]);
    assert.equal(png.calls.encodings[0].mime, 'image/png');

    const webpFallback = renderer({ type: 'image/png' });
    const fallback = await prepareScenePhoto(photo('evidence.webp', 'image/webp'), webpFallback.options);
    assert.equal(webpFallback.calls.encodings[0].mime, 'image/webp');
    assert.equal(fallback.type, 'image/png');
    assert.equal(fallback.name, 'evidence.png');
});

test('video, animated or unsupported image formats remain unchanged', async () => {
    for (const [name, type] of [['video.mp4', 'video/mp4'], ['animated.gif', 'image/gif'], ['camera.heic', 'image/heic']]) {
        const original = photo(name, type);
        assert.equal(await prepareScenePhoto(original, { decode: () => assert.fail('Unsupported files must not be decoded') }), original);
    }
});

test('decode/encode failures, unsupported canvases and larger output keep the selected original', async () => {
    const original = photo();
    assert.equal(await prepareScenePhoto(original, { decode: async () => { throw new Error('Unsupported decoder'); } }), original);
    for (const output of [null, new Blob([]), new Blob([new Uint8Array(original.size + 1)], { type: 'image/jpeg' }), new Blob(['unexpected'], { type: 'image/unknown' })]) {
        const f = renderer();
        assert.equal(await prepareScenePhoto(original, { ...f.options, encode: async () => output }), original);
        assert.equal(f.calls.closed, 1);
        assert.equal(f.canvas.width, 0);
    }
    const f = renderer();
    f.canvas.getContext = () => null;
    assert.equal(await prepareScenePhoto(original, f.options), original);
    assert.equal(f.calls.closed, 1);
});

test('the browser canvas encoder uses the requested format and keeps originals when encoding is unavailable', async () => {
    for (const mode of ['encoded', 'null', 'throws']) {
        const original = photo(), f = renderer(), encodings = [];
        f.canvas.toBlob = (callback, type, quality) => {
            encodings.push({ type, quality });
            if (mode === 'throws') throw new Error('Canvas encoding is not supported');
            callback(mode === 'null' ? null : new Blob(['encoded scene'], { type }));
        };
        const { encode, ...options } = f.options;
        const result = await prepareScenePhoto(original, options);
        assert.deepEqual(encodings, [{ type: 'image/jpeg', quality: 0.84 }]);
        assert.equal(result === original, mode !== 'encoded');
        assert.equal(f.calls.closed, 1);
        assert.equal(f.canvas.width, 0);
    }
});

test('temporary decoding URLs and handlers are released on successful decode and decode error', async t => {
    const before = { Image: globalThis.Image, create: URL.createObjectURL, revoke: URL.revokeObjectURL };
    t.after(() => {
        if (before.Image === undefined) delete globalThis.Image; else globalThis.Image = before.Image;
        URL.createObjectURL = before.create; URL.revokeObjectURL = before.revoke;
    });
    for (const fail of [false, true]) {
        const images = [], revoked = [];
        globalThis.Image = class {
            constructor() { this.naturalWidth = 4000; this.naturalHeight = 3000; images.push(this); }
            set src(value) { this.value = value; if (value) queueMicrotask(() => fail ? this.onerror?.() : this.onload?.()); }
        };
        URL.createObjectURL = () => 'blob:temporary-decoder';
        URL.revokeObjectURL = value => revoked.push(value);
        const original = photo(), f = renderer();
        const { decode, ...options } = f.options;
        const result = await prepareScenePhoto(original, options);
        assert.equal(result === original, fail);
        assert.deepEqual(revoked, ['blob:temporary-decoder']);
        assert.equal(images[0].value, '');
        assert.equal(images[0].onload, null);
        assert.equal(images[0].onerror, null);
    }
});

class Input extends EventTarget {
    constructor(file) { super(); this.files = file ? [file] : []; }
}
const assign = (input, file) => { input.files = [file]; return true; };

test('capture/upload replacement publishes one exact File to preview, autosave and retry FormData', async () => {
    const original = photo(), optimized = photo('scene.jpg', 'image/jpeg', 120000);
    const input = new Input(original), previews = [], snapshots = [], states = [];
    let preparations = 0;
    const preparation = createScenePhotoPreparer({
        prepare: async () => { preparations++; return optimized; }, replace: assign,
        onReady: file => previews.push(file), onBusy: busy => states.push(busy),
    });
    input.addEventListener('change', () => { snapshots.push(input.files[0]); void preparation.select(input); });
    const pending = preparation.select(input);
    assert.equal(preparation.pending, true);
    assert.equal(await pending, optimized);
    assert.equal(preparation.pending, false);
    assert.equal(input.files[0], optimized);
    assert.equal(previews.at(-1), optimized);
    assert.deepEqual(snapshots, [optimized]);
    assert.equal(await preparation.select(input), optimized, 'Retry does not re-encode the same File');
    assert.equal(preparations, 1);
    assert.equal(states.at(-1), false);
    const body = new FormData(); body.append('evidence', input.files[0]);
    assert.equal(body.get('evidence'), optimized);
});

test('a late decode cannot replace a newer photo selected through the other input', async () => {
    const capture = new Input(photo('first.jpg')), upload = new Input(photo('second.jpg'));
    const pending = [], previews = [];
    const preparation = createScenePhotoPreparer({ prepare: file => new Promise(resolve => pending.push({ file, resolve })), replace: assign,
        onReady: file => previews.push(file) });
    const first = preparation.select(capture);
    capture.files = []; // The form clears the inactive capture input on upload.
    const second = preparation.select(upload);
    const replacement = photo('second.jpg', 'image/jpeg', 120000);
    pending[1].resolve(replacement);
    assert.equal(await second, replacement);
    pending[0].resolve(photo('first.jpg', 'image/jpeg', 100000));
    assert.equal(await first, null);
    assert.deepEqual(capture.files, []);
    assert.equal(upload.files[0], replacement);
    assert.deepEqual(previews, [replacement]);
});

test('unsupported file-input replacement keeps the original consistent with previews and saved drafts', async () => {
    const original = photo(), input = new Input(original), previews = [];
    let changes = 0;
    input.addEventListener('change', () => changes++);
    const preparation = createScenePhotoPreparer({ prepare: async () => photo('optimized.jpg', 'image/jpeg', 100000),
        replace: () => false, onReady: file => previews.push(file) });
    assert.equal(await preparation.select(input), original);
    assert.equal(input.files[0], original);
    assert.equal(previews.at(-1), original);
    assert.equal(changes, 0);
});

test('the browser DataTransfer adapter replaces only the selected scene input and emits its save event', async t => {
    const previous = globalThis.DataTransfer;
    t.after(() => {
        if (previous === undefined) delete globalThis.DataTransfer; else globalThis.DataTransfer = previous;
    });
    globalThis.DataTransfer = class {
        constructor() { this.files = []; this.items = { add: file => this.files.push(file) }; }
    };
    const input = new Input(photo()), optimized = photo('prepared.jpg', 'image/jpeg', 100000);
    let changes = 0;
    input.addEventListener('change', event => { changes++; assert.equal(event.bubbles, true); });
    const preparation = createScenePhotoPreparer({ prepare: async () => optimized });
    assert.equal(await preparation.select(input), optimized);
    assert.equal(input.files[0], optimized);
    assert.equal(changes, 1);
});

test('navigation cancels stale publication while leaving the photo available for a later retry', async () => {
    const original = photo(), input = new Input(original), pending = [], previews = [];
    const preparation = createScenePhotoPreparer({ prepare: () => new Promise(resolve => pending.push(resolve)), replace: assign,
        onReady: file => previews.push(file) });
    const abandoned = preparation.select(input);
    preparation.cancel();
    pending[0](photo('late.jpg', 'image/jpeg', 100000));
    assert.equal(await abandoned, null);
    assert.equal(input.files[0], original);
    assert.equal(preparation.pending, false);
    assert.deepEqual(previews, []);
    const retry = preparation.select(input), optimized = photo('scene.jpg', 'image/jpeg', 120000);
    pending[1](optimized);
    assert.equal(await retry, optimized);
    await turn();
    assert.equal(input.files[0], optimized);
});
