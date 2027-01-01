<?php

/**
 * Whitelist management through the real REST server and the real Settings API.
 */
class SettingsIntegrationTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	private function log_in( $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function dispatch( $method, $route, $body = null ) {
		$request = new WP_REST_Request( $method, "/rest-filter/v1/$route" );
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_routes_reject_callers_without_manage_options() {
		foreach ( array( 'vars', 'post-types' ) as $route ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->dispatch( 'GET', $route )->get_status() );
			$this->log_in( 'editor' );
			$this->assertSame( 403, $this->dispatch( 'GET', $route )->get_status() );
		}
		$this->assertSame( 403, $this->dispatch( 'PATCH', 'vars', array( 'vars' => array( 'order' ) ) )->get_status() );
		$this->assertSame( 403, $this->dispatch( 'PATCH', 'post-types', array( 'types' => array( 'post' ) ) )->get_status() );
		$this->assertSame( 403, $this->dispatch( 'DELETE', 'post-types' )->get_status() );
		$this->assertFalse( get_option( REST_FILTER_OPTION ) );
		$this->assertFalse( get_option( REST_FILTER_POST_TYPES_OPTION ) );
	}

	public function test_default_vars_include_core_public_query_vars() {
		$this->log_in( 'administrator' );
		$data = $this->dispatch( 'GET', 'vars' )->get_data();
		$this->assertSame( 'default', $data['source'] );
		foreach ( array( 'order', 'orderby', 's', 'tag', 'posts_per_page', 'meta_query' ) as $var ) {
			$this->assertContains( $var, $data['vars'] );
		}
	}

	public function test_vars_can_be_replaced() {
		$this->log_in( 'administrator' );
		$response = $this->dispatch( 'PATCH', 'vars', array( 'vars' => array( 'order', 'lang', 'bad;var' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'vars'   => array( 'order', 'lang' ),
				'source' => 'option',
			),
			$response->get_data()
		);
		$this->assertSame( array( 'order', 'lang' ), get_option( REST_FILTER_OPTION ) );
	}

	public function test_invalid_vars_are_rejected() {
		$this->log_in( 'administrator' );
		foreach ( array( array(), array( 'vars' => array( 1 => array( 'x' ) ) ), array( 'vars' => array( ';;' ) ) ) as $body ) {
			$this->assertSame( 400, $this->dispatch( 'PATCH', 'vars', $body )->get_status() );
		}
		$this->assertFalse( get_option( REST_FILTER_OPTION ) );
	}

	public function test_post_types_can_be_replaced_and_reset() {
		$this->log_in( 'administrator' );
		$data = $this->dispatch( 'PATCH', 'post-types', array( 'types' => array( 'post', 'nonexistent' ) ) )->get_data();
		$this->assertSame( 'option', $data['source'] );
		$this->assertSame( array( 'post' ), $data['types'] );
		$this->assertContains( 'page', $data['available'] );

		$data = $this->dispatch( 'DELETE', 'post-types' )->get_data();
		$this->assertSame( 'default', $data['source'] );
		$this->assertSame( $data['available'], $data['types'] );
	}

	public function test_settings_api_sanitizes_the_textarea_value() {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		rest_filter_register_setting();
		update_option( REST_FILTER_OPTION, "lang\norder\nbad;var" );
		$this->assertSame( array( 'lang', 'order' ), get_option( REST_FILTER_OPTION ) );

		update_option( REST_FILTER_OPTION, '' );
		$this->assertSame( array( 'lang', 'order' ), get_option( REST_FILTER_OPTION ) );
		unregister_setting( 'rest_filter', REST_FILTER_OPTION );
	}

	public function test_settings_page_renders_for_administrators_only() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->log_in( 'editor' );
		$this->assertSame( '', get_echo( 'rest_filter_render_settings_page' ) );

		$this->log_in( 'administrator' );
		$html = get_echo( 'rest_filter_render_settings_page' );
		$this->assertStringContainsString( 'name="rest_filter_allowed_vars"', $html );
		$this->assertStringContainsString( 'name="rest_filter_post_types[]" value="post"', $html );
		$this->assertStringContainsString( '_wpnonce', $html );
	}
}
