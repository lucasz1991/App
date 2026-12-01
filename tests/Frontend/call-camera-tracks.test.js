import test from 'node:test';
import { callQualityControls } from '../../resources/js/call-media-quality.js';
import assert from 'node:assert/strict';
import { callCameraTracks, nativeCameraBlur, supportsNativeCameraBlur } from '../../resources/js/call-camera-tracks.js';

function camera() {
    const output = Object.assign(new EventTarget(), { enabled: true });
    const local = {
        mediaStreamTrack: output,
        stopped: false,
        stop() { output.stop(); },
        detach() {},
    };
    output.stop = () => { output.enabled = false; local.stopped = true; };
    return local;
}

function setup(capture, platform) {
    const config = { labels: { effectFailed: 'Effect paused' } };
    return Object.assign(callCameraTracks(config, value => value, capture, platform), {
        cameraOn: false, canPublish: true, canControlMedia: true, isActiveRoom: () => true, toast() {},
        deviceErrorLabel() { return 'Camera denied'; },
    });
}

test('a camera that is off stays off when blur is requested', async () => {
    const state = setup(() => assert.fail('Unexpected camera access'));
    await state.setCameraBlur(true);
    assert.equal(state.cameraBlurRequested, false);
    assert.equal(state.cameraOn, false);
});

test('a capture granted after leaving the room is stopped before publication', async () => {
    let grant;
    const pending = new Promise(resolve => { grant = resolve; });
    const room = { localParticipant: { publishTrack: () => assert.fail('Unexpected publication') } };
    const state = setup(() => pending);
    state.cameraBlurRequested = true;
    const operation = state.publishBlurredCamera(room, 1);
    state.disposeCameraTracks();
    const acquired = camera();
    grant(acquired);
    await assert.rejects(operation, { name: 'AbortError' });
    assert.equal(acquired.stopped, true);
});

test('blur can be changed during a call and losing blur turns off the camera immediately', async () => {
    const { state, captures, platform } = await activeCamera('original');
    try {
        assert.equal(state.cameraBlurAvailable(), true);
        await state.setCameraBlur(true);
        assert.equal(captures[0].local.stopped, true);
        assert.equal(captures.length, 2);
        const output = state.room.localParticipant.getTrackPublication().track.mediaStreamTrack;
        assert.ok(output instanceof platform.MediaStreamTrackGenerator);
        assert.equal(state.cameraOn, true);
        const raw = captures[1].local.mediaStreamTrack;
        raw.getSettings = () => ({ backgroundBlur: false });
        raw.dispatchEvent(new Event('configurationchange'));
        assert.equal(output.enabled, false);
        assert.equal(captures[1].local.stopped, true);
        assert.equal(state.cameraOn, false);
        assert.equal(state.cameraBlurRequested, true);
        await state.setCameraBlur(false);
        assert.equal(state.cameraBlurRequested, false);
        assert.equal(captures.length, 2);
    } finally {
        state.disposeCameraTracks();
    }
});

test('an unsupported native blur never publishes the original image', async () => {
    const input = camera();
    const state = setup(async () => input, {});
    const room = { localParticipant: { publishTrack: () => assert.fail('Unexpected publication') } };
    state.cameraBlurRequested = true;
    await assert.rejects(state.publishBlurredCamera(room, 1), /unavailable/);
    assert.equal(input.stopped, true);
    assert.equal(state.cameraBlurRequested, true);
});

test('native blur requires a real device capability, exact constraint and verified settings', async () => {
    const platform = { MediaStreamTrackProcessor: class {}, MediaStreamTrackGenerator: class {} };
    let requested;
    const source = Object.assign(new EventTarget(), {
        getCapabilities: () => ({ backgroundBlur: [true, false] }),
        getSettings: () => ({ backgroundBlur: false }),
        getConstraints: () => ({ width: 640 }),
        applyConstraints: async value => { requested = value; },
    });
    assert.equal(supportsNativeCameraBlur(source, platform), true);
    assert.equal(supportsNativeCameraBlur(source, {}), false);
    await assert.rejects(nativeCameraBlur(source, () => {}, () => {}, platform), /did not enable/);
    assert.deepEqual(requested, { width: 640, backgroundBlur: { exact: true } });
    source.getCapabilities = () => ({ backgroundBlur: [false] });
    assert.equal(supportsNativeCameraBlur(source, platform), false);
});

test('native output discards the first frame and each frame after loss of blur', async () => {
    let controller, active = true, failed = 0;
    const delivered = [], discarded = [];
    const platform = {
        MediaStreamTrackProcessor: class {
            readable = new ReadableStream({ start(ctl) { controller = ctl; } });
        },
        MediaStreamTrackGenerator: class {
            writable = new WritableStream({ write(frame) { delivered.push(frame.id); } });
            stop() {}
        },
    };
    const source = Object.assign(new EventTarget(), {
        getCapabilities: () => ({ backgroundBlur: [true] }),
        getSettings: () => ({ backgroundBlur: active }),
        getConstraints: () => ({}),
        applyConstraints: async () => {},
    });
    const native = await nativeCameraBlur(source, () => {}, () => { failed++; }, platform);
    const enqueue = async id => {
        controller.enqueue({ id, close() { discarded.push(id); } });
        await new Promise(done => setTimeout(done, 0));
    };
    await enqueue('initial');
    await enqueue('protected');
    active = false;
    await enqueue('unprotected');
    assert.deepEqual(delivered, ['protected']);
    assert.deepEqual(discarded, ['initial', 'unprotected']);
    assert.equal(failed, 1);
    native.stop();
});

async function activeCamera(mode) {
    const captures = [], swaps = [];
    let captureGate, swapGate, failBlur = false;
    const platform = {
        MediaStreamTrackProcessor: class {
            readable = new ReadableStream({ start(controller) {
                for (let i = 0; i < 3; i++) controller.enqueue({ close() {} });
            } });
        },
        MediaStreamTrackGenerator: class extends EventTarget {
            writable = new WritableStream();
            stop() {}
        },
    };
    const capture = async options => {
        const local = camera();
        let blurred = false;
        Object.assign(local.mediaStreamTrack, {
            getSettings: () => ({ deviceId: 'front-camera', backgroundBlur: blurred }),
            getCapabilities: () => ({ backgroundBlur: [false, true] }),
            getConstraints: () => ({}),
            async applyConstraints() { blurred = !failBlur; },
        });
        captures.push({ local, options });
        if (captureGate) await captureGate;
        return local;
    };
    let publication;
    const room = { localParticipant: {
        getTrackPublication: () => publication,
        async unpublishTrack(track) {
            assert.equal(publication.track, track);
            publication = undefined;
        },
        async publishTrack(output) {
            assert.equal(publication, undefined, 'The existing camera must be replaced in place');
            publication = { isMuted: false, track: {
                mediaStreamTrack: output,
                stop() { this.mediaStreamTrack.stop(); this.mediaStreamTrack.enabled = false; },
                async replaceTrack(candidate) {
                    swaps.push(candidate);
                    this.mediaStreamTrack = candidate;
                    if (swapGate) await swapGate;
                },
            } };
            return publication;
        },
    } };
    const state = Object.assign(setup(capture, platform), callQualityControls(value => value, {}), {
        room, connectionGeneration: 1, connected: true,
        syncLocalMediaState() { this.cameraOn = Boolean(publication && !publication.isMuted); },
        async enableTrack(kind) {
            assert.equal(kind, 'camera');
            if (this.cameraBlurRequested) return this.publishBlurredCamera(room, this.connectionGeneration);
            const local = await capture({});
            return room.localParticipant.publishTrack(local.mediaStreamTrack);
        },
        isActiveRoom(candidate, generation) { return candidate === this.room && generation === this.connectionGeneration; },
    });
    state.cameraBlurRequested = mode === 'blur';
    await state.enableTrack('camera');
    state.syncLocalMediaState();
    return {
        state, publication, captures, swaps, platform,
        delayCapture(promise) { captureGate = promise; },
        delaySwap(promise) { swapGate = promise; },
        rejectBlur() { failBlur = true; },
    };
}

for (const mode of ['original', 'blur']) {
    test(`active ${mode} camera switches profile while preserving mode, device and publication`, async () => {
        const { state, publication, captures, swaps, platform } = await activeCamera(mode);
        try {
            assert.equal(await state.applyCameraProfile('saver'), true);
            assert.equal(state.cameraProfile, 'auto');
            assert.equal(state.effectiveCameraProfile, 'saver');
            assert.deepEqual(captures[1].options, {
                resolution: { width: 640, height: 360, frameRate: 15 }, deviceId: { exact: 'front-camera' },
            });
            assert.equal(captures[0].local.stopped, true);
            assert.equal(captures[1].local.stopped, false);
            assert.equal(publication.track.mediaStreamTrack, swaps[0]);
            if (mode === 'blur') {
                assert.ok(swaps[0] instanceof platform.MediaStreamTrackGenerator);
                assert.notEqual(swaps[0], captures[1].local.mediaStreamTrack);
            } else {
                assert.equal(swaps[0], captures[1].local.mediaStreamTrack);
            }
            assert.equal(await state.changeCameraProfile('auto'), true);
            assert.equal(captures[2].options.resolution.height, 720);
            assert.equal(swaps.length, 2);
        } finally {
            state.disposeCameraTracks();
        }
    });
}

test('failed blur verification preserves the current protected sender', async () => {
    const { state, publication, swaps, captures, rejectBlur } = await activeCamera('blur');
    const oldOutput = publication.track.mediaStreamTrack;
    try {
        rejectBlur();
        assert.equal(await state.applyCameraProfile('saver'), false);
        assert.equal(publication.track.mediaStreamTrack, oldOutput);
        assert.equal(swaps.length, 0);
        assert.equal(captures[0].local.stopped, false);
        assert.equal(captures[1].local.stopped, true);
        assert.equal(state.effectiveCameraProfile, 'auto');
    } finally {
        state.disposeCameraTracks();
    }
});

test('a late profile capture after disconnect is discarded even if the room is reused', async () => {
    const { state, swaps, captures, delayCapture } = await activeCamera('original');
    let resume;
    delayCapture(new Promise(done => { resume = done; }));
    const pending = state.applyCameraProfile('saver');
    assert.equal(captures.length, 2);
    state.connectionGeneration++;
    state.disposeCameraTracks();
    resume();
    assert.equal(await pending, false);
    assert.equal(captures[1].local.stopped, true);
    assert.equal(swaps.length, 0);
    assert.equal(state.effectiveCameraProfile, 'auto');
});

for (const stage of ['capture', 'swap']) {
    test(`turning the camera off during profile ${stage} prevents a late camera restart`, async () => {
        const { state, swaps, captures, delayCapture, delaySwap } = await activeCamera('original');
        let resume;
        const gate = new Promise(resolve => { resume = resolve; });
        if (stage === 'capture') delayCapture(gate);
        else delaySwap(gate);
        const pending = state.applyCameraProfile('saver');
        await new Promise(resolve => setImmediate(resolve));
        await state.disableCamera(state.room);
        assert.equal(state.cameraOn, false);
        assert.equal(state.room.localParticipant.getTrackPublication(), undefined);
        if (stage === 'swap') assert.equal(swaps[0].enabled, false);
        resume();
        assert.equal(await pending, false);
        assert.equal(state.effectiveCameraProfile, 'auto');
        assert.equal(swaps.length, stage === 'capture' ? 0 : 1);
        assert.ok(captures.every(({ local }) => local.stopped));
        assert.equal(state.room.localParticipant.getTrackPublication(), undefined);
    });
}

test('revoking permission during sender replacement immediately stops both captures', async () => {
    const { state, swaps, captures, delaySwap } = await activeCamera('original');
    let resume;
    delaySwap(new Promise(done => { resume = done; }));
    const pending = state.applyCameraProfile('saver');
    await new Promise(done => setImmediate(done));
    assert.equal(swaps.length, 1);
    state.canPublish = false;
    state.canControlMedia = false;
    state.disposeCameraTracks();
    assert.equal(captures[0].local.stopped, true);
    assert.equal(captures[1].local.stopped, true);
    assert.equal(swaps[0].enabled, false);
    resume();
    assert.equal(await pending, false);
    assert.equal(state.effectiveCameraProfile, 'auto');
});
