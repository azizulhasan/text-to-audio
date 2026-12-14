<?php
/**
 * TTS-378 step 0: frozen shapes of the tta/v1 routes the admin app calls.
 *
 * The route list is built from a grep of src/admin-app/src inside the test,
 * never by hand, so a new screen call cannot slip past. For each route the
 * golden file holds: the methods and argument names/types the route accepts,
 * and for a GET the status and the shape (keys and types, not values) of the
 * answer an administrator gets. Outgoing HTTP is blocked, so nothing reaches
 * the AtlasVoice service and the answers do not depend on the network.
 *
 * Golden file: tests/fixtures/parity/free/rest-shapes.json. After step 0 only
 * the TTS-347 lead changes it (PARITY_UPDATE=1).
 *
 * @package TTA
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-parity-golden.php';

/**
 * @coversNothing
 */
class RestShapeParityTest extends WP_UnitTestCase {

	/** @var int A post for the per-post routes. */
	private $post_id;

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Parity post',
				'post_content' => 'Hello world. This is the parity post.',
				'post_status'  => 'publish',
			)
		);
		global $wp_rest_server;
		$wp_rest_server = null;
		rest_get_server();
		add_filter( 'pre_http_request', array( $this, 'block_http' ), 1, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'block_http' ), 1 );
		parent::tear_down();
	}

	/** No request leaves the test: every outgoing call fails the same way. */
	public function block_http( $pre, $args, $url ) {
		return new WP_Error( 'parity_offline', 'Network blocked in parity tests.' );
	}

	/**
	 * The routes the admin app calls, from its source.
	 *
	 * @return string[]
	 */
	private function screen_routes() {
		return Parity_Golden::admin_app_routes( dirname( __DIR__, 4 ) . '/src/admin-app/src', 'tta/v1/' );
	}

	/**
	 * The registered route a screen path is served by.
	 *
	 * @param string $path e.g. /tta/v1/post-panel/12.
	 * @return array|null [ pattern, endpoints ]
	 */
	private function find_route( $path ) {
		foreach ( rest_get_server()->get_routes() as $pattern => $endpoints ) {
			if ( preg_match( '@^' . $pattern . '$@i', $path ) ) {
				return array( $pattern, $endpoints );
			}
		}
		return null;
	}

	public function test_the_admin_app_still_calls_about_forty_routes() {
		$routes = $this->screen_routes();
		$this->assertGreaterThan( 30, count( $routes ), 'the grep found too few routes: is the admin app source still at src/admin-app/src?' );
	}

	public function test_route_list_and_shapes_equal_the_recording() {
		$out = array();

		foreach ( $this->screen_routes() as $route ) {
			$parts = explode( '?', $route, 2 );
			$path  = '/' . rtrim( $parts[0], '/' );
			$query = array();
			if ( isset( $parts[1] ) ) {
				parse_str( $parts[1], $query );
			}
			if ( '/' === substr( $parts[0], -1 ) ) {
				// A per-post route: the screen appends the post id.
				$path .= '/' . $this->post_id;
			}

			$found = $this->find_route( $path );
			if ( null === $found ) {
				$out[ $route ] = 'NOT REGISTERED';
				continue;
			}

			list( $pattern, $endpoints ) = $found;
			$entry = array(
				'route'     => $pattern,
				'endpoints' => array(),
			);
			$has_get = false;
			foreach ( $endpoints as $endpoint ) {
				$methods = array_keys( $endpoint['methods'] );
				sort( $methods );
				$args = array();
				foreach ( (array) $endpoint['args'] as $name => $arg ) {
					$args[ $name ] = isset( $arg['type'] ) ? $arg['type'] : 'any';
				}
				ksort( $args );
				$entry['endpoints'][] = array(
					'methods' => $methods,
					'args'    => $args,
				);
				$has_get = $has_get || in_array( 'GET', $methods, true );
			}

			if ( $has_get ) {
				$request = new WP_REST_Request( 'GET', $path );
				// The screens always send the REST nonce (src/admin-app/src/api.js).
				$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
				foreach ( $query as $key => $value ) {
					$request->set_param( $key, $value );
				}
				$response       = rest_get_server()->dispatch( $request );
				$entry['get']   = array(
					'status' => $response->get_status(),
					'shape'  => Parity_Golden::shape( $response->get_data() ),
				);
			}

			$out[ $route ] = $entry;
		}

		Parity_Golden::assert_matches( $this, 'rest-shapes.json', $out );
	}
}
