<?php
/**
 * Overview summary: a deterministic, rule-based read of the Overview payload.
 *
 * Each rule is a fixed threshold over numbers the payload already holds, so
 * the summary is free, instant and repeatable. Add-ons can add items through
 * the `digispot_overview_summary_items` and `digispot_overview_do_next`
 * filters; every add-on item is shape-checked and the merged list is capped.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/overview
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Overview_Summary {

	const MAX_ITEMS   = 6;
	const MAX_RISKS   = 4;
	const MAX_DO_NEXT = 6;

	const CLICKS_DROP_PCT    = -20;
	const CLICKS_DROP_PREV   = 50;
	const CLICKS_UP_PCT      = 10;
	const CLICKS_UP_CUR      = 50;
	const SESSIONS_FLOOR     = 200;
	const PAID_SHARE         = 0.8;
	const PAID_SESSIONS      = 100;
	const NOT_INDEXED_SHARE  = 0.05;
	const THIN_MIN_PAGES     = 3;
	const THIN_SHARE         = 0.2;
	const BRAND_TOP3_MIN     = 5;
	const BRAND_TOP3_SHARE   = 0.6;
	const LOW_ENGAGEMENT     = 0.4;
	const PAGE_TWO_MIN       = 3;
	const SCORE_UP_POINTS    = 5;
	const CLEAN_AUDIT_SCORE  = 80;
	const ORGANIC_STRONG     = 0.5;
	const NON_BRAND_TOP3_MIN = 5;
	const ORPHANS_MIN        = 3;
	const BROKEN_HIGH        = 10;

	const TYPES    = array( 'risk', 'win' );
	const TOPICS   = array( 'traffic', 'conversions', 'rankings', 'backlinks', 'content', 'technical' );
	const SOURCES  = array( 'audit', 'site', 'gsc', 'ga4', 'index', 'links', 'addon' );
	const SEVERITY = array( 'critical' => 100, 'high' => 80, 'medium' => 50, 'low' => 30 );

	/** Rule ids free can produce (dismiss accepts these plus add-on ids). */
	const RULE_IDS = array( 'search-blocked', 'critical-issues', 'clicks-drop', 'no-key-events', 'paid-heavy', 'not-indexed', 'decaying', 'thin-content', 'brand-top3', 'low-engagement', 'clicks-up', 'page-two', 'score-up', 'clean-audit', 'organic-strong', 'non-brand-top3' );

	private static function ok( $cell ) {
		return is_array( $cell ) && 'ok' === ( $cell['state'] ?? '' ) && is_array( $cell['data'] ?? null ) ? $cell['data'] : null;
	}

	private static function n( $v ) {
		return number_format_i18n( (float) $v );
	}

	private static function pct( $share ) {
		return number_format_i18n( round( (float) $share * 100 ) );
	}

	/**
	 * Headline: Search Console totals first, else the audit, else null.
	 */
	public function headline( array $o ) {
		$c = self::ok( $o['kpi']['clicks'] ?? null );
		if ( $c ) {
			if ( null !== $c['delta_pct'] ) {
				$sign = $c['delta_pct'] > 0 ? '+' : ( $c['delta_pct'] < 0 ? '−' : '' );
				/* translators: 1: clicks, 2: signed percent change, 3: impressions */
				return sprintf( __( 'Search Console shows %1$s organic clicks (%2$s%% vs the prior 28 days) from %3$s impressions in the last 28 days.', 'digispot-ai' ), self::n( $c['clicks'] ), $sign . number_format_i18n( abs( $c['delta_pct'] ) ), self::n( $c['impressions'] ) );
			}
			/* translators: 1: clicks, 2: impressions */
			return sprintf( __( 'Search Console shows %1$s organic clicks from %2$s impressions in the last 28 days.', 'digispot-ai' ), self::n( $c['clicks'] ), self::n( $c['impressions'] ) );
		}
		$a = $o['health']['audit'] ?? array();
		if ( null !== ( $a['score'] ?? null ) && ! empty( $a['analyzed'] ) ) {
			/* translators: 1: audit score, 2: pages audited, 3: pages with critical issues */
			return sprintf( __( 'Audit score %1$s across %2$s pages; %3$s have critical issues.', 'digispot-ai' ), self::n( $a['score'] ), self::n( $a['analyzed'] ), self::n( $o['_ctx']['critical_pages'] ?? 0 ) );
		}
		return null;
	}

	/** Which sources fed the summary. */
	public function sources( array $o, array $items = array() ) {
		$out = array();
		if ( ! empty( $o['health']['audit']['analyzed'] ) ) {
			$out[] = 'audit';
		}
		if ( self::ok( $o['kpi']['clicks'] ?? null ) ) {
			$out[] = 'gsc';
		}
		if ( self::ok( $o['kpi']['key_events'] ?? null ) ) {
			$out[] = 'ga4';
		}
		if ( null !== ( $o['health']['site']['score'] ?? null ) ) {
			$out[] = 'site';
		}
		foreach ( $items as $i ) {
			if ( ! in_array( $i['id'], self::RULE_IDS, true ) ) {
				$out[] = 'addon';
				break;
			}
		}
		return $out;
	}

	/**
	 * Every candidate item, risks (rule priority) then wins, add-on items merged.
	 * The page applies dismissals and the caps through select().
	 */
	public function items( array $o ) {
		$ctx    = (array) ( $o['_ctx'] ?? array() );
		$clicks = self::ok( $o['kpi']['clicks'] ?? null );
		$events = self::ok( $o['kpi']['key_events'] ?? null );
		$q      = self::ok( $o['kpi']['queries'] ?? null );
		$pages  = self::ok( $o['kpi']['pages'] ?? null );
		$ch     = self::ok( $o['audience']['channels'] ?? null );
		$eng    = self::ok( $o['engagement'] ?? null );
		$audit  = (array) ( $o['health']['audit'] ?? array() );
		$gsc_ui = '/performance?tab=search-console';
		$ga_ui  = '/performance?tab=analytics';
		$risks  = array();
		$wins   = array();

		if ( isset( $ctx['blog_public'] ) && ! $ctx['blog_public'] ) {
			$risks[] = self::item( 'search-blocked', 'risk', 'technical', __( 'Search engines are asked not to index this site.', 'digispot-ai' ), admin_url( 'options-reading.php' ) );
		}
		if ( ! empty( $ctx['critical_pages'] ) ) {
			$lead = '';
			foreach ( (array) ( $ctx['checkers'] ?? array() ) as $c ) {
				if ( $c['critical_pages'] > 0 ) {
					$lead = $c['name'];
					break;
				}
			}
			$text = '' !== $lead
				/* translators: 1: number of pages, 2: name of the most common critical check */
				? sprintf( _n( '%1$s page has critical issues, led by "%2$s".', '%1$s pages have critical issues, led by "%2$s".', (int) $ctx['critical_pages'], 'digispot-ai' ), self::n( $ctx['critical_pages'] ), $lead )
				/* translators: %s: number of pages */
				: sprintf( _n( '%s page has critical issues.', '%s pages have critical issues.', (int) $ctx['critical_pages'], 'digispot-ai' ), self::n( $ctx['critical_pages'] ) );
			$risks[] = self::item( 'critical-issues', 'risk', 'technical', $text, '/seo-audit/issues?severity=critical' );
		}
		if ( $clicks && null !== $clicks['delta_pct'] && $clicks['delta_pct'] <= self::CLICKS_DROP_PCT && (int) $clicks['prev'] >= self::CLICKS_DROP_PREV ) {
			/* translators: 1: percent, 2: previous clicks, 3: current clicks */
			$risks[] = self::item( 'clicks-drop', 'risk', 'traffic', sprintf( __( 'Organic clicks fell %1$s%% vs the prior 28 days (%2$s → %3$s).', 'digispot-ai' ), number_format_i18n( abs( $clicks['delta_pct'] ) ), self::n( $clicks['prev'] ), self::n( $clicks['clicks'] ) ), $gsc_ui );
		}
		if ( $events && $events['sessions'] >= self::SESSIONS_FLOOR && 0 === (int) $events['key_events'] ) {
			/* translators: %s: visits */
			$risks[] = self::item( 'no-key-events', 'risk', 'conversions', sprintf( __( 'No key events from %s visits in 28 days. Mark enquiries, calls and bookings as key events in Google Analytics.', 'digispot-ai' ), self::n( $events['sessions'] ) ), $ga_ui );
		}
		if ( $ch && $ch['paid_share'] > self::PAID_SHARE && $ch['sessions'] >= self::PAID_SESSIONS ) {
			/* translators: 1: paid percent, 2: organic percent */
			$risks[] = self::item( 'paid-heavy', 'risk', 'traffic', sprintf( __( 'Paid ads bring %1$s%% of visits; organic search brings %2$s%%.', 'digispot-ai' ), self::pct( $ch['paid_share'] ), self::pct( $ch['organic_share'] ) ), $ga_ui );
		}
		if ( $pages && null !== $pages['not_indexed'] && $pages['not_indexed'] >= 1 && $pages['inspected'] > 0 && $pages['not_indexed'] / $pages['inspected'] >= self::NOT_INDEXED_SHARE ) {
			/* translators: 1: pages not indexed, 2: pages checked */
			$risks[] = self::item( 'not-indexed', 'risk', 'technical', sprintf( __( '%1$s of %2$s checked pages are not in Google\'s index.', 'digispot-ai' ), self::n( $pages['not_indexed'] ), self::n( $pages['inspected'] ) ), $gsc_ui . '&bucket=not_indexed' );
		}
		if ( ! empty( $ctx['decaying'] ) ) {
			/* translators: %s: number of pages */
			$risks[] = self::item( 'decaying', 'risk', 'traffic', sprintf( _n( '%s page lost a quarter or more of its clicks.', '%s pages lost a quarter or more of their clicks.', (int) $ctx['decaying'], 'digispot-ai' ), self::n( $ctx['decaying'] ) ), $gsc_ui );
		}
		if ( ! empty( $ctx['analyzed'] ) && $ctx['thin'] >= self::THIN_MIN_PAGES && $ctx['thin'] / $ctx['analyzed'] >= self::THIN_SHARE ) {
			/* translators: %s: number of pages */
			$risks[] = self::item( 'thin-content', 'risk', 'content', sprintf( __( '%s pages have under 300 words.', 'digispot-ai' ), self::n( $ctx['thin'] ) ), '/seo-audit/content/pages?filter=thin' );
		}
		if ( $q && $q['seen']['top3'] >= self::BRAND_TOP3_MIN && $q['brand_top3'] / max( 1, $q['seen']['top3'] ) >= self::BRAND_TOP3_SHARE ) {
			/* translators: 1: brand searches in the top 3, 2: all top-3 searches */
			$risks[] = self::item( 'brand-top3', 'risk', 'rankings', sprintf( __( '%1$s of your %2$s top-3 searches name your brand; few other searches reach the top 3.', 'digispot-ai' ), self::n( $q['brand_top3'] ), self::n( $q['seen']['top3'] ) ), '/search-ai/keywords' );
		}
		if ( $eng && $eng['rate'] < self::LOW_ENGAGEMENT && $eng['sessions'] >= self::SESSIONS_FLOOR ) {
			/* translators: %s: percent of visits */
			$risks[] = self::item( 'low-engagement', 'risk', 'conversions', sprintf( __( 'Only %s%% of visits engage; check the pages that lose visitors fastest.', 'digispot-ai' ), self::pct( $eng['rate'] ) ), $ga_ui );
		}

		if ( $clicks && null !== $clicks['delta_pct'] && $clicks['delta_pct'] >= self::CLICKS_UP_PCT && $clicks['clicks'] >= self::CLICKS_UP_CUR ) {
			/* translators: 1: percent, 2: previous clicks, 3: current clicks */
			$wins[] = self::item( 'clicks-up', 'win', 'traffic', sprintf( __( 'Organic clicks rose %1$s%% vs the prior 28 days (%2$s → %3$s).', 'digispot-ai' ), number_format_i18n( $clicks['delta_pct'] ), self::n( $clicks['prev'] ), self::n( $clicks['clicks'] ) ), $gsc_ui );
		}
		if ( $q && $q['seen']['p11_20'] >= self::PAGE_TWO_MIN ) {
			/* translators: %s: number of searches */
			$wins[] = self::item( 'page-two', 'win', 'rankings', sprintf( __( '%s searches sit on page 2 with 10+ impressions each; small fixes can lift them to page 1.', 'digispot-ai' ), self::n( $q['seen']['p11_20'] ) ), '/search-ai/keywords?tab=potential' );
		}
		if ( null !== ( $audit['delta_28d'] ?? null ) && $audit['delta_28d'] >= self::SCORE_UP_POINTS ) {
			/* translators: 1: points, 2: score */
			$wins[] = self::item( 'score-up', 'win', 'technical', sprintf( __( 'Audit score rose %1$s points in 28 days, to %2$s.', 'digispot-ai' ), self::n( $audit['delta_28d'] ), self::n( $audit['score'] ) ), '/seo-audit' );
		}
		if ( ! empty( $audit['analyzed'] ) && empty( $ctx['critical_pages'] ) && (int) ( $audit['score'] ?? 0 ) >= self::CLEAN_AUDIT_SCORE ) {
			/* translators: %s: score */
			$wins[] = self::item( 'clean-audit', 'win', 'technical', sprintf( __( 'No critical issues, and the audit score is %s.', 'digispot-ai' ), self::n( $audit['score'] ) ), '/seo-audit' );
		}
		if ( $ch && $ch['organic_share'] >= self::ORGANIC_STRONG && $ch['sessions'] >= self::SESSIONS_FLOOR ) {
			/* translators: %s: percent */
			$wins[] = self::item( 'organic-strong', 'win', 'traffic', sprintf( __( 'Organic search brings %s%% of visits.', 'digispot-ai' ), self::pct( $ch['organic_share'] ) ), $ga_ui );
		}
		if ( ( $ctx['non_brand_top3'] ?? 0 ) >= self::NON_BRAND_TOP3_MIN ) {
			/* translators: %s: number of searches */
			$wins[] = self::item( 'non-brand-top3', 'win', 'rankings', sprintf( __( '%s non-brand searches rank in the top 3.', 'digispot-ai' ), self::n( $ctx['non_brand_top3'] ) ), '/search-ai/keywords' );
		}

		$public = $o;
		unset( $public['_ctx'] );
		$extra = apply_filters( 'digispot_overview_summary_items', array(), $public );
		$add   = array( 'risk' => array(), 'win' => array() );
		foreach ( is_array( $extra ) ? array_slice( $extra, 0, self::MAX_ITEMS ) : array() as $e ) {
			$clean = self::clean_item( $e );
			if ( $clean && ! in_array( $clean['id'], self::RULE_IDS, true ) ) {
				$add[ $clean['type'] ][] = $clean;
			}
		}
		// Add-on items rank after the two most serious free risks and the first free win,
		// so they stay visible under the caps without pushing a site blocker down.
		array_splice( $risks, min( 2, count( $risks ) ), 0, $add['risk'] );
		array_splice( $wins, min( 1, count( $wins ) ), 0, $add['win'] );
		return array_merge( $risks, $wins );
	}

	/**
	 * Visible items: dismissed ids hidden, at most 4 risks, wins fill the rest, cap 6.
	 *
	 * @param array    $items     From items().
	 * @param string[] $dismissed Ids hidden by the owner.
	 */
	public static function select( array $items, array $dismissed ) {
		$risks = array();
		$wins  = array();
		foreach ( $items as $i ) {
			if ( in_array( $i['id'], $dismissed, true ) ) {
				continue;
			}
			if ( 'risk' === $i['type'] ) {
				if ( count( $risks ) < self::MAX_RISKS ) {
					$risks[] = $i;
				}
			} else {
				$wins[] = $i;
			}
		}
		return array_slice( array_merge( $risks, $wins ), 0, self::MAX_ITEMS );
	}

	private static function item( $id, $type, $topic, $text, $href ) {
		return array( 'id' => $id, 'type' => $type, 'topic' => $topic, 'text' => $text, 'href' => $href );
	}

	/** Shape-check an add-on summary item; null when it does not fit. */
	private static function clean_item( $e ) {
		if ( ! is_array( $e ) ) {
			return null;
		}
		$id    = sanitize_key( (string) ( $e['id'] ?? '' ) );
		$type  = (string) ( $e['type'] ?? '' );
		$topic = (string) ( $e['topic'] ?? '' );
		$text  = trim( wp_strip_all_tags( (string) ( $e['text'] ?? '' ) ) );
		if ( '' === $id || '' === $text || ! in_array( $type, self::TYPES, true ) || ! in_array( $topic, self::TOPICS, true ) ) {
			return null;
		}
		$href = isset( $e['href'] ) && is_string( $e['href'] ) && '' !== $e['href'] ? $e['href'] : null;
		return self::item( $id, $type, $topic, $text, $href );
	}

	private static function score( $severity, $reach ) {
		return self::SEVERITY[ $severity ] + min( 15, (int) round( log10( max( 0, (float) $reach ) + 1 ) * 5 ) );
	}

	private static function next_item( $id, $source, $severity, $text, $meta, $href, $reach, $score = null ) {
		return array(
			'id'       => $id,
			'source'   => $source,
			'severity' => $severity,
			'text'     => $text,
			'meta'     => $meta,
			'href'     => $href,
			'score'    => null !== $score ? (int) $score : self::score( $severity, $reach ),
		);
	}

	/**
	 * Up to six next steps, highest score first (ties by id).
	 */
	public function do_next( array $o ) {
		$ctx   = (array) ( $o['_ctx'] ?? array() );
		$items = array();

		foreach ( array_slice( (array) ( $ctx['checkers'] ?? array() ), 0, 4 ) as $c ) {
			$sev  = $c['critical_pages'] > 0 ? 'critical' : ( $c['min_score'] < 50 ? 'high' : 'medium' );
			$meta = '' !== $c['pack']
				/* translators: %s: audit pack name */
				? sprintf( __( 'Audit · %s', 'digispot-ai' ), $c['pack'] )
				: __( 'Audit', 'digispot-ai' );
			/* translators: 1: check name, 2: number of pages */
			$text    = sprintf( _n( '%1$s on %2$s page', '%1$s on %2$s pages', (int) $c['pages'], 'digispot-ai' ), $c['name'], self::n( $c['pages'] ) );
			$items[] = self::next_item( 'audit-' . sanitize_key( $c['id'] ), 'audit', $sev, $text, $meta, '/seo-audit/issues?issue=' . rawurlencode( $c['id'] ), $c['pages'] );
		}
		foreach ( array_slice( (array) ( $ctx['site_failing'] ?? array() ), 0, 3 ) as $r ) {
			$sev     = 'critical' === $r['severity'] ? 'critical' : ( $r['score'] < 50 ? 'high' : 'medium' );
			$text    = '' !== $r['message'] ? $r['message'] : $r['name'];
			$items[] = self::next_item( 'site-' . sanitize_key( $r['id'] ), 'site', $sev, $text, __( 'Site health', 'digispot-ai' ), '/seo-audit', 1 );
		}
		$pages = self::ok( $o['kpi']['pages'] ?? null );
		if ( $pages && ! empty( $pages['not_indexed'] ) ) {
			/* translators: %s: number of pages */
			$items[] = self::next_item( 'not-indexed', 'index', 'high', sprintf( _n( '%s page is not in Google\'s index', '%s pages are not in Google\'s index', (int) $pages['not_indexed'], 'digispot-ai' ), self::n( $pages['not_indexed'] ) ), __( 'Search Console · URL Inspection', 'digispot-ai' ), '/performance?tab=search-console&bucket=not_indexed', $pages['not_indexed'] );
		}
		if ( ! empty( $ctx['cannibal'] ) ) {
			/* translators: %s: number of searches */
			$items[] = self::next_item( 'cannibal', 'gsc', 'medium', sprintf( _n( '%s search is split between two or more of your pages', '%s searches are split between two or more of your pages', (int) $ctx['cannibal'], 'digispot-ai' ), self::n( $ctx['cannibal'] ) ), __( 'Search Console · 30 days', 'digispot-ai' ), '/performance?tab=search-console', $ctx['cannibal'] );
		}
		if ( ! empty( $ctx['decaying'] ) ) {
			/* translators: %s: number of pages */
			$items[] = self::next_item( 'decaying', 'gsc', 'medium', sprintf( _n( '%s page is losing clicks', '%s pages are losing clicks', (int) $ctx['decaying'], 'digispot-ai' ), self::n( $ctx['decaying'] ) ), __( 'Search Console · 28 days', 'digispot-ai' ), '/performance?tab=search-console', $ctx['decaying'] );
		}
		$st = self::ok( $o['across']['structure'] ?? null );
		if ( $st && $st['broken_links'] >= 1 ) {
			/* translators: %s: number of links */
			$items[] = self::next_item( 'broken-links', 'links', $st['broken_links'] >= self::BROKEN_HIGH ? 'high' : 'medium', sprintf( _n( '%s broken link on your pages', '%s broken links on your pages', (int) $st['broken_links'], 'digispot-ai' ), self::n( $st['broken_links'] ) ), __( 'Links', 'digispot-ai' ), '/seo-audit/links', $st['broken_links'] );
		}
		if ( $st && $st['orphans'] >= self::ORPHANS_MIN ) {
			/* translators: %s: number of pages */
			$items[] = self::next_item( 'orphans', 'links', 'low', sprintf( __( '%s pages have no internal links pointing to them', 'digispot-ai' ), self::n( $st['orphans'] ) ), __( 'Site structure', 'digispot-ai' ), '/seo-audit/structure', $st['orphans'] );
		}
		$events = self::ok( $o['kpi']['key_events'] ?? null );
		if ( $events && $events['sessions'] >= self::SESSIONS_FLOOR && 0 === (int) $events['key_events'] ) {
			$items[] = self::next_item( 'key-events', 'ga4', 'high', __( 'Set up key events so enquiries and bookings are counted', 'digispot-ai' ), __( 'Google Analytics', 'digispot-ai' ), '/performance?tab=analytics', 0, 96 );
		}

		$public = $o;
		unset( $public['_ctx'] );
		$extra = apply_filters( 'digispot_overview_do_next', array(), $public );
		foreach ( is_array( $extra ) ? array_slice( $extra, 0, self::MAX_DO_NEXT ) : array() as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$id   = sanitize_key( (string) ( $e['id'] ?? '' ) );
			$text = trim( wp_strip_all_tags( (string) ( $e['text'] ?? '' ) ) );
			$sev  = (string) ( $e['severity'] ?? '' );
			if ( '' === $id || '' === $text || ! isset( self::SEVERITY[ $sev ] ) ) {
				continue;
			}
			$items[] = array(
				'id'       => 'addon-' . $id,
				'source'   => 'addon',
				'severity' => $sev,
				'text'     => $text,
				'meta'     => trim( wp_strip_all_tags( (string) ( $e['meta'] ?? '' ) ) ),
				'href'     => isset( $e['href'] ) && is_string( $e['href'] ) ? $e['href'] : null,
				'score'    => isset( $e['score'] ) && is_numeric( $e['score'] ) ? min( 115, max( 0, (int) $e['score'] ) ) : self::score( $sev, 1 ),
			);
		}

		usort( $items, static function ( $a, $b ) {
			return $b['score'] <=> $a['score'] ?: strcmp( $a['id'], $b['id'] );
		} );
		return array_slice( $items, 0, self::MAX_DO_NEXT );
	}
}
