<?php
/**
 * Plugin Name: Akilli Story Publisher
 * Description: Publicação independente de imagens editoriais em Stories do Instagram e Facebook.
 * Version: 0.1.1
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Author: Akilli Brasil
 * Author URI: https://akillibrasil.com/
 * License: GPL-2.0-or-later
 * Text Domain: akilli-story-publisher
 */
if (!defined('ABSPATH')) exit;
define('AKSP_VERSION', '0.1.1');
require_once __DIR__.'/includes/core.php';
require_once __DIR__.'/includes/meta.php';
require_once __DIR__.'/includes/queue.php';
require_once __DIR__.'/includes/admin.php';
register_activation_hook(__FILE__, 'aksp_install');
register_deactivation_hook(__FILE__, 'aksp_deactivate');
add_filter('cron_schedules', function($s){$s['aksp_minute']=['interval'=>60,'display'=>'Akilli: 1 minuto'];return $s;});
add_action('aksp_tick','aksp_worker');
add_action('aksp_job','aksp_process',10,1);
add_action('rest_api_init','aksp_routes');
add_action('init','aksp_upgrade_schema',5);
add_action('admin_menu','aksp_menu');
add_action('admin_post_aksp_manual','aksp_manual_admin');
add_action('admin_post_aksp_settings','aksp_save_settings');
add_action('admin_post_aksp_connect','aksp_connect');
add_action('admin_post_aksp_disconnect','aksp_disconnect');
add_action('admin_post_aksp_retry','aksp_retry_admin');
