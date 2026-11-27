<?php
/**
 * Plugin Name: Practice — TOEFL Reading
 * Description: ETS-style TOEFL Reading simulator with multi-module support.
 * Version:     2.6.1
 * Author:      You
 */

if (!defined('ABSPATH')) exit;

define('PTR_VERSION', '2.6.1');
define('PTR_DIR', plugin_dir_path(__FILE__));
define('PTR_URL', plugin_dir_url(__FILE__));

// 1. CPT, DB tables, cron, and ACF fields
// ... (Sections 1, 2, 2b, 3)

register_activation_hook(__FILE__, 'ptr_install_tables');

// 2. Logic, DB helpers, and AJAX handlers
require_once PTR_DIR . 'engine.php';

// 3. Shortcode, routing, and rendered views
require_once PTR_DIR . 'views.php';
