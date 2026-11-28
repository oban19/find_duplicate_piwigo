<?php
// Mocking global environment for Piwigo in an isolated temp directory
// so tests never create _data/ or temporary files inside the repository workspace.
$fd_test_root = rtrim(sys_get_temp_dir(), '/\\') . '/piwigo_fd_test_' . getmypid() . '_' . uniqid('', true) . '/';
if (!is_dir($fd_test_root)) {
    @mkdir($fd_test_root, 0755, true);
}

register_shutdown_function(function () use ($fd_test_root) {
    if (!is_dir($fd_test_root)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fd_test_root, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($fd_test_root);
});

define('PHPWG_ROOT_PATH', $fd_test_root);
define('PHPWG_PLUGINS_PATH', PHPWG_ROOT_PATH . 'plugins/');
if (!defined('ACCESS_ADMINISTRATOR')) {
    define('ACCESS_ADMINISTRATOR', 'admin');
}

// Dummy function to replace core function
if (!function_exists('l10n')) { function l10n($str) { return $str; } }
function get_root_url() {
    return '/';
}

if (!function_exists('check_status')) {
    function check_status($status) {
        return true;
    }
}

global $prefixeTable;
$prefixeTable = 'piwigo_';
if (!defined('IMAGES_TABLE')) {
    define('IMAGES_TABLE', $prefixeTable . 'images');
}
if (!defined('IMAGE_CATEGORY_TABLE')) {
    define('IMAGE_CATEGORY_TABLE', $prefixeTable . 'image_category');
}

// Mock add_event_handler so it doesn't fail when the plugin includes main.inc.php
if (!function_exists('add_event_handler')) {
    function add_event_handler($event, $function, $priority = 50) {
        // Do nothing for tests
    }
}

// Global variables to capture SQL queries and mock Piwigo API calls for assertions
global $captured_queries, $mock_fetch_assoc_result, $mock_fetch_assoc_queue;
global $mock_pwg_token_calls, $mock_pwg_token_throw;
global $mock_conf_updates, $mock_conf_deletes, $mock_deleted_elements, $mock_loaded_languages;
global $mock_derivative_path, $mock_derivative_throw, $mock_derivative_calls;

$captured_queries = [];
$mock_fetch_assoc_result = false;
$mock_fetch_assoc_queue = null;
$mock_pwg_token_calls = 0;
$mock_pwg_token_throw = false;
$mock_conf_updates = [];
$mock_conf_deletes = [];
$mock_deleted_elements = [];
$mock_loaded_languages = [];
$mock_derivative_path = '';
$mock_derivative_throw = false;
$mock_derivative_calls = [];

if (!function_exists('pwg_query')) {
    function pwg_query($query) {
        global $captured_queries;
        $captured_queries[] = trim($query);
        return true;
    }
}

if (!function_exists('pwg_db_fetch_assoc')) {
    function pwg_db_fetch_assoc($result) {
        global $mock_fetch_assoc_result, $mock_fetch_assoc_queue;
        if (is_array($mock_fetch_assoc_queue)) {
            return !empty($mock_fetch_assoc_queue) ? array_shift($mock_fetch_assoc_queue) : false;
        }
        return $mock_fetch_assoc_result;
    }
}

if (!function_exists('get_pwg_token')) {
    function get_pwg_token() {
        return 'test_csrf_token';
    }
}

if (!function_exists('check_pwg_token')) {
    function check_pwg_token() {
        global $mock_pwg_token_calls, $mock_pwg_token_throw;
        $mock_pwg_token_calls++;
        if ($mock_pwg_token_throw) {
            throw new RuntimeException('Invalid CSRF token');
        }
        return true;
    }
}

if (!function_exists('conf_update_param')) {
    function conf_update_param($param, $value) {
        global $conf, $mock_conf_updates;
        if (!is_array($conf)) {
            $conf = [];
        }
        $conf[$param] = $value;
        $mock_conf_updates[] = ['param' => $param, 'value' => $value];
    }
}

if (!function_exists('conf_delete_param')) {
    function conf_delete_param($param) {
        global $conf, $mock_conf_deletes;
        if (is_array($conf) && array_key_exists($param, $conf)) {
            unset($conf[$param]);
        }
        $mock_conf_deletes[] = $param;
    }
}

if (!function_exists('delete_elements')) {
    function delete_elements($ids, $delete_files = false) {
        global $mock_deleted_elements;
        $mock_deleted_elements[] = ['ids' => $ids, 'delete_files' => $delete_files];
    }
}

if (!function_exists('load_language')) {
    function load_language($filename, $dir = '') {
        global $mock_loaded_languages;
        $mock_loaded_languages[] = ['filename' => $filename, 'dir' => $dir];
    }
}

if (!class_exists('PluginMaintain')) {
    class PluginMaintain {
        protected $plugin_id;
        public function __construct($plugin_id) {
            $this->plugin_id = $plugin_id;
        }
    }
}

if (!class_exists('SrcImage')) {
    class SrcImage {
        public $row;
        public function __construct($row) {
            $this->row = $row;
        }
    }
}

if (!class_exists('ImageStdParams')) {
    class ImageStdParams {
        public static function get_by_type($type) {
            return ['type' => $type];
        }
    }
}

if (!class_exists('DerivativeImage')) {
    class DerivativeImage {
        private $params;
        private $src;
        public function __construct($params, $src) {
            $this->params = $params;
            $this->src = $src;
        }
        public function get_path() {
            global $mock_derivative_path, $mock_derivative_throw, $mock_derivative_calls;
            $mock_derivative_calls[] = ['params' => $this->params, 'row' => $this->src->row];
            if ($mock_derivative_throw) {
                throw new RuntimeException('Derivative lookup failed');
            }
            return $mock_derivative_path;
        }
    }
}

// Include the plugin files to make functions and classes available
require_once __DIR__ . '/../main.inc.php';
require_once __DIR__ . '/../include/functions.inc.php';
require_once __DIR__ . '/../maintain.inc.php';

// Helper function to reset test state
function reset_captured_queries() {
    global $captured_queries, $mock_fetch_assoc_result, $mock_fetch_assoc_queue;
    global $mock_pwg_token_calls, $mock_pwg_token_throw;
    global $mock_conf_updates, $mock_conf_deletes, $mock_deleted_elements, $mock_loaded_languages;
    global $mock_derivative_path, $mock_derivative_throw, $mock_derivative_calls;

    $captured_queries = [];
    $mock_fetch_assoc_result = false;
    $mock_fetch_assoc_queue = null;
    $mock_pwg_token_calls = 0;
    $mock_pwg_token_throw = false;
    $mock_conf_updates = [];
    $mock_conf_deletes = [];
    $mock_deleted_elements = [];
    $mock_loaded_languages = [];
    $mock_derivative_path = '';
    $mock_derivative_throw = false;
    $mock_derivative_calls = [];
}

// Helper function to get captured queries
function get_captured_queries() {
    global $captured_queries;
    return $captured_queries;
}
