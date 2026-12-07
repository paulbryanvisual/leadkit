<?php
/**
 * check-send-list.php — "Opened and Clicked" on a campaign's send list.
 *
 * A donor arriving through their personal email link (donor key) on a
 * campaign the Campaigns board knows: their send-list row goes from Sent or
 * Drafted to Opened and Clicked; only Email Draft is written; every other
 * status stays; a repeat visit writes nothing; an unknown campaign is noted
 * and nothing written; the tracking code matches whatever its case; a row
 * connected to someone else is never touched; with no Campaigns board set,
 * nothing changes; monday.com down means it is tried on the next write.
 *
 *   php scripts/check-send-list.php
 *
 * Exits non-zero on any failure.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require __DIR__ . '/wp-stubs.php';

const VB     = '18435450271'; // DEMO – Visitors
const VS     = '18435475074'; // DEMO – Visits
const PB     = '18435400063'; // DEMO – People
const WORKER = 'https://v.3sgf.org';
const SECRET = 'test-secret';

/** A fake Visits Worker: rows in memory, every call recorded. */
class LkWorker {
	public static $rows  = array(); // visitor => { story, hash, pending, dk }
	public static $calls = array();
	public static $down  = array(); // Paths that answer 500.
	/** @var callable|null Runs during POST /donor: another request arriving meanwhile. */
	public static $onDonor = null;
	public static function put( $visitor, $story, $dk = null, $pending = 1 ) {
		self::$rows[ $visitor ] = array( 'story' => $story, 'hash' => md5( json_encode( array( $story, $dk ) ) ), 'pending' => $pending, 'dk' => $dk );
	}
	public static function answer( $url, $args ) {
		$path          = substr( $url, strlen( WORKER ) );
		$body          = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		self::$calls[] = $args['method'] . ' ' . $path;
		if ( ( $args['headers']['Authorization'] ?? '' ) !== 'Bearer ' . SECRET ) {
			return array( 'code' => 401, 'body' => '{"ok":false}' );
		}
		if ( in_array( strtok( $path, '?' ), self::$down, true ) ) {
			return array( 'code' => 500, 'body' => '{"ok":false}' );
		}
		$out = array( 'ok' => true );
		if ( 0 === strpos( $path, '/warm' ) ) {
			parse_str( (string) parse_url( $path, PHP_URL_QUERY ), $q );
			$out = array( 'browsers' => array() );
			foreach ( self::$rows as $v => $r ) {
				if ( $r['pending'] && $r['story'] && count( $out['browsers'] ) < (int) $q['limit'] && ( empty( $q['visitor'] ) || $q['visitor'] === $v ) ) {
					$out['browsers'][] = array( 'visitor' => $v, 'hash' => $r['hash'], 'story' => $r['story'] ) + ( $r['dk'] ? array( 'dk' => $r['dk'] ) : array() );
				}
			}
		} elseif ( '/donor' === $path ) {
			if ( self::$onDonor ) {
				( self::$onDonor )();
			}
			list( $prefix, $id ) = explode( '-', $body['dk'] );
			$r = self::$rows[ $body['visitor'] ] ?? array( 'story' => null, 'dk' => null );
			self::put( $body['visitor'], $r['story'], array( 'prefix' => $prefix, 'id' => $id, 'key' => $body['dk'], 'first_click_at' => $r['dk']['first_click_at'] ?? gmdate( 'c' ) ) );
		} elseif ( '/sent' === $path ) {
			foreach ( $body['sent'] as $s ) {
				if ( isset( self::$rows[ $s['visitor'] ] ) && self::$rows[ $s['visitor'] ]['hash'] === $s['hash'] ) {
					self::$rows[ $s['visitor'] ]['pending'] = 0;
				}
			}
		}
		return array( 'code' => 200, 'body' => json_encode( $out ) );
	}
}
function wp_remote_request( $url, $args ) {
	if ( 0 !== strpos( $url, WORKER . '/' ) ) {
		throw new Exception( 'unexpected request: ' . $url );
	}
	return LkWorker::answer( $url, $args );
}

function lk_setup() {
	lk_reset();
	LkWorker::$rows  = array();
	LkWorker::$calls = array();
	LkWorker::$down  = array();
	LkWorker::$onDonor = null;
	LkMonday::board(
		VB,
		array(
			'name'                    => array( 'Name', 'name' ),
			'text_mm849mr5'           => array( 'visitorid', 'text' ),
			'date_mm84kpqp'           => array( 'First seen', 'date' ),
			'date_mm84w8jj'           => array( 'Last seen', 'date' ),
			'numeric_mm84mt3y'        => array( 'Visits', 'numbers' ),
			'text_mm8447yq'           => array( 'First source', 'text' ),
			'text_mm84pej6'           => array( 'Latest source', 'text' ),
			'numeric_mm84e0t6'        => array( 'Donate clicks', 'numbers' ),
			'long_text_mm84qwht'      => array( 'Journey log', 'long_text' ),
			'text_mm84778t'           => array( 'First referrer', 'text' ),
			'text_mm84yh3a'           => array( 'Latest referrer', 'text' ),
			'link_mm84cbre'           => array( 'Open person', 'link' ),
			'board_relation_mm84ysfv' => array( 'Person', 'board_relation' ),
		)
	);
	LkMonday::board(
		VS,
		array(
			'name'                    => array( 'Name', 'name' ),
			'text_mm84n0qv'           => array( 'visitid', 'text' ),
			'board_relation_mm8460nd' => array( 'Visitor', 'board_relation' ),
			'text_mm84dxxx'           => array( 'visitorid', 'text' ),
			'date_mm84c9a8'           => array( 'Started', 'date' ),
			'text_mm84sz4m'           => array( 'Referrer', 'text' ),
			'text_mm84r9fm'           => array( 'Source', 'text' ),
			'text_mm84vvee'           => array( 'Landing page', 'text' ),
			'numeric_mm84xnm1'        => array( 'Pages', 'numbers' ),
			'numeric_mm84302z'        => array( 'Seconds on site', 'numbers' ),
			'numeric_mm84t2yq'        => array( 'Donate clicks', 'numbers' ),
			'text_mm847jmh'           => array( 'Forms', 'text' ),
			'long_text_mm84vzah'      => array( 'Journey', 'long_text' ),
			'link_mm84xwdw'           => array( 'Open person', 'link' ),
		)
	);
	LkMonday::board(
		PB,
		array(
			'name'           => array( 'Name', 'name' ),
			'email_mm84abcd' => array( 'Email', 'email' ),
			'text_mm8cb5hv'  => array( 'Bloomerang Account', 'text' ),
			'text_mm8gnbs8'  => array( 'Donor key', 'text' ),
			'date_mm8gs213'  => array( 'Clicked email link', 'date' ),
		)
	);
	$people = array(
		'7001' => array( 'Donor One', 'b-12345-7cf7', null ),
		'7002' => array( 'Donor Two', 'm-7002-629a', '2026-10-01' ),
		'7003' => array( 'Someone Else', 'm-7003-0ad6', null ),
		'7004' => array( 'Twin A', 'b-999-aaaa', null ),
		'7005' => array( 'Twin B', 'b-999-aaaa', null ),
		'7006' => array( 'No Key Yet', '', null ),
	);
	foreach ( $people as $id => $p ) {
		LkMonday::$boards[ PB ]['items'][ $id ] = array(
			'name'   => $p[0],
			'values' => array_filter( array( 'text_mm8gnbs8' => $p[1], 'date_mm8gs213' => $p[2] ? array( 'date' => $p[2] ) : null ) ),
		);
	}
	update_option(
		'leadkit_options',
		array(
			'monday_token'          => 'test-token',
			'monday_visitors_board' => VB,
			'monday_visits_board'   => VS,
			'monday_people_board'   => PB,
			'visits_url'            => WORKER,
			'visits_secret'         => SECRET,
		)
	);
}
function lk_view( $id, $path, $t, $ms = 20000 ) {
	return array( 'id' => $id, 'path' => $path, 'active_time_ms' => $ms, 'max_scroll_percent' => 60, 'time' => gmdate( 'c', $t ) );
}
function lk_story( $views ) {
	return array(
		'started_at'       => $views[0]['time'],
		'referrer'         => '',
		'referrers'        => array(),
		'utm'              => array(),
		'utm_first'        => array(),
		'utm_touches'      => array(),
		'page_views'       => $views,
		'donate_clicks'    => array(),
		'lead_forms'       => array(),
		'donation_returns' => array(),
		'timezone'         => 'America/Chicago',
	);
}
/** The Visitors row for a visitor id, or null. */
function lk_vrow( $visitor ) {
	foreach ( LkMonday::$boards[ VB ]['items'] as $id => $it ) {
		if ( ( $it['values']['text_mm849mr5'] ?? '' ) === $visitor ) {
			return array( 'id' => (string) $id ) + $it;
		}
	}
	return null;
}
function lk_person( $id ) {
	return LkMonday::$boards[ PB ]['items'][ $id ];
}
/** The board a call names (one id, or a list of them). */
function lk_board_of( $c ) {
	return implode( ',', (array) ( $c['v']['b'] ?? '' ) );
}
/** Every write that touched the People board, columns included. */
function lk_people_writes() {
	return array_values( array_filter( LkMonday::mutations(), fn( $c ) => PB === lk_board_of( $c ) ) );
}
/** Writes that set a Visitors row's Person. */
function lk_person_writes() {
	return array_values( array_filter( LkMonday::mutations(), fn( $c ) => false !== strpos( (string) ( $c['v']['v'] ?? '' ), 'board_relation_mm84ysfv' ) ) );
}
function lk_dk_log() {
	return array_map( fn( $n ) => $n['key'] . ' ' . $n['what'], (array) get_option( 'leadkit_dk_log', array() ) );
}

$A     = 'a11ce000-0000-4000-8000-000000000001';
$B     = 'b0b00000-0000-4000-8000-000000000002';
$C     = 'c0ffee00-0000-4000-8000-000000000003';
$D     = 'd00d0000-0000-4000-8000-000000000004';
$E     = 'e1e10000-0000-4000-8000-000000000005';
$t0    = time() - 5 * DAY_IN_SECONDS;
$t1    = $t0 + 2 * DAY_IN_SECONDS;
$today = ( new DateTime( 'now', new DateTimeZone( 'America/Chicago' ) ) )->format( 'Y-m-d' );
$url   = fn( $id ) => LkMonday::url( PB, $id );

/** The tracker's post, and what runs after the answer. */
function lk_post( $visitor, $dk ) {
	remove_all_actions( 'shutdown' );
	$res = leadkit_handle_donor_key( new WP_REST_Request( json_encode( array( 'visitor_id' => $visitor, 'dk' => $dk ) ) ) );
	do_action( 'shutdown' );
	delete_transient( 'leadkit_dknow_' . md5( $visitor ) ); // A minute later.
	return $res;
}
function lk_pending() {
	return array_map( fn( $p ) => $p['dk'], (array) get_option( LEADKIT_DK_PENDING, array() ) );
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';


const CB = '18437780653'; // Campaigns
const SL = '18437756390'; // Light the Path – Send List
const SL_PERSON = 'board_relation_mm8k7hw9';
const SL_STATUS = 'color_mm8kqgz';
const SL_NOTE   = 'text_mm8kn222';
const PB_SL     = 'board_relation_mm8kj2gj'; // People's side of the connection.

/** The usual setup, plus Campaigns, a send list, and People connected to it. */
function sl_setup( $statuses, $campaigns_board = true ) {
	lk_setup();
	LkMonday::$boards[ PB ]['cols'][ PB_SL ] = array( 'Light the Path 2026 – Send List', 'board_relation' );
	LkMonday::board(
		CB,
		array(
			'name'          => array( 'Name', 'name' ),
			'text_mm8mr5ct' => array( 'Tracking code', 'text' ),
			'link_mm8ma5b2' => array( 'Send list board', 'link' ),
		)
	);
	LkMonday::$boards[ CB ]['items']['500'] = array(
		'name'   => 'Light the Path 2026',
		'values' => array(
			'text_mm8mr5ct' => 'LightThePath',
			'link_mm8ma5b2' => array( 'url' => 'https://3sgf-team.monday.com/boards/' . SL, 'text' => 'Light the Path 2026 – Send List' ),
		),
	);
	LkMonday::board(
		SL,
		array(
			'name'    => array( 'Name', 'name' ),
			SL_PERSON => array( 'Person', 'board_relation' ),
			SL_STATUS => array( 'Email Draft', 'status' ),
			SL_NOTE   => array( 'Email Draft Note', 'text' ),
		)
	);
	// One send-list row per donor, 8001 for 7001 and so on.
	foreach ( $statuses as $person => $status ) {
		$row = (string) ( 1000 + (int) $person );
		LkMonday::$boards[ SL ]['items'][ $row ] = array(
			'name'   => LkMonday::$boards[ PB ]['items'][ $person ]['name'],
			'values' => array_filter(
				array(
					SL_PERSON => array( 'item_ids' => array( (int) $person ) ),
					SL_STATUS => null === $status ? null : array( 'label' => $status ),
					SL_NOTE   => 'Sent Nov 23 by Britteny Christner.',
				)
			),
		);
		LkMonday::$boards[ PB ]['items'][ $person ]['values'][ PB_SL ] = array( 'item_ids' => array( (int) $row ) );
	}
	if ( $campaigns_board ) {
		$o = get_option( 'leadkit_options' );
		$o['monday_campaigns_board'] = CB;
		update_option( 'leadkit_options', $o );
	}
}
/** A story arriving from an email link on a campaign. */
function sl_story( $views, $campaign ) {
	$s                = lk_story( $views );
	$touch            = array( 'time' => $views[ count( $views ) - 1 ]['time'], 'medium' => 'email', 'source' => 'personal-email', 'campaign' => $campaign, 'content' => 'britteny-2025-eoy', 'term' => 'e20261123-171552' );
	$s['utm']         = $touch;
	$s['utm_first']   = $touch;
	$s['utm_touches'] = array( $touch );
	return $s;
}
function sl_status( $person ) {
	$v = LkMonday::$boards[ SL ]['items'][ (string) ( 1000 + (int) $person ) ]['values'][ SL_STATUS ] ?? null;
	return $v['label'] ?? '';
}
function sl_writes() {
	return array_values( array_filter( LkMonday::mutations(), fn( $c ) => SL === lk_board_of( $c ) ) );
}

// ---- 1. Sent → Opened and Clicked, and only Email Draft is written ------------------------------
sl_setup( array( '7001' => 'Sent', '7003' => 'Sent' ) );
LkWorker::put( $A, sl_story( array( lk_view( 'a1', '/hope/', time() - 60 ) ), 'LightThePath' ), null, 0 );
lk_post( $A, 'b-12345-7cf7' );
lk_eq( sl_status( '7001' ), 'Opened and Clicked', 'Sent: the donor\'s row becomes Opened and Clicked' );
lk_eq( sl_status( '7003' ), 'Sent', 'Sent: someone else\'s row is untouched' );
$w = sl_writes();
lk_ok( 1 === count( $w ) && array( SL_STATUS ) === array_keys( json_decode( $w[0]['v']['v'], true ) ), 'Sent: one write on the send list, Email Draft alone', array_map( fn( $c ) => $c['v'], $w ) );
lk_eq( json_decode( $w[0]['v']['v'], true )[ SL_STATUS ] ?? null, array( 'label' => 'Opened and Clicked' ), 'Sent: written as a label' );
lk_eq( LkMonday::$boards[ SL ]['items']['8001']['values'][ SL_NOTE ] ?? null, 'Sent Nov 23 by Britteny Christner.', 'Sent: Email Draft Note kept' );
lk_ok( in_array( 'b-12345-7cf7 send list ' . SL . ': row 8001 sent → Opened and Clicked', lk_dk_log(), true ), 'Sent: noted', lk_dk_log() );
lk_eq( lk_person( '7001' )['values']['date_mm8gs213'] ?? null, array( 'date' => $today ), 'Sent: Clicked email link still set as before' );

// ---- 2. a repeat visit writes nothing more --------------------------------------------------------
$before = count( LkMonday::mutations() );
LkWorker::put( $A, sl_story( array( lk_view( 'a1', '/hope/', time() - 60 ), lk_view( 'a2', '/donate/', time() - 30 ) ), 'LightThePath' ), LkWorker::$rows[ $A ]['dk'], 1 );
leadkit_send_warm_browsers();
lk_eq( count( sl_writes() ), 1, 'repeat: no new send-list write' );
lk_eq( sl_status( '7001' ), 'Opened and Clicked', 'repeat: still Opened and Clicked' );

// ---- 3. Drafted → Opened and Clicked; the code matches whatever its case --------------------------
sl_setup( array( '7002' => 'Drafted' ) );
LkWorker::put( $B, sl_story( array( lk_view( 'b1', '/hope/', time() - 60 ) ), 'lightthepath' ), null, 0 );
lk_post( $B, 'm-7002-629a' );
lk_eq( sl_status( '7002' ), 'Opened and Clicked', 'Drafted: becomes Opened and Clicked, lowercase code and all' );

// ---- 4. every other status stays ----------------------------------------------------------------
foreach ( array( 'Not emailing', 'Draft deleted', 'Create draft', 'Drafting', 'Needs attention', 'Opened and Clicked', null ) as $i => $status ) {
	sl_setup( array( '7001' => $status ) );
	$v = sprintf( 'f00d%04d-0000-4000-8000-000000000000', $i );
	LkWorker::put( $v, sl_story( array( lk_view( 'x' . $i, '/hope/', time() - 60 ) ), 'LightThePath' ), null, 0 );
	lk_post( $v, 'b-12345-7cf7' );
	lk_eq( array( sl_status( '7001' ), count( sl_writes() ) ), array( (string) $status, 0 ), 'stays: ' . ( $status ?? 'blank' ) );
}

// ---- 5. an unknown campaign: noted, nothing written ------------------------------------------------
sl_setup( array( '7001' => 'Sent' ) );
LkWorker::put( $C, sl_story( array( lk_view( 'c1', '/hope/', time() - 60 ) ), 'spring-appeal' ), null, 0 );
lk_post( $C, 'b-12345-7cf7' );
lk_eq( array( sl_status( '7001' ), count( sl_writes() ) ), array( 'Sent', 0 ), 'unknown campaign: nothing written' );
lk_ok( in_array( 'b-12345-7cf7 send list: no campaign with tracking code "spring-appeal"', lk_dk_log(), true ), 'unknown campaign: noted', lk_dk_log() );
lk_eq( count( array_filter( LkMonday::mutations(), fn( $c ) => CB === lk_board_of( $c ) ) ), 0, 'unknown campaign: nothing made on Campaigns' );

// ---- 6. no row on the send list: noted, nothing made -----------------------------------------------
sl_setup( array( '7003' => 'Sent' ) );
LkWorker::put( $D, sl_story( array( lk_view( 'd1', '/hope/', time() - 60 ) ), 'LightThePath' ), null, 0 );
lk_post( $D, 'b-12345-7cf7' );
lk_eq( count( sl_writes() ), 0, 'no row: nothing written or made' );
lk_ok( in_array( 'b-12345-7cf7 send list ' . SL . ': no row for People item 7001', lk_dk_log(), true ), 'no row: noted', lk_dk_log() );

// ---- 7. a row People links to that connects to someone else is left alone ----------------------------
sl_setup( array( '7001' => 'Sent', '7003' => 'Sent' ) );
LkMonday::$boards[ PB ]['items']['7001']['values'][ PB_SL ] = array( 'item_ids' => array( 8003 ) );
LkWorker::put( $E, sl_story( array( lk_view( 'e1', '/hope/', time() - 60 ) ), 'LightThePath' ), null, 0 );
lk_post( $E, 'b-12345-7cf7' );
lk_eq( array( sl_status( '7001' ), sl_status( '7003' ), count( sl_writes() ) ), array( 'Sent', 'Sent', 0 ), 'someone else\'s row: untouched' );

// ---- 8. no Campaigns board set: exactly as before ----------------------------------------------------
sl_setup( array( '7001' => 'Sent' ), false );
LkWorker::put( $A, sl_story( array( lk_view( 'a1', '/hope/', time() - 60 ) ), 'LightThePath' ), null, 0 );
lk_post( $A, 'b-12345-7cf7' );
lk_eq( array( sl_status( '7001' ), count( sl_writes() ) ), array( 'Sent', 0 ), 'off: nothing on the send list' );
lk_ok( ! array_filter( LkMonday::$calls, fn( $c ) => CB === lk_board_of( $c ) || SL === lk_board_of( $c ) ), 'off: Campaigns and the send list never asked' );

// ---- 9. monday.com down for the send list: tried again on the next write -----------------------------
sl_setup( array( '7001' => 'Sent' ) );
LkMonday::$fault = fn( $q, $v ) => false !== strpos( $q, 'items_page(limit: $l)' ) ? array( 'errors' => array( array( 'message' => 'down' ) ) ) : null;
LkWorker::put( $A, sl_story( array( lk_view( 'a1', '/hope/', time() - 60 ) ), 'LightThePath' ), null, 0 );
lk_post( $A, 'b-12345-7cf7' );
lk_eq( sl_status( '7001' ), 'Sent', 'down: not yet' );
LkMonday::$fault = null;
LkWorker::put( $A, sl_story( array( lk_view( 'a1', '/hope/', time() - 60 ), lk_view( 'a2', '/donate/', time() - 30 ) ), 'LightThePath' ), LkWorker::$rows[ $A ]['dk'], 1 );
leadkit_send_warm_browsers();
lk_eq( sl_status( '7001' ), 'Opened and Clicked', 'down: done on the next write' );

// ---- 10. a visitor with no donor key: nothing on the send list --------------------------------------
sl_setup( array( '7001' => 'Sent' ) );
LkWorker::put( $B, sl_story( array( lk_view( 'b1', '/hope/', time() - 60 ) ), 'LightThePath' ) );
leadkit_send_warm_browsers();
lk_ok( null !== lk_vrow( $B ), 'no key: the browser is written as before' );
lk_eq( array( sl_status( '7001' ), count( sl_writes() ) ), array( 'Sent', 0 ), 'no key: nothing on the send list' );

lk_done();
