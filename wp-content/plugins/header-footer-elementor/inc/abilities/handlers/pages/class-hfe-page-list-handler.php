<?php
/**
 * Page List Handler.
 *
 * Lists Elementor-edited pages and posts with filtering options.
 *
 * @package header-footer-elementor
 * @since 2.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class HFE_Page_List_Handler
 *
 * Implements HFE_Ability_Handler for the pages/list ability.
 *
 * @since 2.9.0
 */
class HFE_Page_List_Handler implements HFE_Ability_Handler {

	use HFE_Abilities_Helpers;

	/**
	 * Get the ability name.
	 *
	 * @since 2.9.0
	 *
	 * @return string Ability name without plugin prefix.
	 */
	public function get_name() {
		return 'pages-list';
	}

	/**
	 * Get the wp_register_ability() args array.
	 *
	 * @since 2.9.0
	 *
	 * @return array Ability registration args.
	 */
	public function get_registration_args() {
		return [
			'label'               => __( 'List Pages', 'header-footer-elementor' ),
			'description'         => __( 'Lists Elementor-edited pages and posts with optional filtering by type, status, and search.', 'header-footer-elementor' ),
			'category'            => 'hfe-pages',
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
			'input_schema'        => [
				'type'       => 'object',
				'properties' => [
					'post_type' => [
						'type'        => 'string',
						'enum'        => [ 'page', 'post', 'any' ],
						'default'     => 'page',
						'description' => __( 'Filter by post type. Use "any" for all supported types.', 'header-footer-elementor' ),
					],
					'status'    => [
						'type'        => 'string',
						'enum'        => [ 'publish', 'draft', 'any' ],
						'default'     => 'publish',
						'description' => __( 'Filter by post status.', 'header-footer-elementor' ),
					],
					'per_page'  => [
						'type'        => 'integer',
						'default'     => 20,
						'description' => __( 'Number of results per page. Maximum 100.', 'header-footer-elementor' ),
					],
					'search'    => [
						'type'        => 'string',
						'description' => __( 'Search by title.', 'header-footer-elementor' ),
					],
				],
			],
			'output_schema'       => [
				'type'       => 'object',
				'properties' => [
					'pages' => [
						'type'  => 'array',
						'items' => [
							'type'       => 'object',
							'properties' => [
								'id'                 => [ 'type' => 'integer' ],
								'title'              => [ 'type' => 'string' ],
								'post_type'          => [ 'type' => 'string' ],
								'status'             => [ 'type' => 'string' ],
								'edit_url'           => [ 'type' => 'string' ],
								'elementor_edit_url' => [ 'type' => 'string' ],
								'view_url'           => [ 'type' => 'string' ],
								'modified_date'      => [ 'type' => 'string' ],
							],
						],
					],
					'total' => [ 'type' => 'integer' ],
				],
			],
			'meta'                => [
				'annotations'  => [
					'readonly'     => true,
					'destructive'  => false,
					'idempotent'   => true,
					'instructions' => 'Lists pages and posts edited with Elementor. Use to show the user their content or find a specific page before updating.',
				],
				'show_in_rest' => true,
				'mcp'          => [ 'public' => true ],
			],
		];
	}

	/**
	 * Execute the ability.
	 *
	 * @since 2.9.0
	 *
	 * @param array $input Validated input parameters.
	 * @return array List of pages and total count.
	 */
	public function execute( $input ) {
		$post_type = ! empty( $input['post_type'] ) ? sanitize_text_field( $input['post_type'] ) : 'page';
		$status    = ! empty( $input['status'] ) ? sanitize_text_field( $input['status'] ) : 'publish';
		$per_page  = ! empty( $input['per_page'] ) ? absint( $input['per_page'] ) : 20;
		$per_page  = min( $per_page, 100 );

		// Build post type argument.
		if ( 'any' === $post_type ) {
			$supported_cpts = get_option( 'elementor_cpt_support', [ 'page', 'post' ] );
			$query_types    = is_array( $supported_cpts ) ? $supported_cpts : [ 'page', 'post' ];
		} else {
			$query_types = [ $post_type ];
		}

		// Exclude elementor-hf CPT — those are templates, not pages.
		$query_types = array_diff( $query_types, [ 'elementor-hf' ] );

		$args = [
			'post_type'      => $query_types,
			'post_status'    => 'any' === $status ? [ 'publish', 'draft' ] : $status,
			'posts_per_page' => $per_page,
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				[
					'key'   => '_elementor_edit_mode',
					'value' => 'builder',
				],
			],
		];

		if ( ! empty( $input['search'] ) ) {
			$args['s'] = sanitize_text_field( $input['search'] );
		}

		// Mirror core REST status handling: a user may only see drafts of post
		// types where they can edit others' posts; otherwise only their own.
		if ( 'publish' !== $status ) {
			$draft_access = $this->get_draft_access( $query_types );

			if ( ! empty( $query_types ) && count( $draft_access['all_hidden'] ) === count( $query_types ) ) {
				// No drafts are visible in any queried type: skip the exclusion lookup.
				if ( 'draft' === $status ) {
					return [
						'pages' => [],
						'total' => 0,
					];
				}

				$args['post_status'] = 'publish';
			} else {
				$hidden_drafts = $this->get_uneditable_draft_ids( $draft_access, $args['meta_query'] );

				if ( ! empty( $hidden_drafts ) ) {
					$args['post__not_in'] = $hidden_drafts; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				}
			}
		}

		$query = new \WP_Query( $args );
		$pages = [];

		foreach ( $query->posts as $post ) {
			// Defence in depth only: the query above is the authoritative filter
			// and keeps `total` accurate, so this should never skip a row.
			if ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}

			$pages[] = [
				'id'                 => $post->ID,
				'title'              => get_the_title( $post->ID ),
				'post_type'          => $post->post_type,
				'status'             => $post->post_status,
				'edit_url'           => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
				'elementor_edit_url' => admin_url( 'post.php?post=' . $post->ID . '&action=elementor' ),
				'view_url'           => get_permalink( $post->ID ),
				'modified_date'      => $post->post_modified,
			];
		}

		return [
			'pages' => $pages,
			'total' => (int) $query->found_posts,
		];
	}

	/**
	 * Classify queried post types by how much of their drafts the user may see.
	 *
	 * @since 2.9.9
	 *
	 * @param array $post_types Post types being queried.
	 * @return array {
	 *     @type string[] $all_hidden    Types the user cannot edit at all (every draft hidden).
	 *     @type string[] $others_hidden Types where only other authors' drafts are hidden.
	 * }
	 */
	private function get_draft_access( $post_types ) {
		$access = [
			'all_hidden'    => [],
			'others_hidden' => [],
		];

		foreach ( $post_types as $post_type ) {
			$type_object = get_post_type_object( $post_type );

			if ( ! $type_object || ! current_user_can( $type_object->cap->edit_posts ) ) {
				$access['all_hidden'][] = $post_type;
			} elseif ( ! current_user_can( $type_object->cap->edit_others_posts ) ) {
				$access['others_hidden'][] = $post_type;
			}
		}

		return $access;
	}

	/**
	 * Get IDs of drafts the current user is not allowed to see.
	 *
	 * Editors and administrators get an empty list (no extra query).
	 *
	 * @since 2.9.9
	 *
	 * @param array $draft_access Result of get_draft_access().
	 * @param array $meta_query   Meta query used by the main listing query.
	 * @return int[] Post IDs to exclude.
	 */
	private function get_uneditable_draft_ids( $draft_access, $meta_query ) {
		$all_hidden    = $draft_access['all_hidden'];
		$others_hidden = $draft_access['others_hidden'];

		$base = [
			'post_status'      => 'draft',
			'posts_per_page'   => -1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
			'meta_query'       => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		];
		$ids  = [];

		if ( ! empty( $all_hidden ) ) {
			$ids = get_posts( array_merge( $base, [ 'post_type' => $all_hidden ] ) );
		}

		if ( ! empty( $others_hidden ) ) {
			$ids = array_merge(
				$ids,
				get_posts(
					array_merge(
						$base,
						[
							'post_type'      => $others_hidden,
							'author__not_in' => [ get_current_user_id() ],
						]
					)
				)
			);
		}

		return array_map( 'absint', $ids );
	}
}
