<?php
/**
 * Page renderer strategy contract.
 *
 * A renderer turns role-based sections into whatever a given site's editing
 * technology understands, and persists them. The planning pipeline above it
 * (intent, keywords, outline) never knows which renderer is in play.
 *
 * Third parties add support for another builder by implementing this interface
 * and registering the class on the `digispot_page_renderers` filter — no core
 * changes required. See Digispot_Renderer_Registry.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-generation
 */

if (!defined('ABSPATH')) {
    exit;
}

interface Digispot_Page_Renderer {

    /** Stable slug, e.g. 'elementor', 'blocks'. */
    public function id();

    /** Human label for the UI. */
    public function label();

    /**
     * Whether this renderer can run on this site right now.
     * Checks the builder is active, of a supported version, etc.
     */
    public function is_available();

    /**
     * Selection weight. Highest available renderer wins when the caller
     * expresses no preference. Blocks is the baseline and sits lowest, so a
     * real builder is preferred whenever one is present.
     */
    public function priority();

    /**
     * Whether this renderer can express a given section role on this site.
     * Lets the planner drop a role rather than emit something that will not
     * render (an Elementor widget disabled via Experiments, say).
     */
    public function supports_role($role);

    /**
     * Turn one role's content into this renderer's native structure.
     *
     * @param string $role    A Digispot_Section_Roles constant.
     * @param array  $content Validated AI content for the section.
     * @param array  $context Page-level context (intent, site profile).
     * @return mixed Renderer-specific section payload.
     * @throws Digispot_Generation_Exception When the role cannot be rendered.
     */
    public function render_section($role, $content, $context = array());

    /**
     * Assemble rendered sections into the final document payload.
     *
     * @param array $sections Output of render_section(), in page order.
     * @return mixed
     */
    public function assemble($sections);

    /**
     * Persist the assembled document onto a post.
     *
     * Implementations own their storage: Elementor writes _elementor_data,
     * blocks write post_content. Both must leave the post in a state the
     * site's own editor can reopen.
     *
     * @param int   $post_id
     * @param mixed $document Output of assemble().
     * @param array $options
     * @return true|WP_Error
     */
    public function persist($post_id, $document, $options = array());

    /**
     * What this renderer can do on this site — reported by the pre-flight
     * capabilities endpoint so the UI and planner know before generating.
     *
     * @return array{
     *   id:string, label:string, available:bool, priority:int,
     *   version:string, roles:array<string,bool>, notes:array<string>
     * }
     */
    public function capabilities();
}
