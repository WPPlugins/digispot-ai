<?php
/**
 * Schema type registry and builders.
 *
 * One place that knows every schema.org type a page can be assigned: its
 * label, its editable fields (what the builder UI renders and what the AI
 * filler is asked for), which fields fill themselves from the post
 * (`auto`), and how the JSON-LD node is built. Builders run on every page
 * view from the post plus the `_digispot_schema_fields` post-meta blob, so
 * auto-mapped values (title, dates, featured image, price) never go stale;
 * only what an editor types is stored.
 *
 * Linking nodes into one @graph (WebPage, author, site entity) is
 * Digispot_Schema_Graph's job; a builder returns one self-contained node.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

class Digispot_Schema_Types {

    /** Types the AI filler can supply field values for (content-dependent types). */
    const SUPPORTED = array( 'FAQPage', 'HowTo', 'Recipe', 'Event', 'Course', 'Service' );

    /** WebPage and its page-role subtypes. */
    const WEBPAGE_TYPES = array( 'WebPage', 'AboutPage', 'ContactPage', 'ProfilePage', 'CollectionPage', 'ItemPage', 'MedicalWebPage', 'CheckoutPage', 'SearchResultsPage' );

    /** Article family: share one builder and link to the author entity. */
    const ARTICLE_TYPES = array( 'Article', 'BlogPosting', 'NewsArticle' );

    /** @var array<string,array>|null */
    private static $definitions = null;

    /**
     * Every assignable type.
     *
     * Field shape: key, label, type (text|textarea|url|image|date|datetime|
     * duration|number|select|list|repeater), optional auto (token resolved
     * by auto_value()), required, options (select), fields (repeater
     * sub-fields), hint (English; reused verbatim in the AI prompt).
     *
     * @return array<string,array{label:string,group:string,rich:bool,fields:array}>
     */
    public static function definitions() {
        if ( null !== self::$definitions ) {
            return self::$definitions;
        }

        $name  = array( 'key' => 'name', 'label' => __( 'Name', 'digispot-ai' ), 'type' => 'text', 'auto' => 'post_title' );
        $desc  = array( 'key' => 'description', 'label' => __( 'Description', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'excerpt', 'hint' => 'One-sentence summary.' );
        $image = array( 'key' => 'image', 'label' => __( 'Image URL', 'digispot-ai' ), 'type' => 'image', 'auto' => 'featured_image' );
        $price = array(
            array( 'key' => 'price', 'label' => __( 'Price', 'digispot-ai' ), 'type' => 'number', 'auto' => 'wc_price' ),
            array( 'key' => 'priceCurrency', 'label' => __( 'Currency (ISO 4217)', 'digispot-ai' ), 'type' => 'text', 'auto' => 'currency' ),
        );
        $rating = array(
            array( 'key' => 'ratingValue', 'label' => __( 'Average rating', 'digispot-ai' ), 'type' => 'number', 'auto' => 'wc_rating' ),
            array( 'key' => 'reviewCount', 'label' => __( 'Number of reviews', 'digispot-ai' ), 'type' => 'number', 'auto' => 'wc_review_count' ),
        );
        $article = array(
            array( 'key' => 'headline', 'label' => __( 'Headline', 'digispot-ai' ), 'type' => 'text', 'auto' => 'post_title' ),
            $desc,
            $image,
            array( 'key' => 'datePublished', 'label' => __( 'Published', 'digispot-ai' ), 'type' => 'datetime', 'auto' => 'date_published' ),
            array( 'key' => 'dateModified', 'label' => __( 'Last updated', 'digispot-ai' ), 'type' => 'datetime', 'auto' => 'date_modified' ),
            array( 'key' => 'author_name', 'label' => __( 'Author name', 'digispot-ai' ), 'type' => 'text', 'auto' => 'author_name' ),
        );
        $webpage = array( $name, $desc, $image );

        $defs = array(
            'Article'     => array( 'label' => __( 'Article', 'digispot-ai' ), 'group' => 'content', 'rich' => true, 'fields' => $article ),
            'BlogPosting' => array( 'label' => __( 'Blog post', 'digispot-ai' ), 'group' => 'content', 'rich' => true, 'fields' => $article ),
            'NewsArticle' => array( 'label' => __( 'News article', 'digispot-ai' ), 'group' => 'content', 'rich' => true, 'fields' => $article ),

            'WebPage'        => array( 'label' => __( 'Web page', 'digispot-ai' ), 'group' => 'page', 'rich' => false, 'fields' => $webpage ),
            'AboutPage'      => array( 'label' => __( 'About page', 'digispot-ai' ), 'group' => 'page', 'rich' => false, 'fields' => $webpage ),
            'ContactPage'    => array( 'label' => __( 'Contact page', 'digispot-ai' ), 'group' => 'page', 'rich' => false, 'fields' => $webpage ),
            'ProfilePage'    => array( 'label' => __( 'Profile page', 'digispot-ai' ), 'group' => 'page', 'rich' => false, 'fields' => $webpage ),
            'CollectionPage' => array( 'label' => __( 'Collection page', 'digispot-ai' ), 'group' => 'page', 'rich' => false, 'fields' => $webpage ),
            'ItemPage'       => array( 'label' => __( 'Item page', 'digispot-ai' ), 'group' => 'page', 'rich' => false, 'fields' => $webpage ),
            'MedicalWebPage' => array(
                'label'  => __( 'Medical page', 'digispot-ai' ),
                'group'  => 'page',
                'rich'   => false,
                'fields' => array_merge(
                    $webpage,
                    array(
                        array( 'key' => 'lastReviewed', 'label' => __( 'Medically reviewed on', 'digispot-ai' ), 'type' => 'date' ),
                        array( 'key' => 'reviewedBy', 'label' => __( 'Reviewed by', 'digispot-ai' ), 'type' => 'text' ),
                    )
                ),
            ),

            'Product' => array(
                'label'  => __( 'Product', 'digispot-ai' ),
                'group'  => 'commerce',
                'rich'   => true,
                'fields' => array_merge(
                    array( $name, $desc, $image ),
                    array(
                        array( 'key' => 'sku', 'label' => __( 'SKU', 'digispot-ai' ), 'type' => 'text', 'auto' => 'wc_sku' ),
                        array( 'key' => 'brand', 'label' => __( 'Brand', 'digispot-ai' ), 'type' => 'text', 'auto' => 'brand' ),
                        array( 'key' => 'gtin', 'label' => __( 'GTIN / EAN / UPC', 'digispot-ai' ), 'type' => 'text', 'auto' => 'gtin' ),
                        array( 'key' => 'mpn', 'label' => __( 'MPN', 'digispot-ai' ), 'type' => 'text', 'auto' => 'mpn' ),
                    ),
                    $price,
                    array(
                        array( 'key' => 'availability', 'label' => __( 'Availability', 'digispot-ai' ), 'type' => 'select', 'auto' => 'wc_availability', 'options' => array( 'InStock', 'OutOfStock', 'PreOrder', 'BackOrder', 'Discontinued', 'LimitedAvailability' ) ),
                        array( 'key' => 'priceValidUntil', 'label' => __( 'Price valid until', 'digispot-ai' ), 'type' => 'date', 'auto' => 'wc_sale_end' ),
                        array( 'key' => 'itemCondition', 'label' => __( 'Condition', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'NewCondition', 'UsedCondition', 'RefurbishedCondition', 'DamagedCondition' ) ),
                    ),
                    $rating
                ),
            ),
            'Review' => array(
                'label'  => __( 'Review', 'digispot-ai' ),
                'group'  => 'commerce',
                'rich'   => true,
                'fields' => array(
                    array( 'key' => 'itemReviewed', 'label' => __( 'Item reviewed', 'digispot-ai' ), 'type' => 'text', 'required' => true ),
                    array( 'key' => 'itemReviewedType', 'label' => __( 'Item type', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'Product', 'Book', 'Course', 'Event', 'LocalBusiness', 'Movie', 'Organization', 'Recipe', 'SoftwareApplication', 'Game' ) ),
                    array( 'key' => 'ratingValue', 'label' => __( 'Rating', 'digispot-ai' ), 'type' => 'number', 'required' => true ),
                    array( 'key' => 'bestRating', 'label' => __( 'Best possible rating', 'digispot-ai' ), 'type' => 'number' ),
                    array( 'key' => 'reviewBody', 'label' => __( 'Summary', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'excerpt' ),
                    array( 'key' => 'author_name', 'label' => __( 'Reviewer', 'digispot-ai' ), 'type' => 'text', 'auto' => 'author_name' ),
                ),
            ),
            'SoftwareApplication' => array(
                'label'  => __( 'Software app', 'digispot-ai' ),
                'group'  => 'commerce',
                'rich'   => true,
                'fields' => array_merge(
                    array( $name, $desc ),
                    array(
                        array( 'key' => 'applicationCategory', 'label' => __( 'Category', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'BusinessApplication', 'DeveloperApplication', 'EducationalApplication', 'FinanceApplication', 'GameApplication', 'HealthApplication', 'LifestyleApplication', 'MultimediaApplication', 'SecurityApplication', 'UtilitiesApplication' ) ),
                        array( 'key' => 'operatingSystem', 'label' => __( 'Operating system', 'digispot-ai' ), 'type' => 'text' ),
                    ),
                    $price,
                    $rating
                ),
            ),
            'Book' => array(
                'label'  => __( 'Book', 'digispot-ai' ),
                'group'  => 'content',
                'rich'   => false,
                'fields' => array(
                    $name,
                    $desc,
                    $image,
                    array( 'key' => 'author_name', 'label' => __( 'Author', 'digispot-ai' ), 'type' => 'text', 'auto' => 'author_name' ),
                    array( 'key' => 'isbn', 'label' => __( 'ISBN', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'numberOfPages', 'label' => __( 'Pages', 'digispot-ai' ), 'type' => 'number' ),
                    array( 'key' => 'bookFormat', 'label' => __( 'Format', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'Hardcover', 'Paperback', 'EBook', 'AudiobookFormat', 'GraphicNovel' ) ),
                    array( 'key' => 'publisher_name', 'label' => __( 'Publisher', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'datePublished', 'label' => __( 'Published', 'digispot-ai' ), 'type' => 'date' ),
                ),
            ),
            'JobPosting' => array(
                'label'  => __( 'Job posting', 'digispot-ai' ),
                'group'  => 'business',
                'rich'   => true,
                'fields' => array(
                    array( 'key' => 'title', 'label' => __( 'Job title', 'digispot-ai' ), 'type' => 'text', 'auto' => 'post_title' ),
                    array( 'key' => 'description', 'label' => __( 'Description', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'content' ),
                    array( 'key' => 'datePosted', 'label' => __( 'Date posted', 'digispot-ai' ), 'type' => 'date', 'auto' => 'date_published' ),
                    array( 'key' => 'validThrough', 'label' => __( 'Apply before', 'digispot-ai' ), 'type' => 'date' ),
                    array( 'key' => 'employmentType', 'label' => __( 'Employment type', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'FULL_TIME', 'PART_TIME', 'CONTRACTOR', 'TEMPORARY', 'INTERN', 'VOLUNTEER', 'PER_DIEM', 'OTHER' ) ),
                    array( 'key' => 'hiringOrganization', 'label' => __( 'Hiring organisation', 'digispot-ai' ), 'type' => 'text', 'auto' => 'site_name' ),
                    array( 'key' => 'remote', 'label' => __( 'Work location', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'onsite', 'remote' ) ),
                    array( 'key' => 'streetAddress', 'label' => __( 'Street address', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'addressLocality', 'label' => __( 'City', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'addressRegion', 'label' => __( 'State / region', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'postalCode', 'label' => __( 'Postal code', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'addressCountry', 'label' => __( 'Country (ISO code)', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'salary', 'label' => __( 'Salary', 'digispot-ai' ), 'type' => 'number' ),
                    array( 'key' => 'salaryCurrency', 'label' => __( 'Salary currency', 'digispot-ai' ), 'type' => 'text', 'auto' => 'currency' ),
                    array( 'key' => 'salaryUnit', 'label' => __( 'Salary per', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'HOUR', 'DAY', 'WEEK', 'MONTH', 'YEAR' ) ),
                ),
            ),
            'VideoObject' => array(
                'label'  => __( 'Video', 'digispot-ai' ),
                'group'  => 'content',
                'rich'   => true,
                'fields' => array(
                    $name,
                    $desc,
                    array( 'key' => 'thumbnailUrl', 'label' => __( 'Thumbnail URL', 'digispot-ai' ), 'type' => 'image', 'auto' => 'featured_image' ),
                    array( 'key' => 'uploadDate', 'label' => __( 'Upload date', 'digispot-ai' ), 'type' => 'datetime', 'auto' => 'date_published' ),
                    array( 'key' => 'embedUrl', 'label' => __( 'Video URL (YouTube, Vimeo or file)', 'digispot-ai' ), 'type' => 'url', 'auto' => 'first_video' ),
                    array( 'key' => 'duration', 'label' => __( 'Duration (ISO 8601, e.g. PT4M30S)', 'digispot-ai' ), 'type' => 'duration' ),
                ),
            ),
            'Person' => array(
                'label'  => __( 'Person', 'digispot-ai' ),
                'group'  => 'business',
                'rich'   => false,
                'fields' => array(
                    $name,
                    $desc,
                    $image,
                    array( 'key' => 'jobTitle', 'label' => __( 'Job title', 'digispot-ai' ), 'type' => 'text' ),
                    array( 'key' => 'worksFor', 'label' => __( 'Works for', 'digispot-ai' ), 'type' => 'text', 'auto' => 'site_name' ),
                    array( 'key' => 'sameAs', 'label' => __( 'Profiles (LinkedIn, X, Wikipedia…)', 'digispot-ai' ), 'type' => 'list', 'item' => 'url' ),
                ),
            ),

            'FAQPage' => array(
                'label'  => __( 'FAQ', 'digispot-ai' ),
                'group'  => 'rich',
                'rich'   => true,
                'fields' => array(
                    array(
                        'key'      => 'questions',
                        'label'    => __( 'Questions', 'digispot-ai' ),
                        'type'     => 'repeater',
                        'required' => true,
                        'hint'     => 'Array of {question, answer} objects. Only questions actually answered in the page content. Do not invent FAQs.',
                        'fields'   => array(
                            array( 'key' => 'question', 'label' => __( 'Question', 'digispot-ai' ), 'type' => 'text' ),
                            array( 'key' => 'answer', 'label' => __( 'Answer', 'digispot-ai' ), 'type' => 'textarea' ),
                        ),
                    ),
                ),
            ),
            'HowTo' => array(
                'label'  => __( 'How-to', 'digispot-ai' ),
                'group'  => 'rich',
                'rich'   => true,
                'fields' => array(
                    array( 'key' => 'description', 'label' => __( 'Description', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'excerpt', 'hint' => 'One-sentence summary of what the reader will accomplish.' ),
                    array( 'key' => 'totalTime', 'label' => __( 'Total time (ISO 8601, e.g. PT30M)', 'digispot-ai' ), 'type' => 'duration', 'hint' => 'ISO 8601 duration, e.g. PT30M. Only if the page states a time.' ),
                    array(
                        'key'      => 'steps',
                        'label'    => __( 'Steps', 'digispot-ai' ),
                        'type'     => 'repeater',
                        'required' => true,
                        'hint'     => 'Ordered array of {name, text} objects, one per step described on the page.',
                        'fields'   => array(
                            array( 'key' => 'name', 'label' => __( 'Step title', 'digispot-ai' ), 'type' => 'text' ),
                            array( 'key' => 'text', 'label' => __( 'Instructions', 'digispot-ai' ), 'type' => 'textarea' ),
                        ),
                    ),
                ),
            ),
            'Recipe' => array(
                'label'  => __( 'Recipe', 'digispot-ai' ),
                'group'  => 'rich',
                'rich'   => true,
                'fields' => array(
                    array( 'key' => 'description', 'label' => __( 'Description', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'excerpt', 'hint' => 'One-sentence summary of the dish.' ),
                    array( 'key' => 'ingredients', 'label' => __( 'Ingredients', 'digispot-ai' ), 'type' => 'list', 'required' => true, 'hint' => 'Array of ingredient strings exactly as listed on the page.' ),
                    array( 'key' => 'instructions', 'label' => __( 'Instructions', 'digispot-ai' ), 'type' => 'list', 'required' => true, 'hint' => 'Ordered array of instruction step strings.' ),
                    array( 'key' => 'prepTime', 'label' => __( 'Prep time (ISO 8601)', 'digispot-ai' ), 'type' => 'duration', 'hint' => 'ISO 8601 duration, e.g. PT15M.' ),
                    array( 'key' => 'cookTime', 'label' => __( 'Cook time (ISO 8601)', 'digispot-ai' ), 'type' => 'duration', 'hint' => 'ISO 8601 duration, e.g. PT1H.' ),
                    array( 'key' => 'totalTime', 'label' => __( 'Total time (ISO 8601)', 'digispot-ai' ), 'type' => 'duration', 'hint' => 'ISO 8601 duration.' ),
                    array( 'key' => 'recipeYield', 'label' => __( 'Yield', 'digispot-ai' ), 'type' => 'text', 'hint' => 'Servings or quantity, e.g. "4 servings".' ),
                    array( 'key' => 'recipeCategory', 'label' => __( 'Category', 'digispot-ai' ), 'type' => 'text', 'hint' => 'e.g. Dessert, Main course.' ),
                    array( 'key' => 'recipeCuisine', 'label' => __( 'Cuisine', 'digispot-ai' ), 'type' => 'text', 'hint' => 'e.g. Italian, South Indian.' ),
                ),
            ),
            'Event' => array(
                'label'  => __( 'Event', 'digispot-ai' ),
                'group'  => 'rich',
                'rich'   => true,
                'fields' => array(
                    array( 'key' => 'startDate', 'label' => __( 'Starts', 'digispot-ai' ), 'type' => 'datetime', 'required' => true, 'hint' => 'ISO 8601 date-time, e.g. 2026-03-14T19:00:00+05:30. Only if the page states a date.' ),
                    array( 'key' => 'endDate', 'label' => __( 'Ends', 'digispot-ai' ), 'type' => 'datetime', 'hint' => 'ISO 8601 date-time.' ),
                    array( 'key' => 'eventStatus', 'label' => __( 'Status', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'EventScheduled', 'EventCancelled', 'EventPostponed', 'EventRescheduled' ), 'hint' => 'One of: EventScheduled, EventCancelled, EventPostponed, EventRescheduled.' ),
                    array( 'key' => 'eventAttendanceMode', 'label' => __( 'Attendance', 'digispot-ai' ), 'type' => 'select', 'options' => array( 'OfflineEventAttendanceMode', 'OnlineEventAttendanceMode', 'MixedEventAttendanceMode' ), 'hint' => 'One of: OfflineEventAttendanceMode, OnlineEventAttendanceMode, MixedEventAttendanceMode.' ),
                    array( 'key' => 'location_name', 'label' => __( 'Venue', 'digispot-ai' ), 'type' => 'text', 'hint' => 'Venue name as written on the page.' ),
                    array( 'key' => 'location_address', 'label' => __( 'Venue address', 'digispot-ai' ), 'type' => 'text', 'hint' => 'Full venue address as written on the page.' ),
                    array( 'key' => 'description', 'label' => __( 'Description', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'excerpt', 'hint' => 'One-sentence summary of the event.' ),
                ),
            ),
            'Course' => array(
                'label'  => __( 'Course', 'digispot-ai' ),
                'group'  => 'rich',
                'rich'   => true,
                'fields' => array(
                    array( 'key' => 'description', 'label' => __( 'Description', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'excerpt', 'required' => true, 'hint' => 'What the course teaches, in one or two sentences.' ),
                    array( 'key' => 'provider', 'label' => __( 'Provider', 'digispot-ai' ), 'type' => 'text', 'auto' => 'site_name', 'hint' => 'Organization offering the course, if named on the page.' ),
                ),
            ),
            'Service' => array(
                'label'  => __( 'Service', 'digispot-ai' ),
                'group'  => 'business',
                'rich'   => false,
                'fields' => array(
                    array( 'key' => 'description', 'label' => __( 'Description', 'digispot-ai' ), 'type' => 'textarea', 'auto' => 'excerpt', 'required' => true, 'hint' => 'What the service is, in one or two sentences.' ),
                    array( 'key' => 'serviceType', 'label' => __( 'Service type', 'digispot-ai' ), 'type' => 'text', 'hint' => 'The specific service offered, e.g. "Dental Implants".' ),
                    array( 'key' => 'areaServed', 'label' => __( 'Area served', 'digispot-ai' ), 'type' => 'text', 'hint' => 'Geographic area served, if stated on the page.' ),
                    array( 'key' => 'provider', 'label' => __( 'Provider', 'digispot-ai' ), 'type' => 'text', 'auto' => 'site_name', 'hint' => 'Business providing the service, if named on the page.' ),
                ),
            ),
        );

        /**
         * Filters the schema type registry.
         *
         * @param array $defs Type => definition.
         */
        self::$definitions = apply_filters( 'digispot_schema_types', $defs );
        return self::$definitions;
    }

    /** @return string[] Every type a page or template may be assigned. */
    public static function assignable() {
        return array_values( array_diff( array_keys( self::definitions() ), array( 'CheckoutPage', 'SearchResultsPage' ) ) );
    }

    /** Whether $type is in the registry. */
    public static function is_known( $type ) {
        return is_string( $type ) && isset( self::definitions()[ $type ] );
    }

    /** The field definitions of one type (empty for an unknown type). */
    public static function fields_for( $type ) {
        $defs = self::definitions();
        return isset( $defs[ $type ] ) ? $defs[ $type ]['fields'] : array();
    }

    /** Default type for a post when nothing else chose one. */
    public static function default_for_post_type( $post_type ) {
        $defaults = array( 'post' => 'Article', 'page' => 'WebPage', 'product' => 'Product' );
        return isset( $defaults[ $post_type ] ) ? $defaults[ $post_type ] : 'WebPage';
    }

    /**
     * Field specs for the AI filler, derived from the registry so the form
     * and the prompt can never ask for different things.
     *
     * @return array{required:string[], optional:string[], hints:array<string,string>}|null
     */
    public static function field_spec( $type ) {
        if ( ! in_array( $type, self::SUPPORTED, true ) ) {
            return null;
        }
        $spec = array( 'required' => array(), 'optional' => array(), 'hints' => array() );
        foreach ( self::fields_for( $type ) as $field ) {
            $spec[ ! empty( $field['required'] ) ? 'required' : 'optional' ][] = $field['key'];
            $spec['hints'][ $field['key'] ] = isset( $field['hint'] ) ? $field['hint'] : $field['label'];
        }
        return $spec;
    }

    /**
     * Check a built schema for the emptiness that makes it invalid.
     *
     * Builders always return a well-formed array; what breaks Rich Results is
     * a required value coming back empty because nothing filled it. Callers
     * refuse the save rather than publish markup Google will reject.
     *
     * @param array $schema Built JSON-LD array.
     * @return string[] Human-readable problems; empty means valid.
     */
    public static function validate( $schema ) {
        $problems = array();
        if ( ! is_array( $schema ) || empty( $schema['@type'] ) ) {
            return array( __( 'Schema is missing an @type.', 'digispot-ai' ) );
        }

        switch ( $schema['@type'] ) {
            case 'FAQPage':
                if ( empty( $schema['mainEntity'] ) ) {
                    $problems[] = __( 'FAQPage has no questions. Add a visible FAQ section on the page (questions and answers a reader can see), then generate again. FAQPage cannot be invented from a homepage with no Q&A — use Service instead.', 'digispot-ai' );
                }
                break;
            case 'HowTo':
                if ( empty( $schema['step'] ) ) {
                    $problems[] = __( 'HowTo has no steps. Add at least one step described on the page.', 'digispot-ai' );
                }
                break;
            case 'Recipe':
                if ( empty( $schema['recipeIngredient'] ) ) {
                    $problems[] = __( 'Recipe has no ingredients.', 'digispot-ai' );
                }
                if ( empty( $schema['recipeInstructions'] ) ) {
                    $problems[] = __( 'Recipe has no instructions.', 'digispot-ai' );
                }
                break;
            case 'Event':
                if ( empty( $schema['startDate'] ) ) {
                    $problems[] = __( 'Event has no start date.', 'digispot-ai' );
                }
                break;
            case 'Review':
                if ( empty( $schema['itemReviewed']['name'] ) || empty( $schema['reviewRating']['ratingValue'] ) ) {
                    $problems[] = __( 'A review needs the item reviewed and a rating.', 'digispot-ai' );
                }
                break;
        }

        return $problems;
    }

    /**
     * Narrow a raw field blob to the keys the type understands, sanitized by
     * each field's kind. Also the boundary for AI output and REST input:
     * nothing outside the registry reaches post meta.
     *
     * @param string $type   schema.org @type.
     * @param array  $fields Raw fields.
     * @return array Filtered fields.
     */
    public static function filter_fields( $type, $fields ) {
        if ( ! self::is_known( $type ) || ! is_array( $fields ) ) {
            return array();
        }
        $out = array();
        foreach ( self::fields_for( $type ) as $field ) {
            $key = $field['key'];
            if ( ! isset( $fields[ $key ] ) ) {
                continue;
            }
            $value = self::sanitize_field( $field, $fields[ $key ] );
            if ( '' === $value || array() === $value || null === $value ) {
                continue;
            }
            $out[ $key ] = $value;
        }
        return $out;
    }

    /**
     * Sanitize one value by its field definition.
     *
     * @param array $field Field definition.
     * @param mixed $value Raw value.
     * @return mixed
     */
    private static function sanitize_field( array $field, $value ) {
        $kind = isset( $field['type'] ) ? $field['type'] : 'text';

        if ( 'repeater' === $kind ) {
            if ( ! is_array( $value ) ) {
                return array();
            }
            $rows = array();
            foreach ( array_slice( array_values( $value ), 0, 100 ) as $row ) {
                if ( is_string( $row ) ) {
                    $row = array( 'text' => $row ); // Older AI fills stored steps as plain strings.
                }
                if ( ! is_array( $row ) ) {
                    continue;
                }
                $clean = array();
                foreach ( $field['fields'] as $sub ) {
                    if ( isset( $row[ $sub['key'] ] ) ) {
                        // Answers and step text may carry inline markup.
                        $clean[ $sub['key'] ] = 'textarea' === $sub['type']
                            ? wp_kses_post( self::scalar( $row[ $sub['key'] ] ) )
                            : sanitize_text_field( self::scalar( $row[ $sub['key'] ] ) );
                    }
                }
                if ( '' !== trim( implode( '', $clean ) ) ) {
                    $rows[] = $clean;
                }
            }
            return $rows;
        }

        if ( 'list' === $kind ) {
            if ( ! is_array( $value ) ) {
                $value = preg_split( '/\r\n|\r|\n/', self::scalar( $value ) );
            }
            $items = array();
            foreach ( array_slice( array_values( $value ), 0, 100 ) as $item ) {
                // A model may return step objects where strings were asked for.
                $item  = is_array( $item ) ? ( isset( $item['text'] ) ? $item['text'] : '' ) : $item;
                $clean = ( isset( $field['item'] ) && 'url' === $field['item'] ) ? esc_url_raw( self::scalar( $item ) ) : sanitize_text_field( self::scalar( $item ) );
                if ( '' !== $clean ) {
                    $items[] = $clean;
                }
            }
            return $items;
        }

        $value = self::scalar( $value );
        switch ( $kind ) {
            case 'url':
            case 'image':
                return esc_url_raw( trim( $value ) );
            case 'textarea':
                return sanitize_textarea_field( $value );
            case 'number':
                $value = trim( $value );
                return is_numeric( $value ) ? $value : '';
            case 'select':
                $value = preg_replace( '#^https?://schema\.org/#i', '', trim( $value ) );
                return in_array( $value, $field['options'], true ) ? $value : '';
            default:
                return sanitize_text_field( $value );
        }
    }

    private static function scalar( $value ) {
        return is_scalar( $value ) ? (string) $value : '';
    }

    /**
     * Resolve an auto-mapping token for a post: what a field shows as its
     * placeholder and what the builder uses when the field is left empty.
     *
     * @param string  $token Token from a field definition.
     * @param WP_Post $post  Source post.
     * @return string
     */
    public static function auto_value( $token, $post ) {
        $product = ( function_exists( 'wc_get_product' ) && 'product' === $post->post_type ) ? wc_get_product( $post->ID ) : null;
        // A password-protected post's text is private: nothing is read from it.
        $locked = '' !== (string) $post->post_password;

        switch ( $token ) {
            case 'post_title':
                return self::plain( get_the_title( $post->ID ) );
            case 'excerpt':
                $meta = get_post_meta( $post->ID, '_digispot_meta_description', true );
                if ( '' !== (string) $meta ) {
                    return self::plain( $meta );
                }
                if ( $locked ) {
                    return '';
                }
                $source = has_excerpt( $post ) ? $post->post_excerpt : strip_shortcodes( $post->post_content );
                return self::plain( wp_trim_words( wp_strip_all_tags( $source ), 30, '…' ) );
            case 'content':
                if ( $locked ) {
                    return '';
                }
                return self::plain( wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 300, '…' ) );
            case 'featured_image':
                $url = get_the_post_thumbnail_url( $post->ID, 'full' );
                return $url ? (string) $url : '';
            case 'date_published':
                return (string) get_the_date( 'c', $post->ID );
            case 'date_modified':
                return (string) get_the_modified_date( 'c', $post->ID );
            case 'author_name':
                $name = $post->post_author ? get_the_author_meta( 'display_name', $post->post_author ) : '';
                return self::plain( $name );
            case 'site_name':
                return self::plain( get_bloginfo( 'name' ) );
            case 'currency':
                return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
            case 'wc_price':
                // The price shoppers see (tax display setting applied), as WooCommerce prints it.
                if ( ! $product || '' === (string) $product->get_price() ) {
                    return '';
                }
                return (string) wc_format_decimal( wc_get_price_to_display( $product ), wc_get_price_decimals() );
            case 'wc_sku':
                return $product ? (string) $product->get_sku() : '';
            case 'wc_availability':
                if ( ! $product ) {
                    return '';
                }
                $stock = array( 'instock' => 'InStock', 'outofstock' => 'OutOfStock', 'onbackorder' => 'BackOrder' );
                return isset( $stock[ $product->get_stock_status() ] ) ? $stock[ $product->get_stock_status() ] : ( $product->is_in_stock() ? 'InStock' : 'OutOfStock' );
            case 'wc_sale_end':
                $until = ( $product && $product->is_on_sale() ) ? $product->get_date_on_sale_to() : null;
                return $until ? $until->date( 'Y-m-d' ) : '';
            case 'wc_rating':
                return ( $product && $product->get_rating_count() > 0 ) ? (string) $product->get_average_rating() : '';
            case 'wc_review_count':
                return ( $product && $product->get_rating_count() > 0 ) ? (string) $product->get_rating_count() : '';
            case 'brand':
                $brand = (string) get_post_meta( $post->ID, '_digispot_brand', true );
                if ( '' === $brand && $product ) {
                    // WooCommerce's own Brands taxonomy (9.6+), then a "brand" attribute.
                    $terms = taxonomy_exists( 'product_brand' ) ? get_the_terms( $post->ID, 'product_brand' ) : false;
                    $brand = ( is_array( $terms ) && $terms ) ? self::plain( $terms[0]->name ) : (string) $product->get_attribute( 'brand' );
                }
                return $brand;
            case 'gtin':
                $gtin = (string) get_post_meta( $post->ID, '_digispot_gtin', true );
                // WooCommerce 9.2+ has its own GTIN/UPC/EAN/ISBN field.
                return ( '' === $gtin && $product && is_callable( array( $product, 'get_global_unique_id' ) ) ) ? (string) $product->get_global_unique_id() : $gtin;
            case 'mpn':
                return (string) get_post_meta( $post->ID, '_digispot_mpn', true );
            case 'first_video':
                if ( $locked ) {
                    return '';
                }
                // The first video the page shows (any provider, builders and blocks included).
                if ( class_exists( 'Digispot_Video_Index' ) ) {
                    $videos = Digispot_Video_Index::get( $post->ID );
                    if ( $videos && '' !== Digispot_Video_Index::url_of( $videos[0] ) ) {
                        return esc_url_raw( Digispot_Video_Index::url_of( $videos[0] ) );
                    }
                }
                if ( preg_match( '#https?://(?:www\.)?(?:youtube\.com/(?:watch\?v=|embed/)|youtu\.be/|vimeo\.com/(?:video/)?)[\w\-?=&;%./]+#i', $post->post_content, $m ) ) {
                    return esc_url_raw( html_entity_decode( $m[0], ENT_QUOTES, 'UTF-8' ) );
                }
                return '';
        }
        return '';
    }

    /**
     * Auto values of every auto-mapped field of $type, keyed by field key.
     *
     * @return array<string,string>
     */
    public static function auto_values( $type, $post ) {
        $out = array();
        foreach ( self::fields_for( $type ) as $field ) {
            if ( ! empty( $field['auto'] ) ) {
                $out[ $field['key'] ] = self::auto_value( $field['auto'], $post );
            }
        }
        return $out;
    }

    /** Plain text for JSON-LD (no tags, no HTML entities like &#8211;). */
    private static function plain( $text ) {
        return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
    }

    /**
     * Build a schema node for the given type, or null if unknown.
     *
     * @param string  $type   schema.org @type.
     * @param WP_Post $post   Source post.
     * @param array   $fields Editor-supplied values (override auto values).
     * @return array|null
     */
    public static function build( $type, $post, $fields = array() ) {
        if ( ! self::is_known( $type ) || ! $post instanceof WP_Post ) {
            return null;
        }
        $fields = is_array( $fields ) ? $fields : array();
        $v      = array_merge( self::auto_values( $type, $post ), self::filter_fields( $type, $fields ) );

        if ( in_array( $type, self::ARTICLE_TYPES, true ) ) {
            return self::build_article( $type, $post, $v );
        }
        if ( in_array( $type, self::WEBPAGE_TYPES, true ) ) {
            return self::build_webpage( $type, $post, $v );
        }
        $method = 'build_' . strtolower( 'FAQPage' === $type ? 'faq' : $type );
        if ( ! method_exists( __CLASS__, $method ) ) {
            return null;
        }
        return self::$method( $post, $v );
    }

    /** Fields shared by most nodes: context, url, name. */
    private static function base( $post, $type, $v ) {
        $node = array(
            '@context' => 'https://schema.org',
            '@type'    => $type,
            'url'      => get_permalink( $post->ID ),
            'name'     => isset( $v['name'] ) && '' !== $v['name'] ? $v['name'] : self::auto_value( 'post_title', $post ),
        );
        if ( ! empty( $v['description'] ) ) {
            $node['description'] = $v['description'];
        }
        return $node;
    }

    /** Copy non-empty $keys from $v onto $node. */
    private static function copy( array $node, array $v, array $keys ) {
        foreach ( $keys as $key ) {
            if ( isset( $v[ $key ] ) && '' !== $v[ $key ] && array() !== $v[ $key ] ) {
                $node[ $key ] = $v[ $key ];
            }
        }
        return $node;
    }

    /** An organisation named by the editor, else the site's name. */
    private static function organization( $name ) {
        return array( '@type' => 'Organization', 'name' => '' !== (string) $name ? $name : self::plain( get_bloginfo( 'name' ) ) );
    }

    private static function offer( $post, array $v ) {
        if ( ! isset( $v['price'] ) || '' === $v['price'] ) {
            return null;
        }
        $offer = array(
            '@type'         => 'Offer',
            'price'         => $v['price'],
            'priceCurrency' => ! empty( $v['priceCurrency'] ) ? strtoupper( $v['priceCurrency'] ) : 'USD',
            'url'           => get_permalink( $post->ID ),
        );
        if ( ! empty( $v['availability'] ) ) {
            $offer['availability'] = 'https://schema.org/' . $v['availability'];
        }
        if ( ! empty( $v['priceValidUntil'] ) ) {
            $offer['priceValidUntil'] = $v['priceValidUntil'];
        }
        if ( ! empty( $v['itemCondition'] ) ) {
            $offer['itemCondition'] = 'https://schema.org/' . $v['itemCondition'];
        }
        return $offer;
    }

    private static function aggregate_rating( array $v ) {
        if ( empty( $v['ratingValue'] ) || empty( $v['reviewCount'] ) ) {
            return null;
        }
        return array( '@type' => 'AggregateRating', 'ratingValue' => $v['ratingValue'], 'reviewCount' => $v['reviewCount'] );
    }

    /** The post's author as a Person; Digispot_Schema_Graph swaps in the linked entity. */
    private static function author( $post, array $v ) {
        $name = isset( $v['author_name'] ) ? $v['author_name'] : '';
        if ( '' === $name ) {
            return null;
        }
        $person = array( '@type' => 'Person', 'name' => $name );
        // Linked to the author entity only while it is the WordPress user's own name.
        if ( $post->post_author && self::auto_value( 'author_name', $post ) === $name && class_exists( 'Digispot_Schema_Graph' ) ) {
            $person['@id'] = Digispot_Schema_Graph::author_id( (int) $post->post_author );
        }
        return $person;
    }

    private static function build_article( $type, $post, $v ) {
        $node = array(
            '@context' => 'https://schema.org',
            '@type'    => $type,
            'headline' => $v['headline'],
            'url'      => get_permalink( $post->ID ),
        );
        $node = self::copy( $node, $v, array( 'description', 'datePublished', 'dateModified' ) );
        if ( ! empty( $v['image'] ) ) {
            $node['image'] = self::image_object( $v['image'], $post );
        }
        $author = self::author( $post, $v );
        if ( $author ) {
            $node['author'] = $author;
        }

        // Categories, the primary one first.
        $categories = 'post' === $post->post_type ? get_the_category( $post->ID ) : array();
        $primary    = class_exists( 'Digispot_Primary_Term' ) ? Digispot_Primary_Term::get( (int) $post->ID, 'category' ) : null;
        if ( $primary && $categories ) {
            usort(
                $categories,
                function ( $a, $b ) use ( $primary ) {
                    return (int) ( $b->term_id === $primary->term_id ) - (int) ( $a->term_id === $primary->term_id );
                }
            );
        }
        if ( $categories ) {
            $node['articleSection'] = wp_list_pluck( $categories, 'name' );
        }
        if ( '' === (string) $post->post_password ) {
            $node['wordCount'] = str_word_count( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) );
        }

        $publisher = class_exists( 'Digispot_Page_Schema_Manager' ) ? Digispot_Page_Schema_Manager::publisher_from_site_schema( get_option( 'digispot_schema_config' ) ) : null;
        if ( $publisher ) {
            $node['publisher'] = $publisher;
        }
        return $node;
    }

    /** ImageObject with dimensions when the URL is the featured image. */
    private static function image_object( $url, $post ) {
        $thumb_id = get_post_thumbnail_id( $post->ID );
        if ( $thumb_id ) {
            $src = wp_get_attachment_image_src( $thumb_id, 'full' );
            if ( $src && $src[0] === $url ) {
                return array( '@type' => 'ImageObject', 'url' => $src[0], 'width' => $src[1], 'height' => $src[2] );
            }
        }
        return array( '@type' => 'ImageObject', 'url' => $url );
    }

    private static function build_webpage( $type, $post, $v ) {
        $node = self::base( $post, $type, $v );
        $node['@id'] = get_permalink( $post->ID );
        $node['datePublished'] = get_the_date( 'c', $post->ID );
        $node['dateModified']  = get_the_modified_date( 'c', $post->ID );
        if ( ! empty( $v['image'] ) ) {
            $node['image'] = $v['image'];
        }
        if ( 'MedicalWebPage' === $type ) {
            $node = self::copy( $node, $v, array( 'lastReviewed' ) );
            if ( ! empty( $v['reviewedBy'] ) ) {
                $node['reviewedBy'] = array( '@type' => 'Person', 'name' => $v['reviewedBy'] );
            }
        }
        return $node;
    }

    private static function build_product( $post, $v ) {
        $node = self::base( $post, 'Product', $v );
        $node['@id'] = get_permalink( $post->ID ) . '#product';
        $node = self::copy( $node, $v, array( 'image', 'sku', 'mpn' ) );
        if ( ! empty( $v['gtin'] ) ) {
            $gtin = preg_replace( '/\D/', '', $v['gtin'] );
            $len  = strlen( $gtin );
            $node[ in_array( $len, array( 8, 12, 14 ), true ) ? 'gtin' . $len : 'gtin13' ] = $gtin;
        }
        if ( ! empty( $v['brand'] ) ) {
            $node['brand'] = array( '@type' => 'Brand', 'name' => $v['brand'] );
        }
        $offer = self::offer( $post, $v );
        if ( $offer ) {
            $node['offers'] = $offer;
        }
        $rating = self::aggregate_rating( $v );
        if ( $rating ) {
            $node['aggregateRating'] = $rating;
        }
        /**
         * Filters a built Product node. The WooCommerce integration adds reviews,
         * variants (ProductGroup), sale prices, shipping and return policy here.
         *
         * @param array   $node Product node.
         * @param WP_Post $post Source post.
         * @param array   $v    Resolved field values (auto values overlaid by the editor's).
         */
        return apply_filters( 'digispot_schema_product_node', $node, $post, $v );
    }

    private static function build_review( $post, $v ) {
        $node = array(
            '@context'     => 'https://schema.org',
            '@type'        => 'Review',
            'url'          => get_permalink( $post->ID ),
            'name'         => self::auto_value( 'post_title', $post ),
            'itemReviewed' => array(
                '@type' => ! empty( $v['itemReviewedType'] ) ? $v['itemReviewedType'] : 'Thing',
                'name'  => isset( $v['itemReviewed'] ) ? $v['itemReviewed'] : '',
            ),
            'reviewRating' => array(
                '@type'       => 'Rating',
                'ratingValue' => isset( $v['ratingValue'] ) ? $v['ratingValue'] : '',
                'bestRating'  => ! empty( $v['bestRating'] ) ? $v['bestRating'] : '5',
            ),
            'datePublished' => get_the_date( 'c', $post->ID ),
        );
        $node   = self::copy( $node, $v, array( 'reviewBody' ) );
        $author = self::author( $post, $v );
        if ( $author ) {
            $node['author'] = $author;
        }
        return $node;
    }

    private static function build_softwareapplication( $post, $v ) {
        $node = self::base( $post, 'SoftwareApplication', $v );
        $node = self::copy( $node, $v, array( 'applicationCategory', 'operatingSystem' ) );
        $offer = self::offer( $post, $v );
        if ( $offer ) {
            $node['offers'] = $offer;
        }
        $rating = self::aggregate_rating( $v );
        if ( $rating ) {
            $node['aggregateRating'] = $rating;
        }
        return $node;
    }

    private static function build_book( $post, $v ) {
        $node = self::base( $post, 'Book', $v );
        $node = self::copy( $node, $v, array( 'image', 'isbn', 'numberOfPages', 'bookFormat', 'datePublished' ) );
        if ( ! empty( $node['bookFormat'] ) ) {
            $node['bookFormat'] = 'https://schema.org/' . $node['bookFormat'];
        }
        $author = self::author( $post, $v );
        if ( $author ) {
            $node['author'] = $author;
        }
        if ( ! empty( $v['publisher_name'] ) ) {
            $node['publisher'] = self::organization( $v['publisher_name'] );
        }
        return $node;
    }

    private static function build_jobposting( $post, $v ) {
        $node = array(
            '@context'           => 'https://schema.org',
            '@type'              => 'JobPosting',
            'title'              => $v['title'],
            'description'        => wpautop( esc_html( isset( $v['description'] ) ? $v['description'] : '' ) ),
            'datePosted'         => isset( $v['datePosted'] ) ? substr( $v['datePosted'], 0, 10 ) : '',
            'url'                => get_permalink( $post->ID ),
            'hiringOrganization' => self::organization( isset( $v['hiringOrganization'] ) ? $v['hiringOrganization'] : '' ),
        );
        $node = self::copy( $node, $v, array( 'validThrough', 'employmentType' ) );
        if ( isset( $v['remote'] ) && 'remote' === $v['remote'] ) {
            $node['jobLocationType'] = 'TELECOMMUTE';
            if ( ! empty( $v['addressCountry'] ) ) {
                $node['applicantLocationRequirements'] = array( '@type' => 'Country', 'name' => $v['addressCountry'] );
            }
        } else {
            $address = self::copy( array( '@type' => 'PostalAddress' ), $v, array( 'streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry' ) );
            if ( count( $address ) > 1 ) {
                $node['jobLocation'] = array( '@type' => 'Place', 'address' => $address );
            }
        }
        if ( ! empty( $v['salary'] ) ) {
            $node['baseSalary'] = array(
                '@type'    => 'MonetaryAmount',
                'currency' => ! empty( $v['salaryCurrency'] ) ? strtoupper( $v['salaryCurrency'] ) : 'USD',
                'value'    => array(
                    '@type'    => 'QuantitativeValue',
                    'value'    => $v['salary'],
                    'unitText' => ! empty( $v['salaryUnit'] ) ? $v['salaryUnit'] : 'YEAR',
                ),
            );
        }
        return $node;
    }

    private static function build_videoobject( $post, $v ) {
        $node = self::base( $post, 'VideoObject', $v );
        if ( empty( $node['description'] ) ) {
            $node['description'] = $node['name'];
        }
        $node = self::copy( $node, $v, array( 'thumbnailUrl', 'uploadDate', 'duration' ) );
        if ( ! empty( $v['embedUrl'] ) ) {
            // A media file is the content itself; a player page is an embed.
            $node[ preg_match( '/\.(mp4|webm|mov|m4v|ogv)(\?|$)/i', $v['embedUrl'] ) ? 'contentUrl' : 'embedUrl' ] = $v['embedUrl'];
        }
        return $node;
    }

    private static function build_person( $post, $v ) {
        $node = self::base( $post, 'Person', $v );
        $node['@id'] = get_permalink( $post->ID ) . '#person';
        $node = self::copy( $node, $v, array( 'image', 'jobTitle', 'sameAs' ) );
        if ( ! empty( $v['worksFor'] ) ) {
            $node['worksFor'] = self::organization( $v['worksFor'] );
        }
        return $node;
    }

    /** FAQPage: an array of Question/Answer pairs. */
    private static function build_faq( $post, $v ) {
        return array(
            '@context'   => 'https://schema.org',
            '@type'      => 'FAQPage',
            'url'        => get_permalink( $post->ID ),
            'mainEntity' => self::faq_entities( isset( $v['questions'] ) ? $v['questions'] : array() ),
        );
    }

    /**
     * Question nodes from {question, answer} rows; rows missing either half are skipped.
     *
     * @param array $rows
     * @return array
     */
    public static function faq_entities( $rows ) {
        $entities = array();
        foreach ( (array) $rows as $qa ) {
            if ( ! is_array( $qa ) || empty( $qa['question'] ) || empty( $qa['answer'] ) ) {
                continue;
            }
            $entities[] = array(
                '@type'          => 'Question',
                'name'           => self::plain( $qa['question'] ),
                'acceptedAnswer' => array( '@type' => 'Answer', 'text' => wp_kses_post( $qa['answer'] ) ),
            );
        }
        return $entities;
    }

    /**
     * HowToStep nodes from {name, text} rows (or plain strings).
     *
     * @param array $rows
     * @return array
     */
    public static function howto_steps( $rows ) {
        $items = array();
        $i     = 1;
        foreach ( (array) $rows as $step ) {
            $text = is_array( $step ) ? ( isset( $step['text'] ) ? $step['text'] : '' ) : $step;
            if ( '' === trim( wp_strip_all_tags( (string) $text ) ) ) {
                continue;
            }
            $item = array( '@type' => 'HowToStep', 'position' => $i++, 'text' => wp_kses_post( $text ) );
            if ( is_array( $step ) && ! empty( $step['name'] ) ) {
                $item['name'] = self::plain( $step['name'] );
            }
            if ( is_array( $step ) && ! empty( $step['image'] ) ) {
                $item['image'] = esc_url_raw( $step['image'] );
            }
            $items[] = $item;
        }
        return $items;
    }

    /** HowTo: a sequence of steps. */
    private static function build_howto( $post, $v ) {
        $node         = self::base( $post, 'HowTo', $v );
        $node['step'] = self::howto_steps( isset( $v['steps'] ) ? $v['steps'] : array() );
        return self::copy( $node, $v, array( 'totalTime' ) );
    }

    private static function build_recipe( $post, $v ) {
        $node = self::base( $post, 'Recipe', $v );
        $node['datePublished'] = get_the_date( 'c', $post->ID );
        $author = self::author( $post, array_merge( $v, array( 'author_name' => self::auto_value( 'author_name', $post ) ) ) );
        if ( $author ) {
            $node['author'] = $author;
        }
        $thumb = self::auto_value( 'featured_image', $post );
        if ( $thumb ) {
            $node['image'] = $thumb;
        }
        $node = self::copy( $node, $v, array( 'prepTime', 'cookTime', 'totalTime', 'recipeYield', 'recipeCategory', 'recipeCuisine' ) );
        if ( ! empty( $v['ingredients'] ) ) {
            $node['recipeIngredient'] = array_values( $v['ingredients'] );
        }
        if ( ! empty( $v['instructions'] ) ) {
            $node['recipeInstructions'] = array_map(
                function ( $s ) {
                    return array( '@type' => 'HowToStep', 'text' => wp_kses_post( $s ) );
                },
                array_values( $v['instructions'] )
            );
        }
        return $node;
    }

    private static function build_event( $post, $v ) {
        $node = self::base( $post, 'Event', $v );
        $node = self::copy( $node, $v, array( 'startDate', 'endDate' ) );
        foreach ( array( 'eventStatus', 'eventAttendanceMode' ) as $k ) {
            if ( ! empty( $v[ $k ] ) ) {
                $node[ $k ] = 'https://schema.org/' . $v[ $k ];
            }
        }
        if ( ! empty( $v['location_name'] ) ) {
            $node['location'] = array(
                '@type'   => 'Place',
                'name'    => $v['location_name'],
                'address' => isset( $v['location_address'] ) ? $v['location_address'] : '',
            );
        } elseif ( isset( $v['eventAttendanceMode'] ) && 'OnlineEventAttendanceMode' === $v['eventAttendanceMode'] ) {
            $node['location'] = array( '@type' => 'VirtualLocation', 'url' => get_permalink( $post->ID ) );
        }
        return $node;
    }

    private static function build_course( $post, $v ) {
        $node             = self::base( $post, 'Course', $v );
        $node['provider'] = self::organization( isset( $v['provider'] ) ? $v['provider'] : '' );
        return $node;
    }

    private static function build_service( $post, $v ) {
        $node             = self::base( $post, 'Service', $v );
        $node['provider'] = self::organization( isset( $v['provider'] ) ? $v['provider'] : '' );
        return self::copy( $node, $v, array( 'serviceType', 'areaServed' ) );
    }
}
