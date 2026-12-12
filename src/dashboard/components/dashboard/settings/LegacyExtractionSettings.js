/**
 * Legacy Extraction Settings (TTS-238 — old system).
 *
 * The four pre-AtlasVoice CSS-based extraction fields:
 *   1. Include Content By CSS Selectors
 *   2. Exclude Content By CSS Selectors
 *   3. Exclude HTML Tags To Speak
 *   4. Exclude Texts To Speak
 *
 * Kept exactly as they were before the TTS-238 split. These fields drive
 * the legacy extraction pipeline (TTSProHelper.js getModifiedContent) and
 * continue to work untouched when opt-in is OFF.
 *
 * New-system equivalents live in AtlasVoiceSettings.js and will be built
 * out into a visual wizard in PR-B / PR-C.
 */
import React from "react";
import {__} from "@wordpress/i18n";
import {withQuery} from "../../context/utilities";
import {Form, Row, Col, OverlayTrigger, Tooltip, Button} from "react-bootstrap";
import Icon from "../../Icon";
import {ProLockIcon} from "./SettingsPrimitives";

/**
 * D26.4 — Open the AtlasVoiceSelector picker on a sample published post.
 * Hits the existing /step-rail/sample-url endpoint to find any recent
 * post, then opens it with `?atlasvoice_picker=1&scope=global`. Save
 * inside the picker writes back through /atlasvoice/save-rule (D26.2).
 */
async function openPickerForGlobal() {
    try {
        const apiRoot = (window.ttsObj && window.ttsObj.api_url) || "/wp-json/";
        const nonce   = (window.wpApiSettings && window.wpApiSettings.nonce)
            || (window.ttsObj && window.ttsObj.rest_nonce)
            || "";
        const r = await fetch(withQuery(apiRoot + "tta/v1/step-rail/sample-url", "scope=global"), {
            credentials: "same-origin",
            headers: {"X-WP-Nonce": nonce},
        });
        const j = await r.json();
        if (!j || !j.url) {
            window.alert(__("No published post found to launch the picker.", "text-to-audio"));
            return;
        }
        const u = new URL(j.url, window.location.origin);
        u.searchParams.set("atlasvoice_picker", "1");
        u.searchParams.set("scope", "global");
        window.open(u.toString(), "_blank");
    } catch (e) {
        window.alert(__("Could not open the picker: ", "text-to-audio") + (e && e.message));
    }
}

export default function LegacyExtractionSettings({settings, handleChange}) {
    return (
        <>
            {/* D26.4 — Pick visually launcher (opens the AtlasVoiceSelector
                picker on a sample post; saves to global CSS-selector keys). */}
            <Row className="mb-3">
                <Col xs={12}>
                    <Button
                        variant="dark"
                        size="sm"
                        onClick={openPickerForGlobal}
                        className="d-inline-flex align-items-center"
                    >
                        <span style={{marginRight: 6}}>&#9654;</span>
                        {__("Pick visually with AtlasVoiceSelector", "text-to-audio")}
                    </Button>
                    <div className="text-muted small mt-1">
                        {__("Opens a sample post in a new tab. Pick / drag in the rail and click Save to update all four fields below.", "text-to-audio")}
                    </div>
                </Col>
            </Row>
            {/* Include Content By CSS Selectors */}
            <Row className="mb-4">
                <Col xs={12}>
                    <div className="d-flex align-items-center justify-content-between mb-2">
                        <div className="d-flex align-items-center">
                            <Form.Label className="setting-label text-dark m-0">
                                {__("Include Content By CSS Selectors", "text-to-audio")}
                            </Form.Label>
                            {!ttsObj.is_pro_active && (
                                <ProLockIcon
                                    tooltipText={__(
                                        "Include Content By CSS Selectors feature is available in pro version",
                                        "text-to-audio"
                                    )}
                                />
                            )}
                        </div>
                        <OverlayTrigger
                            placement="top"
                            overlay={
                                <Tooltip>
                                    {__("Click To Know How It Works?", "text-to-audio")}
                                </Tooltip>
                            }
                        >
                            <a
                                className="text-danger"
                                target="_blank"
                                rel="noopener noreferrer"
                                href="https://www.youtube.com/watch?v=TfgDezWuFkA&t=350s&ab_channel=AtlasAiDev"
                            >
                                <Icon name="youtube" />
                            </a>
                        </OverlayTrigger>
                    </div>
                    <Form.Control
                        as="textarea"
                        rows={3}
                        name="tta__settings_css_selectors"
                        value={settings.tta__settings_css_selectors}
                        onChange={(e) => handleChange(e)}
                        placeholder={
                            ttsObj.is_pro_active
                                ? __("Multiple selector will be multiline.", "text-to-audio")
                                : __("Some content may be missing, It can be found by css selectors", "text-to-audio")
                        }
                        disabled={!ttsObj.is_pro_active}
                        className="tta-textarea"
                    />
                    <Form.Text className="text-muted">
                        {__(
                            "Add CSS selectors for the content areas the player should read. One selector per line. Only target post/page body content. If left empty, the player automatically detects the content area.",
                            "text-to-audio"
                        )}
                    </Form.Text>
                </Col>
            </Row>

            {/* Exclude Content By CSS Selectors */}
            <Row className="mb-4">
                <Col xs={12}>
                    <div className="d-flex align-items-center justify-content-between mb-2">
                        <div className="d-flex align-items-center">
                            <Form.Label className="setting-label text-dark m-0">
                                {__("Exclude Content By CSS Selectors", "text-to-audio")}
                            </Form.Label>
                            {!ttsObj.is_pro_active && (
                                <ProLockIcon
                                    tooltipText={__(
                                        "Exclude Content By CSS Selectors feature is available in pro version",
                                        "text-to-audio"
                                    )}
                                />
                            )}
                        </div>
                        <OverlayTrigger
                            placement="top"
                            overlay={
                                <Tooltip>
                                    {__("Click To Know How It Works?", "text-to-audio")}
                                </Tooltip>
                            }
                        >
                            <a
                                className="text-danger ms-2"
                                target="_blank"
                                rel="noopener noreferrer"
                                href="https://www.youtube.com/watch?v=TfgDezWuFkA&t=350s&ab_channel=AtlasAiDev"
                            >
                                <Icon name="youtube" />
                            </a>
                        </OverlayTrigger>
                    </div>
                    <Form.Control
                        as="textarea"
                        rows={3}
                        name="tta__settings_exclude_content_by_css_selectors"
                        value={settings.tta__settings_exclude_content_by_css_selectors}
                        onChange={(e) => handleChange(e)}
                        placeholder={
                            ttsObj.is_pro_active
                                ? __("Multiple selector will be multiline.", "text-to-audio")
                                : __("Exclude content by CSS selectors", "text-to-audio")
                        }
                        disabled={!ttsObj.is_pro_active}
                        className="tta-textarea"
                    />
                    <small style={{color: "#d32f2f", marginTop: "4px", display: "block"}}>
                        {__('You can add ".atlasvoice_no_read" class to exclude content.', "text-to-audio")}
                    </small>
                    <Form.Text className="text-muted">
                        {__(
                            "Remove specific elements within the included content areas above. One selector per line. Example: .social-share, .related-posts, .author-bio",
                            "text-to-audio"
                        )}
                    </Form.Text>
                </Col>
            </Row>

            {/* Exclude HTML Tags To Speak */}
            <Row className="mb-4">
                <Col xs={12}>
                    <div className="d-flex align-items-center justify-content-between mb-2">
                        <div className="d-flex align-items-center">
                            <Form.Label className="setting-label text-dark m-0">
                                {__("Exclude HTML Tags To Speak", "text-to-audio")}
                            </Form.Label>
                            {!ttsObj.is_pro_active && (
                                <ProLockIcon
                                    tooltipText={__(
                                        "Exclude Tags. So that its content skipped. Like ( Subscript, Superscript etc.) This is a pro feature.",
                                        "text-to-audio"
                                    )}
                                />
                            )}
                        </div>
                        <OverlayTrigger
                            placement="top"
                            overlay={
                                <Tooltip>
                                    {__("Click To Know How It Works?", "text-to-audio")}
                                </Tooltip>
                            }
                        >
                            <a
                                className="text-danger ms-2"
                                target="_blank"
                                rel="noopener noreferrer"
                                href="https://www.youtube.com/watch?v=TfgDezWuFkA&t=350s&ab_channel=AtlasAiDev"
                            >
                                <Icon name="youtube" />
                            </a>
                        </OverlayTrigger>
                    </div>
                    <Form.Control
                        as="textarea"
                        rows={3}
                        name="tta__settings_exclude_tags"
                        value={settings.tta__settings_exclude_tags}
                        onChange={(e) => handleChange(e)}
                        placeholder={
                            ttsObj.is_pro_active
                                ? __("Multiple Tags Will Be Pipe(|) Separated.", "text-to-audio")
                                : __("Exclude tags is a pro feature.", "text-to-audio")
                        }
                        disabled={!ttsObj.is_pro_active}
                        className="tta-textarea"
                    />
                    <Form.Text className="text-muted">
                        {__(
                            "HTML tags to skip within the included content. Pipe-separated. script and style are always skipped. Leave it empty to use the default list, which also skips figure (image captions). Example: sub|sup|blockquote",
                            "text-to-audio"
                        )}
                    </Form.Text>
                </Col>
            </Row>

            {/* Exclude Texts To Speak */}
            <Row className="mb-4">
                <Col xs={12}>
                    <div className="d-flex align-items-center justify-content-between mb-2">
                        <div className="d-flex align-items-center">
                            <Form.Label className="setting-label text-dark m-0">
                                {__("Exclude Texts To Speak", "text-to-audio")}
                            </Form.Label>
                            {!ttsObj.is_pro_active && (
                                <ProLockIcon
                                    tooltipText={__(
                                        "Excluding texts to be spoken is a pro feature.",
                                        "text-to-audio"
                                    )}
                                />
                            )}
                        </div>
                        <OverlayTrigger
                            placement="top"
                            overlay={
                                <Tooltip>
                                    {__("Click To Know How It Works?", "text-to-audio")}
                                </Tooltip>
                            }
                        >
                            <a
                                className="text-danger ms-2"
                                target="_blank"
                                rel="noopener noreferrer"
                                href="https://www.youtube.com/watch?v=TfgDezWuFkA&t=350s&ab_channel=AtlasAiDev"
                            >
                                <Icon name="youtube" />
                            </a>
                        </OverlayTrigger>
                    </div>
                    <Form.Control
                        as="textarea"
                        rows={3}
                        name="tta__settings_exclude_texts"
                        value={settings.tta__settings_exclude_texts}
                        onChange={(e) => handleChange(e)}
                        placeholder={
                            ttsObj.is_pro_active
                                ? __("Multiple Texts Will Be Pipe(|) Separated.", "text-to-audio")
                                : __("Exclude texts is a pro feature.", "text-to-audio")
                        }
                        disabled={!ttsObj.is_pro_active}
                        className="tta-textarea"
                    />
                    <Form.Text className="text-muted">
                        {__(
                            "Exact text patterns to remove from the spoken content. Pipe-separated. Applied after all CSS and tag exclusions. Example: Read more...|Advertisement|Sponsored Content",
                            "text-to-audio"
                        )}
                    </Form.Text>
                </Col>
            </Row>
        </>
    );
}
