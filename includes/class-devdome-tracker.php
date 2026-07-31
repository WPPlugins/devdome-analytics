<?php
/**
 * Tracker — injects the DevDome script into <head> on public frontend pages only.
 */

defined( 'ABSPATH' ) || exit;

class DEVDALYT_Tracker {

	/** data-* attributes for the enqueued tag, filled in by inject(). */
	private $tag_attrs = array();

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'inject' ) );
		add_filter( 'script_loader_tag', array( $this, 'tracker_tag' ), 10, 3 );
		// First-party click collector: track.js (and the inline detector below) beacon outbound clicks
		// to this SAME-DOMAIN path so ad-blockers / privacy browsers can't drop them; we forward the
		// event to the analytics backend server-side. Registered on every request (it's an endpoint).
		add_action( 'init', array( $this, 'maybe_collect' ), 0 );
	}

	/** Same-origin `/dd-e` endpoint: receive an outbound-click beacon and forward it server-side to the
	 *  analytics ingest. Same-domain → never blocked. The link stays clean (no redirect through us). */
	public function maybe_collect() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( (string) wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( '/dd-e' !== untrailingslashit( $path ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			status_header( 204 );
			exit;
		}
		// Only a connected site forwards events; an unconnected site injects no tracker, so any
		// POST here is noise — drop it instead of acting as an open forwarder to the ingest.
		if ( ! DEVDALYT_Analytics::is_connected() ) {
			status_header( 204 );
			exit;
		}
		// Excluded-role users never contribute events — drop their beacons too (covers pages
		// cached before the exclusion was saved, which still carry the tracker snippet).
		if ( $this->user_is_excluded() ) {
			status_header( 204 );
			exit;
		}
		// Light Cloudflare-aware per-IP/minute flood guard (mirrors the devdome-core beacon) so the
		// same-origin endpoint can't be abused to hammer the ingest. Best-effort: if the shared
		// helper is unavailable we skip the guard rather than risk dropping legitimate beacons.
		if ( function_exists( 'devdcorev1_request_ip' ) ) {
			$ip   = devdcorev1_request_ip();
			$key  = 'devdalyt_dde_' . md5( $ip ) . '_' . (int) floor( time() / 60 );
			$hits = (int) get_transient( $key );
			if ( $hits >= 120 ) {
				status_header( 429 );
				exit;
			}
			set_transient( $key, $hits + 1, 120 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- public stateless beacon, no form/state; body is validated below and the ingest re-validates and scores it.
		$body = file_get_contents( 'php://input' );
		if ( false === $body || '' === $body || strlen( $body ) > 8192 ) {
			status_header( 204 );
			exit;
		}
		$data = $this->build_relay_payload( json_decode( $body, true ) );
		if ( null === $data ) {
			status_header( 204 );
			exit;
		}
		$body    = (string) wp_json_encode( $data );
		$headers = array( 'Content-Type' => 'text/plain;charset=UTF-8' );
		// Relay secret: lets the ingest trust the forwarded ip/country (anti-forgery gate).
		// Provisioned outside the plugin - nothing in the suite WRITES it, five plugins read it.
		// It used to live under the bare vendor prefix, the one that got the suite rejected, so
		// this plugin reads its own name. includes/migrate.php copies the old value across on
		// upgrade (COPY, never move: Affiliate Manager, Product Importer and Redirect Manager
		// still read the old row until they get the same rename pass).
		// FLEET OPS: when provisioning a NEW site, write BOTH names until those three are renamed.
		$relay = (string) get_option( 'devdalyt_relay_secret', '' );
		if ( '' !== $relay ) {
			$headers['X-DD-Relay'] = $relay;
		}
		$endpoint = (string) get_option( 'devdalyt_api_endpoint', DEVDALYT_DEFAULT_API_ENDPOINT );
		wp_remote_post( $endpoint, array(
			'body'     => $body,
			'headers'  => $headers,
			'timeout'  => 4,
			'blocking' => true, // the browser beacon is fire-and-forget; block here so we never drop the forward
		) );
		nocache_headers();
		status_header( 204 );
		exit;
	}

	/**
	 * Rebuild the relayed event before it is forwarded. json_decode() parses, it does not
	 * sanitize — so the relay forwards NOTHING it hasn't cleaned itself: the payload is rebuilt
	 * from an allowlist, every field individually validated and sanitized, unknown fields
	 * dropped. /dd-e carries exactly one event, the inline detector's outbound click; anything
	 * else is a probe and is rejected.
	 *
	 * @param mixed $raw Decoded request body.
	 * @return array<string,mixed>|null The clean payload, or null when the body is not the one event we relay.
	 */
	private function build_relay_payload( $raw ) {
		if ( ! is_array( $raw ) || empty( $raw['event_type'] ) || ! is_string( $raw['event_type'] )
			|| 'amazon_outbound_click' !== sanitize_key( $raw['event_type'] ) ) {
			return null;
		}
		$url  = static function ( $k ) use ( $raw ) {
			$v = isset( $raw[ $k ] ) && is_string( $raw[ $k ] ) ? esc_url_raw( substr( $raw[ $k ], 0, 2000 ) ) : '';
			return '' !== $v ? $v : null;
		};
		$id   = static function ( $k ) use ( $raw ) {
			return isset( $raw[ $k ] ) && is_string( $raw[ $k ] ) ? substr( preg_replace( '/[^A-Za-z0-9._-]/', '', $raw[ $k ] ), 0, 64 ) : '';
		};
		$slug = static function ( $k ) use ( $raw ) {
			return isset( $raw[ $k ] ) && is_string( $raw[ $k ] ) ? substr( sanitize_key( $raw[ $k ] ), 0, 32 ) : '';
		};
		$text = static function ( $k, $len ) use ( $raw ) {
			return isset( $raw[ $k ] ) && is_string( $raw[ $k ] ) ? substr( sanitize_text_field( $raw[ $k ] ), 0, $len ) : '';
		};
		// Site/account identity always comes from OUR options, never from the client payload —
		// a forged body cannot report clicks into another site or account.
		$site = (string) get_option( 'devdcorev1_site_id', '' );
		$acct = (string) get_option( 'devdcorev1_account_id', '' );
		$asin = isset( $raw['asin'] ) && is_string( $raw['asin'] ) ? substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( $raw['asin'] ) ), 0, 20 ) : '';
		// page_path is path+query and may hold %XX escapes (sanitize_text_field would strip them):
		// allowlist printable ASCII only — no control bytes, no spaces, nothing a URI can't contain.
		$path = isset( $raw['page_path'] ) && is_string( $raw['page_path'] ) ? substr( preg_replace( '/[^\x21-\x7E]/', '', $raw['page_path'] ), 0, 2000 ) : '';
		$data = array(
			'event_type'  => 'amazon_outbound_click',
			'site_id'     => $site,
			'site_domain' => $site,
			'account_id'  => preg_match( '/^DD\d{8}$/', $acct ) ? $acct : null,
			'page_url'    => $url( 'page_url' ),
			'page_path'   => '' !== $path ? $path : null,
			'referrer'    => $url( 'referrer' ),
			'visitor_id'  => $id( 'visitor_id' ),
			'session_id'  => $id( 'session_id' ),
			'browser'     => $slug( 'browser' ),
			'os'          => $slug( 'os' ),
			'device_type' => $slug( 'device_type' ),
			'user_agent'  => $text( 'user_agent', 500 ),
			'language'    => $text( 'language', 35 ),
			'target_url'  => $url( 'target_url' ),
			'via'         => 'click',
			'asin'        => '' !== $asin ? $asin : null,
		);
		// We forward server-side, so the ingest would otherwise see OUR ip/country. Stamp the real
		// visitor's country (Cloudflare edge header) into the payload so geo attribution stays correct.
		if ( ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			$cc = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) ), 0, 2 ) );
			if ( '' !== $cc && 'XX' !== $cc && 'T1' !== $cc ) {
				$data['country'] = $cc;
			}
		}
		// Forward the REAL visitor IP too — without it the ingest hashes OUR server IP, collapsing
		// every relayed click onto one ip_hash (wrong geo, broken per-visitor identity).
		$vip = '';
		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$vip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
		} elseif ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$parts = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
			$vip   = trim( $parts[0] );
		} elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$vip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		if ( '' !== $vip && filter_var( $vip, FILTER_VALIDATE_IP ) ) {
			$data['ip'] = $vip;
		}
		return $data;
	}

	public function inject() {
		if ( ! $this->should_track() ) {
			return;
		}

		$site_id      = (string) get_option( 'devdcorev1_site_id', '' );
		$account_id   = (string) get_option( 'devdcorev1_account_id', '' );
		$script_url   = (string) get_option( 'devdalyt_script_url', DEVDALYT_DEFAULT_SCRIPT_URL );
		$api_endpoint = (string) get_option( 'devdalyt_api_endpoint', DEVDALYT_DEFAULT_API_ENDPOINT );
		$clicks       = get_option( 'devdalyt_click_tracking_enabled', true ) ? 'true' : 'false';
		$outbound     = get_option( 'devdalyt_outbound_tracking_enabled', true ) ? 'true' : 'false';
		$ai           = get_option( 'devdalyt_ai_tracking_enabled', true ) ? 'true' : 'false';
		$dnt          = get_option( 'devdalyt_respect_dnt', true ) ? 'true' : 'false';
		// The ONE place the user-facing switch is inverted into the tracker's flag. Returning-visitor
		// tracking OFF means cookieless: track.js writes NOTHING to the device (no cookie, no
		// localStorage, no outbox) and sends no visitor/session id — the server derives a rotating
		// one from the request instead. Default true so an upgrade never silently drops the cookie.
		$cookieless   = get_option( 'devdalyt_returning_visitors', true ) ? 'false' : 'true';

		// Note: the site_token is intentionally NOT printed in the public page —
		// the browser tracker is identified by site_id (domain) only. The token
		// stays server-side and is used for the admin "Test connection" call.
		// data-endpoint tells track.js where to beacon events (the ingest API);
		// the data-*-tracking flags let track.js honor the admin switches.
		//
		// The tag loads `async`, where document.currentScript is null at run time — so the script
		// can't read its own data-* attrs. Print window.__DDCFG first as the reliable config source.
		// data-cfasync="false" keeps Cloudflare Rocket Loader from deferring/rewriting the tag.
		// First-party beacon endpoint on THIS site's own domain. track.js posts the outbound-click here
		// instead of the third-party tracker (so blockers can't drop it); the inline detector below is
		// the no-track.js fallback. `fp` also tells track.js the inline detector owns clicks → no dupe.
		$fp_endpoint = esc_url_raw( home_url( '/dd-e' ) );
		// Escaping for a <script> context: JSON_HEX_* renders <, >, &, ' and " as \uXXXX, so no
		// stored value can close the tag or break out of the literal. JS decodes them identically.
		$js_esc = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

		// Registered, never hand-printed (wp.org: no script blocks written into the markup).
		// The version is the PLUGIN's: the tracker file is served by our CDN and is not
		// versioned by us, but an unversioned enqueue is a Plugin Check warning and
		// leaves a stale file cached in the browser across plugin upgrades.
		wp_enqueue_script( 'devdalyt-tracker', $script_url, array(), DEVDALYT_VERSION, false );

		// Config BEFORE the tag: the tag loads `async`, where document.currentScript is null at
		// run time, so track.js cannot read its own data-* attributes. __DDCFG is the reliable
		// source; the attributes stay for the dashboard ownership check and older track.js.
		$cfg_js = sprintf(
			'window.__DDCFG={site:%s,siteId:%s,account:%s,endpoint:%s,respectDnt:%s,cookieless:%s,fp:%s};',
			wp_json_encode( $site_id, $js_esc ),
			wp_json_encode( $site_id, $js_esc ),
			wp_json_encode( $account_id, $js_esc ),
			wp_json_encode( $api_endpoint, $js_esc ),
			$dnt,        // 'true' | 'false' literal - track.js honors navigator.doNotTrack when true
			$cookieless, // 'true' | 'false' literal - track.js writes nothing to the device when true
			wp_json_encode( $fp_endpoint, $js_esc )
		);
		wp_add_inline_script( 'devdalyt-tracker', $cfg_js, 'before' );

		// Outbound-click detector, attached AFTER the tag. wp_add_inline_script prints it in its
		// OWN <script> block, so it still runs when an ad-blocker refuses the external src - which
		// is the entire point of it: clicks stay counted when track.js never loads.
		$dnt_on = ( 'true' === $dnt && '1' === ( isset( $_SERVER['HTTP_DNT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_DNT'] ) ) : '' ) );
		if ( 'true' === $outbound && ! $dnt_on ) {
			wp_add_inline_script( 'devdalyt-tracker', $this->click_detector_js( $fp_endpoint, $site_id, $account_id ), 'after' );
		}

		// data-account also lets the DevDome dashboard verify ownership by reading the live page.
		$this->tag_attrs = array(
			'data-cfasync'           => 'false', // stops Cloudflare Rocket Loader deferring the tag
			'data-site-id'           => $site_id,
			'data-endpoint'          => $api_endpoint,
			'data-click-tracking'    => $clicks,
			'data-outbound-tracking' => $outbound,
			'data-ai-tracking'       => $ai,
			'data-respect-dnt'       => $dnt,
			'data-cookieless'        => $cookieless,
			'data-no-optimize'       => '1',      // cache/optimiser plugins: leave this tag alone
			'data-no-defer'          => '1',
		);
		if ( '' !== $account_id ) {
			$this->tag_attrs['data-account'] = $account_id;
		}
	}

	/** data-* and async are the two things wp_enqueue_script cannot set, so they go on here. */
	public function tracker_tag( $tag, $handle, $src ) {
		if ( 'devdalyt-tracker' !== $handle || ! $this->tag_attrs ) {
			return $tag;
		}
		// Built by wp_get_script_tag(), not by concatenating a tag ourselves: core
		// escapes every attribute AND Plugin Check's NonEnqueuedScript sniff reads
		// a literal script tag in plugin source as hand-printed markup (one ERROR,
		// and wp.org wants zero).
		return wp_get_script_tag( array_merge( array( 'src' => $src, 'async' => true ), $this->tag_attrs ) );
	}

	/** The inline, unblockable outbound-click detector. Self-contained (no external file), beacons
	 *  same-origin to /dd-e. Counts a click the moment a visitor navigates to an external domain. */
	private function click_detector_js( $fp, $site_id, $account_id = '' ) {
		// Same <script>-context escaping as inject(): JSON_HEX_* keeps <, >, &, ' and " out of the
		// literal so no stored value can close the tag. JS decodes the escapes to the same string.
		$cfg = wp_json_encode(
			array( 'fp' => (string) $fp, 's' => (string) $site_id, 'ac' => (string) $account_id ),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		$js = <<<'DDJS'
(function(){try{
var C=__DDCFG_JSON__,FP=C.fp,S=C.s;
if(window.__ddClick)return;window.__ddClick=1;
function gid(k,st){try{var v=st.getItem(k);if(!v){v=(self.crypto&&crypto.randomUUID)?crypto.randomUUID():(Date.now().toString(36)+Math.random().toString(36).slice(2));st.setItem(k,v);}return v;}catch(e){return''+Math.random();}}
var ua=navigator.userAgent||'';
var os=/Windows/.test(ua)?'windows':/Mac OS/.test(ua)?'macos':/Android/.test(ua)?'android':/iPhone|iPad|iPod/.test(ua)?'ios':/Linux/.test(ua)?'linux':'other';
var br=/Edg\//.test(ua)?'edge':/Firefox\//.test(ua)?'firefox':/Chrome\//.test(ua)?'chrome':(/Safari\//.test(ua)&&!/Chrome\//.test(ua))?'safari':'other';
var dev=/Mobile|Android|iPhone|iPad/.test(ua)?'mobile':'desktop';
var SH=/facebook\.|fb\.me|twitter\.|\/\/x\.com|linkedin\.|instagram\.|pinterest\.|reddit\.|redd\.it|whatsapp|wa\.me|t\.me|telegram|tiktok\.|youtube\.|youtu\.be|sharer|\/intent\/|\/submit\?/i;
document.addEventListener('click',function(e){
var a=e.target&&e.target.closest?e.target.closest('a'):null;if(!a)return;
var h=a.getAttribute('href')||'';if(!h||/^(#|mailto:|tel:|sms:|javascript:)/i.test(h))return;
var u;try{u=new URL(h,location.href);}catch(_){return;}
// Same-host links (incl. /go/ and other transit slugs) are NOT beaconed: the server side of the
// hop logs the redirect event itself — beaconing here double-counted every cloaked buy click.
if(!u.host||u.host===location.host)return;if(SH.test(u.href))return;
var p={event_type:'amazon_outbound_click',site_id:S,site_domain:S,account_id:C.ac||null,page_url:location.href,page_path:location.pathname+location.search,referrer:document.referrer||null,visitor_id:gid('td_vid',localStorage),session_id:gid('td_sid',sessionStorage),browser:br,os:os,device_type:dev,user_agent:ua,language:navigator.language,target_url:u.href,via:'click',asin:((a.getAttribute('data-asin')||'').toUpperCase())||null};
var b=JSON.stringify(p);
try{if(navigator.sendBeacon){navigator.sendBeacon(FP,new Blob([b],{type:'text/plain;charset=UTF-8'}));}else{fetch(FP,{method:'POST',body:b,keepalive:true,mode:'same-origin'});}}catch(_){}
},true);
}catch(e){}})();
DDJS;
		return str_replace( '__DDCFG_JSON__', $cfg, $js );
	}

	/** Decide whether the script should be printed for this request. */
	private function should_track() {
		if ( ! DEVDALYT_Analytics::is_connected() ) {
			return false;
		}
		// A Redirect Manager rule is handling this render (JS/click-gated redirect page) — the page
		// is a transit hop, not content. Without this, every pass-through logged a pageview +
		// engagement (phantom "visits" that also consume the billed pageview allowance); the hop
		// itself is reported by RM's server-side redirect event.
		// $GLOBALS['devdome_rm_matched'] is DevDome Redirect Manager's global, not ours — read only.
		if ( ! empty( $GLOBALS['devdome_rm_matched'] ) ) {
			return false;
		}
		if ( ! get_option( 'devdalyt_tracking_enabled', true ) ) {
			return false;
		}
		// Never on admin / login / ajax / cron / REST / feeds / previews.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_preview() || is_customize_preview() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		// Don't track logged-in administrators (when the "Do not track admins" switch is on).
		if ( get_option( 'devdalyt_dnt_admins', true ) && is_user_logged_in() && current_user_can( 'manage_options' ) ) {
			return false;
		}
		// Never track logged-in users holding an excluded role (Settings → Excluded roles).
		if ( $this->user_is_excluded() ) {
			return false;
		}
		return true;
	}

	/** True when the current logged-in user holds any excluded role (never tracked). */
	private function user_is_excluded() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$excluded = (array) get_option( 'devdalyt_excluded_roles', array() );
		if ( ! $excluded ) {
			return false;
		}
		return (bool) array_intersect( (array) wp_get_current_user()->roles, $excluded );
	}
}
