<?php
/**
 * Titles & meta: the variable catalogue and the recommended templates.
 *
 * Recommended templates are what the settings screen offers; they only take
 * effect once the owner saves them for a page type, so a site updating from
 * 1.0.0 keeps exactly the titles it had.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Every template variable: name => [label, where it works]. Scope `image`
 * variables only have a value in image alt/title templates.
 *
 * @return array<string, array{label:string, scope:string}>
 */
function digispot_titles_meta_variables(): array {
	$any      = 'any';
	$singular = 'singular';
	$archive  = 'archive';
	return array(
		'title'            => array( __( 'Title of the post, page, term or archive', 'digispot-ai' ), $any ),
		'sitename'         => array( __( 'Site title', 'digispot-ai' ), $any ),
		'sitedesc'         => array( __( 'Site tagline', 'digispot-ai' ), $any ),
		'sep'              => array( __( 'Separator', 'digispot-ai' ), $any ),
		'page'             => array( __( '"Page 2 of 5" on paged lists and split posts, empty on page 1', 'digispot-ai' ), $any ),
		'pagenumber'       => array( __( 'Current page number', 'digispot-ai' ), $any ),
		'pagetotal'        => array( __( 'Number of pages', 'digispot-ai' ), $any ),
		'excerpt'          => array( __( 'Excerpt, or the start of the content when there is none', 'digispot-ai' ), $singular ),
		'excerpt_only'     => array( __( 'Excerpt only (empty when there is none)', 'digispot-ai' ), $singular ),
		'post_content'     => array( __( 'Start of the content (30 words)', 'digispot-ai' ), $singular ),
		'category'         => array( __( 'Primary category', 'digispot-ai' ), $singular ),
		'tag'              => array( __( 'First tag', 'digispot-ai' ), $singular ),
		'focuskw'          => array( __( 'Focus keyword', 'digispot-ai' ), $singular ),
		'parent_title'     => array( __( 'Parent page title', 'digispot-ai' ), $singular ),
		'date'             => array( __( 'Publish date, or the date of a date archive', 'digispot-ai' ), $any ),
		'modified'         => array( __( 'Last modified date', 'digispot-ai' ), $singular ),
		'id'               => array( __( 'Post ID', 'digispot-ai' ), $singular ),
		'author'           => array( __( 'Author name', 'digispot-ai' ), $any ),
		'author_description' => array( __( 'Author biography', 'digispot-ai' ), $archive ),
		'term_title'       => array( __( 'Category, tag or term name', 'digispot-ai' ), $archive ),
		'term_description' => array( __( 'Category, tag or term description', 'digispot-ai' ), $archive ),
		'pt_single'        => array( __( 'Post type name (singular)', 'digispot-ai' ), $any ),
		'pt_plural'        => array( __( 'Post type name (plural)', 'digispot-ai' ), $any ),
		'searchphrase'     => array( __( 'Search terms', 'digispot-ai' ), $archive ),
		'currentyear'      => array( __( 'Current year', 'digispot-ai' ), $any ),
		'currentmonth'     => array( __( 'Current month', 'digispot-ai' ), $any ),
		'currenttime'      => array( __( 'Current date', 'digispot-ai' ), $any ),
		'customfield(key)' => array( __( 'Value of the custom field "key"', 'digispot-ai' ), $singular ),
		// Image alt/title templates only (Digispot_Image_SEO); empty elsewhere.
		'image_name'       => array( __( 'Image file name, made readable (empty for camera names such as IMG_2034)', 'digispot-ai' ), 'image' ),
		'image_title'      => array( __( 'Image title from the media library', 'digispot-ai' ), 'image' ),
	);
}

/**
 * Recommended settings for an object id (see Digispot_Template_Store::objects()).
 *
 * @return array{title:string, description:string, noindex:bool, nofollow:bool}
 */
function digispot_titles_meta_recommended( string $object ): array {
	$base = array(
		'title'       => '%title% %sep% %sitename%',
		'description' => '',
		'noindex'     => false,
		'nofollow'    => false,
	);
	if ( 0 === strpos( $object, 'pt_' ) ) {
		$base['description'] = '%excerpt%';
		if ( 'pt_attachment' === $object ) {
			$base['noindex'] = true;
		}
	} elseif ( 0 === strpos( $object, 'tax_' ) ) {
		$base['title']       = '%term_title% %page% %sep% %sitename%';
		$base['description'] = '%term_description%';
		// Tags and formats rarely deserve their own search results.
		$base['noindex'] = in_array( $object, array( 'tax_post_tag', 'tax_post_format' ), true );
	} elseif ( 0 === strpos( $object, 'pta_' ) ) {
		$base['title'] = '%pt_plural% %page% %sep% %sitename%';
	} else {
		switch ( $object ) {
			case 'home':
				$base['title']       = '%sitename% %page% %sep% %sitedesc%';
				$base['description'] = '%sitedesc%';
				break;
			case 'author':
				$base['title']       = '%author% %page% %sep% %sitename%';
				$base['description'] = '%author_description%';
				break;
			case 'date':
				$base['title']   = '%date% %page% %sep% %sitename%';
				$base['noindex'] = true;
				break;
			case 'search':
				/* translators: %searchphrase% and %sep% are template variables; keep them as they are. */
				$base['title']   = __( 'Search results for %searchphrase% %page% %sep% %sitename%', 'digispot-ai' ); // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- %…% template variables, not sprintf placeholders.
				$base['noindex'] = true;
				break;
			case '404':
				/* translators: %sep% and %sitename% are template variables; keep them as they are. */
				$base['title'] = __( 'Page not found %sep% %sitename%', 'digispot-ai' ); // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- %…% template variables, not sprintf placeholders.
				break;
		}
	}
	return $base;
}
