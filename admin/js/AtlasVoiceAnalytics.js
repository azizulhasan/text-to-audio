import * as FingerprintJS from './analytics/fingerprint.js';
import {getUserAddress} from "./tts/utilities";
// TTS-345: renew an expired nonce from a page-cached post before /track is sent.
import RestNonce from './tts/RestNonce.js';

class AtlasVoiceAnalytics {
    constructor(postId = '') {
        this.userId = ttsObj.user_id;
        this.apiUrl = ttsObj.api_url + ttsObj.api_namespace + '/' + ttsObj.api_version + '/track'; // Replace with your backend API URL
        this.postId = postId
        this.sessionData = this.getSessionData();
        this._startTimeTracking = false;
        this.listeningLengthInterval = null;

        // Progress milestone tracking
        this._audioDuration = 0;
        this._currentTime = 0;
        this._milestones = {
            '25_percent': false,
            '50_percent': false,
            '75_percent': false
        };

        // TTS-236: Idempotent beforeunload listener.
        // Multiple analytics instances used to attach their own listeners,
        // causing N parallel POSTs to /track on page unload. Now we attach
        // exactly ONE global listener that fires the most recent active instance.
        window.__tta_active_analytics = this;
        if (!window.__tta_beforeunload_attached) {
            window.__tta_beforeunload_attached = true;
            window.addEventListener('beforeunload', function () {
                if (window.__tta_active_analytics) {
                    window.__tta_active_analytics.sendSessionData();
                }
            });
        }

        // TTS-306: fingerprinting and the device-info write used to run here
        // unconditionally, so a site with listening analytics switched OFF
        // still generated a persistent visitor id and stored browser, OS,
        // device type, language and timezone in the visitor's localStorage.
        // Nothing is collected unless the same gate the events already use
        // says yes.
        if (this.shouldTrackAnalyticsData()) {
            if (this.userId == '0') {
                this.getUniqueUserId();
            }
            this.trackDeviceInfo();
        }
    }


    /**
     * Admins only (ttsObj.review_signal): a full play shows the player works on
     * this site, which the review request waits for. Sent at most once a day
     * per browser; visitors never send it.
     */
    static sendReviewSignal() {
        if (!window?.ttsObj?.review_signal) {
            return;
        }
        const today = new Date().toISOString().slice(0, 10);
        try {
            if (window.localStorage.getItem('atlasvoice_review_signal') === today) {
                return;
            }
            window.localStorage.setItem('atlasvoice_review_signal', today);
        } catch (e) {
            // Storage blocked: the server still counts one play per day.
        }
        fetch(ttsObj.api_url + ttsObj.api_namespace + '/' + ttsObj.api_version + '/review-signal', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-WP-Nonce': ttsObj.rest_nonce},
        }).catch(() => {});
    }

    get startTimeTracking() {
        return this._startTimeTracking;
    }

    set startTimeTracking(value) {
        this._startTimeTracking = value;
        this.trackListeningLength();
    }

    handleStartTimeTracking(value) {
        this.trackListeningLength()
    }

    trackInit() {
        // TTS-306: addEvent() below is gated, but getUniqueUserId() was not.
        if (this.userId == '0' && this.shouldTrackAnalyticsData()) {
            this.getUniqueUserId();
        }
        this.addEvent('init');
    }

    trackPlay() {
        this.startTimeTracking = true;
        this.#refreshNonceBeforeUnload();
        this.addEvent('play');
    }

    /**
     * TTS-345: /track is only sent when the page closes (sendBeacon or a
     * keepalive fetch), which can neither read a 403 nor retry. A page served
     * from a page cache can carry a nonce WordPress has already expired, so
     * renew it once per page while the visitor is still here; both senders
     * read ttsObj.rest_nonce at send time.
     *
     * Logged-out visitors only: the renewal route hands out a logged-out
     * nonce, which would break a logged-in user's requests, and logged-in
     * users are not served cached pages anyway.
     */
    #refreshNonceBeforeUnload() {
        if (AtlasVoiceAnalytics.nonceRefreshed || window?.ttsObj?.is_logged_in || !this.shouldTrackAnalyticsData()) {
            return;
        }
        AtlasVoiceAnalytics.nonceRefreshed = true;
        RestNonce.renew();
    }

    trackPause() {
        this.startTimeTracking = false;
        this.addEvent('pause');
    }

    trackResume() {
        this.startTimeTracking = true;
        this.addEvent('resume');
    }

    trackEnd() {
        this.startTimeTracking = false;
        AtlasVoiceAnalytics.sendReviewSignal();
        this.addEvent('end');
        // Reset milestones for next play
        this.resetMilestones();
    }

    /**
     * Set the total duration of the audio
     * @param {number} duration - Duration in seconds
     */
    setAudioDuration(duration) {
        this._audioDuration = duration;
    }

    /**
     * Track progress and fire milestone events at 25%, 50%, 75%
     * @param {number} currentTime - Current playback time in seconds
     */
    trackProgress(currentTime) {
        if (!this._audioDuration || this._audioDuration <= 0) return;

        this._currentTime = currentTime;
        const progressPercent = (currentTime / this._audioDuration) * 100;

        // Track 25% milestone
        if (progressPercent >= 25 && !this._milestones['25_percent']) {
            this._milestones['25_percent'] = true;
            this.addEvent('25_percent');
        }

        // Track 50% milestone
        if (progressPercent >= 50 && !this._milestones['50_percent']) {
            this._milestones['50_percent'] = true;
            this.addEvent('50_percent');
        }

        // Track 75% milestone
        if (progressPercent >= 75 && !this._milestones['75_percent']) {
            this._milestones['75_percent'] = true;
            this.addEvent('75_percent');
        }
    }

    /**
     * Reset milestones for a new playback session
     */
    resetMilestones() {
        this._milestones = {
            '25_percent': false,
            '50_percent': false,
            '75_percent': false
        };
    }

    /**
     * Track download event
     */
    trackDownload() {
        this.addEvent('download');
    }


    trackListeningLength() {
        if (this.startTimeTracking) {
            if (!this.listeningLengthInterval) {
                this.listeningLengthInterval = setInterval(() => {

                    let sessionData = this.getSessionData();
                    if (sessionData?.listening_length) {
                        this.listeningLength = sessionData?.listening_length?.length
                    }

                    this.listeningLength += 1; // Default tracking interval of 5 seconds
                    this.addEvent('time');
                }, 1000);
            }
        } else {
            clearInterval(this.listeningLengthInterval);
            this.listeningLengthInterval = null;
            // Add the total listening length to session data when tracking stops
            if(this.startTimeTracking) {
                this.addEvent('time');
            }
            this.listeningLength = 0; // Reset the listening length for the next session
        }
    }


    getSessionData() {
        const sessionData = sessionStorage.getItem('atlasVoice_analytics_data');
        return sessionData ? JSON.parse(sessionData) : {};
    }

    saveSessionData() {
        sessionStorage.setItem('atlasVoice_analytics_data', JSON.stringify(this.sessionData));
    }

    sendSessionData_old() {
        if (!this.shouldTrackAnalyticsData()) {
            return;
        }

        this.sessionData = this.getSessionData()

        if (Object.keys(this.sessionData)?.length === 0) return;
        fetch(this.apiUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-NONCE': window?.ttsObj?.rest_nonce,
            },
            body: JSON.stringify({
                analytics: this.sessionData,
                post_id: this.postId,
                user_id: this.userId,
                other_data: {}
            }),
        });
        sessionStorage.removeItem('atlasVoice_analytics_data'); // Clear the session data after sending
        sessionStorage.removeItem('atlasVoice_analytics_is_initiated'); // Clear the session data after sending
        window.hasAtlasVoiceAnalyticsBeforeUnloadListener = false;
    }

    sendSessionData() {
        if (!this.shouldTrackAnalyticsData()) return;

        const sessionData = this.getSessionData();
        if (Object.keys(sessionData).length === 0) return;

        const payload = {
            analytics: sessionData,
            post_id: this.postId,
            user_id: this.userId,
            other_data: {},
            rest_nonce: window?.ttsObj?.rest_nonce
        };

        // Convert to JSON once
        const jsonData = JSON.stringify(payload);

        // --- Browser Detection ---
        const userAgent = navigator.userAgent.toLowerCase();
        const isFirefox = userAgent.includes('firefox');
        const isSafari = /^((?!chrome|android).)*safari/i.test(navigator.userAgent);

        // --- 1️⃣ Use sendBeacon for Firefox/Safari ---
        if (navigator.sendBeacon && (isFirefox || isSafari)) {
            try {
                const blob = new Blob([jsonData], { type: 'application/json' });
                const success = navigator.sendBeacon(this.apiUrl, blob);

                if (success) {
                    sessionStorage.removeItem('atlasVoice_analytics_data');
                    sessionStorage.removeItem('atlasVoice_analytics_is_initiated');
                }
            } catch (e) {
                console.warn('sendBeacon failed, fallback to fetch()', e);
                this._sendSessionDataWithFetch(jsonData); // fallback
            }
        }

        // --- 2️⃣ Use normal fetch for Chrome / Edge / others ---
        else {
            this._sendSessionDataWithFetch(jsonData);
        }

        window.hasAtlasVoiceAnalyticsBeforeUnloadListener = false;
    }

// ✅ Helper: Fallback fetch sender
    _sendSessionDataWithFetch(jsonData) {
        fetch(this.apiUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-NONCE': window?.ttsObj?.rest_nonce || ''
            },
            body: jsonData,
            keepalive: true // 👈 ensures fetch tries to finish even during unload
        }).catch(err => console.error('Fetch error:', err))
            .finally(() => {
                sessionStorage.removeItem('atlasVoice_analytics_data');
                sessionStorage.removeItem('atlasVoice_analytics_is_initiated');
            });
    }


    async getUniqueUserId() {
        let userId = this.userId;
        if (this.userId == '0') {
            // Initialize the agent at application startup.
            // If you're using an ad blocker or Brave/Firefox, this import will not work.
            // Please use the NPM package instead: https://t.ly/ORyXk
            /**
             * chrome desktop logged in      :       c22574275fc8a2fb843ffbf953e1052c
             * Chrome dekstop incognito mode :       c22574275fc8a2fb843ffbf953e1052c
             * Firefox desktop not logged in :       fa5adde2cf549ab409591706ebb01c46
             * Edge desktop not logged in    :       de807730a48f78ab5fe12e68277b2c0d
             */
            let fpPromise = FingerprintJS.load()
            // Get the visitor identifier when you need it.

            await fpPromise.then(fp => fp.get())
                .then(result => {
                    // This is the visitor identifier:
                    userId = result.visitorId
                })
        }

        this.userId = userId

    }

    addEvent(eventType, data = {}) {
        if (!this.shouldTrackAnalyticsData()) {
            return;
        }
        let eventData = {}

        if(eventType === 'device_info') {
            this.sessionData[eventType] = data;
            this.saveSessionData();
            return;
        }
        if (this.sessionData?.[eventType]) {
            let eventCount = this.sessionData?.[eventType]?.count;
            eventData = {
                count: eventCount + 1,
                timestamp: new Date().toISOString(),
                ...data,
            };
        } else {
            eventData = {
                count: 1,
                timestamp: new Date().toISOString(),
                ...data,
            };
        }

        this.sessionData[eventType] = eventData;
        this.saveSessionData();

    }

    /**
     * if multiple post data should be track
     * @param eventType
     * @param data
     */
    addEvent_new(eventType, data = {}) {
        // Initialize post data if not already set
        if (!this.sessionData[this.postId]) {
            this.sessionData[this.postId] = {};
        }

        // Initialize event type data if not already set
        if (!this.sessionData[this.postId][eventType]) {
            this.sessionData[this.postId][eventType] = {count: 0};
        }

        // Increment the event count and merge any additional data
        this.sessionData[this.postId][eventType].count += 1;
        this.sessionData[this.postId][eventType] = {
            ...this.sessionData[this.postId][eventType],
            ...data,
        };

        // Save session data
        this.saveSessionData();
    }



    async trackDeviceInfo() {
        // TTS-247: opt-in flag for any listener-location data (city / country
        // / region). Flag lives in the existing ttsObj.settings.analytics
        // envelope. When off, we (1) skip the /geolocation round-trip,
        // (2) blank country/city/region on the device_info payload even
        // though getDeviceData() may have inferred a country from the
        // browser timezone, and (3) blank the same fields on any stale
        // localStorage cache from when the toggle was previously on.
        const geoEnabled = typeof ttsObj !== 'undefined'
            && ttsObj.settings
            && ttsObj.settings.analytics
            && ttsObj.settings.analytics.tts_show_listener_location;

        const stripLocation = (info) => {
            if (info && typeof info === 'object') {
                info.country = null;
                info.city = null;
                info.region = null;
                // TTS-306: getDeviceData() reads exact coordinates when the
                // site already holds geolocation permission. They survived
                // this strip, so they stayed in localStorage and reached
                // /track even with listener location switched off.
                info.location = null;
            }
            return info;
        };

        let storedDeviceInfo = localStorage.getItem('atlasVoice_stored_device_info');
        storedDeviceInfo = JSON.parse(storedDeviceInfo);
        if (storedDeviceInfo) {
            if (!geoEnabled) {
                stripLocation(storedDeviceInfo);
                localStorage.setItem('atlasVoice_stored_device_info', JSON.stringify(storedDeviceInfo));
                this.addEvent('device_info', storedDeviceInfo);
                return;
            }
            // Geo is on but the cache was written while it was off (or the
            // server returned "Unknown"): treat as a cache miss so we
            // re-fetch /geolocation and fill the fields.
            const hasLocation = storedDeviceInfo.country || storedDeviceInfo.city || storedDeviceInfo.region;
            if (hasLocation) {
                this.addEvent('device_info', storedDeviceInfo);
                return;
            }
        }

        const deviceInfo = await this.getDeviceData().then(info => info);

        if (geoEnabled) {
            const geoData = await this.#fetchGeolocation();
            if (geoData) {
                if (geoData.city && geoData.city !== 'Unknown') {
                    deviceInfo.city = geoData.city;
                }
                if (geoData.country && geoData.country !== 'Unknown') {
                    deviceInfo.country = geoData.country;
                }
                if (geoData.region) {
                    deviceInfo.region = geoData.region;
                }
            }
        } else {
            stripLocation(deviceInfo);
        }

        localStorage.setItem('atlasVoice_stored_device_info', JSON.stringify(deviceInfo));

        this.addEvent('device_info', deviceInfo);
    }

    /**
     * getDeviceData()
     * Collects only information that does NOT require explicit user consent,
     * and will collect geolocation ONLY if permission is already granted (no prompt).
     *
     * Returns: Promise resolving to an object with discovered properties.
     *
     * NOTE: It's impossible to read a user's "device name" (e.g., "John's iPhone")
     * from standard browser APIs — browsers do not expose that for privacy reasons.
     * This function infers device/OS/browser from available hints (userAgent / userAgentData).
     *
     * Usage:
     *   getDeviceData().then(data => console.log(data));
     */
    async  getDeviceData() {

        const result = {
            // user agent / hints
            browserName: null,
            browserVersion: null,
            browser: null,

            // platform / OS / device type
            platform: navigator.platform || null,
            deviceType: null, // 'mobile' | 'tablet' | 'desktop' | 'unknown'
            architecture: null,

            // language / timezone
            language: navigator.language || null,
            timeZone: this.#getTimeZone(),

            // location (only if permission already granted; will NOT prompt)
            location: null, // {latitude, longitude, accuracy, timestamp} or null

            // Country from timezone (fallback), city will be populated from server-side geolocation
            country: this.#country(),
            city: null,
            region: null,
        };



        // Parse a best-effort browser name & version from userAgent or userAgentData
        (function parseBrowser() {
            // Prefer userAgentData.brands if available
            // if (result.userAgentData && Array.isArray(result.userAgentData.brands) && result.userAgentData.brands.length) {
            //     // take the highest-ranking brand (best-effort)
            //     const brand = result.userAgentData.brands[result.userAgentData.brands.length - 1];
            //     if (brand) {
            //         result.browserName = brand.brand || null;
            //         result.browserVersion = brand.version || null;
            //     }
            // }

            // Fallback: simple regex-based UA parsing (best-effort; not perfect)
            if (!result.browserName ) {
                const ua = window?.navigator?.userAgent;
                const browsers = [
                    { name: 'Edge', re: /Edg\/([0-9._]+)/ },
                    { name: 'Chrome', re: /Chrome\/([0-9._]+)/ },
                    { name: 'Firefox', re: /Firefox\/([0-9._]+)/ },
                    { name: 'Safari', re: /Version\/([0-9._]+).*Safari/ },
                    { name: 'Opera', re: /OPR\/([0-9._]+)/ },
                    { name: 'IE', re: /MSIE\s([0-9._]+)|Trident\/.*rv:([0-9._]+)/ }
                ];
                for (const b of browsers) {
                    const m = ua.match(b.re);
                    if (m) {
                        result.browser = b.name + '_' + m[1] || m[2] || null;
                        break;
                    }
                }
            }
        })();


        // Geolocation: ONLY read if permission is already granted (do not prompt)
        async function tryGetLocationIfAlreadyGranted() {
            if (!('permissions' in navigator) || !('geolocation' in navigator)) {
                return null;
            }

            try {
                // Some browsers may not support query({name:'geolocation'}) — wrap in try/catch
                const status = await navigator.permissions.query({ name: 'geolocation' });
                if (status && status.state === 'granted') {
                    // Safe to call getCurrentPosition — it will not prompt
                    return new Promise((resolve) => {
                        // set a reasonable short timeout in case of issues
                        const options = { enableHighAccuracy: false, maximumAge: 5 * 60 * 1000, timeout: 5000 };
                        navigator.geolocation.getCurrentPosition(
                            pos => {
                                resolve({
                                    latitude: pos.coords.latitude,
                                    longitude: pos.coords.longitude,
                                    accuracy: pos.coords.accuracy,
                                    timestamp: pos.timestamp
                                });
                            },
                            err => {
                                // If for some reason it fails, return null (but do NOT prompt)
                                resolve(null);
                            },
                            options
                        );
                    });
                } else {
                    // permission not granted — do not prompt
                    return null;
                }
            } catch (e) {
                // Permissions API not available or blocked — do nothing
                return null;
            }
        }

        try {
            const location = await tryGetLocationIfAlreadyGranted();
            if (location) result.location = location;
        } catch (e) {
            // ignore
        }


        function deviceOSInfo(userAgent = navigator.userAgent) {
            userAgent = userAgent.toLowerCase();

            let platform = 'Unknown';
            let deviceType = 'Desktop'; // default
            let architecture = '';

            // ===== WINDOWS =====
            if (userAgent.includes('windows')) {
                if (userAgent.includes('windows nt 10.0')) platform = 'Windows 10';
                else if (userAgent.includes('windows nt 11.0')) platform = 'Windows 11';
                else if (userAgent.includes('windows nt 6.3')) platform = 'Windows 8.1';
                else if (userAgent.includes('windows nt 6.2')) platform = 'Windows 8';
                else if (userAgent.includes('windows nt 6.1')) platform = 'Windows 7';
                else platform = 'Windows';

                if (userAgent.includes('win64') || userAgent.includes('x64') || userAgent.includes('wow64')) {
                    architecture = '64-bit';
                } else if (userAgent.includes('win32') || userAgent.includes('x86')) {
                    architecture = '32-bit';
                }
            }

            // ===== MAC / iOS =====
            else if (userAgent.includes('macintosh') || userAgent.includes('mac os')) {
                platform = 'macOS';
                if (userAgent.includes('arm') || userAgent.includes('apple')) {
                    architecture = 'Apple Silicon';
                } else {
                    architecture = 'Intel';
                }
            } else if (/iphone|ipad|ipod/.test(userAgent)) {
                platform = 'iOS';
                deviceType = /ipad/.test(userAgent) ? 'Tablet' : 'Mobile';
            }

            // ===== ANDROID =====
            else if (userAgent.includes('android')) {
                const versionMatch = userAgent.match(/android\s([\d\.]+)/);
                platform = versionMatch ? `Android ${versionMatch[1]}` : 'Android';
                deviceType = userAgent.includes('mobile') ? 'Mobile' : 'Tablet';
            }

            // ===== LINUX =====
            else if (userAgent.includes('linux')) {
                platform = 'Linux';
                if (userAgent.includes('x86_64')) architecture = '64-bit';
                else if (userAgent.includes('i686')) architecture = '32-bit';
            }

            // ===== Detect device type generally =====
            if (/mobi|android|iphone|ipod/i.test(userAgent)) {
                deviceType = 'Mobile';
            } else if (/ipad|tablet/i.test(userAgent)) {
                deviceType = 'Tablet';
            }

            // ===== Return clean structured data =====
            return {
                platform,        // e.g. "Windows 10"
                architecture,    // e.g. "64-bit"
                deviceType,      // e.g. "Desktop"
            };
        }
        const osIfo = deviceOSInfo()
        if(osIfo?.deviceType) {
            result.deviceType = osIfo.deviceType
        }

        if(osIfo?.platform) {
            result.platform = osIfo.platform
        }
        if(osIfo?.architecture) {
            result.architecture = osIfo.architecture
        }


        return result;
    }

    #getTimeZone() {
        return (typeof Intl === 'object' && Intl.DateTimeFormat) ? Intl.DateTimeFormat().resolvedOptions().timeZone : null;
    }
    #country(){
        const timeZone = this.#getTimeZone();
        let tzData = null;
        if(window?.ct) {
            tzData = ct.getTimezone(timeZone);
        }
        const countryData = tzData ? ct.getCountry(tzData.countries[0]) : null;

        return countryData ? countryData.name : 'Unknown';
    }

    /**
     * Fetch geolocation data (city/country) from server-side API
     * This uses the user's IP address to get accurate location data
     * @returns {Promise<{city: string, country: string, region: string}>}
     */
    async #fetchGeolocation() {
        try {
            const url = `${ttsObj.api_url}${ttsObj.api_namespace}/${ttsObj.api_version}/geolocation`;
            const request = () => fetch(url, {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-NONCE': window?.ttsObj?.rest_nonce || '',
                },
            });
            let response = await request();

            // TTS-345: an expired nonce from a page-cached post; renew it and retry once.
            if (403 === response.status && !window?.ttsObj?.is_logged_in) {
                const body = await response.clone().json().catch(() => null);
                if (RestNonce.isExpired(response.status, body) && await RestNonce.renew()) {
                    response = await request();
                }
            }

            if (!response.ok) {
                throw new Error('Geolocation API request failed');
            }

            const data = await response.json();

            if (data.status && data.data) {
                return data.data;
            }
        } catch (error) {
            console.warn('Failed to fetch geolocation:', error);
        }

        // Return fallback values
        return {
            city: 'Unknown',
            country: this.#country(),
            region: '',
        };
    }


    getReport(period) {
        // Fetch aggregated data from the backend for the given period
        // Period can be 'all_time', '7_days', '15_days', '30_days', etc.
        // Use "&" when the REST base already has a query string (plain-permalink
        // sites use index.php?rest_route=/…) so we don't emit a second "?".
        const base = `${this.apiUrl}/report`;
        const url = base + (base.includes('?') ? '&' : '?') + `period=${encodeURIComponent(period)}`;
        return fetch(url)
            .then(response => response.json());
    }

    shouldTrackAnalyticsData() {
        if (!window?.ttsObj?.settings?.analytics?.tts_enable_analytics) {
            return false;
        }

        const ids = window?.ttsObj?.settings?.analytics?.tts_trackable_post_ids;

        // No list configured → track everything.
        if (!ids || !ids.length) {
            return true;
        }

        // TTS-250: honor the "all" sentinel and any explicitly-listed post for
        // every user — no add-on gate. The free plugin is no longer capped to a
        // fixed number of trackable posts (wp.org Guideline 5: no artificial
        // limits on a shipped feature). Compare as strings since stored IDs may
        // be numbers while this.postId can be a string.
        const norm = ids.map((value) => String(value));

        return norm.includes('all') || norm.includes(String(this.postId));
    }
}

export default AtlasVoiceAnalytics;

/**
 * Load AtlasVoiceAnalytics after DOMContentLoaded if pro version exists.
 */
window.AtlasVoiceAnalytics = AtlasVoiceAnalytics;
