<?php
/**
 * TTS-347: the "What's new" card of Home.
 *
 * @package TTA
 */

use TTA\Help\Whats_New;

/**
 * Whats_New::all(): the items, the filter and what it cleans.
 */
class WhatsNewTest extends WP_UnitTestCase {

	public function tearDown(): void {
		remove_all_filters( 'atlasvoice_whats_new' );
		parent::tearDown();
	}

	public function test_each_item_has_a_title_help_and_a_route_of_the_app() {
		$items = Whats_New::all();

		$this->assertNotEmpty( $items );
		foreach ( $items as $item ) {
			$this->assertSame( array( 'title', 'help', 'route' ), array_keys( $item ) );
			$this->assertNotSame( '', $item['title'] );
			$this->assertMatchesRegularExpression( '/^[a-z0-9_-]*(:[a-z0-9_-]+)?$/', $item['route'] );
		}
	}

	public function test_an_extension_can_add_an_item_and_bad_ones_are_dropped() {
		add_filter(
			'atlasvoice_whats_new',
			static function ( $items ) {
				$items[] = array(
					'title' => '<b>Pro reports</b>',
					'help'  => 'Weekly email.',
					'route' => 'insights:Overview"><script>',
				);
				$items[] = array( 'help' => 'No title.' );
				$items[] = 'not an item';
				return $items;
			}
		);

		$items = Whats_New::all();
		$last  = end( $items );

		$this->assertSame( 'Pro reports', $last['title'] );
		$this->assertSame( 'insights:overviewscript', $last['route'] );
		foreach ( $items as $item ) {
			$this->assertNotSame( 'No title.', $item['help'] );
		}
	}

	public function test_it_shows_six_at_most_and_survives_a_broken_filter() {
		add_filter(
			'atlasvoice_whats_new',
			static function () {
				return array_fill( 0, 10, array( 'title' => 'Same' ) );
			}
		);
		$this->assertCount( 6, Whats_New::all() );

		remove_all_filters( 'atlasvoice_whats_new' );
		add_filter( 'atlasvoice_whats_new', '__return_false' );
		$this->assertSame( array(), Whats_New::all() );
	}
}
