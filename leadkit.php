<?php
/**
 * Plugin Name:       LeadKit — Lead Form & Visitor Tracking
 * Plugin URI:        https://github.com/paulbryanvisual/leadkit
 * Description:       The lead-capture form and first-party visitor tracker, packaged to travel between projects. Renders the form anywhere (template tag or shortcode), lazy-mounts Cloudflare Turnstile, and ships the analytics tracker that attaches behavioural context to every lead.
 * Version:           1.12.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Paul Bryan, PrettyGrand.com
 * Author URI:        https://prettygrand.com/
 * License:           GPL-2.0-or-later
 * Text Domain:       leadkit
 * Update URI:        https://github.com/paulbryanvisual/leadkit
 *
 * @package LeadKit
 *
 * The server side IS in this plugin as of 1.1.0: submissions go to the REST
 * route leadkit/v1/submit, which validates, stores the lead as a `leadkit_lead`
 * post and emails it on. Leaving it out was a real failure — the form pointed at
 * a Cloudflare Pages Function, the site moved hosts, /api/submit became a 404,
 * and every enquiry was lost with no error anywhere.
 *
 * `submit_url` remains configurable for sites that genuinely have their own
 * endpoint; left empty it uses the built-in route, which is the default.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LEADKIT_VERSION', '1.12.0' );
define( 'LEADKIT_DIR', __DIR__ );
define( 'LEADKIT_URL', plugin_dir_url( __FILE__ ) );

require_once LEADKIT_DIR . '/includes/timezone.php';
require_once LEADKIT_DIR . '/includes/jobs.php';
require_once LEADKIT_DIR . '/includes/form.php';
require_once LEADKIT_DIR . '/includes/settings.php';
require_once LEADKIT_DIR . '/includes/mailer.php';
require_once LEADKIT_DIR . '/includes/journey.php';
require_once LEADKIT_DIR . '/includes/updater.php';
require_once LEADKIT_DIR . '/includes/leads.php';
require_once LEADKIT_DIR . '/includes/submit.php';
require_once LEADKIT_DIR . '/includes/returns.php';
require_once LEADKIT_DIR . '/includes/monday-summary.php';
require_once LEADKIT_DIR . '/includes/monday-stops.php';
require_once LEADKIT_DIR . '/includes/monday-people.php';
require_once LEADKIT_DIR . '/includes/monday-crm.php';
require_once LEADKIT_DIR . '/includes/visitors.php';
require_once LEADKIT_DIR . '/includes/browsers.php';
require_once LEADKIT_DIR . '/includes/donor-keys.php';
require_once LEADKIT_DIR . '/includes/email-clicks.php';
require_once LEADKIT_DIR . '/includes/send-list.php';
require_once LEADKIT_DIR . '/includes/gifts.php';
require_once LEADKIT_DIR . '/includes/monday-form.php';
require_once LEADKIT_DIR . '/includes/campaign-total.php';

/**
 * One option, one array — portable and easy to export between installs.
 *
 * @return array{submit_url:string,sync_url:string,track_url:string,turnstile_sitekey:string,storage_prefix:string,donation_hosts:string,attribution_days:string,form_hosts:string,history_param:string}
 */
function leadkit_options() {
	$defaults = array(
		// Empty means "use the route this plugin registers" — resolved below,
		// so the default is correct on any host without anyone configuring it.
		'submit_url'        => '',
		// Empty = this plugin's own routes (leadkit/v1/sync, leadkit/v1/track).
		'sync_url'          => '',
		'track_url'         => '',
		'monday_token'      => '',
		'monday_boards'     => '',
		'monday_people_board' => '',
		'monday_visitors_board' => '',
		'monday_visits_board' => '',
		'monday_donations_board' => '',
		// Campaigns board: tracking code → send list, for Opened and Clicked.
		'monday_campaigns_board' => '',
		// The gift linker: where a donor it makes goes, and how long it
		// leaves a gift with no Person to Zapier first (minutes).
		'people_group'      => '',
		'gift_grace'        => '10',
		// Every visit kept in Cloudflare D1 by the Visits Worker; warm or
		// known browsers come to monday.com.
		'visits_url'        => '',
		'visits_secret'     => '',
		// The gift linker's and the warm-browser sender's schedule (minutes).
		'background_minutes' => '15',
		// Campaign total: on/off, "Column title = Label", goal ($), and an
		// optional board of its own (empty = the Donations board).
		'total_on'          => '',
		'total_rule'        => '',
		'total_goal'        => '',
		'total_board'       => '',
		'untracked_paths'   => '',
		'notify_returns'    => '',
		'turnstile_sitekey' => '',
		'turnstile_secret'  => '',
		'resend_api_key'    => '',
		'turnstile_actions'   => '',
		'turnstile_hostnames' => '',
		'turnstile_fail_open' => '',
		'notify_email'      => '',
		'from_email'        => '',
		'from_name'         => '',
		'storage_prefix'    => 'leadkit',
		'donation_hosts'    => 'givelively.org',
		'attribution_days'  => '0',
		'form_hosts'        => 'forms.monday.com, wkf.ms',
		'history_param'     => 'campaign_history',
	);

	$opts = get_option( 'leadkit_options', array() );
	$opts = wp_parse_args( is_array( $opts ) ? $opts : array(), $defaults );

	/*
	 * `/api/submit` is the Cloudflare-era value. It is a 404 on any other host,
	 * and it is what silently broke the form on migration — so treat it as
	 * unset rather than honouring a URL that cannot work here.
	 */
	if ( '' === $opts['submit_url'] || '/api/submit' === $opts['submit_url'] ) {
		$opts['submit_url'] = leadkit_submit_endpoint();
	}
	// The same for the two Cloudflare-era tracker endpoints, which have no
	// counterpart anywhere but here.
	if ( '' === $opts['sync_url'] || '/api/sync-lead' === $opts['sync_url'] ) {
		$opts['sync_url'] = rest_url( LEADKIT_REST_NS . '/sync' );
	}
	if ( '' === $opts['track_url'] || '/api/track-interaction' === $opts['track_url'] ) {
		$opts['track_url'] = rest_url( LEADKIT_REST_NS . '/track' );
	}

	return $opts;
}

/** The background schedules (gift linker, warm browsers) go with the plugin. */
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'leadkit_link_gifts' );
		wp_clear_scheduled_hook( 'leadkit_send_warm' );
		wp_clear_scheduled_hook( 'leadkit_campaign_total' );
	}
);

/**
 * Pages that are never tracked (Settings → LeadKit → Untracked pages).
 *
 * @return string[] Path prefixes, each with a trailing slash.
 */
function leadkit_untracked_paths() {
	$out = array();
	foreach ( preg_split( '/[\s,]+/', (string) ( leadkit_options()['untracked_paths'] ?? '' ) ) as $p ) {
		$p = strtolower( trim( $p ) );
		if ( '' !== $p ) {
			$out[] = '/' . trim( $p, '/' ) . '/';
		}
	}
	return array_values( array_unique( str_replace( '//', '/', $out ) ) );
}

/**
 * Whether a path is one nobody may be tracked on.
 *
 * Prefix match on whole segments: "/help/" covers /help/ and /help/hotline/
 * but not /helpful/.
 *
 * @param string $path URL path.
 * @return bool
 */
function leadkit_is_untracked_path( $path ) {
	$path = '/' . trim( strtolower( (string) $path ), '/' ) . '/';
	$path = str_replace( '//', '/', $path );
	foreach ( leadkit_untracked_paths() as $prefix ) {
		if ( 0 === strpos( $path, $prefix ) ) {
			return true;
		}
	}
	return false;
}

/**
 * The visitor tracker, on every front-end page but the untracked ones.
 *
 * Deferred: it only binds listeners, so it has no business on the critical
 * path. The config the script needs travels as JSON printed before it.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( is_admin() ) {
			return;
		}

		/*
		 * Not on a page someone at risk might use (a "Get Help" page): no
		 * script at all, so nothing is recorded there and nothing is posted
		 * from it. The filter lets a theme add its own rule.
		 *
		 * @param bool $track Whether to load the tracker on this request.
		 */
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! apply_filters( 'leadkit/track_page', ! leadkit_is_untracked_path( $path ) ) ) {
			return;
		}

		$opts = leadkit_options();

		/*
		 * Versioned by the file's own modification time as well as the plugin
		 * version. The version alone stayed "1.3.0" through several changes
		 * to this file, so browsers and SiteGround's optimizer kept serving
		 * the first copy they saw — and the form silently lost its tracking.
		 */
		wp_enqueue_script(
			'leadkit-tracker',
			LEADKIT_URL . 'assets/tracker.js',
			array(),
			LEADKIT_VERSION . '.' . (int) @filemtime( LEADKIT_DIR . '/assets/tracker.js' ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		wp_add_inline_script(
			'leadkit-tracker',
			'window.LeadKitCfg = ' . wp_json_encode(
				array(
					'submitAction'  => $opts['submit_url'],
					'syncUrl'       => $opts['sync_url'],
					'trackUrl'      => $opts['track_url'],
					// Only where there is a Visitors board to write to.
					'visitorUrl'    => leadkit_visitors_enabled() ? rest_url( LEADKIT_REST_NS . '/visitor' ) : '',
					// Only with a Visits Worker set: every visit goes straight there.
					'visitsUrl'     => leadkit_visits_post_url(),
					// With both: a donor key's browser is written at once, not next run.
					'donorKeyUrl'   => leadkit_browsers_enabled() && leadkit_visitors_enabled() ? rest_url( LEADKIT_REST_NS . '/donor-key' ) : '',
					'packPairSep'   => leadkit_pack_pair_sep(),
					// So pages recorded there before the setting are dropped too.
					'untrackedPaths' => leadkit_untracked_paths(),
					'storagePrefix'   => $opts['storage_prefix'],
					'donationHosts'   => array_values( array_filter( array_map( 'trim', explode( ',', (string) $opts['donation_hosts'] ) ) ) ),
					'attributionDays' => max( 0, (int) $opts['attribution_days'] ),
					'formHosts'       => array_values( array_filter( array_map( 'trim', explode( ',', (string) $opts['form_hosts'] ) ) ) ),
					'historyParam'    => (string) $opts['history_param'],
				)
			) . ';',
			'before'
		);
	}
);

/**
 * Turnstile, mounted on first interaction with the form.
 *
 * The eager widget measured ~600 KB on every page of the original build — a
 * challenge iframe, api.js, a challenge script and a 471 KB XHR — on pages with
 * no intention of submitting anything. Deferring the mount to the first focus
 * or pointer over the form keeps the protection and removes the cost from every
 * page where the form is never touched. Tiny and inlined: no request.
 */
add_action(
	'wp_footer',
	function () {
		$opts = leadkit_options();

		if ( ! $opts['turnstile_sitekey'] || ! leadkit_form_was_rendered() ) {
			return;
		}
		?>
<script>
(function(){
	/*
	 * EVERY form on the page, not the first one.
	 *
	 * This used to be querySelector — singular — so on a page carrying both the
	 * content form and the footer form, only the first ever got the mount
	 * listeners. The other never loaded api.js, so its widget never rendered,
	 * so it could never produce a token. With a secret configured that form
	 * would be rejected on every submission, silently, while the other worked.
	 */
	var forms = document.querySelectorAll('form[data-leadkit]');
	if (!forms.length) return;

	var loading = false;
	function mount() {
		if (loading) return;
		loading = true;
		var s = document.createElement('script');
		s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
		s.async = true;
		s.defer = true;
		document.head.appendChild(s);
	}

	Array.prototype.forEach.call(forms, function (form) {
		if (!form.querySelector('.cf-turnstile')) return;

		['focusin','pointerdown'].forEach(function (e) {
			form.addEventListener(e, mount, {once:true, passive:true});
		});

		/*
		 * A token is single-use. Reset THIS form's widget, by passing its own
		 * container — bare reset() acts on the first widget on the page, which
		 * with two forms is the wrong one.
		 */
		form.addEventListener('submit', function () {
			var box = form.querySelector('.cf-turnstile');
			setTimeout(function () {
				if (window.turnstile && box) { window.turnstile.reset(box); }
			}, 0);
		});
	});
})();
</script>
		<?php
	},
	20
);

/**
 * Default styles — ONLY when the host theme has not claimed the markup with
 * its own class prefix. A theme that renders leadkit_form() under its own
 * prefix (this project uses main-footer) already styles every element, and
 * shipping CSS on top of that would be the drift this plugin exists to avoid.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( apply_filters( 'leadkit/load_default_styles', true ) ) {
			wp_register_style( 'leadkit-form', LEADKIT_URL . 'assets/leadkit.css', array(), LEADKIT_VERSION );
		}
	},
	11
);


/**
 * The block, so the form can be placed from the editor.
 *
 * Registered from block.json — one definition read by both PHP and the editor,
 * rather than a PHP registration and a JS one that drift apart.
 */
add_action(
	'init',
	function () {
		if ( function_exists( 'register_block_type' ) && is_dir( LEADKIT_DIR . '/blocks/form' ) ) {
			register_block_type( LEADKIT_DIR . '/blocks/form' );
		}
	}
);

add_shortcode(
	'leadkit_form',
	function ( $atts ) {
		$atts = shortcode_atts(
			array(
				'class_prefix' => 'leadkit-form',
			),
			$atts,
			'leadkit_form'
		);

		return leadkit_form( $atts, false );
	}
);
