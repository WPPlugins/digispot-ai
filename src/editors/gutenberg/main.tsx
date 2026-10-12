// Sidebar styles. gutenberg-editor.css @imports the shared panel styles so
// this entry emits its own digispot-ai-gutenberg-editor.css (a direct shared
// import lands in a chunk CSS that no PHP enqueues).
import './gutenberg-editor.css';

// Import the UNIFIED Digispot SEO Panel (combines SEO Meta + Social Cards)
import './unified-panel/index';

// Import the Content Editor panel
import './content-editor/index';

// Primary category picker + keep-modified-date checkbox
import './editor-extras/index';

// No need to export anything, this file's purpose is just to "load" the plugin registrations