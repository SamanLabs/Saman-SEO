<?php
/**
 * Adds enrichment to WP core sitemaps plus optional custom sitemap.
 *
 * @package Saman\SEO
 */

namespace Saman\SEO\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Sitemap enhancements.
 */
class Sitemap_Enhancer {

	/**
	 * Transient key caching the computed sitemap index items.
	 *
	 * @var string
	 */
	private const INDEX_CACHE_KEY = 'SAMAN_SEO_sitemap_index_cache';

	/**
	 * Cron hook that resolves YouTube maxres thumbnails in the background.
	 *
	 * @var string
	 */
	const THUMBNAIL_CHECK_HOOK = 'saman_seo_check_youtube_thumbnails';

	/**
	 * YouTube video IDs whose thumbnail choice is not cached yet.
	 *
	 * Filled during a sitemap render and handed to a background cron event
	 * so the render itself never waits on remote HEAD requests.
	 *
	 * @var array<string,bool>
	 */
	private $pending_thumbnail_checks = array();

	/**
	 * Internal flag allowing temporary access to WP core sitemaps.
	 *
	 * @var bool
	 */
	private $allow_core_sitemaps = false;

	/**
	 * Cached instance of the WP sitemaps server.
	 *
	 * @var \WP_Sitemaps|null
	 */
	private $sitemap_server = null;

	/**
	 * Cached map of sitemap groups (post types, taxonomies, authors).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $sitemap_map = array();

	/**
	 * Per-request cache of newest modification timestamp per post type.
	 *
	 * @var array<string,int>
	 */
	private $post_type_lastmod = array();

	/**
	 * Cache for generated sitemap page URL lists.
	 *
	 * @var array<string,array<int,array<string,mixed>>>
	 */
	private $sitemap_page_cache = array();

	/**
	 * Cached max URLs per sitemap page.
	 *
	 * @var int|null
	 */
	private $max_urls_per_page = null;

	/**
	 * Default number of URLs per sitemap page.
	 *
	 * @var int
	 */
	private $default_max_urls_per_page = 1000;

	/**
	 * Cached item counts per sitemap group.
	 *
	 * @var array<string,int>
	 */
	private $group_item_counts = array();

	/**
	 * Default excluded term slugs per taxonomy.
	 *
	 * @var array<string,array<int,string>>
	 */
	private $default_excluded_term_slugs = array(
		'category' => array( 'uncategorized' ),
	);

	/**
	 * Cached excluded term IDs per taxonomy.
	 *
	 * @var array<string,array<int,int>>
	 */
	private $excluded_term_ids = array();

	/**
	 * Boot hooks.
	 *
	 * @return void
	 */
	public function boot() {
		if ( ! \Saman\SEO\Helpers\module_enabled( 'sitemap' ) ) {
			return;
		}

		if ( ! saman_seo_apply_filters( 'saman_seo_feature_toggle', true, 'sitemaps' ) ) {
			return;
		}

		add_filter( 'wp_sitemaps_posts_entry', array( $this, 'include_media_fields' ), 10, 3 );
		add_filter( 'wp_sitemaps_additional_namespaces', array( $this, 'add_namespaces' ) );
		add_filter( 'wp_sitemaps_max_urls', array( $this, 'limit_sitemap_page_size' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'filter_posts_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( $this, 'filter_taxonomy_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_enabled', array( $this, 'disable_core_sitemaps' ) );
		add_filter( 'wp_sitemaps_stylesheet_url', array( $this, 'filter_stylesheet_url' ) );
		add_filter( 'wp_sitemaps_stylesheet_index_url', array( $this, 'filter_stylesheet_url' ) );
		add_action( 'init', array( $this, 'register_custom_sitemap' ) );
		add_action( 'template_redirect', array( $this, 'render_custom_sitemap' ), 0 );
		add_action( self::THUMBNAIL_CHECK_HOOK, array( $this, 'check_youtube_thumbnails' ) );

		// Invalidate the cached sitemap index when content changes.
		add_action( 'save_post', array( $this, 'flush_index_cache' ) );
		add_action( 'deleted_post', array( $this, 'flush_index_cache' ) );
		add_action( 'trashed_post', array( $this, 'flush_index_cache' ) );
	}

	/**
	 * Register extra namespaces for news/video.
	 *
	 * @param array $namespaces Existing.
	 *
	 * @return array
	 */
	public function add_namespaces( $namespaces ) {
		$namespaces['news']  = 'http://www.google.com/schemas/sitemap-news/0.9';
		$namespaces['video'] = 'http://www.google.com/schemas/sitemap-video/1.1';

		return $namespaces;
	}

	/**
	 * Append image and video nodes to a post entry.
	 *
	 * No fixed priority/changefreq is added: Google ignores both, so
	 * constant values only add bytes. Sites that want them can still set
	 * them through the `saman_seo_sitemap_entry` filter.
	 *
	 * @param array  $entry Sitemap entry.
	 * @param int    $post_id Post ID.
	 * @param string $post_type Post type.
	 *
	 * @return array
	 */
	public function include_media_fields( $entry, $post_id, $post_type ) {
		$content        = (string) get_post_field( 'post_content', $post_id );
		$exclude_images = get_option( 'SAMAN_SEO_sitemap_exclude_images', '0' );

		if ( '1' !== $exclude_images ) {
			$images = $this->collect_post_images( $post_id, $content );

			if ( ! empty( $images ) ) {
				$entry['image:image'] = $images;
			}
		}

		$video = $this->build_video_entry( $post_id, $content );
		if ( ! empty( $video ) ) {
			$entry['video:video'] = $video;
		}

		return saman_seo_apply_filters( 'saman_seo_sitemap_entry', $entry, $post_id, $post_type );
	}

	/**
	 * Build a Google video sitemap entry for the first video in a post.
	 *
	 * Google requires thumbnail_loc, title, description and either
	 * content_loc (the media file) or player_loc (an embeddable player).
	 * Returns an empty array when any of those cannot be filled, so no
	 * invalid video node is emitted.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content Post content.
	 * @return array<string,string>
	 */
	private function build_video_entry( $post_id, $content ) {
		$file_url   = $this->detect_video( $content );
		$youtube_id = '' === $file_url ? $this->detect_youtube_id( $content ) : '';

		if ( '' === $file_url && '' === $youtube_id ) {
			return array();
		}

		$thumbnail = '';
		if ( '' !== $youtube_id ) {
			$thumbnail = $this->get_youtube_thumbnail_url( $youtube_id );
		}
		if ( '' === $thumbnail ) {
			$thumbnail = (string) get_the_post_thumbnail_url( $post_id, 'full' );
		}

		$title       = self::plain_text( get_the_title( $post_id ) );
		$description = $this->get_video_description( $post_id, $title );

		if ( '' === $thumbnail || '' === $title || '' === $description ) {
			return array();
		}

		$video = array(
			'video:thumbnail_loc' => esc_url_raw( $thumbnail ),
			'video:title'         => $title,
			'video:description'   => $description,
		);

		if ( '' !== $file_url ) {
			$video['video:content_loc'] = esc_url_raw( $file_url );
		} else {
			$video['video:player_loc'] = 'https://www.youtube.com/embed/' . $youtube_id;
		}

		return $video;
	}

	/**
	 * Description for a video entry: excerpt, then content snippet, then title.
	 *
	 * Google caps video descriptions at 2048 characters.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $title   Fallback title.
	 * @return string
	 */
	private function get_video_description( $post_id, $title ) {
		$description = '';

		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && '' !== trim( (string) $post->post_excerpt ) ) {
			$description = $post->post_excerpt;
		} else {
			$description = \Saman\SEO\Helpers\generate_content_snippet( $post_id, 50 );
		}

		$description = self::plain_text( $description );

		if ( '' === $description ) {
			$description = $title;
		}

		return function_exists( 'mb_substr' ) ? mb_substr( $description, 0, 2048 ) : substr( $description, 0, 2048 );
	}

	/**
	 * Collect sitemap-ready image entries for a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $content Optional post content to parse.
	 * @return array<int,array<string,string>>
	 */
	private function collect_post_images( $post_id, $content = '' ) {
		$images    = array();
		$seen_urls = array();

		$add_image = static function ( $url, $caption = '' ) use ( &$images, &$seen_urls ) {
			$url = esc_url_raw( $url );

			if ( empty( $url ) ) {
				return;
			}

			$key = md5( $url );

			if ( isset( $seen_urls[ $key ] ) ) {
				return;
			}

			$seen_urls[ $key ] = true;

			$image_entry = array(
				'image:loc' => $url,
			);

			$caption = self::plain_text( $caption );
			if ( '' !== $caption ) {
				$image_entry['image:caption'] = $caption;
			}

			$images[] = $image_entry;
		};

		if ( has_post_thumbnail( $post_id ) ) {
			$add_image(
				wp_get_attachment_image_url( get_post_thumbnail_id( $post_id ), 'full' ),
				get_the_title( $post_id )
			);
		}

		$attachments = get_attached_media( 'image', $post_id );

		if ( ! empty( $attachments ) ) {
			foreach ( $attachments as $attachment ) {
				$caption = $attachment->post_excerpt ?: $attachment->post_title;
				$add_image( wp_get_attachment_url( $attachment->ID ), $caption );
			}
		}

		if ( '' === $content ) {
			$content = get_post_field( 'post_content', $post_id );
		}

		if ( $content ) {
			if ( preg_match_all( '#<img[^>]+?(?:data-src|data-lazy-src|src)=["\']([^"\'\s]+)["\'][^>]*>#i', $content, $matches ) ) {
				foreach ( $matches[1] as $src ) {
					$add_image( $src );
				}
			}

			if ( preg_match_all( '#<img[^>]+srcset=["\']([^"\']+)["\'][^>]*>#i', $content, $matches ) ) {
				foreach ( $matches[1] as $srcset ) {
					foreach ( explode( ',', $srcset ) as $candidate ) {
						$parts = preg_split( '/\s+/', trim( $candidate ) );
						if ( ! empty( $parts[0] ) ) {
							$add_image( $parts[0] );
						}
					}
				}
			}
		}

		/**
		 * Filter the images included for a post's sitemap entry.
		 *
		 * @param array<int,array<string,string>> $images  Image entries.
		 * @param int                             $post_id Post ID.
		 */
		return saman_seo_apply_filters( 'saman_seo_sitemap_images', $images, $post_id );
	}

	/**
	 * Reduce sitemap page size to keep large indexes paginated.
	 *
	 * @param int $max_urls Core-provided limit.
	 *
	 * @return int
	 */
	public function limit_sitemap_page_size( $max_urls ) {
		return $this->get_max_urls_per_page( $max_urls );
	}

	/**
	 * Exclude unwanted taxonomy terms from sitemap queries.
	 *
	 * @param array  $args     WP_Term_Query arguments.
	 * @param string $taxonomy Taxonomy slug.
	 *
	 * @return array
	 */
	public function filter_taxonomy_query_args( $args, $taxonomy ) {
		$exclude_ids = $this->resolve_excluded_term_ids( $taxonomy );

		if ( empty( $exclude_ids ) ) {
			return $args;
		}

		if ( isset( $args['exclude'] ) ) {
			$args['exclude'] = array_unique(
				array_merge( (array) $args['exclude'], $exclude_ids )
			);
		} else {
			$args['exclude'] = $exclude_ids;
		}

		return $args;
	}

	/**
	 * Filter posts query args used by WP sitemaps.
	 *
	 * @param array  $args      Query args.
	 * @param string $post_type Post type.
	 *
	 * @return array
	 */
	public function filter_posts_query_args( $args, $post_type ) {
		$args = $this->apply_post_exclusions( $args, $post_type );

		// Core turns the meta cache off for sitemap queries, but every entry reads meta
		// (featured image, video, SEO fields): load it for the whole page in one query.
		$args['update_post_meta_cache'] = true;

		/**
		 * Filter the WP_Query args for sitemap generation.
		 *
		 * @param array  $args      WP_Query args.
		 * @param string $post_type Post type slug.
		 */
		return saman_seo_apply_filters( 'saman_seo_sitemap_post_query_args', $args, $post_type );
	}

	/**
	 * Apply per-post sitemap exclusions to a posts query.
	 *
	 * Three sources, all optional:
	 * - The per-post "exclude from sitemap" toggle stored in plugin meta.
	 * - Posts marked noindex (when SAMAN_SEO_sitemap_exclude_noindex is on).
	 * - A manual ID blocklist (option + saman_seo_sitemap_excluded_post_ids).
	 *
	 * @param array  $args      Query args.
	 * @param string $post_type Post type.
	 *
	 * @return array
	 */
	public function apply_post_exclusions( $args, $post_type = '' ) {
		if ( ! is_array( $args ) ) {
			$args = array();
		}

		// Manual ID blocklist.
		$excluded_ids = $this->get_manually_excluded_post_ids( $post_type );

		if ( ! empty( $excluded_ids ) ) {
			$args['post__not_in'] = array_values(
				array_unique(
					array_merge( (array) ( $args['post__not_in'] ?? array() ), $excluded_ids )
				)
			);
		}

		// Password-protected posts are served with noindex, so listing them
		// reports "Submitted URL marked noindex".
		if ( $this->should_exclude_noindexed() && ! isset( $args['has_password'] ) ) {
			$args['has_password'] = false;
		}

		// Meta-based exclusions: each is an OR-pair so posts without any
		// plugin meta at all are still matched (a bare NOT LIKE would drop them).
		$exclusion_pairs = array(
			array(
				'relation' => 'OR',
				array(
					'key'     => Post_Meta::META_KEY,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => Post_Meta::META_KEY,
					'value'   => $this->serialized_flag( 'sitemap_exclude' ),
					'compare' => 'NOT LIKE',
				),
			),
		);

		if ( $this->should_exclude_noindexed() ) {
			$exclusion_pairs[] = array(
				'relation' => 'OR',
				array(
					'key'     => Post_Meta::META_KEY,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => Post_Meta::META_KEY,
					'value'   => $this->serialized_flag( 'noindex' ),
					'compare' => 'NOT LIKE',
				),
			);
		}

		$args = $this->merge_meta_query( $args, $exclusion_pairs );

		return $args;
	}

	/**
	 * Whether noindexed posts should be dropped from sitemaps.
	 *
	 * Enabled by default: URLs listed in a sitemap should be indexable, and
	 * this matches user expectations set by other SEO plugins.
	 *
	 * @return bool
	 */
	private function should_exclude_noindexed() {
		return saman_seo_apply_filters(
			'saman_seo_sitemap_exclude_noindex',
			'1' === get_option( 'SAMAN_SEO_sitemap_exclude_noindex', '1' )
		);
	}

	/**
	 * Resolve the manually excluded post ID list for a post type.
	 *
	 * Combines the SAMAN_SEO_sitemap_excluded_post_ids option (comma
	 * separated IDs) with the saman_seo_sitemap_excluded_post_ids filter so
	 * developers can hard-code exclusions without touching content.
	 *
	 * @param string $post_type Post type context passed to the filter.
	 * @return array<int,int>
	 */
	public function get_manually_excluded_post_ids( $post_type = '' ) {
		$raw = (string) get_option( 'SAMAN_SEO_sitemap_excluded_post_ids', '' );

		$ids = array_map( 'absint', preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: array() );

		/**
		 * Filter programmatically excluded post IDs.
		 *
		 * @param array<int,int> $ids       Excluded post IDs.
		 * @param string         $post_type Post type being queried.
		 */
		$filtered = saman_seo_apply_filters( 'saman_seo_sitemap_excluded_post_ids', $ids, $post_type );

		$merged = array_unique( array_merge( $ids, array_map( 'absint', (array) $filtered ) ) );

		return array_values( array_filter( $merged ) );
	}

	/**
	 * Build the serialized substring that matches a "1" flag inside the
	 * plugin's serialized meta blob.
	 *
	 * PHP serialization is deterministic for simple string values, so the
	 * fragment is stable regardless of where the key sits inside the array.
	 * Note that serialize() does not escape quotes (it relies on byte-length
	 * prefixes), so the practical safety of a LIKE match comes from the fact
	 * that no realistic meta value contains serialized-PHP text — not from
	 * any escaping behaviour.
	 *
	 * @param string $key Flag key name.
	 * @return string Serialized fragment.
	 */
	private function serialized_flag( $key ) {
		return sprintf( 's:%d:"%s";s:1:"1";', strlen( $key ), $key );
	}

	/**
	 * Merge exclusion clauses into existing query args.
	 *
	 * Preserves any meta_query already present (e.g. from another plugin on
	 * the same hook) by nesting it under an AND relation.
	 *
	 * @param array            $args            Query args.
	 * @param array<int,array> $exclusion_pairs Top-level ANDed clauses.
	 * @return array
	 */
	private function merge_meta_query( $args, $exclusion_pairs ) {
		$existing = $args['meta_query'] ?? array();

		if ( empty( $existing ) || ! is_array( $existing ) ) {
			$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $exclusion_pairs );

			return $args;
		}

		// Nest the pre-existing clause set so its own relation survives.
		$clauses   = $exclusion_pairs;
		$clauses[] = $existing;

		$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $clauses );

		return $args;
	}

	/**
	 * Register pretty URL for custom sitemap.
	 *
	 * @return void
	 */
	public function register_custom_sitemap() {
		add_rewrite_rule( '^sitemap_index\.xml$', 'index.php?SAMAN_SEO_sitemap_index=1', 'top' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_index%', '1' );
		add_rewrite_rule( '^sitemap\.xml$', 'index.php?SAMAN_SEO_sitemap_root=1', 'top' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_root%', '1' );

		add_rewrite_rule(
			'^([a-z0-9_-]+)-sitemap([0-9]+)\.xml$',
			'index.php?SAMAN_SEO_sitemap_slug=$matches[1]&SAMAN_SEO_sitemap_page=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^([a-z0-9_-]+)-sitemap\.xml$',
			'index.php?SAMAN_SEO_sitemap_slug=$matches[1]',
			'top'
		);
		add_rewrite_tag( '%SAMAN_SEO_sitemap_slug%', '([a-z0-9_-]+)' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_page%', '([0-9]+)' );

		add_rewrite_rule( '^sitemap-style\.xsl$', 'index.php?SAMAN_SEO_sitemap_stylesheet=1', 'top' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_stylesheet%', '1' );

		// RSS Sitemap
		add_rewrite_rule( '^sitemap-rss\.xml$', 'index.php?SAMAN_SEO_sitemap_rss=1', 'top' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_rss%', '1' );

		// Google News Sitemap
		add_rewrite_rule( '^sitemap-news\.xml$', 'index.php?SAMAN_SEO_sitemap_news=1', 'top' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_news%', '1' );

		// Video Sitemap
		add_rewrite_rule( '^sitemap-video\.xml$', 'index.php?SAMAN_SEO_sitemap_video=1', 'top' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_video%', '1' );

		// Additional Pages Sitemap
		add_rewrite_rule( '^additional-sitemap\.xml$', 'index.php?SAMAN_SEO_sitemap_additional=1', 'top' );
		add_rewrite_tag( '%SAMAN_SEO_sitemap_additional%', '1' );
	}

	/**
	 * Render custom sitemap when requested.
	 *
	 * @return void
	 */
	public function render_custom_sitemap() {
		if ( $this->is_wp_core_sitemap_request() ) {
			$this->redirect_core_sitemap();
			return;
		}

		if ( get_query_var( 'SAMAN_SEO_sitemap_stylesheet' ) ) {
			$this->render_sitemap_stylesheet();
			return;
		}

		if ( get_query_var( 'SAMAN_SEO_sitemap_root' ) ) {
			$this->redirect_pretty_sitemap();
			return;
		}

		if ( get_query_var( 'SAMAN_SEO_sitemap_index' ) ) {
			$this->render_sitemap_index();
			return;
		}

		if ( get_query_var( 'SAMAN_SEO_sitemap_rss' ) ) {
			$this->render_rss_sitemap();
			return;
		}

		if ( get_query_var( 'SAMAN_SEO_sitemap_news' ) ) {
			$this->render_google_news_sitemap();
			return;
		}

		if ( get_query_var( 'SAMAN_SEO_sitemap_video' ) ) {
			$this->render_video_sitemap();
			return;
		}

		if ( get_query_var( 'SAMAN_SEO_sitemap_additional' ) ) {
			$this->render_additional_pages_sitemap();
			return;
		}

		$slug = get_query_var( 'SAMAN_SEO_sitemap_slug' );
		if ( $slug ) {
			$page = absint( get_query_var( 'SAMAN_SEO_sitemap_page' ) );
			$page = max( 1, $page );

			$this->render_single_sitemap( $slug, $page );
			return;
		}
	}

	/**
	 * Render Saman SEO sitemap index with entries pulled from core providers.
	 *
	 * @return void
	 */
	private function render_sitemap_index() {
		$items = $this->get_sitemap_index_items();

		if ( empty( $items ) ) {
			$this->bail_404();
			return;
		}

		$renderer = $this->get_renderer();

		if ( ! $renderer ) {
			$this->bail_404();
			return;
		}

		nocache_headers();

		$renderer->render_index( $items );

		exit;
	}

	/**
	 * Compile sitemap index items (core + plugin).
	 *
	 * @return array<int,array<string,string>>
	 */
	private function get_sitemap_index_items() {
		$cached = get_transient( self::INDEX_CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$groups = $this->get_sitemap_map();

		if ( empty( $groups ) ) {
			return array();
		}

		$items = array();

		foreach ( $groups as $group ) {
			$max_pages = $this->get_max_pages_for_group( $group );

			if ( $max_pages < 1 ) {
				continue;
			}

			for ( $page = 1; $page <= $max_pages; $page++ ) {
				$item    = array(
					'loc' => $this->build_sitemap_url( $group['slug'], $page ),
				);
				$lastmod = $this->get_sitemap_lastmod( $group, $page );

				if ( $lastmod ) {
					$item['lastmod'] = $lastmod;
				}

				$items[] = $item;
			}
		}

		// Add additional pages if configured
		$additional_pages = get_option( 'SAMAN_SEO_sitemap_additional_pages', array() );
		if ( ! empty( $additional_pages ) && is_array( $additional_pages ) ) {
			// Create a custom sitemap for additional pages
			$items[] = array(
				'loc' => home_url( '/additional-sitemap.xml' ),
			);
		}

		$items = saman_seo_apply_filters( 'saman_seo_sitemap_index_items', $items );

		set_transient( self::INDEX_CACHE_KEY, $items, DAY_IN_SECONDS );

		return $items;
	}

	/**
	 * Invalidate the cached sitemap index when content changes.
	 *
	 * @return void
	 */
	public function flush_index_cache() {
		delete_transient( self::INDEX_CACHE_KEY );
	}

	/**
	 * Render a specific sitemap page (posts, pages, taxonomies, authors).
	 *
	 * @param string $slug Requested slug (post, page, category, etc).
	 * @param int    $page Page number.
	 * @return void
	 */
	private function render_single_sitemap( $slug, $page ) {
		$group = $this->resolve_sitemap_group( $slug );

		if ( ! $group ) {
			$this->bail_404();
			return;
		}

		$max_pages = $this->get_max_pages_for_group( $group );

		if ( $max_pages < 1 || $page > $max_pages ) {
			$this->bail_404();
			return;
		}

		// The index lists pages from raw post counts, but exclusions (noindex,
		// per-post toggle, password, redirects) can leave a listed page with
		// nothing in it. Serve an empty urlset rather than a 404, which
		// search engines report as an unreachable sitemap.
		$url_list = $this->fetch_sitemap_urls( $group, $page );

		$renderer = $this->get_renderer();

		if ( ! $renderer ) {
			$this->bail_404();
			return;
		}

		nocache_headers();

		$this->output_urlset( $url_list, $renderer );

		exit;
	}

	/**
	 * Send a urlset document.
	 *
	 * WP_Sitemaps_Renderer only writes loc/lastmod/changefreq/priority and
	 * drops (with a _doing_it_wrong notice) the image:image and video:video
	 * nodes added in include_media_fields(), so urlsets are written here.
	 *
	 * @param array                      $url_list URL entries.
	 * @param \WP_Sitemaps_Renderer|null $renderer Core renderer (stylesheet URL source).
	 * @return void
	 */
	private function output_urlset( array $url_list, $renderer = null ) {
		$stylesheet = ( $renderer && method_exists( $renderer, 'get_sitemap_stylesheet_url' ) ) ? $renderer->get_sitemap_stylesheet_url() : '';

		$this->schedule_thumbnail_checks();

		header( 'Content-Type: application/xml; charset=UTF-8' );

		echo $this->build_urlset_xml( $url_list, $stylesheet ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every value is XML-escaped in build_urlset_xml().
	}

	/**
	 * Build a sitemap urlset XML document.
	 *
	 * Supports the core fields (loc, lastmod, changefreq, priority) plus
	 * Google's image and video sitemap extensions. Image entries emit only
	 * image:loc (Google deprecated the other image tags in 2022). Video
	 * entries are emitted only when they carry everything Google requires:
	 * thumbnail_loc, title, description and content_loc or player_loc.
	 *
	 * @param array  $url_list       URL entries.
	 * @param string $stylesheet_url Optional XSL stylesheet URL.
	 * @return string
	 */
	public function build_urlset_xml( array $url_list, $stylesheet_url = '' ) {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";

		if ( '' !== (string) $stylesheet_url ) {
			$xml .= '<?xml-stylesheet type="text/xsl" href="' . self::xml_escape( $stylesheet_url ) . '" ?>' . "\n";
		}

		$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
			. ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"'
			. ' xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";

		foreach ( $url_list as $item ) {
			if ( ! is_array( $item ) || empty( $item['loc'] ) ) {
				continue;
			}

			$xml .= "\t<url>\n";
			$xml .= "\t\t<loc>" . self::xml_escape( $item['loc'] ) . "</loc>\n";

			foreach ( array( 'lastmod', 'changefreq', 'priority' ) as $field ) {
				if ( isset( $item[ $field ] ) && '' !== (string) $item[ $field ] ) {
					$xml .= "\t\t<{$field}>" . self::xml_escape( $item[ $field ] ) . "</{$field}>\n";
				}
			}

			if ( ! empty( $item['image:image'] ) && is_array( $item['image:image'] ) ) {
				foreach ( $item['image:image'] as $image ) {
					$image_loc = is_array( $image ) ? ( $image['image:loc'] ?? '' ) : $image;

					if ( is_string( $image_loc ) && '' !== $image_loc ) {
						$xml .= "\t\t<image:image><image:loc>" . self::xml_escape( $image_loc ) . "</image:loc></image:image>\n";
					}
				}
			}

			if ( ! empty( $item['video:video'] ) && is_array( $item['video:video'] ) ) {
				$videos = isset( $item['video:video']['video:title'] ) ? array( $item['video:video'] ) : $item['video:video'];

				foreach ( $videos as $video ) {
					$xml .= self::build_video_xml( $video );
				}
			}

			$xml .= "\t</url>\n";
		}

		$xml .= '</urlset>' . "\n";

		return $xml;
	}

	/**
	 * Build one video:video node, or nothing when required tags are missing.
	 *
	 * @param mixed $video Video entry keyed by "video:*" tag names.
	 * @return string
	 */
	private static function build_video_xml( $video ) {
		if ( ! is_array( $video ) ) {
			return '';
		}

		foreach ( array( 'video:thumbnail_loc', 'video:title', 'video:description' ) as $required ) {
			if ( empty( $video[ $required ] ) ) {
				return '';
			}
		}

		if ( empty( $video['video:content_loc'] ) && empty( $video['video:player_loc'] ) ) {
			return '';
		}

		// Tag order follows Google's video sitemap reference.
		$order = array(
			'video:thumbnail_loc',
			'video:title',
			'video:description',
			'video:content_loc',
			'video:player_loc',
			'video:duration',
			'video:expiration_date',
			'video:publication_date',
			'video:family_friendly',
			'video:requires_subscription',
			'video:live',
		);

		$xml = "\t\t<video:video>\n";
		foreach ( $order as $tag ) {
			if ( isset( $video[ $tag ] ) && '' !== (string) $video[ $tag ] ) {
				$xml .= "\t\t\t<{$tag}>" . self::xml_escape( $video[ $tag ] ) . "</{$tag}>\n";
			}
		}
		$xml .= "\t\t</video:video>\n";

		return $xml;
	}

	/**
	 * Escape a value for XML text or attribute content.
	 *
	 * Characters XML 1.0 does not allow (most C0 controls, U+FFFE/U+FFFF)
	 * are dropped and invalid UTF-8 is substituted, so one bad title cannot
	 * make the whole sitemap unparseable. Values must be plain text: entities
	 * are escaped, not interpreted (see plain_text()).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function xml_escape( $value ) {
		$value = htmlspecialchars( (string) $value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8' );
		$clean = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value );

		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * Turn a WordPress display string into plain text for XML output.
	 *
	 * Titles and excerpts from WordPress are HTML: texturized and entity-encoded
	 * ("&#8217;", "&amp;"). Tags are stripped and entities decoded so that
	 * xml_escape() encodes each character exactly once.
	 *
	 * @param mixed $value HTML-ish text.
	 * @return string
	 */
	private static function plain_text( $value ) {
		$value = wp_strip_all_tags( (string) $value );
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( $value );
	}

	/**
	 * Resolve slug to sitemap group metadata.
	 *
	 * @param string $slug Slug.
	 *
	 * @return array<string,mixed>|null
	 */
	private function resolve_sitemap_group( $slug ) {
		$slug   = $this->sanitize_slug( $slug );
		$groups = $this->get_sitemap_map();

		foreach ( $groups as $group ) {
			if ( $group['slug'] === $slug ) {
				return $group;
			}
		}

		return null;
	}

	/**
	 * Build sitemap map from WP core providers using Yoast-like naming.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function get_sitemap_map() {
		if ( ! empty( $this->sitemap_map ) ) {
			return $this->sitemap_map;
		}

		$server = $this->get_sitemaps_server();

		if ( ! $server ) {
			return array();
		}

		$map       = array();
		$providers = $server->registry->get_providers();

		// Get enabled post types and taxonomies from settings
		$enabled_post_types = get_option( 'SAMAN_SEO_sitemap_post_types', null );
		$enabled_taxonomies = get_option( 'SAMAN_SEO_sitemap_taxonomies', null );
		$include_author     = get_option( 'SAMAN_SEO_sitemap_include_author_pages', '0' );

		// If null, this is first time - get all available post types
		if ( null === $enabled_post_types ) {
			if ( isset( $providers['posts'] ) ) {
				$post_provider      = $providers['posts'];
				$subtypes           = $post_provider->get_object_subtypes();
				$enabled_post_types = array_keys( $subtypes );
			} else {
				$enabled_post_types = array();
			}
		}

		// If null, this is first time - get all available taxonomies
		if ( null === $enabled_taxonomies ) {
			if ( isset( $providers['taxonomies'] ) ) {
				$tax_provider       = $providers['taxonomies'];
				$taxonomies_list    = $tax_provider->get_object_subtypes();
				$enabled_taxonomies = array_keys( $taxonomies_list );
			} else {
				$enabled_taxonomies = array();
			}
		}

		if ( isset( $providers['posts'] ) ) {
			$post_provider = $providers['posts'];
			$subtypes      = $post_provider->get_object_subtypes();

			foreach ( $subtypes as $name => $object ) {
				// Only include if in the enabled list
				if ( ! in_array( $name, $enabled_post_types, true ) ) {
					continue;
				}

				$map[] = array(
					'slug'     => $this->sanitize_slug( $name ),
					'label'    => $object->label ?? $name,
					'provider' => 'posts',
					'subtype'  => $name,
				);
			}
		}

		if ( isset( $providers['taxonomies'] ) ) {
			$tax_provider = $providers['taxonomies'];
			$taxonomies   = $tax_provider->get_object_subtypes();

			foreach ( $taxonomies as $name => $object ) {
				// Only include if in the enabled list
				if ( ! in_array( $name, $enabled_taxonomies, true ) ) {
					continue;
				}

				$map[] = array(
					'slug'     => $this->sanitize_slug( $name ),
					'label'    => $object->label ?? $name,
					'provider' => 'taxonomies',
					'subtype'  => $name,
				);
			}
		}

		if ( isset( $providers['users'] ) && '1' === $include_author ) {
			$map[] = array(
				'slug'     => 'author',
				'label'    => __( 'Authors', 'saman-seo' ),
				'provider' => 'users',
				'subtype'  => '',
			);
		}

		/**
		 * Filter the sitemap groups before output.
		 *
		 * @param array<int,array<string,mixed>> $map Sitemap map.
		 */
		$this->sitemap_map = saman_seo_apply_filters( 'saman_seo_sitemap_map', $map );

		return $this->sitemap_map;
	}

	/**
	 * Retrieve the WordPress sitemap server while temporarily allowing it to run.
	 *
	 * @return \WP_Sitemaps|null
	 */
	private function get_sitemaps_server() {
		if ( $this->sitemap_server instanceof \WP_Sitemaps ) {
			return $this->sitemap_server;
		}

		if ( ! function_exists( 'wp_sitemaps_get_server' ) ) {
			return null;
		}

		$this->allow_core_sitemaps = true;
		$server                    = wp_sitemaps_get_server();

		// Core skips its own providers while sitemaps are disabled, but a theme or
		// another plugin may already have registered one, so the registry is not a
		// reliable "empty" signal: look for the posts provider itself.
		if ( $server && ! $server->registry->get_provider( 'posts' ) && method_exists( $server, 'register_sitemaps' ) ) {
			$server->register_sitemaps();
		}

		$this->allow_core_sitemaps = false;

		if ( ! $server ) {
			return null;
		}

		$this->sitemap_server = $server;

		return $this->sitemap_server;
	}

	/**
	 * Retrieve the WordPress sitemap renderer.
	 *
	 * @return \WP_Sitemaps_Renderer|null
	 */
	private function get_renderer() {
		$server = $this->get_sitemaps_server();

		return $server ? $server->renderer : null;
	}

	/**
	 * Retrieve a provider by name.
	 *
	 * @param string $name Provider name.
	 *
	 * @return \WP_Sitemaps_Provider|null
	 */
	private function get_provider( $name ) {
		$server = $this->get_sitemaps_server();

		if ( ! $server ) {
			return null;
		}

		return $server->registry->get_provider( $name );
	}

	/**
	 * Determine the maximum number of pages for a sitemap group.
	 *
	 * @param array<string,mixed> $group Group metadata.
	 *
	 * @return int
	 */
	private function get_max_pages_for_group( $group ) {
		$count = $this->get_group_item_count( $group );
		$limit = $this->get_max_urls_per_page();

		if ( null !== $count ) {
			if ( $count < 1 || $limit < 1 ) {
				return 0;
			}

			return (int) ceil( $count / $limit );
		}

		$provider = $this->get_provider( $group['provider'] );

		if ( ! $provider ) {
			return 0;
		}

		$this->allow_core_sitemaps = true;

		if ( 'users' === $group['provider'] ) {
			$max_pages = (int) $provider->get_max_num_pages();
		} else {
			$max_pages = (int) $provider->get_max_num_pages( $group['subtype'] );
		}

		$this->allow_core_sitemaps = false;

		return $max_pages;
	}

	/**
	 * Fetch URL list for a sitemap page.
	 *
	 * @param array<string,mixed> $group Group metadata.
	 * @param int                 $page  Page number.
	 * @param bool                $use_cache Whether to reuse cached results.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch_sitemap_urls( $group, $page, $use_cache = true ) {
		$page      = max( 1, (int) $page );
		$cache_key = sprintf( '%s|%d', $group['slug'], $page );

		if ( $use_cache && isset( $this->sitemap_page_cache[ $cache_key ] ) ) {
			return $this->sitemap_page_cache[ $cache_key ];
		}

		$provider = $this->get_provider( $group['provider'] );

		if ( ! $provider ) {
			return array();
		}

		$this->allow_core_sitemaps = true;

		if ( 'users' === $group['provider'] ) {
			$list = $provider->get_url_list( $page );
		} else {
			$list = $provider->get_url_list( $page, $group['subtype'] );
		}

		$this->allow_core_sitemaps = false;

		if ( ! is_array( $list ) ) {
			$list = array();
		}

		$list = $this->drop_redirected_urls( $list );

		if ( $use_cache ) {
			$this->sitemap_page_cache[ $cache_key ] = $list;
		}

		return $list;
	}

	/**
	 * Remove entries whose URL is the source of a live redirect rule.
	 *
	 * A redirect rule wins over the content at that path, so such a URL can
	 * only ever answer 3xx; search engines report it as "Page with redirect"
	 * when it is listed in a sitemap.
	 *
	 * @param array<int,array<string,mixed>> $url_list    Sitemap entries.
	 * @param array<string,true>|null        $sources Normalized source paths; looked up when null.
	 * @return array<int,array<string,mixed>>
	 */
	public function drop_redirected_urls( array $url_list, $sources = null ) {
		if ( empty( $url_list ) ) {
			return $url_list;
		}

		$redirects = null;

		if ( null === $sources ) {
			if ( ! \Saman\SEO\Helpers\module_enabled( 'redirects' ) ) {
				return $url_list;
			}

			$redirects = \Saman\SEO\Plugin::instance()->get( 'redirects' );

			if ( ! $redirects || ! method_exists( $redirects, 'get_active_source_paths' ) ) {
				return $url_list;
			}

			$sources = $redirects->get_active_source_paths();
		}

		if ( empty( $sources ) ) {
			return $url_list;
		}

		$kept = array();

		foreach ( $url_list as $entry ) {
			$path = isset( $entry['loc'] ) ? (string) wp_parse_url( (string) $entry['loc'], PHP_URL_PATH ) : '';

			if ( $redirects ) {
				$path = $redirects->normalize_sitemap_path( $path );
			} else {
				$path = '/' . trim( $path, '/' );
			}

			if ( ! isset( $sources[ $path ] ) ) {
				$kept[] = $entry;
			}
		}

		return $kept;
	}

	/**
	 * Determine last modified timestamp for a sitemap page.
	 *
	 * @param array<string,mixed> $group Group metadata.
	 * @param int                 $page  Page number.
	 *
	 * @return string
	 */
	private function get_sitemap_lastmod( $group, $page ) {
		$filtered_lastmod = saman_seo_apply_filters( 'saman_seo_sitemap_lastmod', '', $group, $page );
		$timestamp        = $this->parse_lastmod_timestamp( $filtered_lastmod );

		// For post-type groups, use a single MAX(post_modified_gmt) query
		// instead of hydrating every URL on the page. The index only needs the
		// newest modification for the group, so the same value serves every
		// page of that group.
		if ( ! $timestamp && 'posts' === ( $group['provider'] ?? '' ) && ! empty( $group['subtype'] ) ) {
			$timestamp = $this->get_post_type_lastmod( $group['subtype'] );
		}

		if ( ! $timestamp ) {
			$url_list  = $this->fetch_sitemap_urls( $group, $page );
			$timestamp = $this->get_latest_lastmod_from_list( $url_list );
		}

		if ( ! $timestamp ) {
			return '';
		}

		return $this->format_lastmod_timestamp( $timestamp );
	}

	/**
	 * Newest post_modified_gmt for a post type, as a Unix timestamp. Memoized
	 * per request; a single indexed aggregate query rather than loading rows.
	 *
	 * @param string $post_type Post type slug.
	 * @return int
	 */
	private function get_post_type_lastmod( $post_type ) {
		global $wpdb;

		if ( isset( $this->post_type_lastmod[ $post_type ] ) ) {
			return $this->post_type_lastmod[ $post_type ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
				$post_type
			)
		);

		$timestamp = $value ? (int) strtotime( $value . ' GMT' ) : 0;

		$this->post_type_lastmod[ $post_type ] = $timestamp;

		return $timestamp;
	}

	/**
	 * Retrieve the newest valid lastmod timestamp from a sitemap entry list.
	 *
	 * @param array<int,array<string,string>> $url_list Sitemap entry list.
	 * @return int
	 */
	private function get_latest_lastmod_from_list( $url_list ) {
		$latest = 0;

		if ( empty( $url_list ) ) {
			return $latest;
		}

		foreach ( $url_list as $entry ) {
			if ( empty( $entry['lastmod'] ) ) {
				continue;
			}

			$timestamp = $this->parse_lastmod_timestamp( $entry['lastmod'] );

			if ( $timestamp > $latest ) {
				$latest = $timestamp;
			}
		}

		return $latest;
	}

	/**
	 * Normalize a provided lastmod value to a Unix timestamp.
	 *
	 * @param mixed $value Raw lastmod value.
	 * @return int
	 */
	private function parse_lastmod_timestamp( $value ) {
		if ( empty( $value ) ) {
			return 0;
		}

		if ( is_numeric( $value ) ) {
			$timestamp = (int) $value;
		} else {
			$timestamp = strtotime( (string) $value );
		}

		return $timestamp ? $timestamp : 0;
	}

	/**
	 * Convert a timestamp to the RFC3339 format expected by sitemap consumers.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private function format_lastmod_timestamp( $timestamp ) {
		if ( empty( $timestamp ) ) {
			return '';
		}

		return gmdate( 'c', (int) $timestamp );
	}

	/**
	 * Build a Yoast-style sitemap URL.
	 *
	 * @param string $slug Slug.
	 * @param int    $page Page number.
	 *
	 * @return string
	 */
	private function build_sitemap_url( $slug, $page ) {
		$page_suffix = ( $page > 1 ) ? $page : '';

		return home_url( sprintf( '/%s-sitemap%s.xml', $slug, $page_suffix ) );
	}

	/**
	 * Sanitize sitemap slug.
	 *
	 * @param string $slug Raw slug.
	 *
	 * @return string
	 */
	private function sanitize_slug( $slug ) {
		$slug = strtolower( (string) $slug );

		return preg_replace( '#[^a-z0-9_-]#', '', $slug );
	}

	/**
	 * Resolve the maximum URLs per sitemap page.
	 *
	 * @return int
	 */
	private function get_max_urls_per_page( $core_default = null ) {
		if ( null !== $this->max_urls_per_page ) {
			return $this->max_urls_per_page;
		}

		// Get from settings first
		$limit = (int) get_option( 'SAMAN_SEO_sitemap_max_urls', $this->default_max_urls_per_page );

		if ( null !== $core_default ) {
			$limit = min( (int) $core_default, $limit );
		}

		if ( defined( 'SAMAN_SEO_SITEMAP_MAX_URLS' ) ) {
			$limit = (int) SAMAN_SEO_SITEMAP_MAX_URLS;
		}

		$limit = (int) saman_seo_apply_filters(
			'saman_seo_sitemap_max_urls',
			$limit,
			$core_default ?? $this->default_max_urls_per_page
		);

		if ( $limit < 1 ) {
			$limit = 1;
		}

		$this->max_urls_per_page = $limit;

		return $this->max_urls_per_page;
	}

	/**
	 * Build taxonomy query args that respect core filters.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<string,mixed>
	 */
	private function get_taxonomy_query_args_for_counts( $taxonomy ) {
		$args = array(
			'taxonomy'               => $taxonomy,
			'orderby'                => 'term_order',
			'number'                 => wp_sitemaps_get_max_urls( 'term' ),
			'hide_empty'             => true,
			'hierarchical'           => false,
			'update_term_meta_cache' => false,
		);

		return apply_filters( 'wp_sitemaps_taxonomies_query_args', $args, $taxonomy );
	}

	/**
	 * Resolve excluded term IDs for a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<int,int>
	 */
	private function resolve_excluded_term_ids( $taxonomy ) {
		if ( isset( $this->excluded_term_ids[ $taxonomy ] ) ) {
			return $this->excluded_term_ids[ $taxonomy ];
		}

		if ( ! taxonomy_exists( $taxonomy ) ) {
			$this->excluded_term_ids[ $taxonomy ] = array();

			return array();
		}

		$slugs = $this->get_excluded_term_slugs( $taxonomy );

		if ( empty( $slugs ) ) {
			$this->excluded_term_ids[ $taxonomy ] = array();

			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'slug'       => $slugs,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}

		$this->excluded_term_ids[ $taxonomy ] = array_map( 'intval', (array) $terms );

		return $this->excluded_term_ids[ $taxonomy ];
	}

	/**
	 * Excluded term slugs per taxonomy.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<int,string>
	 */
	private function get_excluded_term_slugs( $taxonomy ) {
		$defaults = $this->default_excluded_term_slugs[ $taxonomy ] ?? array();

		$slugs = (array) saman_seo_apply_filters(
			'saman_seo_sitemap_excluded_terms',
			$defaults,
			$taxonomy
		);

		$slugs = array_filter(
			array_map(
				static function ( $slug ) {
					return sanitize_title( (string) $slug );
				},
				$slugs
			)
		);

		return array_values( $slugs );
	}

	/**
	 * Return the total number of objects for a sitemap group via cheap counts.
	 *
	 * @param array<string,mixed> $group Group metadata.
	 *
	 * @return int|null
	 */
	private function get_group_item_count( $group ) {
		$cache_key = sprintf( '%s|%s', $group['provider'], $group['subtype'] );

		if ( isset( $this->group_item_counts[ $cache_key ] ) ) {
			return $this->group_item_counts[ $cache_key ];
		}

		$count = null;

		switch ( $group['provider'] ) {
			case 'posts':
				$count = $this->count_posts_for_sitemap( $group['subtype'] );
				break;
			case 'taxonomies':
				$count = $this->count_terms_for_sitemap( $group['subtype'] );
				break;
			case 'users':
				$count = $this->count_users_for_sitemap();
				break;
		}

		/**
		 * Allow custom sitemap providers to supply their total counts.
		 *
		 * @param int|null                 $count Current count (null when unknown).
		 * @param array<string,mixed>      $group Group metadata.
		 */
		$count = saman_seo_apply_filters( 'saman_seo_sitemap_group_count', $count, $group );

		if ( null !== $count ) {
			$count                                 = max( 0, (int) $count );
			$this->group_item_counts[ $cache_key ] = $count;
		}

		return $count;
	}

	/**
	 * Count published posts for a given post type.
	 *
	 * @param string $post_type Post type.
	 * @return int
	 */
	private function count_posts_for_sitemap( $post_type ) {
		if ( ! post_type_exists( $post_type ) ) {
			return 0;
		}

		$counts           = wp_count_posts( $post_type, 'readable' );
		$allowed_statuses = (array) saman_seo_apply_filters(
			'saman_seo_sitemap_count_statuses',
			array( 'publish', 'inherit' ),
			$post_type
		);
		$total            = 0;

		if ( $counts instanceof \stdClass ) {
			foreach ( $allowed_statuses as $status ) {
				if ( isset( $counts->{$status} ) ) {
					$total += (int) $counts->{$status};
				}
			}
		} else {
			$total = (int) $counts;
		}

		return $total;
	}

	/**
	 * Count public terms for a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return int
	 */
	private function count_terms_for_sitemap( $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return 0;
		}

		$args = $this->get_taxonomy_query_args_for_counts( $taxonomy );

		$count = wp_count_terms( $args );

		if ( is_wp_error( $count ) ) {
			return 0;
		}

		return (int) $count;
	}

	/**
	 * Count the number of authors with published posts.
	 *
	 * @return int
	 */
	private function count_users_for_sitemap() {
		$query = new \WP_User_Query(
			array(
				'has_published_posts' => true,
				'fields'              => 'ID',
				'number'              => 1,
				'count_total'         => true,
			)
		);

		return (int) $query->get_total();
	}

	/**
	 * Force stylesheet URL to the Saman SEO version.
	 *
	 * @param string $url Original URL.
	 *
	 * @return string
	 */
	public function filter_stylesheet_url( $url ) {
		if ( $this->is_wp_core_sitemap_request() ) {
			return $url;
		}

		return $this->get_stylesheet_url();
	}

	/**
	 * Send a 404 header when a sitemap cannot be built.
	 *
	 * @return void
	 */
	private function bail_404() {
		global $wp_query;

		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}

		status_header( 404 );
	}

	/**
	 * Extract first self-hosted video file URL from content.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	private function detect_video( $content ) {
		if ( preg_match( '#https?://[^\s"\'<>]+\.(mp4|mov|webm)#i', (string) $content, $matches ) ) {
			return $matches[0];
		}

		return '';
	}

	/**
	 * Extract the first YouTube video ID from content.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	private function detect_youtube_id( $content ) {
		if ( preg_match( '#(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^"\'<>\s]*&(?:amp;)?)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})#i', (string) $content, $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	/**
	 * Get the best known YouTube thumbnail URL without blocking the render.
	 *
	 * The hqdefault.jpg image exists for every YouTube video, so it is returned until
	 * a background check (see check_youtube_thumbnails()) has confirmed and
	 * cached that the higher resolution maxresdefault.jpg exists. Sitemap
	 * renders never wait on a remote request.
	 *
	 * @param string $video_id YouTube video ID.
	 * @return string Empty when the ID is malformed.
	 */
	private function get_youtube_thumbnail_url( $video_id ) {
		$video_id = (string) $video_id;

		if ( ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $video_id ) ) {
			return '';
		}

		$maxres   = 'https://img.youtube.com/vi/' . $video_id . '/maxresdefault.jpg';
		$fallback = 'https://img.youtube.com/vi/' . $video_id . '/hqdefault.jpg';
		$cached   = get_transient( self::youtube_thumbnail_cache_key( $video_id ) );

		if ( 'maxres' === $cached ) {
			return $maxres;
		}

		if ( 'hqdefault' !== $cached ) {
			$this->pending_thumbnail_checks[ $video_id ] = true;
		}

		return $fallback;
	}

	/**
	 * Transient key holding the thumbnail choice for a YouTube video.
	 *
	 * @param string $video_id YouTube video ID.
	 * @return string
	 */
	private static function youtube_thumbnail_cache_key( $video_id ) {
		return 'saman_seo_yt_thumb_' . md5( (string) $video_id );
	}

	/**
	 * Queue one background event to check uncached YouTube thumbnails.
	 *
	 * @return void
	 */
	private function schedule_thumbnail_checks() {
		if ( empty( $this->pending_thumbnail_checks ) || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}

		$ids = array_slice( array_keys( $this->pending_thumbnail_checks ), 0, 50 );
		sort( $ids );

		$this->pending_thumbnail_checks = array();

		if ( ! wp_next_scheduled( self::THUMBNAIL_CHECK_HOOK, array( $ids ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::THUMBNAIL_CHECK_HOOK, array( $ids ) );
		}
	}

	/**
	 * Cron callback: HEAD-check maxresdefault.jpg and cache the result.
	 *
	 * Results are cached for 30 days, since a video's thumbnail set rarely
	 * changes once published.
	 *
	 * @param array $video_ids YouTube video IDs.
	 * @return void
	 */
	public function check_youtube_thumbnails( $video_ids ) {
		foreach ( array_slice( (array) $video_ids, 0, 50 ) as $video_id ) {
			$video_id = (string) $video_id;

			if ( ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $video_id ) ) {
				continue;
			}

			$cache_key = self::youtube_thumbnail_cache_key( $video_id );

			if ( false !== get_transient( $cache_key ) ) {
				continue;
			}

			$response = wp_remote_head(
				'https://img.youtube.com/vi/' . $video_id . '/maxresdefault.jpg',
				array(
					'timeout' => 3,
				)
			);

			if ( is_wp_error( $response ) ) {
				// Transient failure: leave uncached so a later render retries.
				continue;
			}

			$choice = 200 === (int) wp_remote_retrieve_response_code( $response ) ? 'maxres' : 'hqdefault';

			set_transient( $cache_key, $choice, 30 * DAY_IN_SECONDS );
		}
	}

	/**
	 * Force-disable WordPress core sitemaps while this module is active.
	 *
	 * @param bool $enabled Whether core sitemaps are enabled.
	 *
	 * @return bool
	 */
	public function disable_core_sitemaps( $enabled ) {
		if ( $this->allow_core_sitemaps ) {
			return $enabled;
		}

		$should_disable = saman_seo_apply_filters( 'saman_seo_disable_core_sitemaps', true );

		return $should_disable ? false : $enabled;
	}

	/**
	 * Whether the current request targets WP core sitemaps.
	 *
	 * @return bool
	 */
	private function is_wp_core_sitemap_request() {
		return (bool) ( get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' ) );
	}

	/**
	 * Redirect the core sitemap endpoint to the Saman SEO equivalent.
	 *
	 * @return void
	 */
	private function redirect_core_sitemap() {
		$target = saman_seo_apply_filters( 'saman_seo_sitemap_redirect', home_url( '/sitemap_index.xml' ) );
		$this->send_sitemap_redirect( $target );
	}

	/**
	 * Redirect pretty /sitemap.xml requests to the sitemap index.
	 *
	 * @return void
	 */
	private function redirect_pretty_sitemap() {
		$target = saman_seo_apply_filters(
			'saman_seo_pretty_sitemap_redirect',
			saman_seo_apply_filters( 'saman_seo_sitemap_redirect', home_url( '/sitemap_index.xml' ) )
		);

		$this->send_sitemap_redirect( $target );
	}

	/**
	 * Send a 301 redirect to the provided sitemap destination.
	 *
	 * @param string $target Destination URL.
	 * @return void
	 */
	private function send_sitemap_redirect( $target ) {
		if ( empty( $target ) || headers_sent() ) {
			return;
		}

		nocache_headers();
		wp_safe_redirect( esc_url_raw( $target ), 301 );
		exit;
	}

	/**
	 * Render human-friendly XSL stylesheet.
	 *
	 * @return void
	 */
	private function render_sitemap_stylesheet() {
		nocache_headers();
		header( 'Content-Type: application/xml; charset=UTF-8' );

		$css_url = esc_url( plugins_url( 'assets/css/sitemap.css', __DIR__ ) );

		echo '<?xml version="1.0" encoding="UTF-8"?>';
		?>
<xsl:stylesheet version="1.0"
	xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
	xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9">
	<xsl:output method="html" indent="yes" />

	<xsl:template match="/">
		<html lang="en">
			<head>
				<meta charset="utf-8" />
				<title>Saman SEO Sitemap</title>
				<link rel="stylesheet" href="<?php echo $css_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Escaped above; XSL template. ?>" />
			</head>
			<body>
				<main>
					<h1>XML Sitemap Overview</h1>
					<p class="description">
						This sitemap is generated by Saman SEO and helps search engines discover your most important content quickly.
					</p>
					<xsl:choose>
						<xsl:when test="count(/sitemap:sitemapindex/sitemap:sitemap) &gt; 0">
							<div class="meta">
								<strong>Sitemaps:</strong>
								<span class="badge">
									<xsl:value-of select="count(/sitemap:sitemapindex/sitemap:sitemap)" />
								</span>
							</div>
							<table>
								<thead>
									<tr>
										<th scope="col">Sitemap URL</th>
										<th scope="col">Last Modified</th>
									</tr>
								</thead>
								<tbody>
									<xsl:for-each select="/sitemap:sitemapindex/sitemap:sitemap">
										<tr>
											<td>
												<a class="loc">
													<xsl:attribute name="href"><xsl:value-of select="sitemap:loc" /></xsl:attribute>
													<xsl:value-of select="sitemap:loc" />
												</a>
											</td>
											<td>
												<xsl:choose>
													<xsl:when test="sitemap:lastmod">
														<xsl:value-of select="sitemap:lastmod" />
													</xsl:when>
													<xsl:otherwise>—</xsl:otherwise>
												</xsl:choose>
											</td>
										</tr>
									</xsl:for-each>
								</tbody>
							</table>
						</xsl:when>
						<xsl:when test="count(/sitemap:urlset/sitemap:url) &gt; 0">
							<div class="meta">
								<strong>URLs:</strong>
								<span class="badge">
									<xsl:value-of select="count(/sitemap:urlset/sitemap:url)" />
								</span>
							</div>
							<table>
								<thead>
									<tr>
										<th scope="col">Page URL</th>
										<th scope="col">Last Modified</th>
									</tr>
								</thead>
								<tbody>
									<xsl:for-each select="/sitemap:urlset/sitemap:url">
										<tr>
											<td>
												<a class="loc">
													<xsl:attribute name="href"><xsl:value-of select="sitemap:loc" /></xsl:attribute>
													<xsl:value-of select="sitemap:loc" />
												</a>
											</td>
											<td>
												<xsl:choose>
													<xsl:when test="sitemap:lastmod">
														<xsl:value-of select="sitemap:lastmod" />
													</xsl:when>
													<xsl:otherwise>—</xsl:otherwise>
												</xsl:choose>
											</td>
										</tr>
									</xsl:for-each>
								</tbody>
							</table>
						</xsl:when>
						<xsl:otherwise>
							<p>No sitemap entries were found.</p>
						</xsl:otherwise>
					</xsl:choose>
				</main>
			</body>
		</html>
	</xsl:template>
</xsl:stylesheet>
		<?php
		exit;
	}

	/**
	 * Get stylesheet URL.
	 *
	 * @return string
	 */
	private function get_stylesheet_url() {
		return saman_seo_apply_filters( 'saman_seo_sitemap_stylesheet', home_url( '/sitemap-style.xsl' ) );
	}

	/**
	 * Escape content so it can safely live inside a CDATA block.
	 *
	 * @param string $content Raw content.
	 * @return string
	 */
	private function escape_cdata_content( $content ) {
		$content = wp_kses_post( $content );

		return str_replace( ']]>', ']]]]><![CDATA[>', $content );
	}

	/**
	 * Render RSS sitemap.
	 *
	 * @return void
	 */
	private function render_rss_sitemap() {
		if ( '1' !== get_option( 'SAMAN_SEO_sitemap_enable_rss', '0' ) ) {
			$this->bail_404();
			return;
		}

		$posts = get_posts(
			$this->apply_post_exclusions(
				array(
					'posts_per_page' => 50,
					'post_status'    => 'publish',
					'orderby'        => 'date',
					'order'          => 'DESC',
				),
				'post'
			)
		);

		if ( empty( $posts ) ) {
			$this->bail_404();
			return;
		}

		nocache_headers();
		header( 'Content-Type: application/rss+xml; charset=UTF-8' );

		echo '<?xml version="1.0" encoding="UTF-8"?>';
		?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
	<channel>
		<title><?php echo esc_html( get_bloginfo( 'name' ) ); ?></title>
		<link><?php echo esc_url( home_url( '/' ) ); ?></link>
		<description><?php echo esc_html( get_bloginfo( 'description' ) ); ?></description>
		<language><?php echo esc_attr( get_locale() ); ?></language>
		<?php foreach ( $posts as $post ) : ?>
		<item>
			<title><?php echo esc_html( get_the_title( $post ) ); ?></title>
			<link><?php echo esc_url( get_permalink( $post ) ); ?></link>
			<guid><?php echo esc_url( get_permalink( $post ) ); ?></guid>
			<pubDate><?php echo esc_html( get_post_time( 'r', true, $post ) ); ?></pubDate>
			<description><![CDATA[<?php echo $this->escape_cdata_content( get_the_excerpt( $post ) ); ?>]]></description>
			<content:encoded><![CDATA[<?php echo $this->escape_cdata_content( $post->post_content ); ?>]]></content:encoded>
		</item>
		<?php endforeach; ?>
	</channel>
</rss>
		<?php
		exit;
	}

	/**
	 * Render Google News sitemap.
	 *
	 * @return void
	 */
	private function render_google_news_sitemap() {
		if ( '1' !== get_option( 'SAMAN_SEO_sitemap_enable_google_news', '0' ) ) {
			$this->bail_404();
			return;
		}

		$post_types = get_option( 'SAMAN_SEO_sitemap_google_news_post_types', array() );
		$pub_name   = get_option( 'SAMAN_SEO_sitemap_google_news_name', get_bloginfo( 'name' ) );

		if ( empty( $post_types ) ) {
			$post_types = array( 'post' );
		}

		// Google News sitemaps accept up to 1,000 URLs per file. Allow filtering
		// for sites with heavier recent publishing volumes.
		// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Google News max URLs.
		$posts_per_page = saman_seo_apply_filters( 'saman_seo_news_sitemap_posts_per_page', 1000 );

		$posts = get_posts(
			$this->apply_post_exclusions(
				array(
					'post_type'      => $post_types,
					'posts_per_page' => absint( $posts_per_page ),
					'post_status'    => 'publish',
					'date_query'     => array(
						array(
							'after' => '2 days ago',
						),
					),
					'orderby'        => 'date',
					'order'          => 'DESC',
				)
			)
		);

		if ( empty( $posts ) ) {
			$this->bail_404();
			return;
		}

		nocache_headers();
		header( 'Content-Type: application/xml; charset=UTF-8' );

		echo '<?xml version="1.0" encoding="UTF-8"?>';
		?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">
		<?php foreach ( $posts as $post ) : ?>
	<url>
		<loc><?php echo esc_url( get_permalink( $post ) ); ?></loc>
		<news:news>
			<news:publication>
				<news:name><?php echo esc_html( $pub_name ); ?></news:name>
				<news:language><?php echo esc_attr( get_locale() ); ?></news:language>
			</news:publication>
			<news:publication_date><?php echo esc_html( get_post_time( DATE_W3C, true, $post ) ); ?></news:publication_date>
			<news:title><?php echo self::xml_escape( self::plain_text( get_the_title( $post ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML-escaped. ?></news:title>
		</news:news>
	</url>
	<?php endforeach; ?>
</urlset>
		<?php
		exit;
	}

	/**
	 * Render video sitemap.
	 *
	 * Generates a sitemap for posts containing YouTube/Vimeo videos.
	 *
	 * @return void
	 */
	private function render_video_sitemap() {
		// Get video schema service.
		$video_service = \Saman\SEO\Plugin::instance()->get( 'video_schema' );

		if ( ! $video_service ) {
			$this->bail_404();
			return;
		}

		// Get posts with videos.
		$posts_with_videos = $video_service->get_posts_with_videos( 1000, $this->apply_post_exclusions( array(), 'post' ) );

		if ( empty( $posts_with_videos ) ) {
			$this->bail_404();
			return;
		}

		nocache_headers();
		header( 'Content-Type: application/xml; charset=UTF-8' );

		echo '<?xml version="1.0" encoding="UTF-8"?>';
		?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">
		<?php
		foreach ( $posts_with_videos as $item ) :
			$post   = $item['post'];
			$videos = $item['videos'];
			foreach ( $videos as $video ) :
				$title       = self::plain_text( get_the_title( $post ) );
				$description = $this->get_video_description( $post->ID, $title );
				$thumbnail   = '';

				// YouTube/Vimeo URLs are HTML players, so only player_loc is
				// emitted; content_loc is reserved for the media file itself.
				if ( 'youtube' === $video['platform'] ) {
					$thumbnail  = $this->get_youtube_thumbnail_url( $video['id'] );
					$player_loc = 'https://www.youtube.com/embed/' . $video['id'];
				} elseif ( 'vimeo' === $video['platform'] ) {
					$player_loc = 'https://player.vimeo.com/video/' . $video['id'];
				} else {
					continue;
				}

				// thumbnail_loc is required: fall back to the featured image.
				if ( '' === $thumbnail ) {
					$thumbnail = (string) get_the_post_thumbnail_url( $post, 'full' );
				}

				if ( '' === $thumbnail || '' === $title ) {
					continue;
				}
				?>
	<url>
		<loc><?php echo esc_url( get_permalink( $post ) ); ?></loc>
		<video:video>
			<video:thumbnail_loc><?php echo esc_url( $thumbnail ); ?></video:thumbnail_loc>
			<video:title><?php echo self::xml_escape( $title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML-escaped. ?></video:title>
			<video:description><?php echo self::xml_escape( $description ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML-escaped. ?></video:description>
			<video:player_loc><?php echo esc_url( $player_loc ); ?></video:player_loc>
			<video:publication_date><?php echo esc_html( get_post_time( DATE_W3C, true, $post ) ); ?></video:publication_date>
		</video:video>
	</url>
				<?php
	endforeach;
endforeach;
		?>
</urlset>
		<?php
		$this->schedule_thumbnail_checks();
		exit;
	}

	/**
	 * Render additional pages sitemap.
	 *
	 * @return void
	 */
	private function render_additional_pages_sitemap() {
		$additional_pages = get_option( 'SAMAN_SEO_sitemap_additional_pages', array() );

		if ( empty( $additional_pages ) || ! is_array( $additional_pages ) ) {
			$this->bail_404();
			return;
		}

		$url_list = array();

		foreach ( $additional_pages as $page ) {
			if ( empty( $page['url'] ) ) {
				continue;
			}

			$url_list[] = array(
				'loc'      => esc_url_raw( $page['url'] ),
				'priority' => floatval( $page['priority'] ?? 0.5 ),
			);
		}

		if ( empty( $url_list ) ) {
			$this->bail_404();
			return;
		}

		$renderer = $this->get_renderer();

		if ( ! $renderer ) {
			$this->bail_404();
			return;
		}

		nocache_headers();

		$this->output_urlset( $url_list, $renderer );

		exit;
	}
}
