<?php
// Runs inside a real WordPress with Patreon and GitHub mocked. See README for the command.
require_once '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$fails = 0;
function check( $what, $ok ) {
	global $fails;
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'ok    ' : 'FAIL  ' ) . $what . "\n";
}

const A = '03ca69c3-ebea-4b9a-8fac-e4a837873254';
const B = '13ca69c3-ebea-4b9a-8fac-e4a837873254';
const C = '23ca69c3-ebea-4b9a-8fac-e4a837873254';
const D = '33ca69c3-ebea-4b9a-8fac-e4a837873254';

function member( $id, $name, $email, $status, $start, $tiers = array(), $events = array() ) {
	$ref = function ( $type ) {
		return function ( $x ) use ( $type ) { return array( 'type' => $type, 'id' => $x ); };
	};
	return array(
		'type' => 'member', 'id' => $id,
		'attributes' => array( 'full_name' => $name, 'email' => $email, 'patron_status' => $status, 'pledge_relationship_start' => $start ),
		'relationships' => array(
			'currently_entitled_tiers' => array( 'data' => array_map( $ref( 'tier' ), $tiers ) ),
			'pledge_history' => array( 'data' => array_map( $ref( 'pledge-event' ), $events ) ),
		),
	);
}
$included = array(
	array( 'type' => 'tier', 'id' => '101', 'attributes' => array( 'title' => 'Gold, "VIP"' ) ),
	array( 'type' => 'tier', 'id' => '102', 'attributes' => array( 'title' => 'Silver' ) ),
	// Deliberately listed newest first.
	array( 'type' => 'pledge-event', 'id' => 'e2', 'attributes' => array( 'type' => 'pledge_delete', 'date' => '2025-03-01T00:00:00+00:00', 'tier_title' => 'Silver' ) ),
	array( 'type' => 'pledge-event', 'id' => 'e1', 'attributes' => array( 'type' => 'pledge_start', 'date' => '2024-01-01T00:00:00+00:00', 'tier_title' => 'Silver' ) ),
);
$api    = array( 'token' => 'good', 'members' => array(), 'refreshes' => 0, 'down' => false );
$github = array( 'tag_name' => 'v9.9.9', 'html_url' => 'https://github.com/x', 'body' => 'Notes', 'assets' => array( array( 'name' => 'kevin-kos-patreon.zip', 'browser_download_url' => 'https://github.com/x.zip' ) ) );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$api, &$included, &$github ) {
	$reply = function ( $code, $body ) {
		return array( 'headers' => array(), 'body' => json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	if ( false !== strpos( $url, 'api.github.com' ) ) return $reply( 200, $github );
	if ( false === strpos( $url, 'patreon.com' ) ) return $reply( 200, array() );
	if ( $api['down'] ) return new WP_Error( 'http', 'timeout' );
	if ( false !== strpos( $url, '/oauth2/token' ) ) {
		$api['refreshes']++;
		return 'r1' === $args['body']['refresh_token'] ? $reply( 200, array( 'access_token' => 'good', 'refresh_token' => 'r2' ) ) : $reply( 400, array() );
	}
	if ( 'Bearer ' . $api['token'] !== $args['headers']['Authorization'] ) return $reply( 401, array() );
	parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $q );
	if ( preg_match( '#/v2/campaigns$#', parse_url( $url, PHP_URL_PATH ) ) ) return $reply( 200, array(
		'data'     => array( array( 'id' => '42', 'type' => 'campaign', 'relationships' => array( 'tiers' => array( 'data' => array( array( 'type' => 'tier', 'id' => '101' ), array( 'type' => 'tier', 'id' => '102' ) ) ) ) ) ),
		'included' => 'tiers' === ( $q['include'] ?? '' ) && 'title' === ( $q['fields']['tier'] ?? '' ) ? array_merge( $included, array( array( 'type' => 'tier', 'id' => '999', 'attributes' => array( 'title' => 'Other campaign' ) ) ) ) : array(),
	) );
	if ( preg_match( '#/v2/campaigns/42/members$#', parse_url( $url, PHP_URL_PATH ) ) ) {
		$page = (int) ( $q['page']['cursor'] ?? 0 );
		$all  = array_chunk( array_values( $api['members'] ), 2 );
		return $reply( 200, array( 'data' => $all[ $page ] ?? array(), 'included' => $included, 'meta' => array( 'pagination' => array( 'cursors' => array( 'next' => isset( $all[ $page + 1 ] ) ? (string) ( $page + 1 ) : null ), 'total' => count( $api['members'] ) ) ) ) );
	}
	if ( preg_match( '#/v2/webhooks(/\d+)?$#', parse_url( $url, PHP_URL_PATH ), $w ) ) {
		$sent = json_decode( $args['body'] ?? '', true )['data'] ?? null;
		$api['calls'][] = $args['method'];
		if ( $api['hook_error'] ?? 0 ) return $reply( $api['hook_error'], array( 'errors' => array( array( 'detail' => 'Nope <b>' ) ) ) );
		if ( 'POST' === $args['method'] ) {
			$api['posted'] = $sent;
			$api['hooks']['7'] = array( 'type' => 'webhook', 'id' => '7', 'attributes' => $sent['attributes'] + array( 'secret' => 'from-patreon', 'paused' => false, 'num_consecutive_times_failed' => 0, 'last_attempted_at' => null ) );
			return $reply( 201, array( 'data' => $api['hooks']['7'] ) );
		}
		if ( 'PATCH' === $args['method'] ) {
			$api['hooks'][ trim( $w[1], '/' ) ]['attributes']['paused'] = $sent['attributes']['paused'];
			return $reply( 200, array( 'data' => array() ) );
		}
		return $reply( 200, array( 'data' => array_values( $api['hooks'] ) ) );
	}
	$id = basename( parse_url( $url, PHP_URL_PATH ) );
	if ( ! isset( $api['members'][ $id ] ) ) return $reply( 404, array() );
	$m = $api['members'][ $id ];
	unset( $m['relationships']['pledge_history'] ); // Not offered on this endpoint.
	return $reply( 200, array( 'data' => $m, 'included' => $included ) );
}, 10, 3 );

function sync_all() {
	$cursor = ''; $sum = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 );
	do {
		$r = kkp_sync_page( $cursor );
		if ( is_wp_error( $r ) ) return $r;
		foreach ( $sum as $k => $v ) $sum[ $k ] += $r['counts'][ $k ];
		$cursor = (string) $r['next'];
	} while ( '' !== $cursor );
	return $sum;
}
function meta( $member_id, $key ) {
	$u = kkp_find_user( $member_id );
	return $u ? get_user_meta( $u->ID, $key, true ) : null;
}
function hook( $event, $member, $secret = 'shh', $signature = null ) {
	$body = json_encode( array( 'data' => $member ) );
	$req  = new WP_REST_Request( 'POST', '/kkp/v1/webhook' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_header( 'x-patreon-event', $event );
	$req->set_header( 'x-patreon-signature', $signature ?? hash_hmac( 'md5', $body, $secret ) );
	$req->set_body( $body );
	return rest_do_request( $req )->get_status();
}

wp_set_current_user( 0 );
check( 'sync without a token explains itself', is_wp_error( kkp_sync_page( '' ) ) );
check( 'webhook with no secret saved is refused', 401 === hook( 'members:create', member( A, 'x', 'x@x.test', null, null ), '' ) );

update_option( 'kkp_settings', kkp_sanitize_settings( array( 'access_token' => ' Bearer expired ', 'refresh_token' => 'r1', 'client_id' => 'c', 'client_secret' => 's', 'webhook_secret' => 'shh' ) ), false );
check( '"Bearer " prefix is stripped', 'expired' === kkp_settings()['access_token'] );
check( 'blank fields keep saved secrets', 'shh' === kkp_sanitize_settings( array( 'webhook_secret' => '' ) )['webhook_secret'] );

// An administrator whose email matches a patron.
$admin = wp_insert_user( array( 'user_login' => 'boss', 'user_pass' => 'x', 'user_email' => 'boss@x.test', 'role' => 'administrator', 'display_name' => 'Boss' ) );
$api['members'] = array(
	A => member( A, "Ana O'Neil \\ Smith", 'Ana@x.test', 'active_patron', '2024-05-01T00:00:00+00:00', array( '101', '102' ) ),
	B => member( B, 'Bob', 'bob@x.test', 'former_patron', null, array(), array( 'e2', 'e1' ) ),
	C => member( C, 'Hidden', null, 'active_patron', '2024-05-01T00:00:00+00:00', array( '101' ) ),
	D => member( D, 'Patreon Boss', 'boss@x.test', 'active_patron', '2024-05-01T00:00:00+00:00', array( '102' ) ),
);

/* Full sync */
$sum = sync_all();
check( 'expired token is refreshed once and saved', 1 === $api['refreshes'] && 'good' === kkp_settings()['access_token'] && 'r2' === kkp_settings()['refresh_token'] );
check( 'all pages synced: 2 created, 1 matched, 1 without email', array( 'created' => 2, 'updated' => 1, 'skipped' => 1, 'failed' => 0 ) === $sum );
check( 'name survives quotes and backslashes', "Ana O'Neil \\ Smith" === meta( A, '_kkp_name' ) );
check( 'all tier titles stored', array( 'Gold, "VIP"', 'Silver' ) === meta( A, '_kkp_tiers' ) );
check( 'active tier IDs are whole numbers', array( 101, 102 ) === meta( A, '_kkp_active_tiers' ) );
check( 'cancelled member: no active tiers, last tier still shown', array() === meta( B, '_kkp_active_tiers' ) && array( 'Silver' ) === meta( B, '_kkp_tiers' ) );
check( "sync stores this campaign's tier list only", array( 101 => 'Gold, "VIP"', 102 => 'Silver' ) === get_option( 'kkp_tiers' ) );
check( 'active pledge has no end date', '' === meta( A, '_kkp_end' ) );
check( 'end date, start date and last tier come from history', '2025-03-01T00:00:00+00:00' === meta( B, '_kkp_end' ) && '2024-01-01T00:00:00+00:00' === meta( B, '_kkp_start' ) && array( 'Silver' ) === meta( B, '_kkp_tiers' ) );
check( 'new accounts get the customer role', array( get_role( 'customer' ) ? 'customer' : 'subscriber' ) === kkp_find_user( A )->roles );
check( 'second sync creates nothing', 0 === sync_all()['created'] );

/* Usernames */
$u = kkp_find_user( A );
check( 'username is the email, and the public author slug does not reveal it', 'ana@x.test' === $u->user_login && false === strpos( $u->user_nicename, 'x-test' ) );
check( 'nickname and slug are the real name', "Ana O'Neil \\ Smith" === $u->nickname && 'ana-oneil-smith' === $u->user_nicename );
check( 'existing account keeps its own username, nickname and slug', array( 'boss', 'boss', 'boss' ) === array( get_userdata( $admin )->user_login, get_userdata( $admin )->nickname, get_userdata( $admin )->user_nicename ) && ! get_user_meta( $admin, '_kkp_created', true ) );
wp_update_user( array( 'ID' => $u->ID, 'nickname' => 'Annie' ) );
sync_all();
check( 'a nickname the customer chose is kept', 'Annie' === get_userdata( $u->ID )->nickname );
wp_set_password( 'pw', $u->ID );
check( 'customer can log in with it', wp_authenticate( 'ana@x.test', 'pw' ) instanceof WP_User );
$wpdb->update( $wpdb->users, array( 'user_login' => 'patreon_' . A, 'user_nicename' => 'patreon_' . A ), array( 'ID' => $u->ID ) );
update_user_meta( $u->ID, 'nickname', 'patreon_' . A );
delete_user_meta( $u->ID, '_kkp_created' );
clean_user_cache( $u->ID );
sync_all();
$u = get_userdata( $u->ID );
check( 'accounts from older versions are fixed by a sync', array( 'ana@x.test', "Ana O'Neil \\ Smith", 'ana-oneil-smith', '1' ) === array( $u->user_login, $u->nickname, $u->user_nicename, get_user_meta( $u->ID, '_kkp_created', true ) ) );
check( 'fixing names keeps the password', wp_authenticate( 'ana@x.test', 'pw' ) instanceof WP_User );
foreach ( array( '', 'Ана', str_repeat( 'Long ', 30 ) ) as $i => $n ) kkp_save_member( kkp_parse_member( member( "6{$i}ca69c3-ebea-4b9a-8fac-e4a837873254", $n, "n$i@x.test", 'active_patron', null ), array() ), true );
$n0 = kkp_find_user( '60ca69c3-ebea-4b9a-8fac-e4a837873254' ); $n1 = kkp_find_user( '61ca69c3-ebea-4b9a-8fac-e4a837873254' ); $n2 = kkp_find_user( '62ca69c3-ebea-4b9a-8fac-e4a837873254' );
check( 'blank, non-Latin and very long names work', $n0 && $n1 && $n2 && 'Member' === $n0->nickname && 'member' === $n0->user_nicename && 'Ана' === $n1->nickname && 'member-2' === $n1->user_nicename );
wp_insert_user( array( 'user_login' => 'taken@x.test', 'user_pass' => 'x', 'user_email' => 'someone@x.test' ) );
$long  = str_repeat( 'a', 58 ) . '@x.test';
$logins = array();
foreach ( array( 'plus+tag@x.test', 'taken@x.test', $long ) as $i => $email ) {
	$id = "5{$i}ca69c3-ebea-4b9a-8fac-e4a837873254";
	kkp_save_member( kkp_parse_member( member( $id, 'U', $email, 'active_patron', null ), array() ), true );
	$logins[] = kkp_find_user( $id )->user_login;
}
check( 'plus addresses work; taken or overlong ones keep the generated name', 'plus+tag@x.test' === $logins[0] && 0 === strpos( $logins[1], 'patreon_51' ) && 0 === strpos( $logins[2], 'patreon_52' ) );

/* Account takeover: a patron changes their Patreon email after being matched to an admin */
$api['members'][ D ]['attributes']['email'] = 'attacker@x.test';
sync_all();
$boss = get_userdata( $admin );
check( 'matched account keeps its login email, name and role', 'boss@x.test' === $boss->user_email && 'Boss' === $boss->display_name && in_array( 'administrator', $boss->roles, true ) );
check( 'Patreon email still recorded', 'attacker@x.test' === meta( D, '_kkp_email' ) );

/* Webhooks */
$new = '43ca69c3-ebea-4b9a-8fac-e4a837873254';
$api['members'][ $new ] = member( $new, 'New Person', 'new@x.test', 'active_patron', '2026-01-01T00:00:00+00:00', array( '102' ) );
check( 'forged signature is refused', 401 === hook( 'members:create', $api['members'][ $new ], 'shh', str_repeat( '0', 32 ) ) && ! kkp_find_user( $new ) );
check( 'missing signature is refused', 401 === hook( 'members:create', $api['members'][ $new ], 'shh', '' ) );
check( 'signed signup creates the customer', 200 === hook( 'members:create', $api['members'][ $new ] ) && 'New Person' === meta( $new, '_kkp_name' ) );
hook( 'members:pledge:create', $api['members'][ $new ] );
check( 'repeat events do not duplicate', 1 === count( get_users( array( 'meta_key' => '_kkp_id', 'meta_value' => $new ) ) ) );

check( 'webhook signup stores the active tier', array( 102 ) === meta( $new, '_kkp_active_tiers' ) );
$api['members'][ $new ]['relationships']['currently_entitled_tiers']['data'] = array( array( 'type' => 'tier', 'id' => '101' ) );
hook( 'members:pledge:update', $api['members'][ $new ] );
check( 'changing tier replaces the ID', array( 101 ) === meta( $new, '_kkp_active_tiers' ) );
$api['members'][ $new ]['relationships']['currently_entitled_tiers']['data'] = array( array( 'type' => 'tier', 'id' => '102' ) );
hook( 'members:pledge:update', $api['members'][ $new ] );

$old_payload = $api['members'][ $new ];
$api['members'][ $new ]['attributes']['patron_status'] = 'former_patron';
$api['members'][ $new ]['relationships']['currently_entitled_tiers']['data'] = array();
hook( 'members:pledge:delete', $old_payload );
$end = meta( $new, '_kkp_end' );
check( 'cancelling sets the end date and keeps the tier', abs( time() - strtotime( $end ) ) < 60 && array( 'Silver' ) === meta( $new, '_kkp_tiers' ) );
hook( 'members:update', $api['members'][ $new ] );
check( 'cancelling by webhook removes active tiers', array() === meta( $new, '_kkp_active_tiers' ) );
check( 'later update keeps the end date', $end === meta( $new, '_kkp_end' ) );
sync_all();
check( 'full sync without history keeps a known end date', $end === meta( $new, '_kkp_end' ) );

$api['members'][ $new ]['attributes']['patron_status'] = 'active_patron';
$api['members'][ $new ]['attributes']['pledge_relationship_start'] = gmdate( 'c', time() + 60 );
hook( 'members:pledge:create', $api['members'][ $new ] );
check( 'rejoining clears the end date', '' === meta( $new, '_kkp_end' ) );
hook( 'members:pledge:delete', $old_payload );
check( 'late cancel from before the rejoin is ignored', '' === meta( $new, '_kkp_end' ) );

$api['down'] = true;
check( 'Patreon outage asks for a retry', 503 === hook( 'members:update', $old_payload ) );
$api['down'] = false;
unset( $api['members'][ A ] );
check( 'unknown member on an update event changes nothing', 200 === hook( 'members:update', member( A, '', '', null, null ) ) && array( 101, 102 ) === meta( A, '_kkp_active_tiers' ) );
update_user_meta( kkp_find_user( A )->ID, '_kkp_end', '2026-01-01T00:00:00+00:00' ); // Already ended: tiers must still be emptied.
check( 'deleted member loses active tiers and keeps the last tier', 200 === hook( 'members:delete', member( A, '', '', null, null ) ) && array() === meta( A, '_kkp_active_tiers' ) && array( 'Gold, "VIP"', 'Silver' ) === meta( A, '_kkp_tiers' ) );
delete_user_meta( kkp_find_user( A )->ID, '_kkp_end' );
check( 'deleted member gets an end date', 200 === hook( 'members:delete', member( A, '', '', null, null ) ) && '' !== meta( A, '_kkp_end' ) );
check( 'other events and odd payloads are ignored', 200 === hook( 'posts:publish', array( 'type' => 'post', 'id' => '1' ) ) && 200 === hook( 'members:update', array( 'type' => 'member', 'id' => '../campaigns' ) ) );

/* Read-only for customers */
$ana = kkp_find_user( A );
wp_set_current_user( $ana->ID );
$req = new WP_REST_Request( 'POST', '/wp/v2/users/me' );
$req->set_body_params( array( 'meta' => array( '_kkp_tiers' => array( 'Hacked' ) ) ) );
rest_do_request( $req );
$_POST = array( '_kkp_tiers' => 'Hacked', 'email' => 'ana@x.test', 'nickname' => 'ana' );
edit_user( $ana->ID );
check( 'customer cannot change Patreon details', array( 'Gold, "VIP"', 'Silver' ) === meta( A, '_kkp_tiers' ) );
update_user_meta( $ana->ID, '_kkp_name', '<script>x</script>' );
ob_start(); kkp_render_details( $ana ); $html = ob_get_clean();
check( 'details are shown as escaped text, with no inputs', false !== strpos( $html, 'Gold, &quot;VIP&quot;, Silver' ) && false === strpos( $html, '<script' ) && false === strpos( $html, '<input' ) );

/* Webhook section */
wp_set_current_user( 0 ); // Patreon is never logged in; WordPress answers 403 instead of 401 if it is.
$mine = rest_url( 'kkp/v1/webhook' );
$api['hooks'] = array( '5' => array( 'type' => 'webhook', 'id' => '5', 'attributes' => array( 'uri' => 'https://other.test/<script>', 'triggers' => array( 'posts:publish' ), 'paused' => true, 'secret' => 'not-ours' ) ) );
$html = kkp_webhook_section();
check( 'other webhooks are listed, escaped, and ours is offered', false !== strpos( $html, 'other.test/&lt;script&gt;' ) && false !== strpos( $html, 'data-webhook="create"' ) && false === strpos( $html, 'data-webhook="resume"' ) );
check( "another site's secret is neither saved nor shown", 'shh' === kkp_settings()['webhook_secret'] && false === strpos( $html, 'not-ours' ) );
$html = kkp_webhook_section( 'create' );
check( 'create sends our URL, campaign and all six triggers', $mine === $api['posted']['attributes']['uri'] && KKP_TRIGGERS === $api['posted']['attributes']['triggers'] && '42' === $api['posted']['relationships']['campaign']['data']['id'] );
check( "Patreon's secret is saved, not shown, and tokens are kept", 'from-patreon' === kkp_settings()['webhook_secret'] && 'good' === kkp_settings()['access_token'] && false === strpos( $html, 'from-patreon' ) && false !== strpos( $html, 'Connected.' ) );
check( 'a webhook signed with that secret is accepted', 200 === hook( 'members:update', $api['members'][ B ], 'from-patreon' ) && 401 === hook( 'members:update', $api['members'][ B ], 'shh' ) );
$api['calls'] = array(); kkp_webhook_section( 'create' );
check( 'creating twice does not add a second webhook', array( 'GET' ) === $api['calls'] );
$api['hooks']['7']['attributes']['paused'] = true;
check( 'paused webhook offers to unpause', false !== strpos( kkp_webhook_section(), 'data-webhook="resume"' ) );
check( 'unpausing works and leaves other webhooks alone', false !== strpos( kkp_webhook_section( 'resume' ), 'Connected.' ) && false === $api['hooks']['7']['attributes']['paused'] && true === $api['hooks']['5']['attributes']['paused'] );
$api['hooks']['7']['attributes']['secret'] = 'rotated'; kkp_webhook_section();
check( 'a changed secret is picked up', 'rotated' === kkp_settings()['webhook_secret'] );
$api['hook_error'] = 403; $err = kkp_webhook_section( 'create' ); $api['hook_error'] = 0;
check( "Patreon's refusal is reported", is_wp_error( $err ) && false !== strpos( $err->get_error_message(), '403' ) );

/* Settings page */
ob_start(); kkp_settings_page(); $page = ob_get_clean();
$fields = true;
foreach ( array( 'access_token', 'refresh_token', 'client_id', 'client_secret' ) as $key ) $fields = $fields && 1 === substr_count( $page, "name=\"kkp_settings[$key]\"" );
check( 'settings page has every field once and prints no secret', $fields && false === strpos( $page, 'rotated' ) && false === strpos( $page, 'r2' ) );

/* Auto-update */
$file = 'kevin-kos-patreon/kevin-kos-patreon.php';
wp_clean_plugins_cache();
wp_update_plugins();
$offer = get_site_transient( 'update_plugins' )->response[ $file ] ?? null;
check( 'newer release is offered by WordPress', $offer && '9.9.9' === $offer->new_version && 'https://github.com/x.zip' === $offer->package );
check( 'this plugin auto-updates, others are left alone', true === apply_filters( 'auto_update_plugin', null, $offer ) && null === apply_filters( 'auto_update_plugin', null, (object) array( 'plugin' => 'other/other.php' ) ) );
$github['tag_name'] = 'v' . get_plugin_data( WP_PLUGIN_DIR . '/' . $file )['Version'];
delete_site_transient( 'update_plugins' );
wp_update_plugins();
check( 'same version is not offered', ! isset( get_site_transient( 'update_plugins' )->response[ $file ] ) );

kkp_uninstall();
check( 'uninstall removes stored secrets and the tier list', false === get_option( 'kkp_settings' ) && false === get_option( 'kkp_tiers' ) );
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
if ( $fails ) {
	throw new Exception( "$fails checks failed" );
}
