<?php
/**
 * Makes the generated XML sitemaps readable in a browser: a small CSS file
 * (sitemap.css) beside the XML files and an xml-stylesheet instruction in
 * each one. CSS on XML renders in every browser without running WordPress,
 * and search engines ignore it.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Digispot_Sitemap_Stylesheet {

	/** Bump when css() changes; updating sites rewrite the file and re-stamp the XML. */
	const VERSION = '1';

	const FILENAME = 'sitemap.css';

	/** First line of the file, used to tell whether it is current. */
	private static function marker(): string {
		return '/* digispot-sitemap-style ' . self::VERSION . ' */';
	}

	public static function css(): string {
		$heading = self::css_string( __( 'XML Sitemap', 'digispot-ai' ) );
		$intro   = self::css_string( __( 'This file helps search engines find your pages. Visitors don\'t need it.', 'digispot-ai' ) );
		$updated = self::css_string( __( 'Last updated: ', 'digispot-ai' ) );
		$image   = self::css_string( __( 'Image: ', 'digispot-ai' ) );

		$css = '@namespace image url(http://www.google.com/schemas/sitemap-image/1.1);
@namespace news url(http://www.google.com/schemas/sitemap-news/0.9);
@namespace video url(http://www.google.com/schemas/sitemap-video/1.1);
urlset, sitemapindex {
	display: block;
	max-width: 1100px;
	margin: 0 auto;
	padding: 32px 16px;
	background: #f6f7f7;
	color: #1e1e1e;
	font: 13px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
}
urlset::before, sitemapindex::before {
	content: "{heading}\A {intro}";
	white-space: pre-wrap;
	display: block;
	margin: 0 0 20px;
	color: #50575e;
}
urlset::first-line, sitemapindex::first-line {
	font-size: 20px;
	font-weight: 600;
	color: #1e1e1e;
}
url, sitemap {
	display: block;
	margin: 0 0 8px;
	padding: 10px 14px;
	background: #fff;
	border: 1px solid #dcdcde;
	border-radius: 4px;
}
loc {
	display: block;
	color: #2271b1;
	font-weight: 500;
	word-break: break-all;
}
lastmod {
	display: block;
	color: #50575e;
	font-size: 12px;
}
lastmod::before { content: "{updated}"; }
changefreq, priority, news|news, video|video, image|title, image|caption { display: none; }
image|image { display: block; margin-top: 4px; }
image|loc { color: #50575e; font-weight: 400; font-size: 12px; }
image|loc::before { content: "{image}"; }
';

		return self::marker() . "\n" . strtr(
			$css,
			array(
				'{heading}' => $heading,
				'{intro}'   => $intro,
				'{updated}' => $updated,
				'{image}'   => $image,
			)
		);
	}

	/** Write sitemap.css into $dir when missing or out of date. */
	public static function ensure_file( string $dir ): void {
		$path = trailingslashit( $dir ) . self::FILENAME;
		if ( is_readable( $path ) ) {
			$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read one line of our own file.
			$first  = $handle ? trim( (string) fgets( $handle ) ) : '';
			if ( $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			if ( $first === self::marker() ) {
				return;
			}
		}
		if ( false === file_put_contents( $path, self::css() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- static asset beside the generated sitemaps.
			Digispot_Logger::error( 'Digispot AI: could not write sitemap.css (check uploads folder permissions). Sitemaps still work.' );
		}
	}

	/** Point the document at sitemap.css (relative, so always same origin as the XML). */
	public static function add_pi( DOMDocument $doc ): void {
		if ( ! $doc->documentElement ) {
			return;
		}
		foreach ( $doc->childNodes as $node ) {
			if ( $node instanceof DOMProcessingInstruction && 'xml-stylesheet' === $node->target ) {
				return;
			}
		}
		$pi = $doc->createProcessingInstruction( 'xml-stylesheet', 'type="text/css" href="' . self::FILENAME . '"' );
		$doc->insertBefore( $pi, $doc->documentElement );
	}

	/** Quote-safe CSS string body. */
	private static function css_string( string $text ): string {
		return str_replace( array( '\\', '"', "\n", "\r" ), array( '\\\\', '\\"', '\\A ', '' ), $text );
	}
}
