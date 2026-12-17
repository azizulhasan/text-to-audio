<?php
/**
 * Tests for the one link builder behind every Buy, Upgrade, Compare, Demo
 * and refund link in Free and Pro (TTS-258, TTS-405).
 *
 * @package TTA
 */

use TTA\TTA_Helper;

/**
 * @covers \TTA\TTA_Helper::get_marketing_site
 * @covers \TTA\TTA_Helper::get_pro_url
 * @covers \TTA\TTA_Helper::get_pro_url_config
 */
class ProLinksTest extends WP_UnitTestCase {

	public function tear_down() {
		remove_all_filters( 'tts_marketing_site' );
		remove_all_filters( 'tts_pro_url' );
		parent::tear_down();
	}

	public function test_every_page_hangs_off_the_one_site_address() {
		$site  = TTA_Helper::get_marketing_site();
		$bases = TTA_Helper::get_pro_url_config()['bases'];

		$this->assertSame( TTA_Helper::MARKETING_SITE, $site );
		foreach ( array( 'pricing', 'product', 'demo', 'refund' ) as $page ) {
			$this->assertStringStartsWith( $site . '/', $bases[ $page ] );
		}
	}

	public function test_the_site_address_can_be_changed_by_a_filter_to_our_own_hosts_only() {
		add_filter(
			'tts_marketing_site',
			static function () {
				return 'https://atlasaidev.com/';
			}
		);
		$this->assertSame( 'https://atlasaidev.com', TTA_Helper::get_marketing_site() );
		$this->assertStringStartsWith( 'https://atlasaidev.com/plugins/text-to-speech-pro/pricing/?', TTA_Helper::get_pro_url() );

		foreach ( array( 'https://evil.example', 'http://atlasaidev.com', 'https://atlasaidev.com.evil.example', 'javascript:alert(1)', array() ) as $bad ) {
			remove_all_filters( 'tts_marketing_site' );
			add_filter(
				'tts_marketing_site',
				static function () use ( $bad ) {
					return $bad;
				}
			);
			$this->assertSame( TTA_Helper::MARKETING_SITE, TTA_Helper::get_marketing_site(), 'refused: ' . wp_json_encode( $bad ) );
		}
	}

	public function test_a_link_carries_the_utm_tags_of_its_place() {
		parse_str( (string) wp_parse_url( TTA_Helper::get_pro_url( 'admin', 'Home Card' ), PHP_URL_QUERY ), $query );

		$this->assertSame(
			array(
				'utm_source'   => 'text-to-audio',
				'utm_medium'   => 'plugin_admin',
				'utm_campaign' => 'free_to_pro',
				'utm_content'  => 'homecard',
			),
			$query
		);
	}

	public function test_the_wizard_and_pro_are_told_apart() {
		$this->assertStringContainsString( 'utm_medium=onboarding', TTA_Helper::get_pro_url( 'wizard' ) );

		$pro = TTA_Helper::get_pro_url( 'pro', 'voice_upsell' );
		$this->assertStringContainsString( 'utm_source=text-to-audio-pro', $pro );
		$this->assertStringContainsString( 'utm_campaign=pro_upgrade', $pro );
	}

	public function test_a_known_plan_is_named_in_the_link() {
		foreach ( TTA_Helper::PLAN_IDS as $plan ) {
			$this->assertStringEndsWith( '&plan=' . $plan, TTA_Helper::get_pro_url( 'admin', 'x', 'pricing', $plan ) );
		}
		$this->assertSame(
			array( '1-yearly', '1-lifetime', '5-yearly', '5-lifetime', '10-yearly', '10-lifetime' ),
			TTA_Helper::PLAN_IDS,
			'the plan ids are a contract with the website: add only'
		);
	}

	public function test_an_unknown_plan_is_left_out() {
		foreach ( array( '', '3-yearly', '5-monthly', '5-lifetime"><script>', 5 ) as $plan ) {
			$this->assertStringNotContainsString( 'plan=', TTA_Helper::get_pro_url( 'admin', 'x', 'pricing', $plan ) );
		}
	}

	public function test_the_config_for_javascript_lists_the_plans() {
		$this->assertSame( TTA_Helper::PLAN_IDS, TTA_Helper::get_pro_url_config()['plans'] );
	}

	public function test_the_filter_still_sees_every_part_and_the_plan() {
		$seen = array();
		add_filter(
			'tts_pro_url',
			static function ( $url, ...$args ) use ( &$seen ) {
				$seen = $args;
				return $url;
			},
			10,
			5
		);

		TTA_Helper::get_pro_url( 'admin', 'home_card', 'pricing', '5-lifetime' );

		$this->assertSame( array( 'admin', 'home_card', 'pricing', '5-lifetime' ), $seen );
	}
}
