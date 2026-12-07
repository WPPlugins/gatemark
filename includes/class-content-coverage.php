<?php
/**
 * Content Coverage Audit for Editorial Teams.
 *
 * Audits post delivery eligibility across Markdown, Curated Index (/llms.txt),
 * and Full Corpus (/llms-full.txt) without rendering post content.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WP_LLM_Content_Coverage
 */
class WP_LLM_Content_Coverage {

	/**
	 * Per-request memoization cache for top listed post IDs per post type/config.
	 *
	 * @var array<string, int[]>
	 */
	private static $top_ids_cache = array();

	/**
	 * Clear the per-request listing cache (useful in tests or after post mutations).
	 */
	public static function reset_cache() {
		self::$top_ids_cache = array();
	}

	/**
	 * Audit a single post against current plugin settings.
	 *
	 * @param WP_Post $post     Post object.
	 * @param array   $settings Plugin settings array.
	 * @return array
	 */
	public static function audit_post( WP_Post $post, array $settings ) {
		$markdown_types = isset( $settings['markdown_post_types'] ) && is_array( $settings['markdown_post_types'] )
			? $settings['markdown_post_types']
			: array( 'post', 'page' );

		$index_types = isset( $settings['llms_txt_post_types'] ) && is_array( $settings['llms_txt_post_types'] )
			? $settings['llms_txt_post_types']
			: array( 'post', 'page' );

		$excluded_ids_str = isset( $settings['llms_txt_excluded_ids'] ) ? $settings['llms_txt_excluded_ids'] : '';
		$excluded_ids     = array_filter( array_map( 'intval', array_map( 'trim', explode( ',', $excluded_ids_str ) ) ) );

		$is_published = ( 'publish' === $post->post_status );
		$is_password  = ! empty( $post->post_password );
		$is_meta_excl = ! empty( get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true ) );

		// 1. Markdown Delivery Surface
		$md_eligible = false;
		$md_reason   = '';

		$md_endpoints_enabled = ! empty( $settings['enable_accept_markdown'] )
			|| ! empty( $settings['enable_md_extension'] )
			|| ! empty( $settings['enable_query_param'] );

		if ( ! $md_endpoints_enabled ) {
			$md_reason = __( 'Markdown endpoints disabled in plugin settings', 'gatemark' );
		} elseif ( ! $is_published ) {
			/* translators: %s: post status */
			$md_reason = sprintf( __( 'Not published (%s)', 'gatemark' ), $post->post_status );
		} elseif ( $is_password ) {
			$md_reason = __( 'Password protected', 'gatemark' );
		} elseif ( $is_meta_excl ) {
			$md_reason = __( 'Excluded via post settings', 'gatemark' );
		} elseif ( ! in_array( $post->post_type, $markdown_types, true ) ) {
			/* translators: %s: post type name */
			$md_reason = sprintf( __( 'Post type (%s) not enabled for Markdown', 'gatemark' ), $post->post_type );
		} else {
			$md_eligible = true;
			$mechanisms  = array();
			if ( ! empty( $settings['enable_accept_markdown'] ) ) {
				$mechanisms[] = __( 'Accept header', 'gatemark' );
			}
			if ( ! empty( $settings['enable_md_extension'] ) ) {
				$mechanisms[] = __( '.md URL', 'gatemark' );
			}
			if ( ! empty( $settings['enable_query_param'] ) ) {
				$mechanisms[] = __( 'query param', 'gatemark' );
			}
			/* translators: %s: comma-separated list of enabled Markdown delivery mechanisms */
			$md_reason = sprintf( __( 'Eligible (%s)', 'gatemark' ), implode( ', ', $mechanisms ) );
		}

		// 2. Curated Index (/llms.txt) Surface
		$idx_eligible = false;
		$idx_listed   = false;
		$idx_reason   = '';

		if ( empty( $settings['enable_llms_txt'] ) ) {
			$idx_reason = __( '/llms.txt endpoint disabled', 'gatemark' );
		} elseif ( ! $is_published ) {
			/* translators: %s: post status */
			$idx_reason = sprintf( __( 'Not published (%s)', 'gatemark' ), $post->post_status );
		} elseif ( $is_password ) {
			$idx_reason = __( 'Password protected', 'gatemark' );
		} elseif ( $is_meta_excl ) {
			$idx_reason = __( 'Excluded via post settings', 'gatemark' );
		} elseif ( in_array( $post->ID, $excluded_ids, true ) ) {
			$idx_reason = __( 'Excluded by ID in plugin settings', 'gatemark' );
		} elseif ( ! in_array( $post->post_type, $index_types, true ) ) {
			/* translators: %s: post type name */
			$idx_reason = sprintf( __( 'Post type (%s) not included in /llms.txt', 'gatemark' ), $post->post_type );
		} else {
			$idx_eligible = true;
			$is_listed    = self::is_post_listed_in_llms_txt( $post, $settings, $excluded_ids );
			if ( $is_listed ) {
				$idx_listed = true;
				$idx_reason = __( 'Eligible & listed in /llms.txt', 'gatemark' );
			} else {
				$max_items  = isset( $settings['llms_txt_max_items_per_section'] ) ? (int) $settings['llms_txt_max_items_per_section'] : 50;
				/* translators: %d: maximum items per section */
				$idx_reason = sprintf( __( 'Eligible, but capped (exceeds %d-item limit)', 'gatemark' ), $max_items );
			}
		}

		// 3. Full Corpus (/llms-full.txt) Surface
		$corpus_eligible = false;
		$corpus_reason   = '';

		if ( empty( $settings['enable_llms_full_txt'] ) ) {
			$corpus_reason = __( '/llms-full.txt endpoint disabled', 'gatemark' );
		} elseif ( ! $is_published ) {
			/* translators: %s: post status */
			$corpus_reason = sprintf( __( 'Not published (%s)', 'gatemark' ), $post->post_status );
		} elseif ( $is_password ) {
			$corpus_reason = __( 'Password protected', 'gatemark' );
		} elseif ( $is_meta_excl ) {
			$corpus_reason = __( 'Excluded via post settings', 'gatemark' );
		} elseif ( in_array( $post->ID, $excluded_ids, true ) ) {
			$corpus_reason = __( 'Excluded by ID in plugin settings', 'gatemark' );
		} elseif ( ! in_array( $post->post_type, $index_types, true ) ) {
			/* translators: %s: post type name */
			$corpus_reason = sprintf( __( 'Post type (%s) not included in corpus', 'gatemark' ), $post->post_type );
		} else {
			$corpus_eligible = true;
			$corpus_reason   = __( 'Eligible (Included in paginated corpus)', 'gatemark' );
		}

		return array(
			'post_id'   => $post->ID,
			'title'     => get_the_title( $post ),
			'post_type' => $post->post_type,
			'status'    => $post->post_status,
			'edit_url'  => get_edit_post_link( $post->ID, 'raw' ),
			'markdown'  => array(
				'eligible' => $md_eligible,
				'status'   => $md_eligible ? 'eligible' : 'ineligible',
				'reason'   => $md_reason,
			),
			'llms_txt'  => array(
				'eligible' => $idx_eligible,
				'listed'   => $idx_listed,
				'status'   => $idx_listed ? 'listed' : ( $idx_eligible ? 'capped' : 'ineligible' ),
				'reason'   => $idx_reason,
			),
			'corpus'    => array(
				'eligible' => $corpus_eligible,
				'status'   => $corpus_eligible ? 'eligible' : 'ineligible',
				'reason'   => $corpus_reason,
			),
		);
	}

	/**
	 * Check if an eligible post is actually listed in the current capped /llms.txt.
	 *
	 * @param WP_Post $post         Post object.
	 * @param array   $settings     Settings array.
	 * @param array   $excluded_ids Excluded IDs list.
	 * @return bool
	 */
	public static function is_post_listed_in_llms_txt( WP_Post $post, array $settings, array $excluded_ids = array() ) {
		$pinned_ids = isset( $settings['llms_txt_pinned_post_ids'] ) && is_array( $settings['llms_txt_pinned_post_ids'] )
			? array_map( 'intval', $settings['llms_txt_pinned_post_ids'] )
			: array();
		if ( in_array( $post->ID, $pinned_ids, true ) ) {
			return true;
		}

		$max_items = isset( $settings['llms_txt_max_items_per_section'] ) ? (int) $settings['llms_txt_max_items_per_section'] : 50;
		if ( $max_items <= 0 ) {
			$max_items = 50;
		}

		$orderby = isset( $settings['llms_txt_orderby'] ) ? $settings['llms_txt_orderby'] : 'date';
		$order   = isset( $settings['llms_txt_order'] ) ? $settings['llms_txt_order'] : 'DESC';

		// Pinned items are rendered in ## Key Pages and excluded from automatic sections,
		// so automatic sections still list up to $max_items unpinned posts.
		$section_excluded = array_values( array_unique( array_filter( array_merge( array_map( 'intval', $excluded_ids ), $pinned_ids ) ) ) );
		sort( $section_excluded );

		$cache_key = md5( wp_json_encode( array( $post->post_type, $max_items, $orderby, $order, $section_excluded ) ) );
		if ( ! isset( self::$top_ids_cache[ $cache_key ] ) ) {
			$query_args = array(
				'post_type'      => $post->post_type,
				'post_status'    => 'publish',
				'posts_per_page' => $max_items,
				'orderby'        => $orderby,
				'order'          => $order,
				'fields'         => 'ids',
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Mirrors curated /llms.txt exclusion list.
				'post__not_in'   => $section_excluded,
				'has_password'   => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Mirrors curated /llms.txt exclusion meta filter.
				'meta_query'     => array(
					'relation' => 'OR',
					array( 'key' => '_wp_llm_exclude_from_llm', 'compare' => 'NOT EXISTS' ),
					array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '', 'compare' => '=' ),
					array( 'key' => '_wp_llm_exclude_from_llm', 'value' => '0', 'compare' => '=' ),
				),
			);

			self::$top_ids_cache[ $cache_key ] = array_map( 'intval', get_posts( $query_args ) );
		}

		return in_array( (int) $post->ID, self::$top_ids_cache[ $cache_key ], true );
	}
}
