<?php
/*
Plugin Name: Lafkiri Changer
Description: Replace words and sentences on your WordPress site dynamically without editing theme files.
Version: 1.0.3
Author: Achraf Lafkiri
Author URI: https://lafkiri.com
Text Domain: lafkiri-changer
Domain Path: /languages
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Requires at least: 5.0
Tested up to: 6.6
Requires PHP: 7.4
*/

// Prevent direct access
defined('ABSPATH') || exit;

// Define plugin constants
define('LAFKIRI_CHANGER_VERSION', '1.0.3');
define('LAFKIRI_CHANGER_PLUGIN_URL', plugin_dir_url(__FILE__));
define('LAFKIRI_CHANGER_PLUGIN_PATH', plugin_dir_path(__FILE__));

/**
 * Main plugin class
 */
class LafkiriChanger {
    
    private $attributes_to_replace = [
        'placeholder',
        'title',
        'alt',
        'aria-label',
        'value',
        'data-tooltip',
        'data-title'
    ];
    
    /**
     * Constructor
     */
    public function __construct() {
        add_action('init', [$this, 'init']);
        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);
    }
    
    /**
     * Initialize plugin
     */
    public function init() {
        // Load text domain
        load_plugin_textdomain('lafkiri-changer', false, dirname(plugin_basename(__FILE__)) . '/languages/');
        
        // Admin hooks
        if (is_admin()) {
            add_action('admin_menu', [$this, 'add_admin_menu']);
            add_action('admin_enqueue_scripts', [$this, 'admin_assets']);
            add_action('wp_ajax_lafkiri_changer_save', [$this, 'ajax_save']);
            add_action('wp_ajax_lafkiri_changer_delete', [$this, 'ajax_delete']);
            add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'add_settings_link']);
        }
        
        // Frontend hooks
        add_action('wp_enqueue_scripts', [$this, 'frontend_assets']);
        add_filter('script_loader_tag', [$this, 'add_async_attribute'], 10, 2);
    }
    
    /**
     * Plugin activation
     */
    public function activate() {
        if (!get_option('lafkiri_changer_replacements')) {
            add_option('lafkiri_changer_replacements', [], '', 'no');
        }
        
        // Add default replacements if empty
        $replacements = get_option('lafkiri_changer_replacements', []);
        if (empty($replacements)) {
            $defaults = [
                'Cart' => 'Panier',
                'Add to cart' => 'Ajouter au panier',
                'Your cart is currently empty!' => 'Votre panier est actuellement vide',
                'Phone' => 'Téléphone'
            ];
            update_option('lafkiri_changer_replacements', $defaults);
        }
    }
    
    /**
     * Plugin deactivation
     */
    public function deactivate() {
        // Clear any scheduled events
        wp_clear_scheduled_hook('lafkiri_changer_cleanup');
    }
    
    /**
     * Add settings link to plugins page
     */
    public function add_settings_link($links) {
        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('tools.php?page=lafkiri-changer')),
            esc_html__('Settings', 'lafkiri-changer')
        );
        array_unshift($links, $settings_link);
        return $links;
    }
    
    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_management_page(
            esc_html__('Lafkiri Changer', 'lafkiri-changer'),
            esc_html__('Lafkiri Changer', 'lafkiri-changer'),
            'manage_options',
            'lafkiri-changer',
            [$this, 'admin_page']
        );
    }
    
    /**
     * Load admin assets
     */
    public function admin_assets($hook) {
        if ('tools_page_lafkiri-changer' !== $hook) {
            return;
        }
        
        wp_enqueue_style(
            'lafkiri-changer-admin',
            LAFKIRI_CHANGER_PLUGIN_URL . 'assets/admin.css',
            [],
            LAFKIRI_CHANGER_VERSION
        );
        
        wp_enqueue_script(
            'lafkiri-changer-admin',
            LAFKIRI_CHANGER_PLUGIN_URL . 'assets/admin.js',
            ['jquery'],
            LAFKIRI_CHANGER_VERSION,
            true
        );
        
        wp_localize_script('lafkiri-changer-admin', 'lafkiriChanger', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('lafkiri_changer_nonce'),
            'i18n' => [
                'confirm_delete' => esc_html__('Are you sure you want to delete this replacement?', 'lafkiri-changer'),
                'error' => esc_html__('Error occurred. Please try again.', 'lafkiri-changer')
            ]
        ]);
    }
    
    /**
     * Load frontend assets
     */
    public function frontend_assets() {
        $replacements = get_option('lafkiri_changer_replacements', []);
        
        wp_enqueue_script(
            'lafkiri-changer-front',
            LAFKIRI_CHANGER_PLUGIN_URL . 'assets/front.js',
            [],
            LAFKIRI_CHANGER_VERSION,
            true
        );
        
        wp_localize_script('lafkiri-changer-front', 'lafkiriChangerConfig', [
            'replacements' => $replacements,
            'attributes' => $this->attributes_to_replace
        ]);
    }
    
    /**
     * Add async attribute to script tag
     */
    public function add_async_attribute($tag, $handle) {
        if ('lafkiri-changer-front' === $handle) {
            return str_replace(' src', ' async defer src', $tag);
        }
        return $tag;
    }
    
    /**
     * AJAX handler for saving replacements
     */
    public function ajax_save() {
        $this->verify_request();
        
        $original = isset($_POST['original']) ? sanitize_text_field($_POST['original']) : '';
        $replacement = isset($_POST['replacement']) ? sanitize_text_field($_POST['replacement']) : '';
        
        if (empty($original) {
            wp_send_json_error(['message' => esc_html__('Original text is required', 'lafkiri-changer')]);
        }
        
        $replacements = get_option('lafkiri_changer_replacements', []);
        $replacements[$original] = $replacement;
        update_option('lafkiri_changer_replacements', $replacements);
        
        wp_send_json_success([
            'message' => esc_html__('Replacement saved successfully!', 'lafkiri-changer'),
            'replacements' => $replacements
        ]);
    }
    
    /**
     * AJAX handler for deleting replacements
     */
    public function ajax_delete() {
        $this->verify_request();
        
        $original = isset($_POST['original']) ? sanitize_text_field($_POST['original']) : '';
        
        if (empty($original)) {
            wp_send_json_error(['message' => esc_html__('Original text is required', 'lafkiri-changer')]);
        }
        
        $replacements = get_option('lafkiri_changer_replacements', []);
        
        if (isset($replacements[$original])) {
            unset($replacements[$original]);
            update_option('lafkiri_changer_replacements', $replacements);
            
            wp_send_json_success([
                'message' => esc_html__('Replacement deleted successfully!', 'lafkiri-changer'),
                'replacements' => $replacements
            ]);
        }
        
        wp_send_json_error(['message' => esc_html__('Replacement not found', 'lafkiri-changer')]);
    }
    
    /**
     * Verify AJAX request
     */
    private function verify_request() {
        check_ajax_referer('lafkiri_changer_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('Permission denied', 'lafkiri-changer')]);
        }
    }
    
    /**
     * Render admin page
     */
    public function admin_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'lafkiri-changer'));
        }
        
        $replacements = get_option('lafkiri_changer_replacements', []);
        ?>
        <div class="wrap lafkiri-changer">
            <h1><?php echo esc_html__('Lafkiri Changer', 'lafkiri-changer'); ?></h1>
            
            <div class="card">
                <h2><?php echo esc_html__('Add New Replacement', 'lafkiri-changer'); ?></h2>
                <form id="lafkiri-changer-form" class="lafkiri-form">
                    <div class="form-group">
                        <label for="original-text"><?php echo esc_html__('Original Text:', 'lafkiri-changer'); ?></label>
                        <input type="text" id="original-text" name="original" required class="regular-text">
                    </div>
                    <div class="form-group">
                        <label for="replacement-text"><?php echo esc_html__('Replacement Text:', 'lafkiri-changer'); ?></label>
                        <input type="text" id="replacement-text" name="replacement" required class="regular-text">
                    </div>
                    <button type="submit" class="button button-primary">
                        <?php echo esc_html__('Save Replacement', 'lafkiri-changer'); ?>
                    </button>
                </form>
            </div>
            
            <div class="card">
                <h2><?php echo esc_html__('Current Replacements', 'lafkiri-changer'); ?></h2>
                <div id="replacements-list">
                    <?php if (empty($replacements)) : ?>
                        <p><?php echo esc_html__('No replacements added yet.', 'lafkiri-changer'); ?></p>
                    <?php else : ?>
                        <table class="wp-list-table widefat fixed striped">
                            <thead>
                                <tr>
                                    <th><?php echo esc_html__('Original', 'lafkiri-changer'); ?></th>
                                    <th><?php echo esc_html__('Replacement', 'lafkiri-changer'); ?></th>
                                    <th><?php echo esc_html__('Actions', 'lafkiri-changer'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($replacements as $original => $replacement) : ?>
                                    <tr>
                                        <td><?php echo esc_html($original); ?></td>
                                        <td><?php echo esc_html($replacement); ?></td>
                                        <td>
                                            <button class="button button-small delete-replacement" 
                                                    data-original="<?php echo esc_attr($original); ?>">
                                                <?php echo esc_html__('Delete', 'lafkiri-changer'); ?>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="card">
                <h2><?php echo esc_html__('How It Works', 'lafkiri-changer'); ?></h2>
                <ul>
                    <li><?php echo esc_html__('Replaces text in content, attributes (placeholder, title, alt, etc.)', 'lafkiri-changer'); ?></li>
                    <li><?php echo esc_html__('Works with dynamic content (AJAX loaded elements)', 'lafkiri-changer'); ?></li>
                    <li><?php echo esc_html__('Case-insensitive matching (but preserves original case)', 'lafkiri-changer'); ?></li>
                    <li><?php echo esc_html__('Whole word matching only (prevents partial replacements)', 'lafkiri-changer'); ?></li>
                </ul>
                
                <h3><?php echo esc_html__('Tips', 'lafkiri-changer'); ?></h3>
                <ul>
                    <li><?php echo esc_html__('For phrases, include the entire phrase you want to replace', 'lafkiri-changer'); ?></li>
                    <li><?php echo esc_html__('Avoid recursive replacements (e.g., "Phone" → "Telephone")', 'lafkiri-changer'); ?></li>
                    <li><?php echo esc_html__('Clear your cache if you use a caching plugin', 'lafkiri-changer'); ?></li>
                </ul>
            </div>
        </div>
        <?php
    }
}

// Initialize the plugin
new LafkiriChanger();

// Uninstall hook
register_uninstall_hook(__FILE__, 'lafkiri_changer_uninstall');

/**
 * Clean up on uninstall
 */
function lafkiri_changer_uninstall() {
    if (!defined('WP_UNINSTALL_PLUGIN')) {
        exit;
    }
    
    delete_option('lafkiri_changer_replacements');
}