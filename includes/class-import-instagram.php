<?php
/**
 * Instagram Graph API importer.
 *
 * @package Post_Link_Drop
 */

namespace Post_Link_Drop;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Import Instagram class.
 */
class Import_Instagram {

	/**
	 * Instagram Graph API base URL.
	 */
	const API_BASE = 'https://graph.instagram.com';

	/**
	 * Instagram Graph API version.
	 */
	const API_VERSION = 'v26.0';

	/**
	 * API fields to request.
	 */
	const MEDIA_FIELDS = 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,children{media_type,media_url,thumbnail_url}';

	/**
	 * Test the Instagram connection.
	 *
	 * @return array|\WP_Error User data or error.
	 */
	public function test_connection() {
		$access_token = get_option( 'post_link_drop_access_token', '' );
		$user_id      = get_option( 'post_link_drop_ig_user_id', '' );

		if ( empty( $access_token ) || empty( $user_id ) ) {
			return new \WP_Error( 'missing_credentials', __( 'Access token and Instagram User ID are required.', 'post-link-drop' ) );
		}

		$url = add_query_arg(
			array(
				'fields'       => 'id,username',
				'access_token' => $access_token,
			),
			self::API_BASE . '/' . self::API_VERSION . '/' . $user_id
		);

		return $this->api_get( $url, 30 );
	}

	/**
	 * Fetch recent media from Instagram.
	 *
	 * @param int    $limit Maximum number of items to fetch.
	 * @param string $after Pagination cursor.
	 * @return array|\WP_Error Media data or error.
	 */
	public function fetch_media( $limit = 24, $after = '' ) {
		$access_token = get_option( 'post_link_drop_access_token', '' );
		$user_id      = get_option( 'post_link_drop_ig_user_id', '' );

		if ( empty( $access_token ) || empty( $user_id ) ) {
			return new \WP_Error( 'missing_credentials', __( 'Access token and Instagram User ID are required.', 'post-link-drop' ) );
		}

		$args = array(
			'fields'       => self::MEDIA_FIELDS,
			'access_token' => $access_token,
			'limit'        => min( $limit, 100 ), // API max is 100.
		);

		if ( ! empty( $after ) ) {
			$args['after'] = $after;
		}

		$url = add_query_arg( $args, self::API_BASE . '/' . self::API_VERSION . '/' . $user_id . '/media' );

		return $this->api_get( $url, 60 );
	}

	/**
	 * Refresh the long-lived access token and store the new token.
	 *
	 * The token must be at least 24 hours old and not yet expired.
	 *
	 * @since TBD
	 *
	 * @return array|\WP_Error Refresh response or error.
	 */
	public function refresh_access_token() {
		$access_token = get_option( 'post_link_drop_access_token', '' );

		if ( empty( $access_token ) ) {
			return new \WP_Error( 'missing_credentials', __( 'No access token to refresh.', 'post-link-drop' ) );
		}

		$url = add_query_arg(
			array(
				'grant_type'   => 'ig_refresh_token',
				'access_token' => $access_token,
			),
			self::API_BASE . '/refresh_access_token'
		);

		$data = $this->api_get( $url, 30 );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( empty( $data['access_token'] ) ) {
			return new \WP_Error( 'api_error', __( 'Token refresh response did not include an access token.', 'post-link-drop' ) );
		}

		// Updating the token resets the stored expiry (see Jobs::on_token_change()), so set it after.
		update_option( 'post_link_drop_access_token', sanitize_text_field( $data['access_token'] ) );

		if ( ! empty( $data['expires_in'] ) ) {
			update_option( 'post_link_drop_token_expires', time() + absint( $data['expires_in'] ) );
		}

		return $data;
	}

	/**
	 * Make a GET request to the Instagram API.
	 *
	 * @since TBD
	 *
	 * @param string $url     Request URL, including the access token.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array|\WP_Error Decoded response data or error.
	 */
	private function api_get( $url, $timeout = 30 ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => $timeout,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'http_error',
				/* translators: %s: HTTP transport error message. */
				sprintf( __( 'Could not reach Instagram: %s', 'post-link-drop' ), $response->get_error_message() )
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$data        = json_decode( $body, true );

		if ( 200 !== $status_code || ! is_array( $data ) ) {
			return $this->build_api_error( $status_code, $body, $data );
		}

		return $data;
	}

	/**
	 * Build a detailed error from a failed Instagram API response.
	 *
	 * @since TBD
	 *
	 * @param int    $status_code HTTP status code.
	 * @param string $body        Raw response body.
	 * @param mixed  $data        Decoded response body.
	 * @return \WP_Error Error with the API's code, subcode, and trace ID in the message.
	 */
	private function build_api_error( $status_code, $body, $data ) {
		$error = ( is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ) ? $data['error'] : array();

		if ( empty( $error ) ) {
			$snippet = wp_strip_all_tags( (string) $body );
			if ( strlen( $snippet ) > 300 ) {
				$snippet = substr( $snippet, 0, 300 ) . '…';
			}

			return new \WP_Error(
				'api_error',
				/* translators: 1: HTTP status code, 2: response body excerpt. */
				sprintf( __( 'Unexpected response from Instagram (HTTP %1$d): %2$s', 'post-link-drop' ), $status_code, '' !== $snippet ? $snippet : __( '(empty body)', 'post-link-drop' ) ),
				array( 'status' => $status_code )
			);
		}

		$code    = isset( $error['code'] ) ? (int) $error['code'] : 0;
		$subcode = isset( $error['error_subcode'] ) ? (int) $error['error_subcode'] : 0;

		$details = array( 'HTTP ' . $status_code );
		if ( ! empty( $error['type'] ) ) {
			$details[] = $error['type'];
		}
		if ( $code ) {
			$details[] = 'code ' . $code;
		}
		if ( $subcode ) {
			$details[] = 'subcode ' . $subcode;
		}
		if ( ! empty( $error['fbtrace_id'] ) ) {
			$details[] = 'fbtrace_id ' . $error['fbtrace_id'];
		}

		$message = sprintf(
			'%s (%s)',
			$error['message'] ?? __( 'Unknown API error.', 'post-link-drop' ),
			implode( ', ', $details )
		);

		if ( ! empty( $error['error_user_msg'] ) ) {
			$message .= ' ' . $error['error_user_msg'];
		}

		// Code 190 is an invalid, expired, or revoked token.
		if ( 190 === $code && false !== stripos( $message, 'Cannot parse access token' ) ) {
			$message .= ' ' . __( 'The saved token is not a valid Instagram token. Instagram Login tokens start with "IG". Check that your browser did not autofill the field, that the full token was copied, and that it is not a Facebook token (starts with "EAA").', 'post-link-drop' );
		} elseif ( 190 === $code ) {
			$message .= ' ' . __( 'Reconnect needed: confirm your Instagram account still has an accepted Instagram Tester role (if the app is in Development mode) and has not removed the app under Apps and websites, then generate a new token.', 'post-link-drop' );
		}

		return new \WP_Error(
			'api_error',
			$message,
			array(
				'status'  => $status_code,
				'code'    => $code,
				'subcode' => $subcode,
			)
		);
	}

	/**
	 * Run the import process.
	 *
	 * @return array|\WP_Error Import results or error.
	 */
	public function run_import() {
		$limit = absint( get_option( 'post_link_drop_import_limit', 24 ) );

		// Fetch media from Instagram.
		$media_data = $this->fetch_media( $limit );

		if ( is_wp_error( $media_data ) ) {
			update_option( 'post_link_drop_last_error', $media_data->get_error_message() );
			return $media_data;
		}

		if ( empty( $media_data['data'] ) ) {
			update_option( 'post_link_drop_last_import', time() );
			return array(
				'imported' => 0,
				'updated'  => 0,
				'skipped'  => 0,
			);
		}

		$results = array(
			'imported' => 0,
			'updated'  => 0,
			'skipped'  => 0,
			'errors'   => array(),
		);

		foreach ( $media_data['data'] as $media ) {
			$result = $this->process_media_item( $media );

			if ( is_wp_error( $result ) ) {
				$results['errors'][] = $result->get_error_message();
				continue;
			}

			switch ( $result ) {
				case 'imported':
					$results['imported']++;
					break;
				case 'updated':
					$results['updated']++;
					break;
				case 'skipped':
					$results['skipped']++;
					break;
			}
		}

		// Update last import time.
		update_option( 'post_link_drop_last_import', time() );

		// Clear error if successful.
		if ( empty( $results['errors'] ) ) {
			delete_option( 'post_link_drop_last_error' );
		}

		// Clear grid cache.
		Plugin::clear_grid_cache();

		return $results;
	}

	/**
	 * Process a single media item.
	 *
	 * @param array $media Instagram media data.
	 * @return string|\WP_Error Result status or error.
	 */
	private function process_media_item( $media ) {
		$media_id = $media['id'] ?? '';

		if ( empty( $media_id ) ) {
			return new \WP_Error( 'missing_id', __( 'Media item missing ID.', 'post-link-drop' ) );
		}

		// Check if already imported.
		$existing_post_id = CPT_Post_Link_Drop_Item::get_by_ig_media_id( $media_id );

		if ( $existing_post_id ) {
			// Update existing item.
			$updated = $this->update_existing_item( $existing_post_id, $media );
			return $updated ? 'updated' : 'skipped';
		}

		// Create new grid item.
		$post_id = CPT_Post_Link_Drop_Item::create_from_instagram( $media );

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		// Generate alt text.
		$alt_text = post_link_drop()->alt_text->generate(
			$media['caption'] ?? '',
			$media['timestamp'] ?? ''
		);
		update_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'alt_text', $alt_text );

		// Sideload media.
		$attachment_id = post_link_drop()->media->sideload_for_grid_item( $post_id, $media, $alt_text );

		if ( is_wp_error( $attachment_id ) ) {
			// Log error but don't fail the import.
			update_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'sideload_error', $attachment_id->get_error_message() );
		}

		// Store carousel count if applicable.
		if ( 'CAROUSEL_ALBUM' === ( $media['media_type'] ?? '' ) && ! empty( $media['children']['data'] ) ) {
			update_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'carousel_count', count( $media['children']['data'] ) );
		}

		return 'imported';
	}

	/**
	 * Update an existing grid item.
	 *
	 * @param int   $post_id Existing post ID.
	 * @param array $media   Instagram media data.
	 * @return bool True if updated.
	 */
	private function update_existing_item( $post_id, $media ) {
		$updated = false;

		// Update caption if changed.
		$current_caption = get_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'caption_raw', true );
		$new_caption     = $media['caption'] ?? '';

		if ( $current_caption !== $new_caption ) {
			update_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'caption_raw', $new_caption );
			$updated = true;
		}

		// Update permalink if changed.
		$current_permalink = get_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'ig_permalink', true );
		$new_permalink     = $media['permalink'] ?? '';

		if ( $current_permalink !== $new_permalink && ! empty( $new_permalink ) ) {
			update_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'ig_permalink', $new_permalink );
			$updated = true;
		}

		// Update timestamp if changed.
		$current_timestamp = get_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'ig_timestamp', true );
		$new_timestamp     = $media['timestamp'] ?? '';

		if ( $current_timestamp !== $new_timestamp && ! empty( $new_timestamp ) ) {
			update_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'ig_timestamp', $new_timestamp );
			$updated = true;
		}

		// Check if attachment is missing and re-sideload.
		if ( ! post_link_drop()->media->attachment_exists( $post_id ) ) {
			$alt_text      = get_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'alt_text', true );
			$attachment_id = post_link_drop()->media->sideload_for_grid_item( $post_id, $media, $alt_text );

			if ( ! is_wp_error( $attachment_id ) ) {
				$updated = true;
			}
		}

		// Update last synced timestamp.
		if ( $updated ) {
			update_post_meta( $post_id, CPT_Post_Link_Drop_Item::META_PREFIX . 'last_synced', time() );
		}

		return $updated;
	}

	/**
	 * Get the next page cursor from API response.
	 *
	 * @param array $response API response.
	 * @return string|null Cursor or null.
	 */
	public function get_next_cursor( $response ) {
		return $response['paging']['cursors']['after'] ?? null;
	}

	/**
	 * Check if there are more pages.
	 *
	 * @param array $response API response.
	 * @return bool True if more pages exist.
	 */
	public function has_next_page( $response ) {
		return ! empty( $response['paging']['next'] );
	}
}
