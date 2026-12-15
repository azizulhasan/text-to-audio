<?php
/**
 * TTS-378 step 0: the text the plugin prepares for speech, per fixed post.
 *
 * Text collection must be exactly the same in production (2.4.2) and on the
 * branch, and must not change in steps 1 to 6. For each post of the fixed set
 * (tests/fixtures/parity/posts/*.html: block, classic, shortcodes, a stored
 * page-builder sample, over 5,000 characters, emoji, Bengali) this records:
 *
 * - `content`: the_content after the plugin's speech hooks (excluded tags out,
 *   sentence delimiters in): the HTML the browser extractor reads, in one
 *   form for every WordPress version (Parity_Golden::core_markup());
 * - `clean`: tta_clean_content() of that HTML, the server's plain text;
 * - `job_text`: TTA\Cloud\Jobs::text_for_post(), what an audio job sends;
 * - and once, TTA\TTA_Speech::payload(), the rules printed for the browser.
 *
 * Golden file: tests/fixtures/parity/free/spoken-text.json.
 *
 * @package TTA
 */

use TTA\TTA_Speech;

require_once dirname( __DIR__, 2 ) . '/includes/class-parity-golden.php';

/**
 * @coversNothing
 */
class SpokenTextParityTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		foreach ( array( 'tta_settings_data', 'tta_listening_settings', 'tta_customize_settings' ) as $option ) {
			delete_option( $option );
		}
		\TTA\TTA_Cache::flush();
	}

	/** The fixed post set, name => HTML. */
	private function posts() {
		$posts = array();
		foreach ( glob( dirname( __DIR__, 3 ) . '/fixtures/parity/posts/*.html' ) as $file ) {
			// A Windows checkout may turn the line ends into CRLF; the post is the same.
			$posts[ basename( $file, '.html' ) ] = str_replace( "\r\n", "\n", (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		ksort( $posts );
		return $posts;
	}

	public function test_the_fixed_post_set_is_complete() {
		$this->assertSame(
			array( 'bengali', 'block', 'classic', 'emoji', 'long', 'page-builder', 'shortcodes' ),
			array_keys( $this->posts() )
		);
		$this->assertGreaterThan( 5000, mb_strlen( $this->posts()['long'] ) );
	}

	public function test_spoken_text_of_every_fixed_post_equals_the_recording() {
		$out = array( 'payload' => TTA_Speech::payload() );

		$import_id = 900400; // Fixed ids: the text must not depend on the run order.
		foreach ( $this->posts() as $name => $html ) {
			$id = self::factory()->post->create(
				array(
					'import_id'    => $import_id++,
					'post_title'   => 'Parity: ' . $name,
					'post_content' => $html,
					'post_status'  => 'publish',
				)
			);
			$this->go_to( get_permalink( $id ) );
			setup_postdata( get_post( $id ) );

			$content = (string) apply_filters( 'the_content', get_post( $id )->post_content );
			// The block editor's ids and the shortcode counter differ by run order.
			$content = preg_replace( '/\bid="[^"]*"/', 'id="<id>"', $content );

			$out[ $name ] = array(
				// Core's own markup differs by WordPress version: see Parity_Golden::core_markup().
				'content'  => Parity_Golden::core_markup( $content ),
				'clean'    => tta_clean_content( $content ),
				'job_text' => preg_replace( '/\bid="[^"]*"/', 'id="<id>"', \TTA\Cloud\Jobs::text_for_post( $id ) ),
			);
			wp_reset_postdata();
		}

		Parity_Golden::assert_matches( $this, 'spoken-text.json', $out );
	}
}
