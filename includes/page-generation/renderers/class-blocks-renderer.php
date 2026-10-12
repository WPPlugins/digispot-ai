<?php
/**
 * Gutenberg core-blocks renderer — the baseline strategy.
 *
 * Uses only WordPress core blocks, so it works on any site with the block
 * editor and needs no plugin. Output is real block markup in post_content:
 * editable in the default editor, semantically clean for crawlers, and
 * portable — most builders can import it.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-generation
 */

if (!defined('ABSPATH')) {
    exit;
}

class Digispot_Blocks_Renderer implements Digispot_Page_Renderer {

    /** Core blocks this renderer emits. */
    const REQUIRED_BLOCKS = array(
        'core/heading',
        'core/paragraph',
        'core/group',
        'core/columns',
        'core/column',
        'core/buttons',
        'core/button',
        'core/list',
        'core/list-item',
        'core/details',
        'core/separator',
        'core/shortcode',
    );

    public function id() {
        return 'blocks';
    }

    public function label() {
        return 'WordPress Blocks';
    }

    /**
     * Available whenever the block editor exists. This is the floor: if this
     * returns false the site cannot generate at all.
     */
    public function is_available() {
        return function_exists('register_block_type') && class_exists('WP_Block_Type_Registry');
    }

    /**
     * Lowest priority on purpose — a real builder is preferred when present,
     * and blocks catch everything else.
     */
    public function priority() {
        return 10;
    }

    /**
     * Every role is expressible in core blocks, so nothing is ever dropped for
     * lack of a widget.
     */
    public function supports_role($role) {
        return Digispot_Section_Roles::exists($role);
    }

    public function render_section($role, $content, $context = array()) {
        switch (Digispot_Section_Roles::shape($role)) {
            case 'cards':
                return $this->render_cards($role, $content);
            case 'qa':
                return $this->render_qa($content);
            case 'quotes':
                return $this->render_quotes($content);
            case 'people':
                return $this->render_people($content);
            case 'tiers':
                return $this->render_tiers($content);
            case 'action':
                return $this->render_action($content);
            case 'embed':
                return $this->render_embed($role, $content, $context);
            case 'prose':
            default:
                return $this->render_prose($role, $content);
        }
    }

    public function assemble($sections) {
        $parts = array_filter(array_map('trim', (array) $sections));

        return implode("\n\n", $parts);
    }

    public function persist($post_id, $document, $options = array()) {
        // Refuse to write nothing. Without this an empty document — every
        // section having failed — would silently wipe whatever the page
        // already held and still report success. Mirrors the Elementor
        // renderer, which rejects an empty document for the same reason.
        if (!is_string($document) || '' === trim($document)) {
            return new WP_Error(
                'empty_document',
                'Refusing to save an empty page: no sections were generated.'
            );
        }

        $updated = wp_update_post(
            array(
                'ID'           => $post_id,
                'post_content' => wp_slash($document),
            ),
            true
        );

        if (is_wp_error($updated)) {
            return $updated;
        }

        // Mark the page as block-edited so the editor opens it correctly and
        // no stale builder metadata claims it.
        delete_post_meta($post_id, '_elementor_edit_mode');
        delete_post_meta($post_id, '_elementor_data');

        if (!empty($options['page_template'])) {
            update_post_meta($post_id, '_wp_page_template', $options['page_template']);
        }

        return true;
    }

    public function capabilities() {
        $registry = class_exists('WP_Block_Type_Registry')
            ? WP_Block_Type_Registry::get_instance()->get_all_registered()
            : array();

        $missing = array();
        foreach (self::REQUIRED_BLOCKS as $block) {
            if (!isset($registry[$block])) {
                $missing[] = $block;
            }
        }

        $roles = array();
        foreach (Digispot_Section_Roles::all() as $role) {
            $roles[$role] = $this->supports_role($role);
        }

        $notes = array();
        if ($missing) {
            $notes[] = 'Core blocks not registered: ' . implode(', ', $missing);
        }

        return array(
            'id'        => $this->id(),
            'label'     => $this->label(),
            'available' => $this->is_available(),
            'priority'  => $this->priority(),
            'version'   => get_bloginfo('version'),
            'roles'     => $roles,
            'notes'     => $notes,
        );
    }

    // ---- Shape renderers ---------------------------------------------------

    private function render_prose($role, $c) {
        $level = Digispot_Section_Roles::get($role)['heading_level'] ?? 'h2';
        $out   = array();

        if (!empty($c['heading'])) {
            $out[] = $this->heading($c['heading'], $level);
        }
        if (!empty($c['body_text'])) {
            $out[] = $this->paragraphs($c['body_text']);
        }
        if (!empty($c['button_text'])) {
            $out[] = $this->button($c['button_text'], $c['button_url'] ?? '#');
        }

        return $this->group($out);
    }

    private function render_cards($role, $c) {
        $out = array();

        if (!empty($c['section_heading'])) {
            $out[] = $this->heading($c['section_heading'], 'h2');
        }
        if (!empty($c['section_subheading'])) {
            $out[] = $this->paragraphs($c['section_subheading']);
        }

        $items   = $this->rows($c, array('items', 'cards'));
        $columns = array();

        foreach ($items as $item) {
            $inner = array();
            if (!empty($item['title'])) {
                $inner[] = $this->heading($item['title'], 'h3');
            }
            if (!empty($item['description'])) {
                $inner[] = $this->paragraphs($item['description']);
            }
            $columns[] = $this->column($inner);
        }

        if ($columns) {
            $out[] = $this->columns($columns);
        }

        return $this->group($out);
    }

    /**
     * FAQ as core/details — native accordion behaviour, and the question stays
     * a real heading so it is crawlable and eligible for FAQ rich results.
     */
    private function render_qa($c) {
        $out = array();

        if (!empty($c['section_heading'])) {
            $out[] = $this->heading($c['section_heading'], 'h2');
        }

        foreach ($this->rows($c, array('faq_items', 'items', 'questions')) as $row) {
            if (empty($row['question'])) {
                continue;
            }
            $summary = esc_html($row['question']);
            $answer  = $this->paragraphs($row['answer'] ?? '');

            $out[] = "<!-- wp:details -->\n"
                . '<details class="wp-block-details"><summary>' . $summary . '</summary>'
                . "\n" . $answer . "\n"
                . "</details>\n<!-- /wp:details -->";
        }

        return $this->group($out);
    }

    private function render_quotes($c) {
        $out = array();

        if (!empty($c['section_heading'])) {
            $out[] = $this->heading($c['section_heading'], 'h2');
        }

        $cols = array();
        foreach ($this->rows($c, array('testimonials', 'items', 'quotes')) as $row) {
            $inner = array();

            if (!empty($row['rating'])) {
                $stars   = str_repeat('★', max(1, min(5, (int) $row['rating'])));
                $inner[] = $this->paragraphs($stars);
            }
            if (!empty($row['quote'])) {
                $inner[] = "<!-- wp:quote -->\n"
                    . '<blockquote class="wp-block-quote">'
                    . $this->paragraphs($row['quote']);

                $cite = trim(($row['author_name'] ?? '') . (empty($row['author_title']) ? '' : ' — ' . $row['author_title']));
                if ('' !== $cite) {
                    $inner[count($inner) - 1] .= '<cite>' . esc_html($cite) . '</cite>';
                }
                $inner[count($inner) - 1] .= "</blockquote>\n<!-- /wp:quote -->";
            }

            if ($inner) {
                $cols[] = $this->column($inner);
            }
        }

        if ($cols) {
            $out[] = $this->columns($cols);
        }

        return $this->group($out);
    }

    private function render_people($c) {
        $out = array();

        if (!empty($c['section_heading'])) {
            $out[] = $this->heading($c['section_heading'], 'h2');
        }

        $cols = array();
        foreach ($this->rows($c, array('members', 'items', 'team')) as $row) {
            $inner = array();
            if (!empty($row['name'])) {
                $inner[] = $this->heading($row['name'], 'h3');
            }
            if (!empty($row['job_title'])) {
                $inner[] = $this->paragraphs('<strong>' . esc_html($row['job_title']) . '</strong>');
            }
            if (!empty($row['bio'])) {
                $inner[] = $this->paragraphs($row['bio']);
            }
            if ($inner) {
                $cols[] = $this->column($inner);
            }
        }

        if ($cols) {
            $out[] = $this->columns($cols);
        }

        return $this->group($out);
    }

    private function render_tiers($c) {
        $out = array();

        if (!empty($c['section_heading'])) {
            $out[] = $this->heading($c['section_heading'], 'h2');
        }

        $cols = array();
        foreach ($this->rows($c, array('tiers', 'items', 'plans')) as $row) {
            $inner = array();

            if (!empty($row['plan_name'])) {
                $inner[] = $this->heading($row['plan_name'], 'h3');
            }
            if (!empty($row['price'])) {
                $price   = esc_html($row['price']) . (empty($row['billing_period']) ? '' : ' ' . esc_html($row['billing_period']));
                $inner[] = $this->paragraphs('<strong>' . $price . '</strong>');
            }
            if (!empty($row['plan_description'])) {
                $inner[] = $this->paragraphs($row['plan_description']);
            }

            $features = array();
            foreach ((array) ($row['features'] ?? array()) as $f) {
                $text = is_array($f) ? ($f['text'] ?? '') : $f;
                if ('' !== $text) {
                    $features[] = $text;
                }
            }
            if ($features) {
                $inner[] = $this->list_block($features);
            }

            if (!empty($row['button_text'])) {
                $inner[] = $this->button($row['button_text'], $row['button_url'] ?? '#');
            }

            if ($inner) {
                $cols[] = $this->column($inner);
            }
        }

        if ($cols) {
            $out[] = $this->columns($cols);
        }

        return $this->group($out);
    }

    private function render_action($c) {
        $out = array();

        if (!empty($c['heading'])) {
            $out[] = $this->heading($c['heading'], 'h2');
        }
        if (!empty($c['description'])) {
            $out[] = $this->paragraphs($c['description']);
        }
        if (!empty($c['button_text'])) {
            $out[] = $this->button($c['button_text'], $c['button_url'] ?? '#');
        }

        return $this->group($out, array('backgroundColor' => 'primary'));
    }

    /**
     * Contact and location. The payload (form shortcode, address) is supplied
     * by the plugin, never invented by the model.
     */
    private function render_embed($role, $c, $context) {
        $out = array();

        if (!empty($c['heading'])) {
            $out[] = $this->heading($c['heading'], 'h2');
        }
        if (!empty($c['description'])) {
            $out[] = $this->paragraphs($c['description']);
        }

        if (Digispot_Section_Roles::CONTACT === $role && !empty($context['form_shortcode'])) {
            $out[] = "<!-- wp:shortcode -->\n" . $context['form_shortcode'] . "\n<!-- /wp:shortcode -->";
        }

        if (Digispot_Section_Roles::LOCATION === $role && !empty($context['address'])) {
            $address = esc_html($context['address']);
            $query   = rawurlencode($context['address']);
            $out[]   = $this->paragraphs(
                '<a href="https://www.google.com/maps/search/?api=1&query=' . $query . '" '
                . 'target="_blank" rel="noopener">' . $address . '</a>'
            );
        }

        return $this->group($out);
    }

    // ---- Block primitives --------------------------------------------------

    /**
     * Pull repeater rows from whichever field the model used.
     */
    private function rows($content, $candidates) {
        foreach ($candidates as $key) {
            if (!empty($content[$key]) && is_array($content[$key])) {
                return array_values(array_filter($content[$key], 'is_array'));
            }
        }
        return array();
    }

    private function heading($text, $level = 'h2') {
        $n     = (int) substr($level, 1);
        $attrs = 2 === $n ? '' : ' {"level":' . $n . '}';

        return "<!-- wp:heading{$attrs} -->\n"
            . "<{$level} class=\"wp-block-heading\">" . esc_html($text) . "</{$level}>\n"
            . '<!-- /wp:heading -->';
    }

    /**
     * Split on blank lines so multi-paragraph copy becomes multiple blocks
     * rather than one wall of text.
     */
    private function paragraphs($text) {
        $text  = trim((string) $text);
        if ('' === $text) {
            return '';
        }

        $chunks = preg_split('/\n\s*\n/', $text);
        $out    = array();

        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ('' === $chunk) {
                continue;
            }
            // Copy may carry inline markup (links, <strong>); keep only what
            // post content is allowed to hold.
            $out[] = "<!-- wp:paragraph -->\n<p>" . wp_kses_post($chunk) . "</p>\n<!-- /wp:paragraph -->";
        }

        return implode("\n", $out);
    }

    private function button($text, $url) {
        $url = $url ? esc_url($url) : '#';

        return "<!-- wp:buttons -->\n"
            . '<div class="wp-block-buttons">'
            . "<!-- wp:button -->\n"
            . '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . $url . '">'
            . esc_html($text)
            . "</a></div>\n<!-- /wp:button -->"
            . "</div>\n<!-- /wp:buttons -->";
    }

    private function list_block($items) {
        $li = array();
        foreach ($items as $item) {
            $li[] = "<!-- wp:list-item -->\n<li>" . esc_html($item) . "</li>\n<!-- /wp:list-item -->";
        }

        return "<!-- wp:list -->\n<ul class=\"wp-block-list\">\n"
            . implode("\n", $li)
            . "\n</ul>\n<!-- /wp:list -->";
    }

    private function column($inner) {
        $body = implode("\n", array_filter($inner));

        return "<!-- wp:column -->\n<div class=\"wp-block-column\">\n"
            . $body
            . "\n</div>\n<!-- /wp:column -->";
    }

    private function columns($cols) {
        return "<!-- wp:columns -->\n<div class=\"wp-block-columns\">\n"
            . implode("\n", $cols)
            . "\n</div>\n<!-- /wp:columns -->";
    }

    /**
     * Wrap a section in a group so it is one movable unit in the editor and
     * carries a real <section> landmark for accessibility.
     */
    private function group($inner, $attrs = array()) {
        $body = implode("\n", array_filter($inner));
        if ('' === trim($body)) {
            return '';
        }

        $attrs['tagName'] = 'section';
        $json             = wp_json_encode($attrs);
        $class            = empty($attrs['backgroundColor'])
            ? 'wp-block-group'
            : 'wp-block-group has-' . sanitize_html_class($attrs['backgroundColor']) . '-background-color has-background';

        return "<!-- wp:group {$json} -->\n"
            . '<section class="' . $class . '">'
            . "\n" . $body . "\n"
            . "</section>\n<!-- /wp:group -->";
    }
}
