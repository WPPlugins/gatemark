<?php
/**
 * Per-Post Metabox & Meta Fields for LLM Visibility Optimization.
 *
 * Allows editors to configure per-post exclusions (`noai`), custom LLM summaries,
 * and custom Markdown overrides, plus see token savings between HTML and Markdown.
 *
 * @package WP_LLM_Full_Control
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_LLM_Post_Meta {

	/**
	 * Settings instance.
	 *
	 * @var WP_LLM_Settings
	 */
	private $settings;

	/**
	 * Markdown converter instance.
	 *
	 * @var WP_LLM_Markdown_Converter
	 */
	private $converter;

	/**
	 * Constructor.
	 *
	 * @param WP_LLM_Settings           $settings  Settings instance.
	 * @param WP_LLM_Markdown_Converter $converter Markdown converter.
	 */
	public function __construct( WP_LLM_Settings $settings, WP_LLM_Markdown_Converter $converter ) {
		$this->settings  = $settings;
		$this->converter = $converter;

		add_action( 'init', array( $this, 'register_meta_fields' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post', array( $this, 'save_post_meta' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'register_post_list_hooks' ) );
		add_action( 'admin_notices', array( $this, 'render_bulk_admin_notices' ) );
	}

	/**
	 * Register post meta keys for REST API / Gutenberg compatibility.
	 */
	public function register_meta_fields() {
		$post_types = (array) $this->settings->get( 'markdown_post_types', array( 'post', 'page' ) );

		foreach ( $post_types as $pt ) {
			register_post_meta(
				$pt,
				'_wp_llm_exclude_from_llm',
				array(
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'boolean',
					'sanitize_callback' => 'rest_sanitize_boolean',
					'auth_callback'     => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);

			register_post_meta(
				$pt,
				'_wp_llm_custom_summary',
				array(
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_textarea_field',
					'auth_callback'     => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);

			register_post_meta(
				$pt,
				'_wp_llm_custom_markdown',
				array(
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
					'sanitize_callback' => function( $val ) {
						return is_string( $val ) ? trim( $val ) : '';
					},
					'auth_callback'     => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}
	}

	/**
	 * Register the LLM Full Control metabox on configured post types.
	 */
	public function add_meta_boxes() {
		$post_types = (array) $this->settings->get( 'markdown_post_types', array( 'post', 'page' ) );

		foreach ( $post_types as $pt ) {
			add_meta_box(
				'wp_llm_full_control_metabox',
				__( 'LLM & AI Agent Optimization', 'gatemark' ),
				array( $this, 'render_metabox' ),
				$pt,
				'normal',
				'high'
			);
		}
	}

	/**
	 * Render the metabox UI.
	 *
	 * @param WP_Post $post Current post object.
	 */
	public function render_metabox( WP_Post $post ) {
		wp_nonce_field( 'wp_llm_save_post_meta', 'wp_llm_post_meta_nonce' );

		$exclude         = get_post_meta( $post->ID, '_wp_llm_exclude_from_llm', true );
		$custom_summary  = get_post_meta( $post->ID, '_wp_llm_custom_summary', true );
		$custom_markdown = get_post_meta( $post->ID, '_wp_llm_custom_markdown', true );

		$md_preview  = $this->converter->post_to_markdown( $post );
		$md_tokens   = WP_LLM_Markdown_Converter::estimate_tokens( $md_preview );
		$html_tokens = WP_LLM_Markdown_Converter::estimate_tokens( $post->post_content ) + 450; // Approximate wrapper overhead
		$md_url      = WP_LLM_Markdown_Converter::get_markdown_url( $post );
		?>
		<div class="wp-llm-metabox-wrap" style="padding: 8px 0;">
			<?php if ( 'publish' === $post->post_status ) : ?>
				<div style="background: #f0f6fc; border-left: 4px solid #2271b1; padding: 10px 14px; margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
					<div>
						<strong><?php esc_html_e( 'Estimated Markdown Payload:', 'gatemark' ); ?></strong>
						<code>~<?php echo esc_html( (string) $md_tokens ); ?> tokens</code>
						<span style="color: #50575e; margin-left: 8px;">
							(<?php /* translators: %d: estimated token count of the HTML page. */ printf( esc_html__( 'vs ~%d tokens in full HTML page wrapper', 'gatemark' ), (int) $html_tokens ); ?>)
						</span>
					</div>
					<div>
						<a href="<?php echo esc_url( $md_url ); ?>" target="_blank" class="button button-small">
							<?php esc_html_e( 'View .md Endpoint ↗', 'gatemark' ); ?>
						</a>
					</div>
				</div>
			<?php endif; ?>

			<p>
				<label for="wp_llm_exclude_from_llm" style="font-weight: 600;">
					<input type="checkbox" id="wp_llm_exclude_from_llm" name="wp_llm_exclude_from_llm" value="1" <?php checked( ! empty( $exclude ) ); ?> />
					<?php esc_html_e( 'Exclude this entry from /llms.txt, Markdown negotiation, and emit X-Robots-Tag: noai', 'gatemark' ); ?>
				</label>
			</p>

			<p style="margin-top: 14px;">
				<label for="wp_llm_custom_summary" style="font-weight: 600; display: block; margin-bottom: 4px;">
					<?php esc_html_e( 'Custom LLM Summary / TL;DR (Optional)', 'gatemark' ); ?>
				</label>
				<textarea id="wp_llm_custom_summary" name="wp_llm_custom_summary" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'Concise 1-2 sentence summary used in /llms.txt index descriptions and Markdown frontmatter...', 'gatemark' ); ?>"><?php echo esc_textarea( (string) $custom_summary ); ?></textarea>
				<span class="description"><?php esc_html_e( 'If left blank, the post excerpt or auto-trimmed opening sentences will be used.', 'gatemark' ); ?></span>
			</p>

			<p style="margin-top: 14px;">
				<label for="wp_llm_custom_markdown" style="font-weight: 600; display: block; margin-bottom: 4px;">
					<?php esc_html_e( 'Custom Markdown Body Override (Optional)', 'gatemark' ); ?>
				</label>
				<textarea id="wp_llm_custom_markdown" name="wp_llm_custom_markdown" rows="6" class="large-text code" placeholder="<?php esc_attr_e( 'Leave empty to automatically convert post HTML to clean Markdown...', 'gatemark' ); ?>"><?php echo esc_textarea( (string) $custom_markdown ); ?></textarea>
				<span class="description"><?php esc_html_e( 'Provide bespoke Markdown here if you want coding agents (Accept: text/markdown) to receive custom content instead of auto-converted HTML.', 'gatemark' ); ?></span>
			</p>

			<details style="margin-top: 14px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; padding: 8px 12px;">
				<summary style="cursor: pointer; font-weight: 600; color: #1d2327;">
					<?php esc_html_e( 'Preview Generated Markdown Output', 'gatemark' ); ?>
				</summary>
				<div style="position: relative; margin-top: 10px;">
					<pre class="wp-llm-code-preview" style="background: #1e1e1e; color: #d4d4d4; padding: 12px; overflow-x: auto; max-height: 320px; border-radius: 4px; font-size: 12px; line-height: 1.5; white-space: pre-wrap; margin: 0;"><?php echo esc_html( $md_preview ); ?></pre>
				</div>
			</details>
		</div>
		<?php
	}

	/**
	 * Save post meta fields when a post is saved.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save_post_meta( $post_id, $post ) {
		if ( ! isset( $_POST['wp_llm_post_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_llm_post_meta_nonce'] ) ), 'wp_llm_save_post_meta' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$exclude = ! empty( $_POST['wp_llm_exclude_from_llm'] ) ? '1' : '';
		if ( $exclude ) {
			update_post_meta( $post_id, '_wp_llm_exclude_from_llm', '1' );
		} else {
			delete_post_meta( $post_id, '_wp_llm_exclude_from_llm' );
		}

		if ( isset( $_POST['wp_llm_custom_summary'] ) ) {
			$summary = sanitize_textarea_field( wp_unslash( $_POST['wp_llm_custom_summary'] ) );
			if ( '' !== trim( $summary ) ) {
				update_post_meta( $post_id, '_wp_llm_custom_summary', $summary );
			} else {
				delete_post_meta( $post_id, '_wp_llm_custom_summary' );
			}
		}

		if ( isset( $_POST['wp_llm_custom_markdown'] ) && is_string( $_POST['wp_llm_custom_markdown'] ) ) {
			$custom_md = sanitize_textarea_field( wp_unslash( $_POST['wp_llm_custom_markdown'] ) );
			if ( '' !== trim( $custom_md ) ) {
				update_post_meta( $post_id, '_wp_llm_custom_markdown', $custom_md );
			} else {
				delete_post_meta( $post_id, '_wp_llm_custom_markdown' );
			}
		}
	}

	/**
	 * Register hooks for post list columns and bulk actions.
	 */
	public function register_post_list_hooks() {
		$markdown_types = (array) $this->settings->get( 'markdown_post_types', array( 'post', 'page' ) );
		$index_types    = (array) $this->settings->get( 'llms_txt_post_types', array( 'post', 'page' ) );
		$post_types     = array_values( array_unique( array_merge( $markdown_types, $index_types ) ) );

		foreach ( $post_types as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", array( $this, 'register_post_list_columns' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( $this, 'render_post_list_column' ), 10, 2 );
			if ( 'page' === $pt ) {
				add_action( 'manage_pages_custom_column', array( $this, 'render_post_list_column' ), 10, 2 );
			}
			add_filter( "bulk_actions-edit-{$pt}", array( $this, 'register_bulk_actions' ) );
			add_filter( "handle_bulk_actions-edit-{$pt}", array( $this, 'handle_bulk_action' ), 10, 3 );
		}
	}

	/**
	 * Register the LLM Access column in post list tables.
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function register_post_list_columns( $columns ) {
		$new_columns = array();
		foreach ( $columns as $key => $title ) {
			$new_columns[ $key ] = $title;
			if ( 'title' === $key ) {
				$new_columns['wp_llm_status'] = __( 'LLM Access', 'gatemark' );
			}
		}
		if ( ! isset( $new_columns['wp_llm_status'] ) ) {
			$new_columns['wp_llm_status'] = __( 'LLM Access', 'gatemark' );
		}
		return $new_columns;
	}

	/**
	 * Render the LLM Access column content.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 */
	public function render_post_list_column( $column, $post_id ) {
		if ( 'wp_llm_status' !== $column ) {
			return;
		}

		$is_excluded = ! empty( get_post_meta( $post_id, '_wp_llm_exclude_from_llm', true ) );

		if ( $is_excluded ) {
			echo '<span class="wp-llm-status-badge wp-llm-status-excluded" style="display:inline-block;padding:2px 8px;border-radius:3px;font-size:12px;font-weight:500;background:#fcf0f2;color:#d63638;border:1px solid #f8c9cf;">' . esc_html__( 'Excluded', 'gatemark' ) . '</span>';
		} else {
			echo '<span class="wp-llm-status-badge wp-llm-status-included" style="display:inline-block;padding:2px 8px;border-radius:3px;font-size:12px;font-weight:500;background:#edf8ee;color:#1e7e34;border:1px solid #c3e6cb;">' . esc_html__( 'Included', 'gatemark' ) . '</span>';
		}
	}

	/**
	 * Register bulk actions for LLM exclusion / inclusion.
	 *
	 * @param array $bulk_actions Existing bulk actions.
	 * @return array Modified bulk actions.
	 */
	public function register_bulk_actions( $bulk_actions ) {
		$bulk_actions['wp_llm_exclude'] = __( 'Exclude from LLMs', 'gatemark' );
		$bulk_actions['wp_llm_include'] = __( 'Include in LLMs', 'gatemark' );
		return $bulk_actions;
	}

	/**
	 * Handle bulk actions for LLM exclusion / inclusion.
	 *
	 * @param string $redirect_to The redirect URL.
	 * @param string $doaction    The action being taken.
	 * @param array  $post_ids    The items to take the action on.
	 * @return string Modified redirect URL.
	 */
	public function handle_bulk_action( $redirect_to, $doaction, $post_ids ) {
		if ( 'wp_llm_exclude' !== $doaction && 'wp_llm_include' !== $doaction ) {
			return $redirect_to;
		}

		$changed   = 0;
		$unchanged = 0;
		$skipped   = 0;

		foreach ( (array) $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				$skipped++;
				continue;
			}

			$is_excluded = ! empty( get_post_meta( $post_id, '_wp_llm_exclude_from_llm', true ) );

			if ( 'wp_llm_exclude' === $doaction ) {
				if ( $is_excluded ) {
					$unchanged++;
				} else {
					update_post_meta( $post_id, '_wp_llm_exclude_from_llm', '1' );
					$changed++;
				}
			} elseif ( 'wp_llm_include' === $doaction ) {
				if ( ! $is_excluded ) {
					$unchanged++;
				} else {
					delete_post_meta( $post_id, '_wp_llm_exclude_from_llm' );
					$changed++;
				}
			}
		}

		if ( $changed > 0 ) {
			do_action( 'wp_llm_flush_caches' );
		}

		return add_query_arg(
			array(
				'wp_llm_bulk_action'    => $doaction,
				'wp_llm_bulk_changed'   => $changed,
				'wp_llm_bulk_unchanged' => $unchanged,
				'wp_llm_bulk_skipped'   => $skipped,
			),
			$redirect_to
		);
	}

	/**
	 * Render bulk action feedback notices in admin.
	 */
	public function render_bulk_admin_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit' !== $screen->base ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect feedback parameters from bulk action handler.
		if ( ! isset( $_GET['wp_llm_bulk_action'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect feedback parameters from bulk action handler.
		$action = sanitize_key( wp_unslash( $_GET['wp_llm_bulk_action'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect feedback parameters from bulk action handler.
		$changed = isset( $_GET['wp_llm_bulk_changed'] ) ? (int) $_GET['wp_llm_bulk_changed'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect feedback parameters from bulk action handler.
		$unchanged = isset( $_GET['wp_llm_bulk_unchanged'] ) ? (int) $_GET['wp_llm_bulk_unchanged'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect feedback parameters from bulk action handler.
		$skipped = isset( $_GET['wp_llm_bulk_skipped'] ) ? (int) $_GET['wp_llm_bulk_skipped'] : 0;

		if ( 'wp_llm_exclude' !== $action && 'wp_llm_include' !== $action ) {
			return;
		}

		$messages = array();
		if ( 'wp_llm_exclude' === $action ) {
			/* translators: %d: count of newly excluded posts */
			$messages[] = sprintf( _n( '%d post excluded from LLMs.', '%d posts excluded from LLMs.', $changed, 'gatemark' ), $changed );
			if ( $unchanged > 0 ) {
				/* translators: %d: count of already excluded posts */
				$messages[] = sprintf( _n( '%d was already excluded.', '%d were already excluded.', $unchanged, 'gatemark' ), $unchanged );
			}
		} else {
			/* translators: %d: count of newly included posts */
			$messages[] = sprintf( _n( '%d post included in LLMs.', '%d posts included in LLMs.', $changed, 'gatemark' ), $changed );
			if ( $unchanged > 0 ) {
				/* translators: %d: count of already included posts */
				$messages[] = sprintf( _n( '%d was already included.', '%d were already included.', $unchanged, 'gatemark' ), $unchanged );
			}
		}

		if ( $skipped > 0 ) {
			/* translators: %d: count of skipped posts due to lack of permission */
			$messages[] = sprintf( _n( '%d skipped due to insufficient permissions.', '%d skipped due to insufficient permissions.', $skipped, 'gatemark' ), $skipped );
		}

		$notice_class = $skipped > 0 && 0 === $changed ? 'notice-warning' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $notice_class ) . ' wp-llm-bulk-notice is-dismissible"><p>' . esc_html( implode( ' ', $messages ) ) . '</p></div>';
	}
}
