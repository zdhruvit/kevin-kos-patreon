<?php
/**
 * Plugin Name:       Kevin Kos Patreon Sync
 * Description:       Syncs Patreon members into WordPress customers, by button and by webhook.
 * Version:           1.0.4
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Update URI:        https://github.com/zdhruvit/kevin-kos-patreon
 */

defined( 'ABSPATH' ) || exit;

const KKP_REPO = 'zdhruvit/kevin-kos-patreon';
const KKP_SLUG = 'kevin-kos-patreon';

// User meta key => label. The leading underscore and the absence of any form or
// register_meta() call is what keeps these read-only: nothing but this file writes them.
const KKP_FIELDS = array(
	'_kkp_id'     => 'Patreon ID',
	'_kkp_name'   => 'Full name',
	'_kkp_email'  => 'Email',
	'_kkp_status' => 'Patron status',
	'_kkp_start'  => 'Pledge start date',
	'_kkp_end'    => 'Pledge end date',
	'_kkp_tiers'  => 'Tiers',
);

const KKP_SETTINGS = array(
	'access_token'   => 'Creator access token',
	'refresh_token'  => 'Creator refresh token',
	'client_id'      => 'Client ID',
	'client_secret'  => 'Client secret',
	'webhook_secret' => 'Webhook secret',
);

register_activation_hook( __FILE__, 'kkp_activate' );
function kkp_activate() {
	add_option( 'kkp_settings', array(), '', false ); // Secrets: don't autoload on every request.
}

register_uninstall_hook( __FILE__, 'kkp_uninstall' );
function kkp_uninstall() {
	delete_option( 'kkp_settings' );
	delete_option( 'kkp_campaign_id' );
	delete_option( 'kkp_tiers' );
}

function kkp_settings() {
	return array_merge( array_fill_keys( array_keys( KKP_SETTINGS ), '' ), (array) get_option( 'kkp_settings', array() ) );
}

// Serialises work across PHP processes; Patreon fires several webhooks at once for one new patron.
function kkp_lock( $name, $fn ) {
	global $wpdb;
	$key = md5( DB_NAME . $wpdb->prefix . $name );
	$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $key ) );
	try {
		return $fn();
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	}
}

/* ---------------------------------------------------------------- Patreon API */

function kkp_api( $path, $query, $method = 'GET', $payload = null, $may_refresh = true ) {
	$token = kkp_settings()['access_token'];
	if ( ! $token ) {
		return new WP_Error( 'kkp_no_token', 'Add your Patreon access token first.' );
	}

	$args = array(
		'method'     => $method,
		'timeout'    => 30,
		'user-agent' => 'Kevin Kos - Patreon Sync', // Patreon may answer 403 without one.
		'headers'    => array( 'Authorization' => 'Bearer ' . $token ),
	);
	if ( $payload ) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = wp_json_encode( array( 'data' => $payload ) );
	}
	$res = wp_remote_request( 'https://www.patreon.com/api/oauth2/v2/' . $path . '?' . http_build_query( $query, '', '&' ), $args );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$code = wp_remote_retrieve_response_code( $res );
	if ( 401 === $code && $may_refresh && kkp_refresh_token( $token ) ) {
		return kkp_api( $path, $query, $method, $payload, false );
	}
	if ( 401 === $code ) {
		return new WP_Error( 'kkp_auth', 'Patreon rejected the access token and it could not be renewed. Paste a new access token in Settings > Patreon Sync.', array( 'status' => 401 ) );
	}

	$body = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! in_array( $code, array( 200, 201 ), true ) || ! is_array( $body ) ) {
		$detail = is_array( $body ) ? ( $body['errors'][0]['detail'] ?? '' ) : '';
		return new WP_Error( 'kkp_http', trim( "Patreon returned HTTP $code. $detail" ), array( 'status' => $code ) );
	}
	return $body;
}

// Bypasses the object cache. Call inside kkp_lock( 'refresh' ) before rewriting the settings,
// so that one process can't overwrite tokens another has just renewed.
function kkp_fresh_settings() {
	wp_cache_delete( 'kkp_settings', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	return kkp_settings();
}

// Refresh tokens are single use, so only one process may spend it.
function kkp_refresh_token( $rejected_token ) {
	return kkp_lock( 'refresh', function () use ( $rejected_token ) {
		$s = kkp_fresh_settings();
		if ( $s['access_token'] !== $rejected_token ) {
			return true; // Another process already refreshed it.
		}
		if ( ! $s['refresh_token'] || ! $s['client_id'] || ! $s['client_secret'] ) {
			return false;
		}

		$res  = wp_remote_post(
			'https://www.patreon.com/api/oauth2/token',
			array(
				'timeout'    => 30,
				'user-agent' => 'Kevin Kos - Patreon Sync',
				'body'       => array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $s['refresh_token'],
					'client_id'     => $s['client_id'],
					'client_secret' => $s['client_secret'],
				),
			)
		);
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) || empty( $body['access_token'] ) ) {
			return false;
		}

		$s['access_token']  = $body['access_token'];
		$s['refresh_token'] = $body['refresh_token'] ?? $s['refresh_token'];
		update_option( 'kkp_settings', $s, false );
		return true;
	} );
}

/* ------------------------------------------------------------------ Member sync */

const KKP_MEMBER_QUERY = array(
	'include'        => 'currently_entitled_tiers',
	'fields[member]' => 'full_name,email,patron_status,pledge_relationship_start',
	'fields[tier]'   => 'title',
);

function kkp_included( $body ) {
	$map = array();
	foreach ( $body['included'] ?? array() as $item ) {
		$map[ $item['type'] . ':' . $item['id'] ] = $item['attributes'] ?? array();
	}
	return $map;
}

// Patreon has no "pledge end" attribute, so it comes from the last pledge_delete in the history.
function kkp_parse_member( $member, $included ) {
	$related = function ( $name ) use ( $member, $included ) {
		$rows = array();
		foreach ( $member['relationships'][ $name ]['data'] ?? array() as $ref ) {
			$rows[] = $included[ $ref['type'] . ':' . $ref['id'] ] ?? array();
		}
		return $rows;
	};

	$events = $related( 'pledge_history' );
	usort( $events, function ( $a, $b ) {
		return strtotime( $a['date'] ?? '' ) <=> strtotime( $b['date'] ?? '' );
	} );
	$start     = '';
	$end       = '';
	$last_tier = '';
	foreach ( $events as $event ) {
		$type = $event['type'] ?? '';
		if ( 'pledge_start' === $type ) {
			$start = $event['date'] ?? '';
			$end   = '';
		} elseif ( 'pledge_delete' === $type ) {
			$end = $event['date'] ?? '';
		}
		$last_tier = ( $event['tier_title'] ?? '' ) ?: $last_tier;
	}

	// Former patrons are entitled to nothing, so fall back to the tier they last pledged to.
	$tiers = array_values( array_filter( array_column( $related( 'currently_entitled_tiers' ), 'title' ) ) );
	$attr  = $member['attributes'] ?? array();
	return array(
		'id'     => $member['id'],
		'name'   => $attr['full_name'] ?? '',
		'email'  => $attr['email'] ?? '',
		'status' => $attr['patron_status'] ?? '',
		'start'  => ( $attr['pledge_relationship_start'] ?? '' ) ?: $start,
		'end'    => $end,
		'tiers'  => $tiers ?: array_filter( array( $last_tier ) ),
		// Current entitlements only, never the fallback above: other plugins grant access from this.
		'active' => array_map( 'intval', array_column( $member['relationships']['currently_entitled_tiers']['data'] ?? array(), 'id' ) ),
	);
}

function kkp_find_user( $member_id ) {
	return get_users( array( 'meta_key' => '_kkp_id', 'meta_value' => $member_id, 'number' => 1 ) )[0] ?? false;
}

// True for the patreon_<member id> placeholder that accounts are first inserted with.
function kkp_is_generated( $value ) {
	return 0 === strpos( $value, 'patreon_' ) && wp_is_uuid( substr( $value, 8 ) );
}

// Public in author URLs, so it is built from the name and never from the email.
function kkp_slug( $name ) {
	return trim( substr( sanitize_title( sanitize_user( $name, true ) ), 0, 45 ), '-' ) ?: 'member';
}

// Swaps the placeholder for the email. WordPress has no API for changing a username, and
// wp_insert_user() strips "+" from new ones, hence the direct query.
function kkp_email_as_username( $user ) {
	global $wpdb;
	$email = $user->user_email;
	// user_login holds 60 characters, and a name sanitize_user() alters could never log in.
	if ( ! kkp_is_generated( $user->user_login ) || ! $email || strlen( $email ) > 60 || sanitize_user( $email ) !== $email || username_exists( $email ) ) {
		return;
	}
	$wpdb->update( $wpdb->users, array( 'user_login' => $email ), array( 'ID' => $user->ID ) );
	clean_user_cache( $user );
}

// Versions before 1.0.3 left the placeholder in the nickname and author slug.
function kkp_fix_old_names( $user, $name ) {
	$fix = array();
	if ( kkp_is_generated( $user->nickname ) ) {
		$fix['nickname'] = $name;
	}
	if ( kkp_is_generated( $user->user_nicename ) ) {
		$fix['user_nicename'] = kkp_slug( $name );
		// The slug was the last sign that this plugin created the account, so keep a record.
		update_user_meta( $user->ID, '_kkp_created', 1 );
	}
	if ( 'Patreon member' === $user->display_name ) {
		$fix['display_name'] = $name;
	}
	if ( $fix ) {
		wp_update_user( wp_slash( array( 'ID' => $user->ID ) + $fix ) );
	}
}

/**
 * @param array $m          From kkp_parse_member().
 * @param bool  $full       True when $m came with pledge history, so an empty end date is meaningful.
 * @param bool  $ended_now  True when Patreon just told us the pledge was deleted.
 * @return string created|updated|skipped|failed
 */
function kkp_save_member( $m, $full, $ended_now = false ) {
	return kkp_lock( 'member' . $m['id'], function () use ( $m, $full, $ended_now ) {
		$email  = strtolower( sanitize_email( $m['email'] ) );
		$name   = sanitize_text_field( $m['name'] );
		$user   = kkp_find_user( $m['id'] ) ?: ( $email ? get_user_by( 'email', $email ) : false );
		$result = 'updated';

		if ( ! $user ) {
			if ( ! $email ) {
				return 'skipped'; // Patron hides their email: there is nothing to log in with.
			}
			$parts = explode( ' ', $name, 2 );
			$id    = wp_insert_user( wp_slash( array(
				'user_login'    => 'patreon_' . $m['id'],
				'user_pass'     => wp_generate_password( 24 ),
				'user_email'    => $email,
				'user_nicename' => kkp_slug( $name ),
				'nickname'      => $name ?: 'Member',
				'display_name'  => $name ?: 'Member',
				'first_name'    => $parts[0],
				'last_name'     => $parts[1] ?? '',
				'role'          => get_role( 'customer' ) ? 'customer' : 'subscriber',
			) ) );
			if ( is_wp_error( $id ) ) {
				return 'failed';
			}
			update_user_meta( $id, '_kkp_created', 1 );
			$user   = get_userdata( $id );
			$result = 'created';
		}

		kkp_fix_old_names( $user, $name ?: 'Member' );
		kkp_email_as_username( $user );

		// An existing account's login email, name and role are never touched: copying a Patreon
		// email over user_email would let a patron take over whichever account they matched.

		$old_end = get_user_meta( $user->ID, '_kkp_end', true );
		$end     = $m['end'];
		if ( ! $end && ( ! $full || 'former_patron' === $m['status'] ) ) {
			$end = $old_end;
		}
		if ( $end && $m['start'] && strtotime( $m['start'] ) > strtotime( $end ) ) {
			$end = ''; // They came back.
		}
		if ( $ended_now && ! $end ) {
			$end = gmdate( 'c' );
		}

		$meta = array(
			'_kkp_id'     => $m['id'],
			'_kkp_name'   => $name,
			'_kkp_email'  => $email,
			'_kkp_status' => sanitize_text_field( $m['status'] ),
			'_kkp_start'  => sanitize_text_field( $m['start'] ),
			'_kkp_end'    => sanitize_text_field( $end ),
			'_kkp_active_tiers' => $m['active'], // Written even when empty, which is what removes access.
		);
		if ( $m['tiers'] ) {
			$meta['_kkp_tiers'] = array_map( 'sanitize_text_field', $m['tiers'] );
		}
		foreach ( $meta as $key => $value ) {
			update_user_meta( $user->ID, $key, wp_slash( $value ) );
		}
		return $result;
	} );
}

function kkp_fetch_campaign_id() {
	$campaigns = kkp_api( 'campaigns', array( 'include' => 'tiers', 'fields[tier]' => 'title' ) );
	if ( is_wp_error( $campaigns ) ) {
		return $campaigns;
	}
	// ponytail: first campaign only; add a picker if this account ever owns several.
	$id = $campaigns['data'][0]['id'] ?? '';
	if ( ! $id ) {
		return new WP_Error( 'kkp_campaign', 'This Patreon token has no campaign.' );
	}
	update_option( 'kkp_campaign_id', $id, false );

	// Tier ID => title, read by the calculators plugin.
	$own   = array_column( $campaigns['data'][0]['relationships']['tiers']['data'] ?? array(), 'id' );
	$tiers = array();
	foreach ( $campaigns['included'] ?? array() as $item ) {
		if ( 'tier' === $item['type'] && ( ! $own || in_array( $item['id'], $own, true ) ) ) {
			$tiers[ (int) $item['id'] ] = sanitize_text_field( $item['attributes']['title'] ?? '' );
		}
	}
	update_option( 'kkp_tiers', $tiers, false );
	return $id;
}

// One page per request; the browser loops, so large campaigns can't hit a PHP timeout.
function kkp_sync_page( $cursor ) {
	$campaign_id = '' === $cursor ? kkp_fetch_campaign_id() : get_option( 'kkp_campaign_id' );
	if ( is_wp_error( $campaign_id ) ) {
		return $campaign_id;
	}

	$query = array(
		'include'              => 'currently_entitled_tiers,pledge_history',
		'fields[pledge-event]' => 'date,type,tier_title',
		'page[count]'          => 50,
	) + KKP_MEMBER_QUERY;
	if ( '' !== $cursor ) {
		$query['page[cursor]'] = $cursor;
	}
	$body = kkp_api( 'campaigns/' . rawurlencode( $campaign_id ) . '/members', $query );
	if ( is_wp_error( $body ) ) {
		return $body;
	}

	$counts   = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 );
	$included = kkp_included( $body );
	foreach ( $body['data'] ?? array() as $member ) {
		$counts[ kkp_save_member( kkp_parse_member( $member, $included ), true ) ]++;
	}
	return array(
		'next'   => $body['meta']['pagination']['cursors']['next'] ?? '',
		'total'  => $body['meta']['pagination']['total'] ?? 0,
		'counts' => $counts,
	);
}

/* ---------------------------------------------------------------------- Webhook */

add_action( 'rest_api_init', function () {
	register_rest_route( 'kkp/v1', '/webhook', array(
		'methods'             => 'POST',
		'callback'            => 'kkp_webhook',
		'permission_callback' => 'kkp_webhook_is_signed',
	) );
} );

function kkp_webhook_is_signed( WP_REST_Request $req ) {
	$secret = kkp_settings()['webhook_secret'];
	$given  = (string) $req->get_header( 'x-patreon-signature' );
	return $secret && hash_equals( hash_hmac( 'md5', $req->get_body(), $secret ), strtolower( $given ) );
}

// The payload only says which member changed. The member is then re-read from Patreon, so
// late, repeated or out-of-order deliveries can't write stale data.
function kkp_webhook( WP_REST_Request $req ) {
	$event  = (string) $req->get_header( 'x-patreon-event' );
	$delete = ':delete' === substr( $event, -7 );
	$data   = $req->get_json_params()['data'] ?? array();

	foreach ( isset( $data['id'] ) ? array( $data ) : $data as $item ) {
		$id = $item['id'] ?? '';
		if ( 'member' !== ( $item['type'] ?? '' ) || ! wp_is_uuid( $id ) ) {
			continue;
		}

		$body = kkp_api( 'members/' . $id, KKP_MEMBER_QUERY );
		if ( is_wp_error( $body ) ) {
			if ( 404 !== ( $body->get_error_data()['status'] ?? 0 ) ) {
				return new WP_Error( 'kkp_retry', 'Could not reach Patreon.', array( 'status' => 503 ) ); // Patreon retries.
			}
			$user = kkp_find_user( $id );
			if ( $delete && $user ) {
				update_user_meta( $user->ID, '_kkp_active_tiers', array() );
				if ( ! get_user_meta( $user->ID, '_kkp_end', true ) ) {
					update_user_meta( $user->ID, '_kkp_end', gmdate( 'c' ) );
				}
			}
			continue;
		}

		$member      = kkp_parse_member( $body['data'], kkp_included( $body ) );
		$their_start = $item['attributes']['pledge_relationship_start'] ?? '';
		$rejoined    = $their_start && strtotime( $member['start'] ) > strtotime( $their_start );
		if ( 'failed' === kkp_save_member( $member, false, $delete && ! $rejoined ) ) {
			return new WP_Error( 'kkp_retry', 'Could not save the member.', array( 'status' => 503 ) );
		}
	}
	return array( 'ok' => true );
}

/* ----------------------------------------------------------- Webhook management */

const KKP_TRIGGERS = array( 'members:create', 'members:update', 'members:delete', 'members:pledge:create', 'members:pledge:update', 'members:pledge:delete' );

/**
 * Lists the Patreon webhooks, after optionally creating or unpausing this site's one.
 *
 * @param string $do create|resume|'' Anything else just lists.
 * @return string|WP_Error HTML
 */
function kkp_webhook_section( $do = '' ) {
	$url  = rest_url( 'kkp/v1/webhook' );
	$list = kkp_api( 'webhooks', array( 'fields[webhook]' => 'uri,triggers,paused,num_consecutive_times_failed,last_attempted_at,secret' ) );
	if ( is_wp_error( $list ) ) {
		return $list;
	}
	$ours = null;
	foreach ( $list['data'] ?? array() as $hook ) {
		if ( ! $ours && 0 === strcasecmp( untrailingslashit( $hook['attributes']['uri'] ?? '' ), untrailingslashit( $url ) ) ) {
			$ours = $hook;
		}
	}

	if ( 'create' === $do && ! $ours ) {
		$campaign_id = get_option( 'kkp_campaign_id' ) ?: kkp_fetch_campaign_id();
		if ( is_wp_error( $campaign_id ) ) {
			return $campaign_id;
		}
		$made = kkp_api( 'webhooks', array(), 'POST', array(
			'type'          => 'webhook',
			'attributes'    => array( 'triggers' => KKP_TRIGGERS, 'uri' => $url ),
			'relationships' => array( 'campaign' => array( 'data' => array( 'type' => 'campaign', 'id' => (string) $campaign_id ) ) ),
		) );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		kkp_save_webhook_secret( $made['data']['attributes']['secret'] ?? '' );
		return kkp_webhook_section();
	}
	if ( 'resume' === $do && $ours ) {
		$resumed = kkp_api( 'webhooks/' . rawurlencode( $ours['id'] ), array(), 'PATCH', array(
			'id'         => $ours['id'],
			'type'       => 'webhook',
			'attributes' => array( 'paused' => false ),
		) );
		return is_wp_error( $resumed ) ? $resumed : kkp_webhook_section();
	}

	// Patreon chooses the secret. Re-reading it here also repairs a missing or outdated copy.
	if ( $ours ) {
		kkp_save_webhook_secret( $ours['attributes']['secret'] ?? '' );
	}

	if ( ! $ours ) {
		$html = '<p><strong>This site is not connected.</strong> New pledges and sign-ups only arrive when you click Sync.</p>'
			. '<p><button type="button" class="button button-primary" data-webhook="create">Create webhook</button></p>';
	} elseif ( ! empty( $ours['attributes']['paused'] ) ) {
		$html = '<p><strong>This site\'s webhook is paused.</strong> Patreon stopped sending updates after repeated failures. Unpausing also sends the ones it missed.</p>'
			. '<p><button type="button" class="button button-primary" data-webhook="resume">Unpause webhook</button></p>';
	} elseif ( ! kkp_settings()['webhook_secret'] ) {
		$html = '<p><strong>Patreon did not share this webhook\'s secret, so its updates are refused.</strong> Delete the webhook on Patreon, then create it again here.</p>';
	} else {
		$html = '<p><strong>Connected.</strong> New pledges and sign-ups arrive automatically.</p>';
	}

	if ( ! empty( $list['data'] ) ) {
		$html .= '<table class="widefat striped"><thead><tr><th scope="col">URL</th><th scope="col">Status</th><th scope="col">Last sent</th><th scope="col">Events</th></tr></thead><tbody>';
		foreach ( $list['data'] as $hook ) {
			$a      = $hook['attributes'] ?? array();
			$failed = (int) ( $a['num_consecutive_times_failed'] ?? 0 );
			$last   = strtotime( $a['last_attempted_at'] ?? '' );
			$html  .= sprintf(
				'<tr><td style="word-break:break-all">%s%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $a['uri'] ?? '' ),
				$ours && $ours['id'] === $hook['id'] ? ' <strong>(this site)</strong>' : '',
				( empty( $a['paused'] ) ? 'Active' : 'Paused' ) . ( $failed ? ", $failed failed in a row" : '' ),
				$last ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) ) : 'Never',
				esc_html( implode( ', ', (array) ( $a['triggers'] ?? array() ) ) )
			);
		}
		$html .= '</tbody></table>';
	}
	return $html . '<p class="description">Patreon only lists webhooks made with this access token\'s API client. Ones added on the Patreon website may be missing here.</p>';
}

function kkp_save_webhook_secret( $secret ) {
	if ( ! $secret || kkp_settings()['webhook_secret'] === $secret ) {
		return;
	}
	kkp_lock( 'refresh', function () use ( $secret ) {
		update_option( 'kkp_settings', array( 'webhook_secret' => $secret ) + kkp_fresh_settings(), false );
	} );
}

/* --------------------------------------------------------------- Customer details */

function kkp_render_details( $user = null ) {
	$user_id = $user instanceof WP_User ? $user->ID : get_current_user_id();
	if ( ! get_user_meta( $user_id, '_kkp_id', true ) ) {
		return;
	}
	echo '<h2>Patreon membership</h2><table class="form-table shop_table"><tbody>';
	foreach ( KKP_FIELDS as $key => $label ) {
		$value = get_user_meta( $user_id, $key, true );
		if ( is_array( $value ) ) {
			$value = implode( ', ', $value );
		} elseif ( $value && in_array( $key, array( '_kkp_start', '_kkp_end' ), true ) ) {
			$value = wp_date( get_option( 'date_format' ), strtotime( $value ) );
		} elseif ( '_kkp_status' === $key ) {
			$value = ucfirst( str_replace( '_', ' ', $value ) );
		}
		printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ?: '—' ) );
	}
	echo '</tbody></table>';
}
add_action( 'show_user_profile', 'kkp_render_details' );
add_action( 'edit_user_profile', 'kkp_render_details' );
add_action( 'woocommerce_after_edit_account_form', 'kkp_render_details' ); // My Account > Account details.

/* ---------------------------------------------------------------- Settings screen */

add_action( 'admin_init', function () {
	register_setting( 'kkp', 'kkp_settings', array( 'sanitize_callback' => 'kkp_sanitize_settings' ) );
} );

// Saved secrets are never printed back, so an empty box means "keep what's stored".
function kkp_sanitize_settings( $input ) {
	$out = kkp_settings();
	foreach ( array_keys( KKP_SETTINGS ) as $key ) {
		$value = is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
		$value = preg_replace( '/\s+/', '', preg_replace( '/^\s*Bearer\s+/i', '', $value ) );
		if ( '' !== $value ) {
			$out[ $key ] = $value;
		}
	}
	return $out;
}

add_action( 'admin_menu', function () {
	add_options_page( 'Patreon Sync', 'Patreon Sync', 'manage_options', 'kkp', 'kkp_settings_page' );
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=kkp' ) ) . '">Settings</a>' );
	return $links;
} );

add_action( 'wp_ajax_kkp_sync', function () {
	check_ajax_referer( 'kkp_sync' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	$result = kkp_sync_page( sanitize_text_field( wp_unslash( $_POST['cursor'] ?? '' ) ) );
	is_wp_error( $result ) ? wp_send_json_error( $result->get_error_message() ) : wp_send_json_success( $result );
} );

add_action( 'wp_ajax_kkp_webhook', function () {
	check_ajax_referer( 'kkp_sync' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	$result = kkp_webhook_section( sanitize_key( $_POST['do'] ?? '' ) );
	is_wp_error( $result ) ? wp_send_json_error( $result->get_error_message() ) : wp_send_json_success( $result );
} );

function kkp_settings_page() {
	$s      = kkp_settings();
	$renews = $s['refresh_token'] && $s['client_id'] && $s['client_secret'];
	$field  = function ( $key, $help = '' ) use ( $s ) {
		printf(
			'<tr><th scope="row"><label for="kkp-%1$s">%2$s</label></th><td><input type="password" class="regular-text" autocomplete="new-password" id="kkp-%1$s" name="kkp_settings[%1$s]" placeholder="%3$s">%4$s</td></tr>',
			esc_attr( $key ),
			esc_html( KKP_SETTINGS[ $key ] ),
			$s[ $key ] ? 'Saved. Leave blank to keep it' : '',
			$help ? '<p class="description">' . wp_kses_post( $help ) . '</p>' : ''
		);
	};
	$clients = '<a href="https://www.patreon.com/portal/registration/register-clients" target="_blank" rel="noopener">Patreon &rsaquo; Clients &amp; API Keys</a>';
	?>
	<div class="wrap">
		<h1>Patreon Sync</h1>

		<h2>Sync members</h2>
		<p>Fetches every Patreon member and creates or updates their customer account. No emails are sent.</p>
		<p><button type="button" class="button button-primary" id="kkp-sync" <?php disabled( ! $s['access_token'] ); ?>>Sync all members</button></p>
		<p id="kkp-status" role="status"><?php echo $s['access_token'] ? '' : 'Save your access token below to turn this on.'; ?></p>

		<?php if ( $s['access_token'] ) : ?>
			<h2>Webhook</h2>
			<div id="kkp-webhook" aria-live="polite"><p>Checking Patreon…</p></div>
		<?php endif; ?>

		<h2>Patreon connection</h2>
		<form method="post" action="options.php">
			<?php settings_fields( 'kkp' ); ?>
			<table class="form-table">
				<?php
				$field( 'access_token', "All you need to sync. Copy it from $clients." );
				?>
			</table>
			<details>
				<summary><strong>Renew the access token automatically</strong> (optional, <?php echo $renews ? 'on' : 'off'; ?>)</summary>
				<p>Patreon access tokens expire. Fill in all three and the plugin renews the token itself; otherwise paste a new one above when syncing stops. They are on the same <?php echo wp_kses_post( $clients ); ?> page.</p>
				<table class="form-table">
					<?php array_map( $field, array( 'refresh_token', 'client_id', 'client_secret' ) ); ?>
				</table>
			</details>
			<?php submit_button( 'Save connection' ); ?>
		</form>
	</div>
	<script>
	( () => {
		const button = document.getElementById( 'kkp-sync' ), status = document.getElementById( 'kkp-status' );
		const nonce = <?php echo wp_json_encode( wp_create_nonce( 'kkp_sync' ) ); ?>;
		const zero = () => ( { created: 0, updated: 0, skipped: 0, failed: 0 } );
		let cursor = '', sum = zero(); // Kept after an error, so the next click resumes.
		button.addEventListener( 'click', async () => {
			button.disabled = true;
			status.textContent = 'Syncing…';
			try {
				do {
					const res = await fetch( ajaxurl, { method: 'POST', body: new URLSearchParams( { action: 'kkp_sync', _ajax_nonce: nonce, cursor } ) } );
					const json = await res.json().catch( () => null );
					if ( ! json || ! json.success ) throw new Error( json && typeof json.data === 'string' ? json.data : 'The server returned HTTP ' + res.status + '.' );
					for ( const k in sum ) sum[ k ] += json.data.counts[ k ];
					cursor = json.data.next || '';
					const done = Object.values( sum ).reduce( ( a, b ) => a + b );
					status.textContent = 'Syncing… ' + done + ( json.data.total ? ' of ' + json.data.total : '' );
				} while ( cursor );
				status.textContent = `Done. ${ sum.created } created, ${ sum.updated } updated`
					+ ( sum.skipped ? `, ${ sum.skipped } skipped because Patreon shared no email` : '' )
					+ ( sum.failed ? `, ${ sum.failed } could not be saved` : '' ) + '.';
				sum = zero();
			} catch ( e ) {
				status.textContent = 'Sync stopped: ' + e.message + ' Click the button to carry on.';
			}
			button.disabled = false;
		} );

		const box = document.getElementById( 'kkp-webhook' );
		const webhook = async ( action ) => {
			try {
				const res = await fetch( ajaxurl, { method: 'POST', body: new URLSearchParams( { action: 'kkp_webhook', _ajax_nonce: nonce, do: action } ) } );
				const json = await res.json().catch( () => null );
				if ( ! json || ! json.success ) throw new Error( json && typeof json.data === 'string' ? json.data : 'The server returned HTTP ' + res.status + '.' );
				box.innerHTML = json.data; // Escaped in kkp_webhook_section().
			} catch ( e ) {
				box.innerHTML = '<p></p><p><button type="button" class="button" data-webhook="">Check again</button></p>';
				box.firstChild.textContent = 'Webhook problem: ' + e.message;
			}
		};
		if ( box ) {
			box.addEventListener( 'click', ( e ) => {
				const b = e.target.closest( '[data-webhook]' );
				if ( ! b ) return;
				b.disabled = true;
				b.textContent = 'Working…';
				webhook( b.dataset.webhook );
			} );
			webhook( '' );
		}
	} )();
	</script>
	<?php
}

/* ------------------------------------------------------------------- Auto-update */

function kkp_latest_release() {
	$res = wp_remote_get( 'https://api.github.com/repos/' . KKP_REPO . '/releases/latest', array( 'timeout' => 10 ) );
	$rel = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
		return null;
	}
	foreach ( $rel['assets'] ?? array() as $asset ) {
		if ( KKP_SLUG . '.zip' === $asset['name'] ) {
			return array(
				'name'          => 'Kevin Kos Patreon Sync',
				'slug'          => KKP_SLUG,
				'version'       => ltrim( $rel['tag_name'], 'v' ),
				'url'           => $rel['html_url'],
				'package'       => $asset['browser_download_url'],
				'download_link' => $asset['browser_download_url'],
				'sections'      => array( 'changelog' => wpautop( esc_html( $rel['body'] ?? '' ) ) ),
			);
		}
	}
	return null;
}

// WordPress calls this for plugins whose Update URI is on github.com, on its normal update schedule.
add_filter( 'update_plugins_github.com', function ( $update, $data, $file ) {
	return plugin_basename( __FILE__ ) === $file ? ( kkp_latest_release() ?: $update ) : $update;
}, 10, 3 );

add_filter( 'auto_update_plugin', function ( $update, $item ) {
	return plugin_basename( __FILE__ ) === ( $item->plugin ?? '' ) ? true : $update;
}, 10, 2 );

// Fills the "View details" popup, which otherwise looks the plugin up on wordpress.org.
add_filter( 'plugins_api', function ( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || KKP_SLUG !== ( $args->slug ?? '' ) ) {
		return $result;
	}
	$release = kkp_latest_release();
	return $release ? (object) $release : $result;
}, 10, 3 );
