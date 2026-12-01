<?php

namespace Soli\Taken;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hides taken from not-logged-in visitors on every surface:
 *
 * - Query Loop blocks and other secondary WP_Query instances return nothing
 * - The single page responds with HTTP 403; the archive is disabled
 *   (has_archive => false), and a ?post_type= query gets the same 403
 * - The REST endpoints (collection and single) respond with HTTP 403
 * - oEmbed returns nothing, and canonical redirects never reveal a taak URL
 *
 * Site search is handled in Post_Type via a per-request exclude_from_search.
 * Logged-in users (any role) see everything; draft/private post statuses keep
 * their normal WordPress rules.
 */
class Visibility {

	public function init() {
		add_action( 'pre_get_posts', array( $this, 'hide_from_public_queries' ) );
		// Before redirect_canonical (priority 10), so ?p=<id> gets the 403 and not a redirect.
		add_action( 'template_redirect', array( $this, 'guard_front_end' ), 1 );
		add_filter( 'redirect_canonical', array( $this, 'guard_redirect_canonical' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'guard_rest' ), 10, 3 );
		add_filter( 'rest_prepare_' . Post_Type::POST_TYPE, array( $this, 'guard_rest_prepare' ) );
		add_filter( 'oembed_response_data', array( $this, 'guard_oembed' ), 10, 2 );
	}

	/**
	 * Empty every logged-out query that targets taken, or strip the
	 * post type when the query mixes multiple types (e.g. REST search).
	 *
	 * The main query is left alone entirely: single and archive get a 403
	 * from guard_front_end() (emptying them here would turn that into a
	 * silent 404), and site search is covered by the per-request
	 * exclude_from_search flag in Post_Type.
	 */
	public function hide_from_public_queries( $query ) {
		if ( is_admin() || is_user_logged_in() ) {
			return;
		}

		if ( $query->is_main_query() ) {
			return;
		}

		$post_type = $query->get( 'post_type' );
		if ( empty( $post_type ) ) {
			return;
		}

		if ( is_array( $post_type ) ) {
			if ( ! in_array( Post_Type::POST_TYPE, $post_type, true ) ) {
				return;
			}
			$remaining = array_values( array_diff( $post_type, array( Post_Type::POST_TYPE ) ) );
			if ( empty( $remaining ) ) {
				$query->set( 'post__in', array( 0 ) );
			} else {
				$query->set( 'post_type', $remaining );
			}
		} elseif ( Post_Type::POST_TYPE === $post_type ) {
			$query->set( 'post__in', array( 0 ) );
		}
	}

	/**
	 * 403 for logged-out visits to a single taak or any main query that
	 * targets the post type (e.g. ?post_type=soli_taak), following the
	 * guard pattern in wp-soli-event-plugin.
	 *
	 * With has_archive => false, WordPress does not flag a ?post_type=
	 * request as a post type archive, so the query var is checked
	 * directly — otherwise that URL would render as a 200 listing.
	 */
	public function guard_front_end() {
		if ( is_admin() || is_user_logged_in() ) {
			return;
		}

		$queried_types = (array) get_query_var( 'post_type' );
		if ( ! is_singular( Post_Type::POST_TYPE )
			&& ! in_array( Post_Type::POST_TYPE, $queried_types, true )
			&& ! $this->is_taak_id( get_query_var( 'p' ) )
			&& ! $this->is_taak_id( get_query_var( 'page_id' ) )
		) {
			return;
		}

		wp_die(
			esc_html__( 'Taken are only visible to members. Please log in to view them.', 'soli-taken' ),
			esc_html__( 'Forbidden', 'soli-taken' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * Stops redirect_canonical() from sending a logged-out visitor to a taak
	 * permalink, which would reveal its title slug. Covers ?p=<id> and the
	 * slug guessing WordPress does on a 404.
	 *
	 * @param string|false $redirect_url Target URL.
	 * @return string|false
	 */
	public function guard_redirect_canonical( $redirect_url ) {
		if ( ! $redirect_url || is_user_logged_in() ) {
			return $redirect_url;
		}

		// url_to_postid() runs a WP_Query, which hide_from_public_queries() would empty.
		remove_action( 'pre_get_posts', array( $this, 'hide_from_public_queries' ) );
		$post_id = url_to_postid( $redirect_url );
		add_action( 'pre_get_posts', array( $this, 'hide_from_public_queries' ) );

		if ( $this->is_taak_id( $post_id ) ) {
			return false;
		}

		$query = array();
		wp_parse_str( (string) wp_parse_url( $redirect_url, PHP_URL_QUERY ), $query );
		if ( isset( $query[ Post_Type::POST_TYPE ] )
			|| ( isset( $query['post_type'] ) && in_array( Post_Type::POST_TYPE, (array) $query['post_type'], true ) )
		) {
			return false;
		}

		return $redirect_url;
	}

	/**
	 * 403 for logged-out REST requests handled by the taken controllers.
	 * Matches the handler, not the route string: core matches routes
	 * case-insensitively, so /wp/v2/TAKEN reaches the same controller.
	 * Logged-in requests (cookie or application password) pass through so the
	 * editor and the Query Loop preview keep working.
	 *
	 * @param mixed            $response Current response, null when nothing intervened yet.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  The request (unused).
	 * @return mixed
	 */
	public function guard_rest( $response, $handler, $request ) {
		if ( null !== $response || is_user_logged_in() ) {
			return $response;
		}

		$callback = $handler['callback'] ?? null;
		if ( ! is_array( $callback ) || ! is_object( $callback[0] ?? null ) ) {
			return $response;
		}

		if ( ! in_array( $callback[0], $this->rest_controllers(), true ) ) {
			return $response;
		}

		return $this->rest_forbidden();
	}

	/**
	 * Last line for any REST path that still prepares a taak for a
	 * logged-out visitor.
	 *
	 * @param \WP_REST_Response $response Prepared response.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function guard_rest_prepare( $response ) {
		return is_user_logged_in() ? $response : $this->rest_forbidden();
	}

	/**
	 * No oEmbed data for a taak, also when a later change makes it embeddable.
	 *
	 * @param array|false $data oEmbed response data.
	 * @param \WP_Post    $post The post.
	 * @return array|false
	 */
	public function guard_oembed( $data, $post ) {
		if ( Post_Type::POST_TYPE === get_post_type( $post ) && ! is_user_logged_in() ) {
			return false;
		}
		return $data;
	}

	private function is_taak_id( $id ) {
		$id = absint( $id );
		return $id > 0 && Post_Type::POST_TYPE === get_post_type( $id );
	}

	private function rest_controllers() {
		$type = get_post_type_object( Post_Type::POST_TYPE );
		if ( ! $type ) {
			return array();
		}
		return array_filter(
			array(
				$type->get_rest_controller(),
				$type->get_revisions_rest_controller(),
				$type->get_autosave_rest_controller(),
			)
		);
	}

	private function rest_forbidden() {
		return new \WP_Error(
			'rest_forbidden',
			__( 'Taken are only visible to members.', 'soli-taken' ),
			array( 'status' => 403 )
		);
	}
}
