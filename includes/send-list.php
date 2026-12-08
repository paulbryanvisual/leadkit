<?php
/**
 * Send lists: "Opened and Clicked" on a campaign's send list.
 *
 * Each campaign has a row on the Campaigns board, with its Tracking code (the
 * utm_campaign its links carry, e.g. LightThePath) and its Send list board,
 * whose rows connect to People through a "Person" column. When a browser that
 * a donor key named (donor-keys.php) has arrived through a campaign link,
 * that donor's row on the campaign's send list gets Email Draft =
 * "Opened and Clicked", when it says "Sent" or "Drafted":
 *
 *   Sent     the email went out and the donor clicked it.
 *   Drafted  the officer sent it before their drafts script noticed; the
 *            script records the send itself when it sees Opened and Clicked.
 *
 * Every other status is left alone (Opened and Clicked already, Create draft,
 * Drafting, Draft deleted, Needs attention, Not emailing, blank), and only
 * Email Draft is written: Email Draft Note and Gmail Draft IDs belong to the
 * drafts script. A campaign code the Campaigns board doesn't have, or a donor
 * with no row on its send list, is noted with the donor keys' notes and
 * nothing is made.
 *
 * Columns are found by title, never by id (each campaign's send list is a
 * copy of the board, with new column ids), and never created; the
 * leadkit/send_list_columns filter changes the titles. The Campaigns lookup
 * (tracking code → send list board) is cached for five minutes.
 *
 * Only a browser that ran the tracker reaches this, so a link scanner opening
 * the email never counts as a click.
 *
 * @package LeadKit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const LEADKIT_SEND_LIST_COLUMNS = array(
	'code'   => 'Tracking code',  // Campaigns: the campaign's utm_campaign.
	'board'  => 'Send list board', // Campaigns: a link to its send list board.
	'person' => 'Person',          // Send list: the connection to People.
	'status' => 'Email Draft',     // Send list: the status written.
);
const LEADKIT_SEND_LIST_FROM   = array( 'sent', 'drafted' );
const LEADKIT_SEND_LIST_TO     = 'Opened and Clicked';
const LEADKIT_SEND_LIST_CACHE  = 5 * MINUTE_IN_SECONDS;

/**
 * The column titles send lists use.
 *
 * @return array { code, board, person, status }
 */
function leadkit_send_list_columns() {
	/**
	 * The column titles send lists use: 'code' and 'board' on the Campaigns
	 * board, 'person' and 'status' on each send list.
	 *
	 * @param array $titles { code, board, person, status }.
	 */
	return (array) apply_filters( 'leadkit/send_list_columns', LEADKIT_SEND_LIST_COLUMNS ) + LEADKIT_SEND_LIST_COLUMNS;
}

/**
 * The Campaigns board id, from Settings → LeadKit.
 *
 * @return string
 */
function leadkit_monday_campaigns_board() {
	return preg_replace( '/\D/', '', (string) ( leadkit_options()['monday_campaigns_board'] ?? '' ) );
}

/**
 * Mark the donor's rows on the send lists of the campaigns this browser
 * arrived through. Each campaign is done once per browser and donor; one
 * monday.com could not answer is tried again on the browser's next write.
 *
 * @param string $visitor Visitor id.
 * @param array  $st      Visitor state (by reference: sl_done).
 * @return int Rows set to Opened and Clicked.
 */
function leadkit_send_list_mark( $visitor, &$st ) {
	$person = (string) ( $st['dk_person'] ?? '' );
	if ( '' === $person || ! leadkit_monday_campaigns_board() ) {
		return 0;
	}
	$done  = (array) ( $st['sl_done'] ?? array() );
	$codes = array();
	foreach ( (array) ( $st['touches'] ?? array() ) as $t ) {
		$code = strtolower( trim( (string) ( $t['campaign'] ?? '' ) ) );
		if ( '' !== $code && ! in_array( $code . '|' . $person, $done, true ) ) {
			$codes[ $code ] = true;
		}
	}
	$marked = 0;
	foreach ( array_keys( $codes ) as $code ) {
		$n = leadkit_send_list_opened( $visitor, (string) ( $st['dk'] ?? '' ), $person, $code );
		if ( null === $n ) {
			continue; // monday.com did not answer: next write.
		}
		$marked += $n;
		$done[]  = $code . '|' . $person;
	}
	$st['sl_done'] = array_slice( $done, -50 );
	return $marked;
}

/**
 * Set Opened and Clicked on the donor's rows of one campaign's send list.
 *
 * @param string $visitor Visitor id (for the notes).
 * @param string $key     Donor key (for the notes).
 * @param string $person  People item id.
 * @param string $code    utm_campaign, lowercase.
 * @return int|null Rows set; null when monday.com could not be asked.
 */
function leadkit_send_list_opened( $visitor, $key, $person, $code ) {
	$camps = leadkit_send_list_campaigns();
	if ( null === $camps ) {
		return null;
	}
	$board = $camps[ $code ] ?? '';
	if ( ! $board ) {
		leadkit_dk_note( $visitor, $key, sprintf( 'send list: no campaign with tracking code "%s"', $code ) );
		return 0;
	}
	$titles = leadkit_send_list_columns();
	$cols   = leadkit_monday_board_columns( $board );
	if ( null === $cols ) {
		return null;
	}
	$p_col = $cols[ strtolower( $titles['person'] ) ] ?? null;
	$s_col = $cols[ strtolower( $titles['status'] ) ] ?? null;
	if ( ! $p_col || 'board_relation' !== $p_col['type'] || ! $s_col || 'status' !== $s_col['type'] ) {
		leadkit_dk_note( $visitor, $key, sprintf( 'send list %s: no "%s" connection and "%s" status columns', $board, $titles['person'], $titles['status'] ) );
		return 0;
	}

	$rows = leadkit_send_list_rows( $person, $board );
	if ( null === $rows ) {
		return null;
	}
	if ( ! $rows ) {
		leadkit_dk_note( $visitor, $key, sprintf( 'send list %s: no row for People item %s', $board, $person ) );
		return 0;
	}

	// Each row's status, and that it really connects to this person.
	$data = leadkit_monday(
		'query ($i: [ID!], $c: [String!]) { items(ids: $i) { id column_values(ids: $c) { id text ... on BoardRelationValue { linked_item_ids } } } }',
		array( 'i' => $rows, 'c' => array( $p_col['id'], $s_col['id'] ) )
	);
	if ( null === $data ) {
		return null;
	}
	$set = 0;
	foreach ( (array) ( $data['items'] ?? array() ) as $it ) {
		$status = '';
		$linked = array();
		foreach ( (array) ( $it['column_values'] ?? array() ) as $cv ) {
			if ( (string) ( $cv['id'] ?? '' ) === $s_col['id'] ) {
				$status = strtolower( trim( (string) ( $cv['text'] ?? '' ) ) );
			} elseif ( (string) ( $cv['id'] ?? '' ) === $p_col['id'] ) {
				$linked = array_map( 'strval', (array) ( $cv['linked_item_ids'] ?? array() ) );
			}
		}
		if ( ! in_array( $person, $linked, true ) || ! in_array( $status, LEADKIT_SEND_LIST_FROM, true ) ) {
			continue; // Someone else's row, or a status that stays.
		}
		if ( ! leadkit_visitor_set( $board, (string) $it['id'], array( $s_col['id'] => array( 'label' => LEADKIT_SEND_LIST_TO ) ) ) ) {
			return null; // Try the campaign again next write; rows already set are skipped then.
		}
		leadkit_dk_note( $visitor, $key, sprintf( 'send list %s: row %s %s → %s', $board, $it['id'], $status, LEADKIT_SEND_LIST_TO ) );
		++$set;
	}
	return $set;
}

/**
 * The person's rows on one board, through People's connection columns.
 *
 * @param string $person People item id.
 * @param string $board  Send list board id.
 * @return string[]|null Item ids; null when monday.com could not be asked.
 */
function leadkit_send_list_rows( $person, $board ) {
	$people = leadkit_monday_people_board();
	$cols   = $people ? leadkit_monday_board_columns( $people ) : array();
	if ( null === $cols ) {
		return null;
	}
	$rel = array_values( array_map( fn( $c ) => $c['id'], array_filter( $cols, fn( $c ) => 'board_relation' === $c['type'] ) ) );
	if ( ! $rel ) {
		return array();
	}
	$data = leadkit_monday(
		'query ($i: [ID!], $c: [String!]) { items(ids: $i) { id column_values(ids: $c) { id text ... on BoardRelationValue { linked_item_ids } } } }',
		array( 'i' => array( $person ), 'c' => $rel )
	);
	if ( null === $data ) {
		return null;
	}
	$ids = array();
	foreach ( (array) ( $data['items'][0]['column_values'] ?? array() ) as $cv ) {
		foreach ( (array) ( $cv['linked_item_ids'] ?? array() ) as $id ) {
			$ids[] = (string) $id;
		}
	}
	$ids = array_values( array_unique( $ids ) );
	if ( ! $ids ) {
		return array();
	}
	// Which board each one is on; only the send list's.
	$data = leadkit_monday( 'query ($i: [ID!]) { items(ids: $i) { id name url board { id } } }', array( 'i' => array_slice( $ids, 0, 100 ) ) );
	if ( null === $data ) {
		return null;
	}
	return array_values(
		array_map(
			fn( $it ) => (string) $it['id'],
			array_filter( (array) ( $data['items'] ?? array() ), fn( $it ) => (string) ( $it['board']['id'] ?? '' ) === (string) $board )
		)
	);
}

/**
 * Tracking code (lowercase) → send list board id, from the Campaigns board.
 * Cached five minutes.
 *
 * @return array|null code => board id; null when monday.com could not be asked.
 */
function leadkit_send_list_campaigns() {
	$camps = leadkit_monday_campaigns_board();
	if ( ! $camps ) {
		return array();
	}
	$tkey   = leadkit_monday_columns_key( 'camps', $camps );
	$cached = get_transient( $tkey );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$titles = leadkit_send_list_columns();
	$cols   = leadkit_monday_board_columns( $camps );
	if ( null === $cols ) {
		return null;
	}
	$code_col  = $cols[ strtolower( $titles['code'] ) ]['id'] ?? '';
	$board_col = $cols[ strtolower( $titles['board'] ) ]['id'] ?? '';
	if ( ! $code_col || ! $board_col ) {
		set_transient( $tkey, array(), LEADKIT_SEND_LIST_CACHE );
		return array();
	}
	$data = leadkit_monday(
		'query ($b: [ID!], $l: Int!, $c: [String!]) { boards(ids: $b) { items_page(limit: $l) { cursor items { column_values(ids: $c) { id text } } } } }',
		array( 'b' => array( $camps ), 'l' => 200, 'c' => array( $code_col, $board_col ) )
	);
	if ( null === $data ) {
		return null;
	}
	$map = array();
	foreach ( (array) ( $data['boards'][0]['items_page']['items'] ?? array() ) as $it ) {
		$code  = '';
		$board = '';
		foreach ( (array) ( $it['column_values'] ?? array() ) as $cv ) {
			if ( (string) ( $cv['id'] ?? '' ) === $code_col ) {
				$code = strtolower( trim( (string) ( $cv['text'] ?? '' ) ) );
			} elseif ( (string) ( $cv['id'] ?? '' ) === $board_col && preg_match( '#/boards/(\d+)#', (string) ( $cv['text'] ?? '' ), $m ) ) {
				$board = $m[1];
			}
		}
		if ( '' !== $code && '' !== $board ) {
			$map[ $code ] = $board;
		}
	}
	set_transient( $tkey, $map, LEADKIT_SEND_LIST_CACHE );
	return $map;
}
