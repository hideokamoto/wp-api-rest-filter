<?php

/**
 * `filter[...]` on real REST API collections: request -> posts controller -> WP_Query -> database.
 */
class FilterParamIntegrationTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		// The core test case resets post types only for core's own tests.
		foreach ( array( 'rf_event', 'rf_hidden' ) as $post_type ) {
			if ( post_type_exists( $post_type ) ) {
				unregister_post_type( $post_type );
			}
		}
		parent::tear_down();
	}

	private function create_post( $title, $args = array() ) {
		return self::factory()->post->create( array_merge( array( 'post_title' => $title ), $args ) );
	}

	/**
	 * Creates three posts, oldest first.
	 */
	private function create_dated_posts( $post_type = 'post' ) {
		$ids = array();
		foreach ( array( '2020-01-01', '2021-01-01', '2022-01-01' ) as $date ) {
			$ids[] = $this->create_post( $date, array( 'post_date' => "$date 00:00:00", 'post_type' => $post_type ) );
		}
		return $ids;
	}

	private function get( $filter = null, $route = '/wp/v2/posts' ) {
		$request = new WP_REST_Request( 'GET', $route );
		if ( null !== $filter ) {
			$request->set_query_params( array( 'filter' => $filter ) );
		}
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		return $response;
	}

	private function get_ids( $filter = null, $route = '/wp/v2/posts' ) {
		return wp_list_pluck( $this->get( $filter, $route )->get_data(), 'id' );
	}

	public function test_order_is_applied() {
		$ids = $this->create_dated_posts();
		$this->assertSame( array_reverse( $ids ), $this->get_ids() );
		$this->assertSame( $ids, $this->get_ids( array( 'order' => 'ASC' ) ) );
	}

	public function test_non_array_filter_is_ignored() {
		$ids = $this->create_dated_posts();
		$this->assertSame( array_reverse( $ids ), $this->get_ids( 'order=ASC' ) );
	}

	public function test_posts_per_page_limits_results_and_paging_headers() {
		$this->create_dated_posts();
		$response = $this->get( array( 'posts_per_page' => '2' ) );
		$this->assertCount( 2, $response->get_data() );
		$headers = $response->get_headers();
		$this->assertSame( 3, (int) $headers['X-WP-Total'] );
	}

	public function test_posts_per_page_out_of_range_keeps_the_rest_default() {
		self::factory()->post->create_many( 12 );
		foreach ( array( '-1', '0', '101' ) as $value ) {
			$this->assertCount( 10, $this->get_ids( array( 'posts_per_page' => $value ) ), "posts_per_page=$value" );
		}
	}

	public function test_meta_vars_select_posts() {
		$blue = $this->create_post( 'blue' );
		$red  = $this->create_post( 'red' );
		$this->create_post( 'none' );
		update_post_meta( $blue, 'color', 'blue' );
		update_post_meta( $red, 'color', 'red' );

		$this->assertSame( array( $blue ), $this->get_ids( array( 'meta_key' => 'color', 'meta_value' => 'blue' ) ) );
		$this->assertSame(
			array( $red ),
			$this->get_ids(
				array(
					'meta_query' => array(
						array(
							'key'     => 'color',
							'value'   => 'blue',
							'compare' => '!=',
						),
					),
				)
			)
		);
	}

	public function test_taxonomy_var_selects_posts() {
		$tagged = $this->create_post( 'tagged' );
		$this->create_post( 'untagged' );
		wp_set_post_tags( $tagged, 'news' );
		$this->assertSame( array( $tagged ), $this->get_ids( array( 'tag' => 'news' ) ) );
	}

	/**
	 * Bogo registers `lang` through `query_vars`, and reads it from WP_Query.
	 */
	public function test_var_registered_by_another_plugin_reaches_wp_query() {
		$this->create_post( 'post' );
		$seen = array();
		add_action(
			'pre_get_posts',
			function ( $query ) use ( &$seen ) {
				$seen[] = $query->get( 'lang' );
			}
		);
		$this->get( array( 'lang' => 'en' ) );
		$this->assertNotContains( 'en', $seen, 'An unregistered var must not reach WP_Query.' );

		add_filter(
			'query_vars',
			function ( $vars ) {
				$vars[] = 'lang';
				return $vars;
			}
		);
		$this->get( array( 'lang' => 'en' ) );
		$this->assertContains( 'en', $seen );
	}

	public function test_saved_whitelist_blocks_other_vars() {
		$ids = $this->create_dated_posts();
		update_option( REST_FILTER_OPTION, array( 'posts_per_page' ), false );
		$this->assertSame(
			array( $ids[2], $ids[1] ),
			$this->get_ids( array( 'order' => 'ASC', 'posts_per_page' => '2' ) )
		);
	}

	public function test_saved_post_types_limit_where_filter_applies() {
		$posts = $this->create_dated_posts();
		$pages = $this->create_dated_posts( 'page' );
		update_option( REST_FILTER_POST_TYPES_OPTION, array( 'page' ), false );
		$this->assertSame( array_reverse( $posts ), $this->get_ids( array( 'order' => 'ASC' ) ) );
		$this->assertSame( $pages, $this->get_ids( array( 'order' => 'ASC' ), '/wp/v2/pages' ) );
	}

	public function test_custom_post_type_in_rest_accepts_filter() {
		register_post_type( 'rf_event', array( 'public' => true, 'show_in_rest' => true ) );
		register_post_type( 'rf_hidden', array( 'public' => true, 'show_in_rest' => false ) );
		$ids = $this->create_dated_posts( 'rf_event' );
		$this->assertSame( $ids, $this->get_ids( array( 'order' => 'ASC' ), '/wp/v2/rf_event' ) );
		$this->assertContains( 'rf_event', rest_filter_default_post_types() );
		$this->assertNotContains( 'rf_hidden', rest_filter_default_post_types() );
	}

	/**
	 * `post_status` is a private query var in core, so the default whitelist leaves it out.
	 */
	public function test_post_status_is_not_accepted_by_default() {
		$published = $this->create_post( 'published' );
		$this->create_post( 'draft', array( 'post_status' => 'draft' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( $published ), $this->get_ids( array( 'post_status' => 'draft' ) ) );
	}

	/**
	 * Even when a site allows `post_status`, the posts controller drops every post the caller cannot read.
	 */
	public function test_allowed_post_status_does_not_expose_drafts_to_anonymous_callers() {
		$draft = $this->create_post( 'draft', array( 'post_status' => 'draft' ) );
		update_option( REST_FILTER_OPTION, array( 'post_status' ), false );
		$this->assertSame( array(), $this->get_ids( array( 'post_status' => 'draft' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( $draft ), $this->get_ids( array( 'post_status' => 'draft' ) ) );
	}
}
