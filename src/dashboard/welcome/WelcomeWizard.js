import React, { useState, useCallback, useEffect, useRef } from 'react';
import { __ } from '@wordpress/i18n';
import { wizardFetch } from './wizardApi';
import { pickAtlasVoiceLanguage } from '../components/dashboard/listening/gttsLanguages';
import StepPostType from './steps/StepPostType';
import StepVoice from './steps/StepVoice';
import StepCustomize from './steps/StepCustomize';
import StepAnalytics from './steps/StepAnalytics';
import StepFinish from './steps/StepFinish';
import StepHearDifference from './steps/StepHearDifference';
import StepContentCheck from './steps/StepContentCheck';
import { atlasMcpWizardAction, finishButtonLabel, installAtlasMcp } from './atlasMcpInstall';

const TOTAL_STEPS = 6;

const wizardData = window.ttsWizardData || {};

/**
 * Fire-and-forget onboarding analytics event.
 * Never throws or blocks the wizard flow.
 */
const trackOnboardingEvent = (event, step = null, data = null) => {
    try {
        const body = { event };
        if (step !== null) body.step = step;
        if (data !== null) body.data = data;

        fetch(wizardData.api_url + 'onboarding-event', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': wizardData.nonce,
            },
            body: JSON.stringify(body),
        }).catch(() => {}); // silently ignore errors
    } catch {
        // never block the wizard
    }
};

/**
 * Main WelcomeWizard container.
 * Manages step navigation, aggregated state, and final save.
 * UI matches the Pro wizard layout: sticky header + progress bar + sticky footer.
 */
/**
 * TTS-320: the engine step 2 starts on — what the site uses now, or AtlasVoice
 * TTS (recommended) for a Free site still on the browser voice.
 */
const initialEngine = () => {
    const tts = wizardData.atlasvoice_tts || {};
    const player = Number(tts.playerId || 1);
    if (tts.connected && player === 3) {
        return 'tts';
    }
    const option = (wizardData.voice_options || []).find((o) => Number(o.player_id) === player);
    if (option) {
        return option.id;
    }
    return wizardData.is_atlasvoice_addon_functional ? 'browser' : 'tts';
};

/**
 * TTS-320: the player id the chosen engine uses.
 *
 * @param {string} engine
 * @param {Object} currentCustomize Saved customize settings.
 * @returns {number}
 */
const playerForEngine = (engine, currentCustomize) => {
    if (engine === 'tts') {
        return 3;
    }
    const option = (wizardData.voice_options || []).find((o) => o.id === engine);
    if (option) {
        return Number(option.player_id);
    }
    const current = Number((currentCustomize.buttonSettings || {}).id || 1);
    // Leaving AtlasVoice TTS or a Pro voice for the browser voice.
    return current === 1 || current === 2 ? current : 1;
};

const WelcomeWizard = () => {
    const [step, setStep] = useState(1);

    const [settings, setSettings] = useState({
        postType:
            (wizardData.current_settings &&
                wizardData.current_settings
                    .tta__settings_allow_listening_for_post_types &&
                wizardData.current_settings
                    .tta__settings_allow_listening_for_post_types[0]) ||
            'post',
    });

    const [listening, setListening] = useState({
        voice:
            (wizardData.current_listening &&
                wizardData.current_listening.tta__listening_voice) ||
            '',
        lang:
            (wizardData.current_listening &&
                wizardData.current_listening.tta__listening_lang) ||
            '',
        pitch:
            (wizardData.current_listening &&
                wizardData.current_listening.tta__listening_pitch) ||
            1,
        rate:
            (wizardData.current_listening &&
                wizardData.current_listening.tta__listening_rate) ||
            1,
        volume:
            (wizardData.current_listening &&
                wizardData.current_listening.tta__listening_volume) ||
            1,
        // TTS-320: the voice engine picked in step 2 and, for AtlasVoice TTS,
        // the connection details (nothing is sent before Connect and continue).
        engine: initialEngine(),
        email: wizardData.admin_email || '',
        consent: false,
        connectError: '',
    });
    const [connecting, setConnecting] = useState(false);
    const [ttsState, setTtsState] = useState(wizardData.atlasvoice_tts || {});

    const [customize, setCustomize] = useState({
        // TTS-258: the wizard's customize step always starts from a clean,
        // neutral player (white background, black text + border) regardless of
        // any previously saved customization, so the live preview is legible.
        backgroundColor: '#ffffff',
        color: '#000000',
        border_color: '#000000',
        borderRadius:
            (wizardData.current_customize &&
                wizardData.current_customize.borderRadius) ||
            '10',
    });

    const [analytics, setAnalytics] = useState({
        // Off by default: the owner turns listen tracking on when they want it.
        enableAnalytics: false,
        // TTS-250: track every post by default (the "all" sentinel); the free
        // plugin no longer caps the number of trackable posts.
        trackablePostIds: ['all'],
    });

    const [saving, setSaving] = useState(false);

    // Step 6: install/activate AtlasMCP on finish. Ticked by default (owner's
    // choice); the button says so ("Install and finish setup").
    const atlasMcpAction = atlasMcpWizardAction(wizardData.atlasmcp);
    const [installAtlasMcpChecked, setInstallAtlasMcpChecked] = useState(true);
    const [atlasMcpResult, setAtlasMcpResult] = useState(null);

    /** Track wizard start time for duration calculation. */
    const startTimeRef = useRef(Date.now());

    /** Fire wizard_started event on mount (fire-and-forget). */
    useEffect(() => {
        trackOnboardingEvent('wizard_started');
    }, []);

    /* ------------------------------------------------------------------ */
    /*  Finish handler — save all endpoints in parallel                    */
    /* ------------------------------------------------------------------ */
    const handleFinish = useCallback(async () => {
        setSaving(true);
        try {
            const currentSettings = wizardData.current_settings || {};
            const currentCustomize = wizardData.current_customize || {};

            const requests = [
                wizardFetch('settings-data', {
                    ...currentSettings,
                    tta__settings_allow_listening_for_post_types: [
                        settings.postType,
                    ],
                    tta_onboarding_completed: true,
                }),
                wizardFetch('listening', {
                    tta__listening_voice: listening.voice,
                    // AtlasVoice TTS reads in one of its own languages.
                    tta__listening_lang: listening.engine === 'tts'
                        ? (listening.ttsLang || pickAtlasVoiceLanguage(listening.lang || wizardData.site_locale))
                        : listening.lang,
                    tta__listening_pitch: listening.pitch,
                    tta__listening_rate: listening.rate,
                    tta__listening_volume: listening.volume,
                }),
                wizardFetch('customize', {
                    ...currentCustomize,
                    buttonSettings: {
                        ...(currentCustomize.buttonSettings || {}),
                        id: playerForEngine(listening.engine, currentCustomize),
                    },
                    backgroundColor: customize.backgroundColor,
                    color: customize.color,
                    border_color: customize.border_color,
                    borderRadius: customize.borderRadius,
                }),
            ];

            // Save analytics settings (uses 'analytics' param, not 'fields').
            const analyticsFormData = new FormData();
            analyticsFormData.append('analytics', JSON.stringify({
                tts_enable_analytics: analytics.enableAnalytics,
                tts_trackable_post_ids: analytics.enableAnalytics
                    ? analytics.trackablePostIds
                    : [],
            }));
            requests.push(
                fetch(window.ttsWizardData.api_url + 'save_analytics_settings', {
                    method: 'POST',
                    body: analyticsFormData,
                    headers: { 'X-WP-Nonce': window.ttsWizardData.nonce },
                }).then((r) => r.json())
            );

            await Promise.all(requests);

            // Settings are saved first, so a failed install never loses them.
            if (atlasMcpAction && installAtlasMcpChecked) {
                setAtlasMcpResult(await installAtlasMcp(
                    wizardData.atlasmcp,
                    wizardData.rest_root || '',
                    wizardData.nonce,
                    window.fetch.bind(window)
                ));
            }

            // Track wizard completion with duration (fire-and-forget).
            const timeSpent = Math.round((Date.now() - startTimeRef.current) / 1000);
            trackOnboardingEvent('wizard_completed', null, {
                time_spent_seconds: String(timeSpent),
            });

            setStep(TOTAL_STEPS + 1); // Go to finish step
        } catch (err) {
            // eslint-disable-next-line no-console
            console.error('Wizard save error:', err);
            alert(__('There was an error saving your settings. Please try again.', 'text-to-audio'));
        } finally {
            setSaving(false);
        }
    }, [settings, listening, customize, analytics, atlasMcpAction, installAtlasMcpChecked]);

    /* ------------------------------------------------------------------ */
    /*  Skip handler — mark onboarding complete and redirect               */
    /* ------------------------------------------------------------------ */
    const handleSkip = async () => {
        try {
            const currentSettings = wizardData.current_settings || {};
            await wizardFetch('settings-data', {
                ...currentSettings,
                tta_onboarding_completed: true,
            });
        } catch {
            // Even if save fails, redirect to dashboard
        }
        window.location.href = wizardData.dashboard_url || (wizardData.admin_url + '?page=text-to-audio');
    };

    /* ------------------------------------------------------------------ */
    /*  Navigation                                                        */
    /* ------------------------------------------------------------------ */
    /**
     * TTS-320: connect AtlasVoice TTS when leaving step 2 with it picked. The
     * wizard never waits for the email confirmation.
     *
     * @returns {Promise<boolean>} true to move on.
     */
    const connectAtlasVoiceTts = async () => {
        setConnecting(true);
        setListening((l) => ({ ...l, connectError: '' }));
        try {
            const res = await fetch(wizardData.api_url + 'atlasvoice_service', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': wizardData.nonce },
                body: JSON.stringify({ consent: true, email: listening.email }),
            });
            const json = await res.json();
            if (json && json.status) {
                setTtsState({ ...ttsState, connected: true, pending: !!(json.data && json.data.pendingApproval), playerId: 3 });
                return true;
            }
            const message = json && json.code === 'project_exists'
                ? __('This site is already connected to another AtlasVoice account. Finish setup with the browser voice, then move the site to your email in Listening.', 'text-to-audio')
                : (json && json.message) || __('Could not connect. Please try again.', 'text-to-audio');
            setListening((l) => ({ ...l, connectError: message }));
            return false;
        } catch (e) {
            setListening((l) => ({ ...l, connectError: __('Could not connect. Please try again.', 'text-to-audio') }));
            return false;
        } finally {
            setConnecting(false);
        }
    };

    const needsConnect = step === 2 && listening.engine === 'tts' && !ttsState.connected;
    const nextBlocked = needsConnect && (!listening.consent || !listening.email);

    const goNext = async () => {
        if (needsConnect && !(await connectAtlasVoiceTts())) {
            return;
        }

        // Track step completion (fire-and-forget).
        trackOnboardingEvent('step_completed', step);

        if (step === TOTAL_STEPS) {
            handleFinish();
        } else {
            setStep((s) => s + 1);
        }
    };

    const goBack = () => {
        if (step > 1) setStep((s) => s - 1);
    };

    /* ------------------------------------------------------------------ */
    /*  Next button label — descriptive per step                           */
    /* ------------------------------------------------------------------ */
    const getNextLabel = () => {
        if (step === TOTAL_STEPS) {
            return saving
                ? __('Saving...', 'text-to-audio')
                : finishButtonLabel(atlasMcpAction, installAtlasMcpChecked, __);
        }
        if (needsConnect) {
            return connecting
                ? __('Connecting…', 'text-to-audio')
                : __('Connect and continue', 'text-to-audio');
        }
        const labels = {
            1: __('Next: Choose Voice', 'text-to-audio'),
            2: __('Next: Hear the Difference', 'text-to-audio'),
            3: __('Next: Check Content', 'text-to-audio'),
            4: __('Next: Customize', 'text-to-audio'),
            5: __('Next: Analytics', 'text-to-audio'),
        };
        return labels[step] || __('Next', 'text-to-audio');
    };

    /* ------------------------------------------------------------------ */
    /*  Step rendering                                                     */
    /* ------------------------------------------------------------------ */
    const renderStep = () => {
        switch (step) {
            case 1:
                return (
                    <StepPostType
                        data={settings}
                        onChange={setSettings}
                    />
                );
            case 2:
                return (
                    <StepVoice
                        data={listening}
                        onChange={setListening}
                        ttsState={ttsState}
                    />
                );
            case 3:
                return (
                    <StepHearDifference
                        listening={listening}
                    />
                );
            case 4:
                return (
                    <StepContentCheck
                        postType={settings.postType}
                    />
                );
            case 5:
                return (
                    <StepCustomize
                        data={customize}
                        onChange={setCustomize}
                        listening={listening}
                    />
                );
            case 6:
                return (
                    <StepAnalytics
                        data={analytics}
                        onChange={setAnalytics}
                        selectedPostType={settings.postType}
                        atlasMcpAction={atlasMcpAction}
                        installAtlasMcp={installAtlasMcpChecked}
                        onInstallAtlasMcpChange={setInstallAtlasMcpChecked}
                    />
                );
            case TOTAL_STEPS + 1:
                return (
                    <StepFinish
                        selectedPostType={settings.postType}
                        listening={listening}
                        customize={customize}
                        analytics={analytics}
                        atlasMcpResult={atlasMcpResult}
                    />
                );
            default:
                return null;
        }
    };

    /* ------------------------------------------------------------------ */
    /*  Render                                                             */
    /* ------------------------------------------------------------------ */
    return (
        <div style={styles.wrapper}>
            {/* Header */}
            <div style={styles.header}>
                <div style={styles.headerInner}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '12px' }}>
                        <span style={styles.logo}>
                            {wizardData.logo_url ? (
                                <img
                                    src={wizardData.logo_url}
                                    alt="AtlasVoice"
                                    style={{ width: 24, height: 24 }}
                                />
                            ) : (
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M12 3C7.03 3 3 7.03 3 12s4.03 9 9 9 9-4.03 9-9-4.03-9-9-9zm0 16.2c-3.97 0-7.2-3.23-7.2-7.2S8.03 4.8 12 4.8s7.2 3.23 7.2 7.2-3.23 7.2-7.2 7.2zm-1.5-3.6l5.1-3.6-5.1-3.6v7.2z" fill="#FF7853"/>
                                </svg>
                            )}
                        </span>
                        <span style={styles.headerTitle}>
                            {__('AtlasVoice Setup', 'text-to-audio')}
                        </span>
                        {step <= TOTAL_STEPS && (
                            <span style={styles.stepBadge}>
                                {__('Step', 'text-to-audio')} {step} {__('of', 'text-to-audio')} {TOTAL_STEPS}
                            </span>
                        )}
                    </div>
                    {step <= TOTAL_STEPS && (
                        <button onClick={handleSkip} style={styles.skipBtn}>
                            {__('Skip Setup', 'text-to-audio')}
                        </button>
                    )}
                </div>
                {/* Progress bar */}
                {step <= TOTAL_STEPS && (
                    <div style={styles.progressTrack}>
                        <div style={{ ...styles.progressBar, width: `${(step / TOTAL_STEPS) * 100}%` }} />
                    </div>
                )}
            </div>

            {/* Content */}
            <div style={styles.content}>
                <div style={styles.contentInner}>
                    {renderStep()}
                </div>
            </div>

            {/* Footer (not shown on finish screen) */}
            {step <= TOTAL_STEPS && (
                <div style={styles.footer}>
                    <div style={styles.footerInner}>
                        {step > 1 ? (
                            <button onClick={goBack} style={styles.backBtn}>
                                &larr; {__('Back', 'text-to-audio')}
                            </button>
                        ) : <div />}
                        <button
                            onClick={goNext}
                            disabled={saving || connecting || nextBlocked}
                            style={{
                                ...styles.nextBtn,
                                opacity: saving || connecting || nextBlocked ? 0.6 : 1,
                            }}
                            onMouseEnter={(e) => { if (!saving) e.currentTarget.style.background = '#ff5533'; }}
                            onMouseLeave={(e) => { e.currentTarget.style.background = '#FF7853'; }}
                        >
                            {getNextLabel()} &rarr;
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
};

const styles = {
    wrapper: {
        minHeight: '100vh',
        background: '#f0f0f1',
        fontFamily: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif',
        display: 'flex',
        flexDirection: 'column',
    },
    header: {
        background: '#fff',
        borderBottom: '1px solid #dcdcde',
        position: 'sticky',
        top: 0,
        zIndex: 100,
    },
    headerInner: {
        maxWidth: '800px',
        margin: '0 auto',
        padding: '16px 24px',
        display: 'flex',
        justifyContent: 'space-between',
        alignItems: 'center',
    },
    headerTitle: {
        fontSize: '18px',
        fontWeight: 600,
        color: '#1d2327',
    },
    stepBadge: {
        fontSize: '13px',
        color: '#787c82',
        background: '#f0f0f1',
        padding: '4px 10px',
        borderRadius: '12px',
    },
    skipBtn: {
        background: 'none',
        border: 'none',
        color: '#787c82',
        cursor: 'pointer',
        fontSize: '13px',
        textDecoration: 'underline',
    },
    progressTrack: {
        height: '3px',
        background: '#dcdcde',
    },
    progressBar: {
        height: '100%',
        background: '#FF7853',
        transition: 'width 0.3s ease',
    },
    content: {
        flex: 1,
        padding: '40px 24px',
    },
    contentInner: {
        maxWidth: '720px',
        margin: '0 auto',
        background: '#fff',
        borderRadius: '8px',
        border: '1px solid #dcdcde',
        padding: '32px',
    },
    footer: {
        background: '#fff',
        borderTop: '1px solid #dcdcde',
        padding: '16px 24px',
        position: 'sticky',
        bottom: 0,
    },
    footerInner: {
        maxWidth: '720px',
        margin: '0 auto',
        display: 'flex',
        justifyContent: 'space-between',
        alignItems: 'center',
    },
    backBtn: {
        background: '#fff',
        border: '1px solid #dcdcde',
        borderRadius: '4px',
        padding: '8px 20px',
        cursor: 'pointer',
        fontSize: '14px',
        color: '#1d2327',
    },
    nextBtn: {
        background: '#FF7853',
        color: '#fff',
        border: 'none',
        borderRadius: '4px',
        padding: '10px 24px',
        cursor: 'pointer',
        fontSize: '14px',
        fontWeight: 500,
    },
    logo: {
        display: 'flex',
        alignItems: 'center',
    },
};

export default WelcomeWizard;
