import { createLocalVideoTrack, Track } from 'livekit-client';
import { cameraCaptureOptions } from './call-media-quality.js';

const abortCamera = () => new DOMException('Camera operation changed.', 'AbortError');

export function supportsNativeCameraBlur(track, platform = globalThis) {
    return Boolean(platform.MediaStreamTrackProcessor && platform.MediaStreamTrackGenerator
        && track?.getCapabilities?.().backgroundBlur?.includes(true));
}

// Publish a gated output. If an OS setting changes, even before the
// configurationchange notification arrives, subsequent frames are dropped.
export async function nativeCameraBlur(track, onFrame, onFailure, platform = globalThis) {
    if (!supportsNativeCameraBlur(track, platform)) throw new Error('Native blur unavailable');
    await track.applyConstraints({ ...track.getConstraints(), backgroundBlur: { exact: true } });
    const active = () => track.getSettings().backgroundBlur === true;
    if (!active()) throw new Error('Camera did not enable native blur');
    const input = new platform.MediaStreamTrackProcessor({ track });
    const output = new platform.MediaStreamTrackGenerator({ kind: 'video' });
    const controller = new AbortController();
    let warmed = false;
    const check = () => { if (!active()) onFailure(); };
    track.addEventListener('configurationchange', check);
    track.addEventListener('ended', onFailure);
    input.readable.pipeThrough(new TransformStream({
        transform(frame, sink) {
            if (!active() || controller.signal.aborted) {
                frame.close();
                onFailure();
            } else if (!warmed) {
                warmed = true;
                frame.close();
            } else {
                sink.enqueue(frame);
                onFrame();
            }
        },
    })).pipeTo(output.writable, { signal: controller.signal })
        .then(() => { if (!controller.signal.aborted) onFailure(); }, () => { if (!controller.signal.aborted) onFailure(); });
    return {
        track: output,
        stop() {
            track.removeEventListener('configurationchange', check);
            track.removeEventListener('ended', onFailure);
            controller.abort();
            output.stop();
        },
    };
}

// Keep SDK tracks, processors and timers outside Alpine's reactive proxies.
export function callCameraTracks(config, rawRoom, capture = createLocalVideoTrack, platform = globalThis) {
    let revision = 0;
    let sending = null;
    let replacingInput = null;
    const loading = new Set();

    function release(item) {
        if (!item || item.stopped) return;
        item.stopped = true;
        clearInterval(item.watchdog);
        item.native?.stop();
        item.output?.removeEventListener('ended', item.fail);
        if (item.output) item.output.enabled = false;
        item.local.detach();
        item.local.stop();
    }

    function cancelPending() {
        revision++;
        for (const item of loading) release(item);
        // LiveKit can expose the new sender while its replacement is still pending.
        replacingInput?.stop();
        replacingInput = null;
    }

    async function stopSending(component, participant) {
        const track = participant?.getTrackPublication?.(Track.Source.Camera)?.track;
        if (track?.mediaStreamTrack) track.mediaStreamTrack.enabled = false;
        release(sending);
        sending = null;
        component.cameraOn = false;
        if (track) {
            track.stop();
            await participant.unpublishTrack(track);
        }
    }

    async function captureCamera(component, blurred, deviceId, current, profile = component.effectiveCameraProfile) {
        const options = cameraCaptureOptions(profile);
        if (deviceId) options.deviceId = { exact: deviceId };
        const local = await capture(options);
        const item = { local, output: null, stopped: false };
        loading.add(item);
        try {
            if (!current()) throw abortCamera();
            const raw = local.mediaStreamTrack;
            if (!blurred) {
                item.output = raw;
                return item;
            }
            if (config.cameraEffectsEnabled === false) throw new Error('Native blur unavailable');
            let lastFrame = 0;
            let frames = 0;
            item.native = await nativeCameraBlur(raw, () => {
                lastFrame = Date.now();
                frames++;
            }, () => {
                if (item.fail) item.fail();
                else release(item);
            }, platform);
            item.output = item.native.track;
            if (!current() || item.stopped) {
                item.native?.stop();
                local.stop();
                throw abortCamera();
            }
            const readyBy = Date.now() + 6000;
            // Only publish once the protected output is producing frames.
            while (!item.stopped && frames < 2 && Date.now() < readyBy) {
                if (!current()) throw abortCamera();
                await new Promise(resolve => setTimeout(resolve, 40));
            }
            if (!current() || item.stopped || frames < 2 || !item.output || item.output === raw) throw abortCamera();
            item.fail = () => {
                if (item.stopped) return;
                if (item !== sending) return release(item);
                void stopSending(component, rawRoom(component.room)?.localParticipant).catch(() => {});
                component.toast(config.labels.effectFailed, 'warning');
            };
            item.output.addEventListener('ended', item.fail);
            item.watchdog = setInterval(() => {
                if (Date.now() - lastFrame > 3500) item.fail();
            }, 1000);
            return item;
        } catch (error) {
            release(item);
            throw error;
        } finally {
            loading.delete(item);
        }
    }

    return {
        cameraBlurRequested: false,

        cameraBlurAvailable() {
            if (config.cameraEffectsEnabled === false) return false;
            if (this.cameraBlurRequested) return true;
            if (!this.cameraOn) return false;
            const track = sending?.local.mediaStreamTrack
                ?? rawRoom(this.room)?.localParticipant.getTrackPublication?.(Track.Source.Camera)?.track?.mediaStreamTrack;
            return supportsNativeCameraBlur(track, platform);
        },

        async setCameraBlur(enabled) {
            if (!this.canControlMedia || this.cameraBusy || this.profileBusy || this.audioOnly
                || this.cameraBlurRequested === enabled || (enabled && !this.cameraBlurAvailable())) return;
            this.cameraBlurRequested = enabled;
            if (!this.cameraOn) return;

            const room = rawRoom(this.room);
            const generation = this.connectionGeneration;
            this.cameraBusy = true;
            try {
                // Stop the previous image before enabling a different privacy setting.
                await this.disableCamera(room, { unpublish: true });
                if (!this.isActiveRoom(room, generation) || !this.canControlMedia || this.audioOnly) return;
                await this.enableTrack('camera');
            } catch (error) {
                if (this.isActiveRoom(room, generation)) {
                    this.toast(enabled ? config.labels.effectFailed : this.deviceErrorLabel(error, 'camera'), 'warning');
                }
            } finally {
                if (this.isActiveRoom(room, generation)) {
                    this.syncLocalMediaState(room);
                    this.cameraBusy = false;
                }
            }
        },

        async publishBlurredCamera(room, connection) {
            const request = revision;
            const current = () => request === revision && this.isActiveRoom(room, connection) && this.canPublish
                && this.cameraBlurRequested && !this.audioOnly && !this.leaving && !this.failed;
            if (!current()) throw abortCamera();
            const item = await captureCamera(this, true, '', current);
            try {
                if (!current() || item.stopped) throw abortCamera();
                sending = item;
                const publication = await room.localParticipant.publishTrack(item.output, { source: Track.Source.Camera });
                if (!current() || item.stopped) {
                    await room.localParticipant.unpublishTrack(publication.track);
                    throw abortCamera();
                }
            } catch (error) {
                if (item === sending) sending = null;
                release(item);
                throw error;
            }
        },

        async disableCamera(room, { unpublish = false } = {}) {
            cancelPending();
            if (unpublish || sending || this.cameraProfileChanging) await stopSending(this, room.localParticipant);
            else await room.localParticipant.setCameraEnabled(false);
        },

        async replaceCameraProfile(room, connection, publication, profile) {
            const participant = room.localParticipant;
            const track = publication.track;
            const previous = sending;
            const previousOutput = track.mediaStreamTrack;
            const request = revision;
            const current = () => request === revision && this.isActiveRoom(room, connection)
                && this.canControlMedia && this.cameraOn && !this.audioOnly
                && !publication.isMuted && participant.getTrackPublication(Track.Source.Camera)?.track === track
                && sending === previous && !previous?.stopped;
            if (!current() || track.getProcessor?.() || (previous && previous.output !== previousOutput)) throw abortCamera();
            const deviceId = previous?.local.mediaStreamTrack.getSettings?.().deviceId
                || previousOutput.getSettings?.().deviceId || '';
            const next = await captureCamera(this, this.cameraBlurRequested, deviceId, current, profile);
            // Keep the candidate under lifecycle control until the SDK finishes replacing
            // the sender. Closing the room or losing permission stops it even mid-swap.
            loading.add(next);
            try {
                if (!current() || next.stopped) throw abortCamera();
                if (!previous) replacingInput = previousOutput;
                await track.replaceTrack(next.output, { userProvidedTrack: true });
                if (!current() || next.stopped) throw abortCamera();
                sending = next;
                if (previous) release(previous);
                else previousOutput.stop();
            } catch (error) {
                // The SDK may reject after changing the sender. Never restart a
                // replacement from raw capture or bring back a superseded camera.
                if (track.mediaStreamTrack === next.output || track.sender?.track === next.output) {
                    if (current()) {
                        await stopSending(this, participant);
                    }
                    if (previous && sending === previous) {
                        release(previous);
                        sending = null;
                    } else if (!previous) {
                        previousOutput.stop();
                    }
                }
                throw error;
            } finally {
                if (replacingInput === previousOutput) replacingInput = null;
                loading.delete(next);
                if (sending !== next) release(next);
            }
        },

        disposeCameraTracks() {
            cancelPending();
            release(sending);
            sending = null;
        },
    };
}
