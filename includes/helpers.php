<?php

// Absolute path to the WordPress directory.
if (!defined('ABSPATH')) {
    die();
}

use TTA\TTA_Helper;

/**
 * Clean content like title/description.
 *
 * @param $text
 *
 * @return mixed|null
 */
function tta_clean_content($text)
{
    // TTS-251: normalize fancy quotes/apostrophes to plain ASCII " and ' — but
    // WITHOUT a leading backslash. The content is later wp_json_encode()'d into the
    // inline player payload; emitting "\'" / "\\"" here makes json_encode escape the
    // backslash to "\\\\", so the runtime string keeps a literal backslash that the
    // speech engine (and Pro's cloud-TTS MP3 path) reads aloud as "backslash".
    $quotationMarks = array(
        "'" => "'",
        '"' => '"',
        '&#8216;' => "'",
        '&#8217;' => "'",
        '&rsquo;' => "'",
        '&lsquo;' => "'",
        '&#8218;' => '',
        '&#8220;' => '"',
        '&#8221;' => '"',
        '&#8222;' => '"',
        '&ldquo;' => '"',
        '&rdquo;' => '"',
        '&quot;' => '"',
        // ADD these — actual Unicode characters (decoded by wp_strip_all_tags before replacements run)
        "\u{201C}" => '"',  // " LEFT DOUBLE QUOTATION MARK
        "\u{201D}" => '"',  // " RIGHT DOUBLE QUOTATION MARK
        "\u{2018}" => "'",  // ' LEFT SINGLE QUOTATION MARK
        "\u{2019}" => "'",  // ' RIGHT SINGLE QUOTATION MARK
        "\u{201A}" => "'",  // ‚ SINGLE LOW-9 QUOTATION MARK
        "\u{201E}" => '"',  // „ DOUBLE LOW-9 QUOTATION MARK
    );

    $otherMarks = array(
        '&auml;' => 'ä',
        '&Auml;' => 'Ä',
        '&ouml;' => 'ö',
        '&Ouml;' => 'Ö',
        '&uuml;' => 'ü',
        '&Uuml;' => 'Ü',
        '&szlig;' => 'ß',
        '&euro;' => '€',
        '&copy;' => '©',
        '&trade;' => '™',
        '&reg;' => '®',
        // TTS-235: Convert &nbsp; to a regular space instead of removing it.
        // Removing it joins words: "releasing&nbsp;nearly" became "releasingnearly".
        '&nbsp;' => ' ',
        '&mdash;' => '—',
        '&amp;' => '&',
        '&gt;' => 'greater than',
        '&lt;' => 'less than',
        '&#8211;' => '-',
        '&#8212;' => '—',
    );

    $text = apply_filters('tta_before_clean_content', $text);

    /**
     * TTS-239: Strip <figure>, <figcaption>, <aside> (with inner text) before
     * wp_strip_all_tags, which would otherwise keep caption/aside text and bake
     * it into generated audio for cloud providers (ChatGPT/GCTTS/ElevenLabs).
     *
     * TTS-280: the tag list is no longer hardcoded here. It comes from
     * TTA_Speech::have_exclude_tags(), which is seeded from the Settings UI —
     * previously tta__settings_exclude_tags was never applied on the PHP path at
     * all, so a Free user's exclude-tags setting did nothing. The same three tags
     * remain the default when that setting has never been configured.
     */
    $text = \TTA\TTA_Speech::strip_excluded_tags($text);

    // TTS-235: Remove elements matching exclude CSS selectors before stripping tags.
    // When DOM reading is on, the JS path handles this via querySelectorAll().remove().
    // When DOM reading is off, we convert CSS selectors to regex and strip matching
    // elements from the HTML here. Supports .class, #id, and tag.class selectors.
    $text = TTA_Helper::strip_elements_by_css_selectors($text);

    // TTS-251: Block-level elements (headings, paragraphs, list items, blockquotes,
    // table/definition cells) and <hr>/<br> dividers often carry no terminal
    // punctuation, so once their tags are stripped they glue onto the next block's
    // first sentence — e.g. a heading reads "Why she did it In January 1968…", and
    // list items run together as one breath.
    //
    // TTS-280: this was the third place in the codebase inserting block-boundary
    // delimiters, each with its own tag list and its own idea of "already
    // punctuated". It now runs through TTA_Speech, which is filterable, walks past
    // closing quotes so '…that.”' does not become '…that.”.', and knows the
    // terminators of all 81 supported languages instead of Latin only.
    //
    // It runs HERE, after the exclusions above, so we never insert a delimiter
    // into content that is about to be removed.
    $text = \TTA\TTA_Speech::add_delimiter_if_need($text);

    // TTS-235: Add a space before tags only when preceded by a word character.
    // This prevents joining words when tags are stripped: "on<a>Kharg</a>" → "on Kharg"
    // But avoids adding space after punctuation: "diseases.</strong>" stays "diseases."
    $text = preg_replace('/(?<=\w)</', ' <', $text);

    $text = wp_strip_all_tags($text, true);

    // TTS-235: Ensure valid UTF-8 encoding after tag stripping.
    // Prevents multibyte characters (Hebrew, Arabic, etc.) from becoming corrupted (�).
    $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');

    $text = apply_filters('tta_after_clean_content', $text);

    // TTS-235: Convert Unicode special chars to ASCII equivalents.
    // wp_strip_all_tags decodes HTML entities (&#8211; → –, &nbsp; → \xC2\xA0),
    // so we must handle the actual Unicode characters here.
    $unicodeChars = array(
        "\u{2013}" => '-',  // – EN DASH
        "\u{2014}" => '-',  // — EM DASH
        "\u{2015}" => '-',  // ― HORIZONTAL BAR
        "\u{2012}" => '-',  // ‒ FIGURE DASH
        "\u{00A0}" => ' ',  // NON-BREAKING SPACE (decoded from &nbsp;)
    );
    $text = str_replace(array_keys($unicodeChars), array_values($unicodeChars), $text);

    $text = str_replace(array_keys($quotationMarks), array_values($quotationMarks), $text);
    $text = str_replace(array_keys($otherMarks), array_values($otherMarks), $text);


    // TTS-251: strip any backslash(es) appearing immediately before a quote or
    // apostrophe so a literal "\" is never spoken — covers both our own past
    // escaping and any backslashes present in the source content.
    $text = preg_replace('/\\\\+(?=["\'])/', '', $text);

    $text = TTA_Helper::clean_string($text);

    return apply_filters('tta_clean_content', $text);

}

/**
 * Append a delimiter to a string unless it already ends in one.
 *
 * TTS-280: renamed from tta_should_add_delimiter(). It appends and returns a
 * string; it does not answer a yes/no question, and the old name said it did.
 * The "already punctuated" test now lives in TTA_Speech so the PHP and DOM paths
 * share one definition — the old inline $delimiterArr was Latin-only and used
 * byte-based substr(), so it never matched a CJK or Devanagari ending.
 *
 * @param string $title     Text to terminate.
 * @param string $delimiter Delimiter to append when one is missing.
 *
 * @return string
 */
function tta_append_delimiter($title, $delimiter)
{
    if (!$title) {
        return $title;
    }

    if (!\TTA\TTA_Speech::tta_should_add_delimiter($title)) {
        return $title . ' ';
    }

    return $title . $delimiter . " ";

}

/**
 * TTS-280: deprecated alias for tta_append_delimiter().
 *
 * DO NOT REMOVE without first raising Pro's minimum Free version. An
 * un-updated Pro calls this from TTA_Pro_Api_Routes.php, so a user who updates
 * Free before Pro would get a fatal on every generation request.
 *
 * @deprecated 2.3.11 Use tta_append_delimiter().
 *
 * @param string $title     Text to terminate.
 * @param string $delimiter Delimiter to append when one is missing.
 *
 * @return string
 */
function tta_should_add_delimiter($title, $delimiter)
{
    return tta_append_delimiter($title, $delimiter);
}


/**
 * @param $atts
 *
 * @param $is_block
 *
 */
/**
 * TTS-305: explain an empty player to whoever can fix it.
 *
 * Printed only for users who can edit posts, so visitors never see it and the
 * markup cost on a public page is zero.
 *
 * @param string $reason Already-translated reason.
 * @return string HTML comment, or an empty string for visitors.
 */
function tta_button_skip_note($reason)
{
    if (!$reason || !function_exists('current_user_can') || !current_user_can('edit_posts')) {
        return '';
    }

    return "
<!-- AtlasVoice: no player here - " . esc_html($reason) . " -->
";
}

/**
 * A post's title as its player reads it and names its files.
 *
 * @param WP_Post $post The post.
 * @return string
 */
function tta_player_title($post)
{
    $title = tta_clean_content($post->post_title);
    $title = tta_append_delimiter($title, \TTA\TTA_Speech::default_delimiter());

    return apply_filters('tta__content_title', $title, $post);
}

/**
 * TTS-423: the text of a post as the page gives it to its player, before the
 * last cleaning. One place for the page and for audio the server makes itself.
 *
 * @param WP_Post $post     The post.
 * @param array   $settings The plugin's "settings" options.
 * @param string  $title    From tta_player_title().
 * @return array content, excerpt, before, after, and the article alone (description).
 */
function tta_compose_post_text($post, $settings, $title)
{
    $sentence_delimiter = \TTA\TTA_Speech::default_delimiter();
    $excerpt_sanitized  = '';

    if (isset($settings['tta__settings_add_post_excerpt_to_read']) && $settings['tta__settings_add_post_excerpt_to_read']) {
        /**
         * Version 1.9.15
         * When excerpt is empty is call this function wp_trim_excerpt
         * and then it take unlimited time. some time memory exhausted.
         * that is why this remove filter and backup then add it to
         * wp_filter object.
         */
        global $wp_filter;
        // Backup current filters
        $backup_filters = $wp_filter['get_the_excerpt'] ?? null;
        // Remove all filters
        remove_all_filters('get_the_excerpt');
        // Call excerpt without filters
        $excerpt = get_the_excerpt($post);
        // Restore filters
        if ( $backup_filters !== null ) {
            $wp_filter['get_the_excerpt'] = $backup_filters;
        }
        $excerpt_sanitized = tta_clean_content($excerpt);
        $excerpt_sanitized = tta_append_delimiter($excerpt_sanitized, $sentence_delimiter);
        $excerpt_sanitized = apply_filters('tta__content_excerpt', $excerpt_sanitized, $post);
    }

    $content = $title;
    if ($excerpt_sanitized) {
        $content .= $excerpt_sanitized;
    }

    $description = get_the_content(null, false, $post);
    $description_sanitized = $description;
    $content .= apply_filters('tta__content_description', $description_sanitized, $description, $post->ID, $post);


    $text_before_content = isset($settings['tta__settings_text_before_content']) && $settings['tta__settings_text_before_content'] ? $settings['tta__settings_text_before_content'] : '';
    $text_before_content = TTA_Helper::clean_content($text_before_content);
    $text_before_content = tta_append_delimiter($text_before_content, $sentence_delimiter);


    $text_after_content = isset($settings['tta__settings_text_after_content']) && $settings['tta__settings_text_after_content'] ? $settings['tta__settings_text_after_content'] : '';
    $text_after_content = TTA_Helper::clean_content($text_after_content);
    $text_after_content = tta_append_delimiter($text_after_content, $sentence_delimiter);


    // Append ACF/compatible plugin content to $content (before intro/outro).
    // This ensures ACF content is always in ttsCurrentContent regardless of DOM reading mode.
    $compatible_data = TTA_Helper::tts_get_settings('compatible');
    $compatible_content = apply_filters('tts_compatible_plugins_content', [], $compatible_data, $post);
    if (!empty($compatible_content)) {
        $acf_texts = [];
        if (isset($compatible_content['tts_acf_fields']) && is_array($compatible_content['tts_acf_fields'])) {
            foreach ($compatible_content['tts_acf_fields'] as $field_value) {
                if (is_string($field_value) && !empty(trim($field_value))) {
                    $acf_texts[] = trim($field_value);
                }
            }
        }
        if (!empty($acf_texts)) {
            $content .= ' ' . implode('. ', $acf_texts);
        }
    }

    // TTS-250: bake intro/outro straight into the PHP content unless something
    // declares it will handle intro/outro ordering itself. The Pro player JS
    // (players 2-6) composes intro + title + excerpt + body + ACF + outro in
    // getContent(), so it sets `tts_content_handles_intro_outro` true for those
    // players; the free player reads ttsCurrentContent directly and bakes here.
    // Uses a positive capability filter instead of any Pro/license check.
    if ( ! apply_filters( 'tts_content_handles_intro_outro', false ) ) {
        $content = $text_before_content . ' ' . $content;
        $content .= ' ' . $text_after_content;
    }

    return array(
        'content'     => $content,
        'excerpt'     => $excerpt_sanitized,
        'before'      => $text_before_content,
        'after'       => $text_after_content,
        'description' => $description,
    );
}

/**
 * The last cleaning of a player's text.
 *
 * @param string  $content Text from tta_compose_post_text(), a shortcode or a block.
 * @param WP_Post $post    The post.
 * @return string
 */
function tta_finish_player_text($content, $post)
{
    $content = tta_clean_content($content);

    /**
     * AtlasVoice integration hook (TTS-238 v5 §1 P1). One-line emission
     * point — keeps the legacy code path byte-identical when no AtlasVoice
     * listener is attached. Real logic lives in
     * `includes/atlasvoice/ReadersIntegration.php`.
     */
    $content = apply_filters( 'atlasvoice_after_clean_content', $content, $post );

    $content = TTA_Helper::sazitize_content($content);
    $content = TTA_Helper::clean_content($content);
    $content = trim($content);

    return $content;
}

/**
 * Build the player markup for a shortcode, block or the_content.
 *
 * @param array  $atts        Shortcode or block attributes.
 * @param bool   $is_block    True when called from the block.
 * @param string $tag_content Content wrapped by the shortcode.
 * @return string|null Player HTML, an HTML note for editors, or null in the admin.
 */
function tta_get_button_content($atts, $is_block = false, $tag_content = '')
{
    
    static $player_number = 0;
    static $block_btn_no = 0;

    // TTS-303: a shortcode inside a discarded pass (excerpt, wp_head, a plugin
    // reading the_content in wp_footer) would still print its payload.
    if ( ! TTA_Helper::is_display_content_pass() ) {
        return '';
    }
    $player_number++;
    global $post;

    // TTS-270: an explicit id="" is a deliberate cross-post override, not a
    // secondary loop. Keep the original global so every exit can restore it —
    // leaving it clobbered suppressed every later AtlasVoice shortcode on the
    // page, because is_secondary_loop() reads get_the_ID().
    $original_post   = $post;
    $has_explicit_id = false;
    if ( isset( $atts['id'] ) && $atts['id'] ) {
        $override_post = get_post( (int) $atts['id'] );
        if ( $override_post instanceof WP_Post ) {
            $post            = $override_post;
            $has_explicit_id = true;
        }
    }

    /**
     * TTS-168
     */
    if(is_admin()) {
        $post = $original_post;
        return;
    }

    // this is a pro feature to show button on blog main page with title and excerpt.
    // TTS-270: is_secondary_loop() compares get_the_ID() against the queried
    // object; with an explicit id= those differ by design, so the guard must
    // not apply to that call.
    // TTS-305: an empty return told nobody anything. A customer put the
    // shortcode in footer.php, saw nothing, and could not tell whether the
    // plugin had rejected the page or the theme never ran the code (block
    // themes do not load footer.php at all). Editors now get the reason as an
    // HTML comment; visitors still get nothing.
    $skip_reason = '';
    if (!TTA_Helper::should_load_button($post, 'tta_get_button_content', $skip_reason)) {
        $post = $original_post;
        return tta_button_skip_note($skip_reason);
    }
    if ($block_btn_no > 0) {
        $post = $original_post;
        return tta_button_skip_note(__('an AtlasVoice block has already rendered on this page', 'text-to-audio'));
    }
    if (! $has_explicit_id && TTA_Helper::is_secondary_loop()) {
        $post = $original_post;
        return tta_button_skip_note(__('this runs inside a secondary loop; pass the post explicitly, e.g. [atlasvoice id="123"]', 'text-to-audio'));
    }

    $settings = TTA_Helper::tts_get_settings('settings');
    $customize = TTA_Helper::tts_get_settings('customize');

    if ($is_block) {
        $customize = TTA_Helper::get_block_css($atts, $customize);
        $block_btn_no++;
    }

    $date = TTA_Helper::get_post_date($post);
    $should_display_icon = isset($settings['tta__settings_display_btn_icon']) && $settings['tta__settings_display_btn_icon'] ? 'inline-block' : 'none';
    $get_content_from_dom = isset($settings['tta__settings_read_content_from_dom']) && $settings['tta__settings_read_content_from_dom'];

    $content = '';
    // Button listen text.
    if ($atts || has_filter('tta__button_text_arr')) {
        if (isset($atts['text_to_read']) && $atts['text_to_read']) {
            $content = tta_clean_content($atts['text_to_read']);
            $get_content_from_dom = false;
        }
    }

    if ($tag_content) {
        $content = tta_clean_content($tag_content);
        $get_content_from_dom = false;
    }

    $title = tta_player_title($post);
    $excerpt_sanitized = '';
    $text_before_content = '';
    $text_after_content = '';
    $own_text = ! empty($content);
    if(empty($content)) {
        $composed            = tta_compose_post_text($post, $settings, $title);
        $content             = $composed['content'];
        $excerpt_sanitized   = $composed['excerpt'];
        $text_before_content = $composed['before'];
        $text_after_content  = $composed['after'];
    }

    /**
     * Clean content, sanitize content. remove shortcode,
     * and then trim content.
     */

    $content = tta_finish_player_text($content, $post);
    
    // Get content reading time.
    $content_read_time = apply_filters('tts_content_reading_time', 1, $content, $post);
    $text_arr = get_button_text($atts, $content_read_time);

    // TTS-249: the legacy "old player" was removed — the new player is always
    // used. $use_old_player is retained only as a (false) payload field for
    // backward compatibility with any cached JS; the JS no longer branches on it.
    $use_old_player = false;
    $justify_content_css = ' space-between';

    // Button style.
    $backgroundColor = isset($customize['backgroundColor']) ? $customize['backgroundColor'] : '#184c53';
    $color = isset($customize['color']) ? $customize['color'] : '#ffffff';
    $width = isset($customize['width']) ? $customize['width'] : '100';
    $height = isset($customize['height']) ? $customize['height'] . 'px' : '50px';
    $border = isset($customize['border']) ? $customize['border'] . 'px' : '0px';
    $border_color = isset($customize['border_color']) ? $customize['border_color'] : '#000000';
    $border_radius = isset($customize['borderRadius']) ? $customize['borderRadius'] . 'px' : '4px';
    $border = $border . ' solid ' . $border_color;
    $font_size = isset($customize['fontSize']) ? $customize['fontSize'] . 'px' : '18px';
    $margin_top = isset($customize['marginTop']) ? $customize['marginTop'] . 'px' : '0px';
    $margin_bottom = isset($customize['marginBottom']) ? $customize['marginBottom'] . 'px' : '0px';
    // TTS-296: px, not %. Customize offers four identical number fields with no
    // unit selector, so the same value has to mean the same distance on all four
    // sides; as a percentage the left gap also moved with the container width.
    $margin_left = isset($customize['marginLeft']) ? $customize['marginLeft'] . 'px' : '0px';
    $margin_right = isset($customize['marginRight']) ? $customize['marginRight'] . 'px' : '0px';
    if ($is_block) {
        $btn_style = 'background-color:' . esc_attr($backgroundColor) . ' !important;color:' . esc_attr($color) . ' !important;width:' . esc_attr($width) . '%;height:' . esc_attr($height) . ';font-size:' . esc_attr($font_size) . ';border:' . esc_attr($border) . ';display:flex;align-content:center;justify-content:'.$justify_content_css.';align-items:center;border-radius:' . esc_attr($border_radius) . ';text-decoration:none;cursor:pointer;margin-top:' . esc_attr($margin_top) . ';margin-bottom:' . esc_attr($margin_bottom) . ';margin-left:' . esc_attr($margin_left) . ';margin-right:' . esc_attr($margin_right) . ';';
    } else {
        $btn_style = 'background-color:' . esc_attr($backgroundColor) . ';color:' . esc_attr($color) . ';width:' . esc_attr($width) . '%;height:' . esc_attr($height) . ';font-size:' . esc_attr($font_size) . ';border:' . esc_attr($border) . ';display:flex;align-content:center;justify-content:'.$justify_content_css.';align-items:center;border-radius:' . esc_attr($border_radius) . ';text-decoration:none;cursor:pointer;margin-top:' . esc_attr($margin_top) . ';margin-bottom:' . esc_attr($margin_bottom) . ';margin-left:' . esc_attr($margin_left) . ';margin-right:' . esc_attr($margin_right) . ';';
    }

    // TTS-249 (A1): the user-facing Custom CSS field was removed (wp.org bars
    // persisting arbitrary CSS). Any previously-saved value was migrated to WP
    // core's Additional CSS on upgrade and is no longer read/echoed here.
    //
    // TTS-249: the old compatibility_with_themes() helper (hardcoded
    // `max-width:650px; margin:auto` for `twenty*` themes only) was removed —
    // theme compatibility is now handled universally by the enqueued stylesheet
    // (`tts-play-button{display:block;width:100%}`), which defers the content-
    // width cap to the active theme's own responsive layout. The frontend player
    // JS never consumed this value, so it stays empty.
    $custom_css = '';
    // Custom class to button.
    $class = (isset($text_arr['class'])) && strlen($text_arr['class']) ? esc_attr($text_arr['class']) : "";
    $class .= (isset($atts['class'])) && strlen($atts['class']) ? esc_attr($atts['class']) : "";

    $button = "<tts-play-button data-id='" . esc_attr($player_number) . "' class='tts_play_button' role='region' aria-label='" . esc_attr__('Text to speech player', 'text-to-audio') . "'></tts-play-button>";


    // init button scripts
    $params = [
        'content'             => $content,
        'player_number'       => $player_number,
        'class'               => $class,
        'btn_style'           => $btn_style,
        'text_arr'            => $text_arr,
        'custom_css'          => $custom_css,
        'should_display_icon' => $should_display_icon,
        'title'               => $title,
        'date'                => $date,
        'content_read_time'   => $content_read_time,
        'atts'                => $atts,
        'post'                => $post,
        'excerpt_sanitized'   => $excerpt_sanitized,
        'text_before_content' => $text_before_content,
        'text_after_content'  => $text_after_content,
        'own_text' => $own_text,
        'get_content_from_dom' => $get_content_from_dom,
        'use_old_player' => $use_old_player,
        // TTS-280: single filterable speech surface, consumed by the Pro DOM path.
        'speech' => \TTA\TTA_Speech::payload(),
    ];

    do_action('tts_enqueue_button_scripts', $params);
    $data = apply_filters('tts__listening_button', $button, $player_number, $class, $post);

    // TTS-351: after the filter, so Pro's players (2-7) get the staging note too.
    if (class_exists('\\TTA\\AtlasVoice\\Mode')) {
        $data .= \TTA\AtlasVoice\Mode::staging_note_html(isset($post->ID) ? (int) $post->ID : 0);
    }

    // TTS-247: escape the filter output before returning so shortcode /
    // block / the_content callers can echo the result safely. Allow-list
    // covers our default markup (<tts-play-button>) plus the common HTML
    // surfaces a third-party filter might use (button, span, svg, img, a).
    $allowed = array(
        'tts-play-button' => array(
            'data-id'    => true,
            'class'      => true,
            'role'       => true,
            'aria-label' => true,
            'style'      => true,
        ),
        'button' => array(
            'class' => true, 'id' => true, 'style' => true, 'type' => true,
            'aria-label' => true, 'aria-pressed' => true, 'role' => true,
            'data-id' => true, 'data-state' => true, 'tabindex' => true, 'data-id'    => true,
        ),
        'span'   => array( 'class' => true, 'id' => true, 'style' => true, 'aria-hidden' => true ),
        'a'      => array( 'class' => true, 'id' => true, 'style' => true, 'href' => true, 'target' => true, 'rel' => true, 'aria-label' => true, 'data-atlasvoice-action' => true, 'data-post-id' => true ),
        'img'    => array( 'class' => true, 'id' => true, 'style' => true, 'src' => true, 'alt' => true, 'width' => true, 'height' => true ),
        'svg'    => array( 'class' => true, 'xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true, 'aria-hidden' => true ),
        'path'   => array( 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true ),
        'g'      => array( 'fill' => true, 'stroke' => true ),
        'div'    => array( 'class' => true, 'id' => true, 'style' => true , 'data-id' => true ),
        'br'     => array(),
    );
    $output = wp_kses( (string) $data, $allowed );
    // TTS-270: restore the global before handing control back, so an id="" render
    // cannot leak its post into the rest of the page.
    $post = $original_post;

    return $output;
}


add_action('tts_enqueue_button_scripts', 'tts_enqueue_button_scripts', 10, 1);

/**
 * Enqueue button scripts
 */
function tts_enqueue_button_scripts($params)
{
    // enqueue footer script — TTS-247: priority 5 so wp_add_inline_script
    // queues before core's wp_print_scripts (priority 10).
    add_action('wp_print_footer_scripts', function () use ($params) {
        extract($params);
        $original_title = trim($title);
        $temp_title = trim(get_the_title($post));
        $temp_title = tta_clean_content($temp_title);

        // Get plugin all settings and pass it to TTS javascript Object.
        $plugin_all_settings = TTA_Helper::tts_get_settings('', $post->ID);

        if (isset($atts['lang']) && $atts['lang'] && isset($plugin_all_settings['listening']['tta__listening_lang']) && $atts['lang'] != $plugin_all_settings['listening']['tta__listening_lang']) {
            $plugin_all_settings['listening']['tta__listening_lang'] = $atts['lang'];
        }

        if (isset($atts['voice']) && $atts['voice'] && isset($plugin_all_settings['listening']['tta__listening_voice']) && $atts['voice'] != $plugin_all_settings['listening']['tta__listening_voice']) {
            $plugin_all_settings['listening']['tta__listening_voice'] = $atts['voice'];
        }


        if (apply_filters('tts_ignore_match_80_percent', false) && tts_text_match_80_percent($original_title, $temp_title)) {
            get_enqueued_js_object($params, $plugin_all_settings);
        } else {
            get_enqueued_js_object($params, $plugin_all_settings);
        }
    }, 5);
}

/**
 * Print the player's data for one post as a JSON payload.
 *
 * @param array $params              Player values (post, title, content, date, player_number and others).
 * @param array $plugin_all_settings All plugin settings.
 * @return void
 */
function get_enqueued_js_object($params, $plugin_all_settings)
{
    extract($params);

    $language = TTA_Helper::tts_site_language($plugin_all_settings);
    $voice = TTA_Helper::tts_get_voice($plugin_all_settings);
    $language_and_voice = TTA_Helper::get_player_language_and_player_voice($language, $voice, $plugin_all_settings, $post);
    $language = $language_and_voice['language'];
    $voice = $language_and_voice['voice'];
    $file_url_key = TTA_Helper::tts_get_file_url_key($language, $voice);
    $file_name = TTA_Helper::tts_file_name($title, $language, $voice, $post->ID, $post);
    $mp3_file_urls = TTA_Helper::get_mp3_file_urls($file_url_key, $post, $date, $file_name);
    $compatible_data = TTA_Helper::tts_get_settings('compatible');
    $compatible_content = apply_filters('tts_compatible_plugins_content', [], $compatible_data, $post);

    // TTS-270: the per-post data below is emitted as JSON in the markup, never
    // as inline JS. JS optimizers that merge inline scripts (WP-Optimize,
    // Autoptimize, LiteSpeed, WP Rocket, Perfmatters…) bake the merged result
    // into ONE shared cache file, so post A's audio then plays on every post.
    // Markup is rendered per request and is never merged.
    $payload = array(
        'playerNo'             => (int) $player_number,
        'playerId'             => (string) get_player_id(),
        'content'              => (string) apply_filters( 'atlasvoice_player_content', $content, $post, $language, $voice, $player_number ),
        'listening'            => $plugin_all_settings['listening'],
        'cssClass'             => (string) $class,
        'btnStyle'             => (string) $btn_style,
        'textArr'              => $text_arr,
        'customCSS'            => (string) $custom_css,
        'shouldDisplayIcon'    => (string) $should_display_icon,
        'readingTime'          => (string) $content_read_time,
        'postId'               => (string) (int) $post->ID,
        'fileURLs'             => $mp3_file_urls,
        'get_content_from_dom' => $get_content_from_dom,
        // TTS-280: single filterable speech surface, consumed by the Pro DOM path.
        'speech'               => \TTA\TTA_Speech::payload(),
        'use_old_player'       => (string) $use_old_player,
        'settings'             => isset( $plugin_all_settings['settings'] ) ? $plugin_all_settings['settings'] : new \stdClass(),
        'extra'                => array(
            // TTS-359: TTS.settings is filled by the first player only, so a page
            // with players for several posts needs each player's own post ID here.
            'post_id'             => (int) $post->ID,
            // false: this visitor may not make audio, so the player does not ask.
            'can_generate'        => \TTA\Audio\Text_Gate::may_make_audio( $post ),
            // Lets this visitor's play start the post's first audio ("Visitors"); '' when it may not.
            'visitor_start'       => \TTA\Audio\Visitor_Start::page_token( $post, $file_url_key, $file_name, ! empty( $own_text ) ),
            'title'               => (string) $title,
            'file_name'           => (string) $file_name,
            'date'                => (string) $date,
            'language'            => (string) $language,
            'voice'               => (string) $voice,
            'file_url_key'        => (string) $file_url_key,
			// After a voice change: the post's audio of an earlier voice, language => address.
			'earlier_audio'       => (object) apply_filters( 'atlasvoice_earlier_audio', array(), $mp3_file_urls, $file_url_key ),
            'compatible_contents' => $compatible_content,
            'excerpt'             => (string) $excerpt_sanitized,
            'text_before_content' => (string) apply_filters( 'atlasvoice__text_before_content', $text_before_content, $post, $language, $voice, $player_number ),
            'text_after_content'  => (string) apply_filters( 'atlasvoice__text_after_content', $text_after_content, $post, $language, $voice, $player_number ),
        ),
    );

    // TTS-270: the hydrator is deliberately POST-INDEPENDENT — identical bytes on
    // every page — so an optimizer merging it into a shared bundle is harmless.
    // Only the JSON above varies per post, and that no longer travels in JS.
    $inline_payload = <<<'JS'
(function(){
if(window.AtlasVoicePayload&&window.AtlasVoicePayload.hydrate){window.AtlasVoicePayload.hydrate();return;}
function hydrate(){
var nodes=document.querySelectorAll('script.atlasvoice-payload:not([data-atlasvoice-hydrated])');
for(var i=0;i<nodes.length;i++){
var node=nodes[i],data;
try{data=JSON.parse(node.textContent);}catch(e){continue;}
node.setAttribute('data-atlasvoice-hydrated','1');
if(window.ttsObj&&window.ttsObj.settings){window.ttsObj.settings.settings=data.settings;}
if(!window.TTS){window.TTS={};}
if(!window.TTS.contents){window.TTS.contents={};}
if(!window.TTS.extra){window.TTS.extra={};}
if(!window.TTS.buttons){window.TTS.buttons={};}
window.TTS.contents[data.playerNo]=data.content;
window.TTS.extra[data.playerNo]=data.extra;
window.TTS.extra.player_id=data.playerId;
window.TTS.buttons[data.playerNo]={textArr:data.textArr};
if(!window.TTS.hasOwnProperty('settings')){window.TTS.settings={listening:data.listening,cssClass:data.cssClass,btnStyle:data.btnStyle,textArr:data.textArr,customCSS:data.customCSS,shouldDisplayIcon:data.shouldDisplayIcon,readingTime:data.readingTime,postId:data.postId,fileURLs:data.fileURLs,get_content_from_dom:data.get_content_from_dom,speech:data.speech,use_old_player:data.use_old_player};}
}
}
window.AtlasVoicePayload={hydrate:hydrate};
hydrate();
if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',hydrate);}
})();
JS;

    // TTS-247: attach the hydrator to every button-script handle in the
    // filtered list. Free ships 'text-to-audio-button'; companion plugins
    // (e.g. Pro) extend via `tts_button_inline_handles`.
    // TTS-270: the hydrator is post-independent, so attach it once per handle
    // per request. wp_add_inline_script() concatenates on repeat calls, which
    // emitted the whole function once per button (6 buttons = 6 identical
    // copies). One copy is enough: hydrate() loops every payload node and
    // re-runs on DOMContentLoaded, so late-printed buttons are still covered.
    // Keyed by handle because only one of several registered handles may be
    // enqueued on a given page.
    static $hydrator_added = array();
    $inline_handles = apply_filters( 'tts_button_inline_handles', array( 'text-to-audio-button' ), $params, $plugin_all_settings );
    foreach ( (array) $inline_handles as $handle ) {
        if ( isset( $hydrator_added[ $handle ] ) ) {
            continue;
        }
        if ( wp_script_is( $handle, 'registered' ) ) {
            wp_add_inline_script( $handle, $inline_payload, 'before' );
            $hydrator_added[ $handle ] = true;
        }
    }

    // TTS-270: JSON_HEX_TAG keeps a literal `</script>` inside post content from
    // closing the block early. This runs on wp_print_footer_scripts priority 5,
    // so the JSON is in the DOM before core prints scripts (priority 10) and the
    // hydrator executes; the DOMContentLoaded re-run covers deferred bundles.
    $payload_json = wp_json_encode( $payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
    printf(
        '<script type="application/json" class="atlasvoice-payload" data-player-no="%d">%s</script>',
        (int) $player_number,
        $payload_json // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode with JSON_HEX_* is the escaping.
    );

    // TTS-270: the trailing ob_start()/echo ob_get_clean() pair was removed — it
    // buffered nothing once TTS-247 moved the payload to wp_add_inline_script and
    // TTS-250 moved AudioObject schema output to Pro. This function now emits only
    // the JSON payload above; the caller ignores the return value.
}


/**
 * Check whether two texts share at least 80% of their words (Jaccard similarity).
 *
 * @param string $text1 First text.
 * @param string $text2 Second text.
 * @return bool True when the texts match by 80% or more.
 */
function tts_text_match_80_percent($text1, $text2)
{
    // Tokenize the input texts into words
    $words1 = explode(" ", $text1);
    $words2 = explode(" ", $text2);

    // Convert the arrays of words into sets for faster comparison
    $set1 = array_unique($words1);
    $set2 = array_unique($words2);

    // Calculate the intersection and union of the two sets
    $intersection = count(array_intersect($set1, $set2));
    $union = count($set1) + count($set2) - $intersection;

    // Calculate the Jaccard similarity coefficient
    $jaccardSimilarity = $intersection / $union;

    // If the similarity is at least 80%, return true; otherwise, return false
    if ($jaccardSimilarity >= 0.8) {
        return true;
    } else {
        return false;
    }
}


/**
 * Get button text
 */
function get_button_text($atts, $content_read_time)
{
    $saved_texts = get_option('tta__button_text_arr');
    // TTS-270: remember whether the option already existed, so the persist at the
    // end of this function only ever seeds and never rewrites admin state.
    $saved_texts_existed = ! empty( $saved_texts );
    if (!$saved_texts) {
        $saved_texts = set_initial_button_texts($content_read_time);
    }

    // Per-player overrides take precedence when present (TTS-241).
    $player_id = (int) get_player_id();
    if ($player_id < 1) {
        $player_id = 1;
    }
    $player_states = isset($saved_texts['players'][$player_id]) && is_array($saved_texts['players'][$player_id])
        ? $saved_texts['players'][$player_id]
        : [];

    // TTS-247: the translated defaults below are now passed as literal __()
    // calls at this call site (instead of `'Listen'` strings being translated
    // inside get_text_value()). This is required so that makepot / wp-cli can
    // extract the strings — the WP.org review flagged the previous design as
    // a gettext-with-variables violation. See TTA_Helper::get_text_value().
    $resolve = function ($state, $flat_key, $fallback) use ($atts, $saved_texts, $player_states) {
        // TTS-270: an instance attribute is the most specific expression of
        // intent, so the per-player Customize value — which ships populated for
        // every state and therefore always short-circuited — must yield to it.
        // Detection mirrors TTA_Helper::get_text_value() so sanitising and
        // escaping stay in that one helper instead of being duplicated here.
        $has_instance_att = isset( $atts[ $flat_key ] ) && strlen( $atts[ $flat_key ] );

        if ( ! $has_instance_att && ! empty( $player_states[ $state ]['text'] ) ) {
            return $player_states[ $state ]['text'];
        }

        return TTA_Helper::get_text_value($atts, $saved_texts, $flat_key, $fallback);
    };

    $listen_text = $resolve('listen', 'listen_text', __( 'Listen', 'text-to-audio' ));
    $pause_text  = $resolve('pause',  'pause_text',  __( 'Pause',  'text-to-audio' ));
    $resume_text = $resolve('resume', 'resume_text', __( 'Resume', 'text-to-audio' ));
    $replay_text = $resolve('replay', 'replay_text', __( 'Replay', 'text-to-audio' ));
    $start_text  = TTA_Helper::get_text_value($atts, $saved_texts, 'start_text', __( 'Start', 'text-to-audio' ));
    $stop_text   = TTA_Helper::get_text_value($atts, $saved_texts, 'stop_text',  __( 'Stop',  'text-to-audio' ));

    $text_arr = [
        'listen_text' => $listen_text,
        'pause_text' => $pause_text,
        'resume_text' => $resume_text,
        'replay_text' => $replay_text,
        'start_text' => $start_text,
        'stop_text' => $stop_text,
        // Hover titles per state (resolved per-player; falls back to flat keys).
        'listen_hover_title' => $player_states['listen']['hover'] ?? ($saved_texts['listen_hover_title'] ?? ''),
        'pause_hover_title'  => $player_states['pause']['hover']  ?? ($saved_texts['pause_hover_title']  ?? ''),
        'resume_hover_title' => $player_states['resume']['hover'] ?? ($saved_texts['resume_hover_title'] ?? ''),
        'replay_hover_title' => $player_states['replay']['hover'] ?? ($saved_texts['replay_hover_title'] ?? ''),
        // Pass through the full per-player map so the JS layer can read it directly.
        'players' => isset($saved_texts['players']) && is_array($saved_texts['players']) ? $saved_texts['players'] : [],
    ];


    $customize_settings = (array)TTA_Helper::tts_get_settings('customize');
    $text_arr = get_text_array_from_shortcode($customize_settings, $text_arr, $atts);

    // The filter still runs last, so existing `tta__button_text_arr` integrations
    // keep overriding every source below it exactly as before.
    $text_arr = apply_filters('tta__button_text_arr', $text_arr, $atts, $content_read_time);

    // TTS-270: this option is site-wide admin state owned by the Customize
    // screen. Writing it on every front-end render meant a single
    // [atlasvoice listen_text="…"] relabelled every button on the site from the
    // next request onward — and cost a DB write on every page view. Seeding is
    // handled at the top of this function, so only persist when nothing existed.
    if ( ! $saved_texts_existed ) {
        update_option('tta__button_text_arr', $text_arr);
    }


    return $text_arr;
}


/**
 * Apply the site-wide "play button shortcode" field from Customize.
 *
 * @param array $customize_settings Customize settings.
 * @param array $text_arr           Resolved texts so far.
 * @param array $instance_atts      TTS-270: this render's own shortcode/block
 *                                  attributes. Defaults to an empty array so
 *                                  existing callers (including Pro) are
 *                                  unaffected.
 *
 * @return array
 */
function get_text_array_from_shortcode($customize_settings, $text_arr, $instance_atts = array())
{
    $shortcode = '[atlasvoice]';
    if (isset($customize_settings['tta_play_btn_shortcode']) && $customize_settings['tta_play_btn_shortcode']) {
        $shortcode = $customize_settings['tta_play_btn_shortcode'];
    }

    // Define the pattern for matching attributes and their values
    $pattern = '/\b(\w+)="([^"]*)"/';

    // Match all attribute-value pairs
    preg_match_all($pattern, $shortcode, $matches, PREG_SET_ORDER);

    // Create an associative array to store attribute values
    $attributes = array();

    // Iterate through matches and populate the array
    foreach ($matches as $match) {
        $attributes[$match[1]] = $match[2];
    }

    foreach ($attributes as $key => $value) {
        // TTS-270: this field is a site-wide default. It must not overwrite a
        // value the individual shortcode/block supplied for itself.
        if ( is_array( $instance_atts ) && isset( $instance_atts[ $key ] ) && strlen( $instance_atts[ $key ] ) ) {
            continue;
        }
        if (isset($attributes[$key]) && $attributes[$key]) {
            $text = sanitize_text_field($value);
            $text = esc_html($text);
            if ($text) {
                $text_arr[$key] = $text;
            }
        }
    }


    return $text_arr;

}

/**
 * Compatible with Payment forms, Buy now buttons and Invoicing System | GetPaid
 *
 * @see https://wordpress.org/plugins/invoicing/
 */
$display_button_priority = apply_filters('tta_display_button_priority', 999);

add_filter('the_content', 'add_listen_button', $display_button_priority);


/**
 * Add listening button to every post by default.
 */
function add_listen_button($content)
{
    static $button_no = 0;
    global $post;

    // TTS-303: skip passes whose output is discarded instead of locking to the
    // first pass - an excerpt pass that ran first claimed the lock and the real
    // article body rendered no player.
    if ( ! TTA_Helper::is_display_content_pass() ) {
        return $content;
    }
    $button_no++;
    if (!TTA_Helper::should_load_button($post) || TTA_Helper::is_secondary_loop() ) {
       return $content;
    }

    TTA_Helper::set_default_settings();
    $button = '';
    $settings = TTA_Helper::tts_get_settings('settings');
    $customize = TTA_Helper::tts_get_settings('customize');
    if (isset($customize['buttonSettings'])) {
        $button_settings = (array)$customize['buttonSettings'];
    } else {
        $button_settings = [
            'button_position' => 'before_content',
            'id' => 1
        ];
    }


    if (isset($settings['tta__settings_enable_button_add']) && $settings['tta__settings_enable_button_add']) {
        // TODO: write functionality if current page is home page where content is excerpt.
        $reduce_enqueue = apply_filters('tts_reduce_enqueue', ['reduce_enqueue_status' => false, 'button_no' => 1]);
        if (
            isset($reduce_enqueue['button_no'])
            && isset($reduce_enqueue['reduce_enqueue_status'])
            && $reduce_enqueue['reduce_enqueue_status']
            && $reduce_enqueue['button_no'] > 0
        ) {
            if ($button_no == $reduce_enqueue['button_no'] && isset($post->post_content) && !(has_shortcode($post->post_content, 'tta_listen_btn') || has_shortcode($post->post_content, 'atlasvoice'))) {
                // TTS-247: tta_get_button_content() now wp_kses-escapes its
                // own output around the tts__listening_button filter point.
                $button = tta_get_button_content('');
            }
        } else {
            if (!TTA_Helper::tts_has_shortcode($post)) {
                $button = tta_get_button_content('');
            }
        }
    }
    $button_position = 'before_content';
    if (isset($button_settings['button_position'])) {
        $button_position = $button_settings['button_position'];
    }
    $final_content = $button . $content;
    if ($button_position == 'after_content') {
        $final_content = $content . $button;
    }

    return apply_filters('tts_button_with_content', $final_content, $button, $content, $button_position, $post);

}


/**
 * Get the registered shortcodes used in content.
 *
 * @param string $content Content to search.
 * @return string[] Shortcode tag names.
 */
function get_used_shortcodes($content)
{
    global $shortcode_tags;
    if (false === strpos($content, '[')) {
        return array();
    }
    if (empty($shortcode_tags) || !is_array($shortcode_tags)) {
        return array();
    }
    // Find all registered tag names in $content.
    preg_match_all('@\[([^<>&/\[\]\x00-\x20=]++)@', $content, $matches);
    $tagnames = array_intersect(array_keys($shortcode_tags), $matches[1]);

    return $tagnames;
}

/**
 * Get the WordPress locale names, keyed by locale code.
 *
 * @return array Locale names keyed by locale code.
 */
function tta_get_default_languages()
{
    return array(
        'af' => 'Afrikaans',
        'ar' => 'العربية',
        'ary' => 'العربية المغربية',
        'as' => 'অসমীয়া',
        'azb' => 'گؤنئی آذربایجان',
        'az' => 'Azərbaycan dili',
        'bel' => 'Беларуская мова',
        'bg_BG' => 'Български',
        'bn_BD' => 'বাংলা',
        'bo' => 'བོད་ཡིག',
        'bs_BA' => 'Bosanski',
        'ca' => 'Català',
        'ceb' => 'Cebuano',
        'cs_CZ' => 'Čeština',
        'cy' => 'Cymraeg',
        'da_DK' => 'Dansk',
        'de_DE_formal' => 'Deutsch (Sie)',
        'de_DE' => 'Deutsch',
        'de_CH_informal' => 'Deutsch (Schweiz, Du)',
        'de_CH' => 'Deutsch (Schweiz)',
        'de_AT' => 'Deutsch (Österreich)',
        'dsb' => 'Dolnoserbšćina',
        'dzo' => 'རྫོང་ཁ',
        'el' => 'Ελληνικά',
        'en_CA' => 'English (Canada)',
        'en_NZ' => 'English (New Zealand)',
        'en_ZA' => 'English (South Africa)',
        'en_GB' => 'English (UK)',
        'en_AU' => 'English (Australia)',
        'eo' => 'Esperanto',
        'es_DO' => 'Español de República Dominicana',
        'es_CR' => 'Español de Costa Rica',
        'es_VE' => 'Español de Venezuela',
        'es_CO' => 'Español de Colombia',
        'es_CL' => 'Español de Chile',
        'es_UY' => 'Español de Uruguay',
        'es_PR' => 'Español de Puerto Rico',
        'es_ES' => 'Español',
        'es_GT' => 'Español de Guatemala',
        'es_PE' => 'Español de Perú',
        'es_MX' => 'Español de México',
        'es_EC' => 'Español de Ecuador',
        'es_AR' => 'Español de Argentina',
        'et' => 'Eesti',
        'eu' => 'Euskara',
        'fa_AF' => '(فارسی (افغانستان',
        'fa_IR' => 'فارسی',
        'fi' => 'Suomi',
        'fr_FR' => 'Français',
        'fr_CA' => 'Français du Canada',
        'fr_BE' => 'Français de Belgique',
        'fur' => 'Friulian',
        'gd' => 'Gàidhlig',
        'gl_ES' => 'Galego',
        'gu' => 'ગુજરાતી',
        'haz' => 'هزاره گی',
        'he_IL' => 'עִבְרִית',
        'hi_IN' => 'हिन्दी',
        'hr' => 'Hrvatski',
        'hsb' => 'Hornjoserbšćina',
        'hu_HU' => 'Magyar',
        'hy' => 'Հայերեն',
        'id_ID' => 'Bahasa Indonesia',
        'is_IS' => 'Íslenska',
        'it_IT' => 'Italiano',
        'ja' => '日本語',
        'jv_ID' => 'Basa Jawa',
        'ka_GE' => 'ქართული',
        'kab' => 'Taqbaylit',
        'kk' => 'Қазақ тілі',
        'km' => 'ភាសាខ្មែរ',
        'kn' => 'ಕನ್ನಡ',
        'ko_KR' => '한국어',
        'ckb' => 'كوردی‎',
        'lo' => 'ພາສາລາວ',
        'lt_LT' => 'Lietuvių kalba',
        'lv' => 'Latviešu valoda',
        'mk_MK' => 'Македонски јазик',
        'ml_IN' => 'മലയാളം',
        'mn' => 'Монгол',
        'mr' => 'मराठी',
        'ms_MY' => 'Bahasa Melayu',
        'my_MM' => 'ဗမာစာ',
        'nb_NO' => 'Norsk bokmål',
        'ne_NP' => 'नेपाली',
        'nl_NL_formal' => 'Nederlands (Formeel)',
        'nl_BE' => 'Nederlands (België)',
        'nl_NL' => 'Nederlands',
        'nn_NO' => 'Norsk nynorsk',
        'oci' => 'Occitan',
        'pa_IN' => 'ਪੰਜਾਬੀ',
        'pl_PL' => 'Polski',
        'ps' => 'پښتو',
        'pt_PT' => 'Português',
        'pt_PT_ao90' => 'Português (AO90)',
        'pt_AO' => 'Português de Angola',
        'pt_BR' => 'Português do Brasil',
        'rhg' => 'Ruáinga',
        'ro_RO' => 'Română',
        'ru_RU' => 'Русский',
        'sah' => 'Сахалыы',
        'snd' => 'سنڌي',
        'si_LK' => 'සිංහල',
        'sk_SK' => 'Slovenčina',
        'skr' => 'سرائیکی',
        'sl_SI' => 'Slovenščina',
        'sq' => 'Shqip',
        'sr_RS' => 'Српски језик',
        'sv_SE' => 'Svenska',
        'sw' => 'Kiswahili',
        'szl' => 'Ślōnskŏ gŏdka',
        'ta_IN' => 'தமிழ்',
        'ta_LK' => 'தமிழ்',
        'te' => 'తెలుగు',
        'th' => 'ไทย',
        'tl' => 'Tagalog',
        'tr_TR' => 'Türkçe',
        'tt_RU' => 'Татар теле',
        'tah' => 'Reo Tahiti',
        'ug_CN' => 'ئۇيغۇرچە',
        'uk' => 'Українська',
        'ur' => 'اردو',
        'uz_UZ' => 'O‘zbekcha',
        'vi' => 'Tiếng Việt',
        'zh_TW' => '繁體中文',
        'zh_HK' => '香港中文版	',
        'zh_CN' => '简体中文',
    );
}

// Define rtl
/**
 * Check whether the site locale is written right to left.
 *
 * @return bool True for Arabic, Hebrew and Urdu locales.
 */
function tta_is_rtl()
{
    global $locale;
    if (false !== strpos($locale, 'ar')
        || false !== strpos($locale, 'he')
        || false !== strpos($locale, 'he_IL')
        || false !== strpos($locale, 'ur')
    ) {
        $rtl = true;
    } else {
        $rtl = false;
    }

    return $rtl;
}


/**
 * TTS-249: build the player-1 button CSS from the global customize settings,
 * for injection into the document head via wp_add_inline_style() (attached to
 * the `text-to-audio-button` stylesheet handle). This replaces the inline
 * style="" attribute the JS used to set on the button — the values are global
 * per-site settings (identical for every player-1 button), so one class-scoped
 * rule covers them all. The hover/icon values are exposed as --tts-* custom
 * properties which the static stylesheet (text-to-audio-button.css) consumes.
 *
 * @return string CSS (no <style> wrapper).
 */
function tta_get_player_button_inline_css()
{
    $customize = (array) TTA_Helper::tts_get_settings('customize');
    $settings  = (array) TTA_Helper::tts_get_settings('settings');

    $backgroundColor = isset($customize['backgroundColor']) ? $customize['backgroundColor'] : '#184c53';
    $color           = isset($customize['color']) ? $customize['color'] : '#ffffff';
    $width           = isset($customize['width']) ? $customize['width'] : '100';
    $height          = isset($customize['height']) ? $customize['height'] . 'px' : '50px';
    $border          = isset($customize['border']) ? $customize['border'] . 'px' : '0px';
    $border_color    = isset($customize['border_color']) ? $customize['border_color'] : '#000000';
    $border          = $border . ' solid ' . $border_color;
    $border_radius   = isset($customize['borderRadius']) ? $customize['borderRadius'] . 'px' : '4px';
    $font_size       = isset($customize['fontSize']) ? $customize['fontSize'] . 'px' : '18px';
    $margin_top      = isset($customize['marginTop']) ? $customize['marginTop'] . 'px' : '0px';
    $margin_bottom   = isset($customize['marginBottom']) ? $customize['marginBottom'] . 'px' : '0px';
    // TTS-296: px, not % — see the matching note on the inline-style path above.
    $margin_left     = isset($customize['marginLeft']) ? $customize['marginLeft'] . 'px' : '0px';
    $margin_right    = isset($customize['marginRight']) ? $customize['marginRight'] . 'px' : '0px';
    $hover_bg        = isset($customize['hoverBackgroundColor']) ? $customize['hoverBackgroundColor'] : '#000000';
    $hover_color     = isset($customize['hoverTextColor']) ? $customize['hoverTextColor'] : '#ffffff';
    $icon_display    = (isset($settings['tta__settings_display_btn_icon']) && $settings['tta__settings_display_btn_icon']) ? 'inline-block' : 'none';

    // TTS-407: player 1's <button> only; Pro's MP3 player uses the class on a <div>.
    $css  = ':where(button).tts__listent_content{';
    $css .= 'background-color:' . esc_attr($backgroundColor) . ';';
    $css .= 'color:' . esc_attr($color) . ';';
    $css .= 'width:' . esc_attr($width) . '%;';
    $css .= 'height:' . esc_attr($height) . ';';
    $css .= 'font-size:' . esc_attr($font_size) . ';';
    $css .= 'border:' . esc_attr($border) . ';';
    $css .= 'border-radius:' . esc_attr($border_radius) . ';';
    $css .= 'margin:' . esc_attr($margin_top) . ' ' . esc_attr($margin_right) . ' ' . esc_attr($margin_bottom) . ' ' . esc_attr($margin_left) . ';';
    $css .= 'display:flex;align-items:center;justify-content:space-between;padding:8px 12px;text-decoration:none;cursor:pointer;box-sizing:border-box;';
    // Hover/icon values consumed by the static stylesheet's :hover rules.
    $css .= '--tts-hover-bg:' . esc_attr($hover_bg) . ';';
    $css .= '--tts-hover-color:' . esc_attr($hover_color) . ';';
    $css .= '--tts-color:' . esc_attr($color) . ';';
    $css .= '--tts-icon-display:' . esc_attr($icon_display) . ';';
    $css .= '}';

    return $css;
}


/**
 * Save the default button texts on first use and return them.
 *
 * @param string $content_read_time Reading time, passed to the filter.
 * @return array Button texts, filtered by `tts_initial_button_texts`.
 */
function set_initial_button_texts($content_read_time)
{
    if (!get_option('tta__button_text_arr')) {

        // Button listen text.
        $listen_text = __("Listen", 'text-to-audio');
        $pause_text = __('Pause', 'text-to-audio');
        $resume_text = __('Resume', 'text-to-audio');
        $replay_text = __('Replay', 'text-to-audio');
        $start_text = __('Start', 'text-to-audio');
        $stop_text = __('Stop', 'text-to-audio');

        update_option('tta__button_text_arr', [
            'listen_text' => $listen_text,
            'pause_text' => $pause_text,
            'resume_text' => $resume_text,
            'replay_text' => $replay_text,
            'start_text' => $start_text,
            'stop_text' => $stop_text,
            'players' => \TTA\TTA_Player_Icons::default_players(),
        ]);

    }

    return apply_filters('tts_initial_button_texts', [
        'listen_text' => $listen_text,
        'pause_text' => $pause_text,
        'resume_text' => $resume_text,
        'replay_text' => $replay_text,
        'start_text' => $start_text,
        'stop_text' => $stop_text,
    ], $content_read_time);
}


/**
 * Get the active player ID from the settings.
 *
 * Falls back to player 1 when the saved player is not available, for example
 * after Pro was deactivated. Filter: `tts_get_player_id`.
 *
 * @return int Player ID.
 */
function get_player_id()
{

    $customize_settings = (array)TTA_Helper::tts_get_settings('customize');
    $customize_settings['buttonSettings'] = isset($customize_settings['buttonSettings']) ? (array)$customize_settings['buttonSettings'] : [
        'id' => 1,
        'button_position' => 'before_content',
        'display_player_to' => ['all'],
        'who_can_download_mp3_file' => ['all'],
    ];


    $player_id = isset($customize_settings['buttonSettings']['id']) ? (int) $customize_settings['buttonSettings']['id'] : 1;

    $player_id = (int) apply_filters('tts_get_player_id', $player_id);

    // TTS-249: capability fallback — NOT a license check. Free ships only player 1;
    // Pro registers 2-6 via `tts_available_players`. If the saved id has no
    // implementation present (e.g. Pro was deactivated leaving a stale id), fall
    // back to 1 so the player still works. This replaces the old license clamp
    // that the wp.org review flagged as trialware (Guideline 5).
    $available = array_keys( TTA_Helper::get_available_players() );
    if (!in_array($player_id, $available, true)) {
        $player_id = 1;
    }

    return $player_id;


}

/**
 * TTS-250: Detect whether the AtlasVoice companion add-on plugin is installed
 * and active. This is a plugin-PRESENCE check (the add-on is a separate plugin),
 * NOT a license/trialware gate — the free plugin is fully functional on its own.
 * Renamed from is_pro_active() to better reflect intent; is_pro_active() is kept
 * below as a deprecated backward-compatible alias.
 */
function is_atlasvoice_addon_functional()
{

    if (!function_exists('is_plugin_active')) {
        include_once ABSPATH . 'wp-admin/includes/plugin.php';
    }

    $addon_plugins = [
        'text-to-speech-pro/text-to-audio-pro.php',
        'text-to-speech-pro-premium/text-to-audio-pro.php',
        'text-to-audio-pro/text-to-audio-pro.php',
        'text-to-audio-pro-premium/text-to-audio-pro.php',
    ];

    $status = false;

    foreach ($addon_plugins as $plugin) {
        if (is_plugin_active($plugin)) {
            $status = true;
            break; // Exit loop as soon as one active plugin is found
        }
    }

    // New filter name; old name kept applied for backward compatibility.
    $status = apply_filters('tts_is_atlasvoice_addon_functional', $status);
    $status = apply_filters('tts_is_pro_active', $status);


    return $status;


}

/**
 * @deprecated TTS-250 Use is_atlasvoice_addon_functional() instead.
 * Backward-compatible alias retained as a safety net.
 */
function is_pro_active()
{
    return is_atlasvoice_addon_functional();
}

/**
 * Write debug logs for Text-to-Audio plugin.
 *
 * @param string $message  The log message.
 */
function tts_debug( $message ) {
    // TTS-247: write to uploads/atlasvoice/ instead of wp-content/debug.log.
    // wp.org guideline forbids writing into the plugin folder or hijacking
    // core's debug.log; create the per-plugin folder lazily under wp_upload_dir().
    $upload = wp_upload_dir();
    if ( ! empty( $upload['error'] ) ) {
        return;
    }
    $dir = trailingslashit( $upload['basedir'] ) . 'atlasvoice';
    if ( ! file_exists( $dir ) ) {
        wp_mkdir_p( $dir );
        @file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
    }
    $log_file = $dir . '/debug.log';

    // TTS-247: print_r is the readable serializer for debug logs; the
    // log file is gated by tts_debug() being called explicitly from a
    // dev/troubleshoot context, not in production hot paths.
    $time = gmdate( 'Y-m-d H:i:s' );
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
    $formatted_message = "[$time] [atlasvoice] " . print_r( $message, true ) . PHP_EOL;

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    file_put_contents( $log_file, $formatted_message, FILE_APPEND | LOCK_EX );
}

/**
 * TTS-238: Emit AtlasVoice comment markers around post content for Free sites.
 *
 * Strictly opt-in. Runs ONLY when:
 *   - Setting `tta__settings_use_atlasvoice_extractor` is ON
 *   - Pro plugin is NOT active (Pro emits markers in its own filter so we skip
 *     here to avoid double-wrapping)
 *   - We're in the main query on a singular post the plugin should handle
 *
 * Additive-only: never modifies content when opt-in is off. Filter-gated
 * so integrators can fine-tune (tts_free_emit_atlasvoice_markers).
 */
function tta_free_emit_atlasvoice_markers( $content ) {
    // Pro handles its own emission — don't double-wrap.
    if ( function_exists( 'is_pro_active' ) && is_pro_active() ) {
        return $content;
    }

    if ( is_admin() || ! in_the_loop() || ! is_main_query() ) {
        return $content;
    }

    if ( ! is_singular() ) {
        return $content;
    }

    // Respect "Allow Listening For Post Type" and skip secondary loops: don't emit
    // markers/wrapper on content the player itself would skip (e.g. a Page when only
    // `post` is enabled, or a Post Cards sub-loop). Same gate as the player button so
    // emission and the player stay in lockstep.
    if ( ! \TTA\TTA_Helper::should_load_button() || TTA_Helper::is_secondary_loop() ) {
        return $content;
    }

    // D26.7 — emit the wrapper + comment markers on Free (was previously
    // gated on the now-removed `tta__settings_use_atlasvoice_extractor`).
    // The wrapper can be opted out via tta__settings_emit_legacy_wrapper
    // for themes whose layout breaks on it; markers always emit so the
    // picker has something to target.
    $settings    = \TTA\TTA_Helper::tts_get_settings( 'settings' );
    $emit_wrapper = ! isset( $settings['tta__settings_emit_legacy_wrapper'] )
        ? true
        : ! empty( $settings['tta__settings_emit_legacy_wrapper'] );
    $emit_wrapper = (bool) apply_filters( 'tts_emit_legacy_wrapper', $emit_wrapper, $content, get_the_ID() );

    // Let integrators opt out of marker emission specifically.
    $emit_markers = (bool) apply_filters( 'tts_free_emit_atlasvoice_markers', true, get_the_ID() );

    if ( ! $emit_markers && ! $emit_wrapper ) {
        return $content;
    }

    static $btn_no = 0;
    $btn_no++;

    $body = $emit_wrapper
        ? '<div class="tts_content_wrapper_' . intval( $btn_no ) . '">' . $content . '</div>'
        : $content;

    if ( ! $emit_markers ) {
        return $body;
    }

    return '<!--atlasvoice:start:' . intval( $btn_no ) . '-->'
         . $body
         . '<!--atlasvoice:end:' . intval( $btn_no ) . '-->';
}
add_filter( 'the_content', 'tta_free_emit_atlasvoice_markers', 20 );

