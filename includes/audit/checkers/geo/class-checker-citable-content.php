<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Citable Content Checker (1.0.1, GEO pack)
 *
 * Facts/figures backed by a link to an authoritative source are what AI
 * answer engines prefer to cite. Info-only (R4).
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Citable_Content extends Digispot_Checker_Base {

	const AUTHORITATIVE = '/\.gov\b|\.edu\b|\.org\b|wikipedia|who\.int|nih\.gov|pubmed/i';

	public function __construct() {
		$this->id       = 'citable_content';
		$this->name     = __( 'Citable Content', 'digispot-ai' );
		$this->category = 'content';
		$this->weight   = 1;
	}

	public function pack() {
		return 'geo';
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-text-analyzer.php';
		require_once dirname( __DIR__, 2 ) . '/lib/class-link-parser.php';

		$content = $this->get_post_content( $post_id );
		$facts   = Digispot_Text_Analyzer::number_facts( $content );

		if ( count( $facts ) < 3 ) {
			return $this->not_applicable( __( 'Not enough statistics on this page to check citations', 'digispot-ai' ) );
		}

		$html  = $this->main_html( $post_id );
		$links = Digispot_Link_Parser::external( Digispot_Link_Parser::from_html( $html, home_url() ) );

		$authoritative = 0;
		foreach ( $links as $link ) {
			if ( preg_match( self::AUTHORITATIVE, $link['href'] ) ) {
				$authoritative++;
			}
		}

		if ( $authoritative > 0 ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => sprintf( /* translators: %s: authoritative */ __( 'Statistics are backed by %s authoritative source link(s)', 'digispot-ai' ), $authoritative ),
				'evidence' => array( 'facts' => count( $facts ), 'authoritative_links' => $authoritative ),
			) );
		}

		return $this->finding( array(
			'severity'       => 'info',
			'score'          => 70,
			'message'        => sprintf( /* translators: %s: facts */ __( '%s statistic(s) found with no link to an authoritative source', 'digispot-ai' ), count( $facts ) ),
			'recommendation' => __( 'Link facts and figures to an authoritative source (.gov, .edu, a major health/reference body) -- AI answer engines prefer content they can verify.', 'digispot-ai' ),
			'evidence'       => array( 'facts' => count( $facts ) ),
		) );
	}
}
