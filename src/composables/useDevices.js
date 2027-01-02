/*!
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createSharedComposable } from '@vueuse/core'
import createHark from 'hark'
import { computed, onScopeDispose, ref, watch } from 'vue'
import { PARTICIPANT } from '../constants.ts'
import { useSoundsStore } from '../stores/sounds.js'
import attachMediaStream from '../utils/attachmediastream.js'
import TrackToStream from '../utils/media/pipeline/TrackToStream.js'
import VirtualBackground from '../utils/media/pipeline/VirtualBackground.js'
import { callParticipantsAudioPlayer, mediaDevicesManager } from '../utils/webrtc/index.js'

/** Permissions bitmask of each active subscriber */
const subscribersPermissions = []
const videoElement = ref(null)

/**
 * Composable to manage local audio/video devices (microphone and camera).
 *
 * This is a shared composable — all callers access the same instance.
 * Permissions are managed per-subscriber via subscribeToDevices(permissions)
 * and unsubscribeFromDevices(permissions). The combined (OR) permissions
 * of all current subscribers determine which media streams are allowed and started.
 *
 * @return {{[key:string]: Function|import('vue').Ref|import('vue').ComputedRef}}
 */
export const useDevices = createSharedComposable(function() {
	// Internal variables
	let initialized = false
	let pendingGetUserMediaAudioCount = 0
	let pendingGetUserMediaVideoCount = 0
	let startingRequestsCount = 0
	let combinedRequest = null

	const soundsStore = useSoundsStore()

	const hark = ref(null)
	const videoTrackToStream = ref(null)

	window.OCA.Talk.mediaDevicesManager = mediaDevicesManager

	// Public refs
	const currentVolume = ref(-100)
	const currentThreshold = ref(-100)
	const virtualBackground = ref(null)
	const audioStream = ref(null)
	const audioStreamError = ref(null)
	const videoStream = ref(null)
	const videoStreamError = ref(null)
	const audioStreamPending = ref(false)
	const videoStreamPending = ref(false)
	const microphonePermission = ref(undefined)
	const cameraPermission = ref(undefined)
	const permissionStatuses = []

	const permissionsQueried = Promise.all([
		queryPermission('microphone', microphonePermission),
		queryPermission('camera', cameraPermission),
	])

	const devices = computed(() => {
		return mediaDevicesManager.attributes.devices
	})

	const devicesEnumerated = computed(() => {
		return mediaDevicesManager.attributes.devicesEnumerated
	})

	const audioInputId = computed({
		get() {
			return mediaDevicesManager.attributes.audioInputId
		},
		set(value) {
			mediaDevicesManager.set('audioInputId', value)
		},
	})

	const audioPreviewAvailable = computed(() => {
		return !!audioInputId.value && !!audioStream.value
	})

	const audioStreamInputId = computed(() => {
		if (!audioStream.value) {
			return null
		}
		const audioTracks = audioStream.value.getAudioTracks()
		return audioTracks.length < 1 ? null : audioTracks[0].getSettings().deviceId
	})

	const audioOutputId = computed({
		get() {
			return mediaDevicesManager.attributes.audioOutputId
		},
		set(value) {
			mediaDevicesManager.set('audioOutputId', value)
		},
	})

	const audioOutputSupported = computed(() => {
		return mediaDevicesManager.isAudioOutputSelectSupported
	})

	const videoInputId = computed({
		get() {
			return mediaDevicesManager.attributes.videoInputId
		},
		set(value) {
			mediaDevicesManager.set('videoInputId', value)
		},
	})

	const videoPreviewAvailable = computed(() => {
		return !!videoInputId.value && !!videoStream.value
	})

	const videoStreamInputId = computed(() => {
		if (!videoStream.value) {
			return null
		}
		const videoTracks = videoStream.value.getVideoTracks()
		return videoTracks.length < 1 ? null : videoTracks[0].getSettings().deviceId
	})

	watch(audioInputId, () => {
		if (initialized) {
			updateAudioStream()
		}
	})

	watch(audioOutputId, (deviceId) => {
		if (initialized && deviceId !== undefined) {
			soundsStore.setGeneralAudioOutput(deviceId)

			if (callParticipantsAudioPlayer) {
				callParticipantsAudioPlayer.setGeneralAudioOutput(deviceId)
			}
		}
	})

	watch(videoInputId, () => {
		if (initialized) {
			updateVideoStream()
		}
	})

	// Access can be granted later in the browser settings, without a new request
	watch(microphonePermission, (permission) => {
		if (initialized && permission === 'granted' && audioStreamError.value && !audioStreamPending.value) {
			updateAudioStream()
		}
	})

	watch(cameraPermission, (permission) => {
		if (initialized && permission === 'granted' && videoStreamError.value && !videoStreamPending.value) {
			updateVideoStream()
		}
	})

	/**
	 * Called for shared composable when all subscribers are unmounted
	 */
	onScopeDispose(() => {
		permissionStatuses.forEach((status) => {
			status.onchange = null
		})
		stopDevices()
	})

	/**
	 * Query the browser permission state and keep it updated
	 *
	 * @param {string} name permission name
	 * @param {import('vue').Ref} state ref to update
	 */
	async function queryPermission(name, state) {
		try {
			const permissionStatus = await navigator.permissions.query({ name })
			state.value = permissionStatus.state
			permissionStatus.onchange = () => {
				state.value = permissionStatus.state
			}
			permissionStatuses.push(permissionStatus)
		} catch {
			// Permission name is not supported by the browser
		}
	}

	/**
	 * Subscribe element to device changes
	 * If at least one component instance is subscribed, initialize devices
	 * Streams are started based on the combined (OR) permissions of all subscribers
	 *
	 * @param {number} permissions - requested permission (for call - attendee check, for device preview - MAX_DEFAULT)
	 * @public
	 */
	function subscribeToDevices(permissions = PARTICIPANT.PERMISSIONS.MAX_DEFAULT) {
		subscribersPermissions.push(permissions)
		if (!initialized) {
			initializeDevices()
		} else {
			// A new subscriber may request additional media access
			startPermittedStreams()
		}
	}

	/**
	 * Unsubscribe element from device changes
	 * If no more component instances are subscribed, stop devices
	 * If reduced permissions no longer allow a stream, that stream should be stopped
	 *
	 * @param {number} permissions bitmask, must match the value passed to subscribeToDevices
	 * @public
	 */
	function unsubscribeFromDevices(permissions = PARTICIPANT.PERMISSIONS.MAX_DEFAULT) {
		const index = subscribersPermissions.indexOf(permissions)
		if (index === -1) {
			console.error('Attempt to unsubscribe from devices with unknown permissions')
			return
		}

		subscribersPermissions.splice(index, 1)
		if (subscribersPermissions.length === 0) {
			stopDevices()
			return
		}

		// Stop streams no longer permitted by any remaining subscriber
		stopForbiddenStreams()
	}

	/**
	 * Update the permissions of one of existing subscribers.
	 * Starts streams newly permitted by the updated permissions,
	 * and stops streams no longer permitted by any subscriber.
	 *
	 * @param {number} oldPermissions bitmask passed to subscribeToDevices originally (from watcher)
	 * @param {number} newPermissions updated bitmask value (e.g. from attendee object)
	 * @public
	 */
	function updateSubscriptionPermissions(oldPermissions, newPermissions) {
		const index = subscribersPermissions.indexOf(oldPermissions)
		if (index === -1) {
			console.error('Attempt to update permissions for unknown subscription')
			return
		}

		subscribersPermissions[index] = newPermissions

		if (!initialized) {
			return
		}

		startPermittedStreams()
		stopForbiddenStreams()
	}

	/**
	 * Start streams that are permitted and not yet running
	 */
	function startPermittedStreams() {
		if (hasAudioPermission() && !audioStream.value && !pendingGetUserMediaAudioCount) {
			updateAudioStream()
		}
		if (hasVideoPermission() && !videoStream.value && !pendingGetUserMediaVideoCount) {
			updateVideoStream()
		}
	}

	/**
	 * Stop streams that are no longer permitted by any subscriber
	 */
	function stopForbiddenStreams() {
		if (!hasAudioPermission()) {
			stopAudioStream()
		}
		if (!hasVideoPermission()) {
			stopVideoStream()
		}
	}

	/**
	 * Get combined permissions of all active subscribers (bitwise OR)
	 */
	function getEffectivePermissions() {
		return subscribersPermissions.reduce((acc, p) => acc | p, 0)
	}

	/**
	 * Checks whether any subscriber allows publishing audio
	 */
	function hasAudioPermission() {
		return !!(getEffectivePermissions() & PARTICIPANT.PERMISSIONS.PUBLISH_AUDIO)
	}

	/**
	 * Checks whether any subscriber allows publishing video
	 */
	function hasVideoPermission() {
		return !!(getEffectivePermissions() & PARTICIPANT.PERMISSIONS.PUBLISH_VIDEO)
	}

	/**
	 * Start tracking device events (audio and video)
	 *
	 * @public
	 */
	function initializeDevices() {
		// Check if has been initialized
		if (initialized) {
			return
		} else {
			initialized = true
		}

		if (!mediaDevicesManager.isSupported()) {
			// DOMException constructor is not supported in Internet Explorer,
			// so a plain object is used instead.
			audioStreamError.value = {
				message: 'MediaDevicesManager is not supported',
				name: 'NotSupportedError',
			}
			videoStreamError.value = {
				message: 'MediaDevicesManager is not supported',
				name: 'NotSupportedError',
			}
		}

		virtualBackground.value = new VirtualBackground()
		// The virtual background should be enabled and disabled as needed by components
		virtualBackground.value.setEnabled(false)

		videoTrackToStream.value = new TrackToStream()
		videoTrackToStream.value.addInputTrackSlot('video')

		virtualBackground.value.connectTrackSink('default', videoTrackToStream.value, 'video')

		mediaDevicesManager.enableDeviceEvents()
		updateAudioStream()
		updateVideoStream()

		if (mediaDevicesManager.attributes.audioOutputId !== soundsStore.audioOutputDeviceId) {
			soundsStore.setGeneralAudioOutput(mediaDevicesManager.attributes.audioOutputId)
		}
	}

	/**
	 * Force enumerate devices (audio and video)
	 *
	 * @public
	 */
	function updateDevices() {
		mediaDevicesManager._updateDevices()
	}

	/**
	 * Update preference counters for devices (audio and video)
	 *
	 * @param {string} kind the kind of the input stream to update ('audioinput', 'audiooutput' or 'videoinput')
	 * @public
	 */
	function updatePreferences(kind) {
		mediaDevicesManager.updatePreferences(kind)
	}

	/**
	 * Stop tracking device events (audio and video)
	 *
	 * @public
	 */
	function stopDevices() {
		// Check if has been initialized
		if (!initialized) {
			return
		} else {
			initialized = false
		}

		stopAudioStream()
		stopVideoStream()
		mediaDevicesManager.disableDeviceEvents()

		videoTrackToStream.value = null

		if (virtualBackground.value) {
			virtualBackground.value.destroy()
			virtualBackground.value = null
		}

		videoElement.value = null
	}

	/**
	 * Set audio stream, start listening speaking events
	 *
	 * @param {MediaStream|null} stream audio stream
	 */
	function setAudioStream(stream) {
		audioStream.value = stream
		if (!stream) {
			return
		}

		hark.value = createHark(stream)
		hark.value.on('volume_change', (volume, volumeThreshold) => {
			currentVolume.value = volume
			currentThreshold.value = volumeThreshold
		})
	}

	/**
	 * Stop and remove audio stream
	 */
	function stopAudioStream() {
		if (!audioStream.value) {
			return
		}

		audioStream.value.getTracks().forEach((track) => track.stop())
		audioStream.value = null
		audioStreamError.value = null

		if (hark.value) {
			hark.value.off('volume_change')
			hark.value.stop()
			hark.value = null
		}
	}

	/**
	 * Reset an update counter and update audio stream if needed
	 */
	function resetPendingGetUserMediaAudioCount() {
		const shouldUpdateAgain = pendingGetUserMediaAudioCount > 1
		pendingGetUserMediaAudioCount = 0
		audioStreamPending.value = false
		if (shouldUpdateAgain) {
			updateAudioStream()
		}
	}

	/**
	 * Reset an update counter and update audio stream if needed
	 *
	 * @param {import('vue').Ref} video element ref to attach track to
	 */
	function registerVideoElement(video) {
		videoElement.value = video
		// Attach video stream to the new element
		if (videoElement.value && videoStream.value) {
			setVideoStream(videoStream.value)
		}
	}

	/**
	 * Request a stream for a single kind of device
	 * If access to both kinds has to be prompted, they are requested together, so the browser shows a single prompt
	 *
	 * @param {'audio'|'video'} kind the kind of the stream to request
	 * @return {Promise<MediaStream>}
	 */
	async function requestStream(kind) {
		startingRequestsCount++
		await permissionsQueried
		if (startingRequestsCount === 2 && microphonePermission.value === 'prompt' && cameraPermission.value === 'prompt') {
			combinedRequest = mediaDevicesManager.getUserMedia({ audio: true, video: true })
				.finally(() => {
					combinedRequest = null
				})
		}
		startingRequestsCount--

		if (!combinedRequest) {
			return mediaDevicesManager.getUserMedia({ [kind]: true })
		}

		try {
			const stream = await combinedRequest
			return new MediaStream(kind === 'audio' ? stream.getAudioTracks() : stream.getVideoTracks())
		} catch (error) {
			if (error.name === 'NotAllowedError') {
				throw error
			}
			// One of the devices is not available, but the other one might be
			return mediaDevicesManager.getUserMedia({ [kind]: true })
		}
	}

	/**
	 * Update audio stream
	 *
	 * @param {boolean} force whether to force the update (e.g. due to constraints change)
	 */
	function updateAudioStream(force = false) {
		if (!mediaDevicesManager.isSupported()) {
			return
		}

		if (!hasAudioPermission()) {
			return
		}

		if (!force && audioStreamInputId.value && audioStreamInputId.value === audioInputId.value) {
			return
		}
		if (pendingGetUserMediaAudioCount) {
			pendingGetUserMediaAudioCount++
			return
		}
		// When the audio input device changes the previous stream must be
		// stopped before a new one is requested, as for example currently
		// Firefox does not support having two different audio input devices
		// active at the same time:
		// https://bugzilla.mozilla.org/show_bug.cgi?id=1468700
		stopAudioStream()

		if (audioInputId.value === null || audioInputId.value === undefined) {
			return
		}
		pendingGetUserMediaAudioCount = 1
		audioStreamPending.value = true

		requestStream('audio')
			.then((stream) => {
				audioStreamError.value = null
				if (!initialized) {
					// The promise was fulfilled once the stream is no
					// longer needed, so just discard it.
					stream.getTracks().forEach((track) => track.stop())
				} else {
					setAudioStream(stream)
				}
			})
			.catch((error) => {
				console.error('Error getting audio stream: ' + error.name + ': ' + error.message)
				audioStreamError.value = error
				setAudioStream(null)
			})
			.finally(() => {
				resetPendingGetUserMediaAudioCount()
			})
	}

	/**
	 * Set video stream and virtual background, attach to <video> element
	 *
	 * @param {MediaStream|null} stream video stream
	 */
	function setVideoStream(stream) {
		videoStream.value = stream
		// check if <video> element is mounted
		if (!videoElement.value) {
			return
		}
		if (!stream) {
			virtualBackground.value._setInputTrack('default', null)
			return
		}

		virtualBackground.value._setInputTrack('default', videoStream.value.getVideoTracks()[0])

		const options = { autoplay: true, mirror: true, muted: true }
		attachMediaStream(videoTrackToStream.value.getStream(), videoElement.value, options)
	}

	/**
	 * Stop and remove video stream
	 */
	function stopVideoStream() {
		virtualBackground.value._setInputTrack('default', null)
		if (!videoStream.value) {
			return
		}

		videoStream.value.getTracks().forEach((track) => track.stop())
		videoStream.value = null
		videoStreamError.value = null

		// check if <video> element is mounted
		if (videoElement.value) {
			videoElement.value.srcObject = null
		}
	}

	/**
	 * Reset an update counter and update video stream if needed
	 */
	function resetPendingGetUserMediaVideoCount() {
		const shouldUpdateAgain = pendingGetUserMediaVideoCount > 1
		pendingGetUserMediaVideoCount = 0
		videoStreamPending.value = false
		if (shouldUpdateAgain) {
			updateVideoStream()
		}
	}

	/**
	 * Update video stream
	 */
	function updateVideoStream() {
		if (!mediaDevicesManager.isSupported()) {
			return
		}

		if (!hasVideoPermission()) {
			return
		}

		if (videoStreamInputId.value && videoStreamInputId.value === videoInputId.value) {
			return
		}
		if (pendingGetUserMediaVideoCount) {
			pendingGetUserMediaVideoCount++
			return
		}

		// Video stream is stopped too to avoid potential issues similar to
		// the audio ones (see "updateAudioStream").
		stopVideoStream()

		if (videoInputId.value === null || videoInputId.value === undefined) {
			return
		}

		pendingGetUserMediaVideoCount = 1
		videoStreamPending.value = true

		requestStream('video')
			.then((stream) => {
				videoStreamError.value = null
				if (!initialized) {
					// The promise was fulfilled once the stream is no
					// longer needed, so just discard it.
					stream.getTracks().forEach((track) => track.stop())
				} else {
					setVideoStream(stream)
				}
			})
			.catch((error) => {
				console.error('Error getting video stream: ' + error.name + ': ' + error.message)
				videoStreamError.value = error
				setVideoStream(null)
			})
			.finally(() => {
				resetPendingGetUserMediaVideoCount()
			})
	}

	return {
		devices,
		updateDevices,
		currentVolume,
		currentThreshold,
		audioPreviewAvailable,
		videoPreviewAvailable,
		audioInputId,
		audioOutputId,
		videoInputId,
		audioOutputSupported,
		updateAudioStream,
		subscribeToDevices,
		unsubscribeFromDevices,
		updateSubscriptionPermissions,
		// MediaDevicesPreview only
		audioStream,
		audioStreamError,
		videoStream,
		videoStreamError,
		// MediaSettings only
		devicesEnumerated,
		audioStreamPending,
		videoStreamPending,
		microphonePermission,
		cameraPermission,
		startPermittedStreams,
		updatePreferences,
		virtualBackground,
		registerVideoElement,
	}
})
