<?php
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

check_status(ACCESS_ADMINISTRATOR);

global $template, $page;

include_once(PHPWG_ROOT_PATH . 'admin/include/functions.php');
include_once(FIND_DUPLICATES_PATH . 'main.inc.php');
include_once(FIND_DUPLICATES_PATH . 'include/functions.inc.php');

// Verify table existence early (in case plugin is accessed while uninstalled)
$escaped_table_like = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), FIND_DUPLICATES_TABLE);
$table_check = pwg_query("SHOW TABLES LIKE '" . $escaped_table_like . "'");
if (!pwg_db_fetch_assoc($table_check)) {
  $page['errors'][] = l10n('An error occurred.');
  return;
}

// Safe check for development - ensure is_favorite column exists
find_duplicates_ensure_favorite_column();

// Helper: send JSON response with safe headers and terminate
function find_duplicates_json_response($payload, $status_code = 200) {
  if (!headers_sent()) {
    if ($status_code !== 200 && function_exists('http_response_code')) {
      http_response_code($status_code);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
  }
  echo json_encode($payload);
  die();
}

// Resolve AJAX action (prefer POST, fallback to GET for routing compatibility)
$fd_ajax_action = isset($_POST['action']) ? $_POST['action'] : (isset($_GET['action']) ? $_GET['action'] : '');

$fd_ajax_result = find_duplicates_handle_ajax_action($fd_ajax_action, $_POST, $_SERVER);
if ($fd_ajax_result !== null) {
  find_duplicates_json_response($fd_ajax_result['payload'], $fd_ajax_result['status_code']);
}

// User Settings
global $conf;

$should_save_settings = (isset($_GET['similarity']) || isset($_GET['fd_mode']));

// Read similarity
$similarity_limit = isset($_GET['similarity'])
  ? (int)$_GET['similarity']
  : (isset($conf['find_duplicates_similarity']) ? (int)$conf['find_duplicates_similarity'] : 100);
if ($similarity_limit < 80) $similarity_limit = 80;
if ($similarity_limit > 100) $similarity_limit = 100;

// Read same_album
$same_album = isset($_GET['same_album'])
  ? ($_GET['same_album'] == '1' ? 1 : 0)
  : (isset($conf['find_duplicates_same_album']) ? (int)$conf['find_duplicates_same_album'] : 0);

// Read fd_mode
$fd_mode = isset($_GET['fd_mode'])
  ? $_GET['fd_mode']
  : (isset($conf['find_duplicates_mode']) ? $conf['find_duplicates_mode'] : 'visual');
if (!in_array($fd_mode, array('visual', 'time'))) $fd_mode = 'visual';

$fd_show_hidden = (isset($_GET['fd_show_hidden']) && $_GET['fd_show_hidden'] == '1') ? 1 : 0;

$fd_time_interval = isset($_GET['fd_time_interval'])
  ? (int)$_GET['fd_time_interval']
  : (isset($conf['find_duplicates_time_interval']) ? (int)$conf['find_duplicates_time_interval'] : 15);
$allowed_time_intervals = array(5, 10, 15, 30, 60);
if (!in_array($fd_time_interval, $allowed_time_intervals, true)) {
  $fd_time_interval = 15;
}
$fd_search_group = isset($_GET['fd_search_group']) ? $_GET['fd_search_group'] : '';

$fd_filter_album = isset($_GET['fd_filter_album'])
  ? (int)$_GET['fd_filter_album']
  : (isset($conf['find_duplicates_filter_album']) ? (int)$conf['find_duplicates_filter_album'] : 0);

// Save to db only if a valid CSRF token is provided
$token = isset($_POST['pwg_token']) ? $_POST['pwg_token'] : (isset($_GET['pwg_token']) ? $_GET['pwg_token'] : '');
$is_valid_token = (!empty($token) && function_exists('get_pwg_token') && hash_equals(get_pwg_token(), $token));

if ($should_save_settings && $is_valid_token) {
  conf_update_param('find_duplicates_similarity', $similarity_limit);
  conf_update_param('find_duplicates_same_album', $same_album);
  conf_update_param('find_duplicates_mode', $fd_mode);
  conf_update_param('find_duplicates_filter_album', $fd_filter_album);
  conf_update_param('find_duplicates_time_interval', $fd_time_interval);
}

if ($should_save_settings) {
  $conf['find_duplicates_similarity'] = $similarity_limit;
  $conf['find_duplicates_same_album'] = $same_album;
  $conf['find_duplicates_mode'] = $fd_mode;
  $conf['find_duplicates_filter_album'] = $fd_filter_album;
  $conf['find_duplicates_time_interval'] = $fd_time_interval;
}

// User Settings for Pagination
$current_page_idx = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$items_per_page = 20;

// ---------------------------------------------------------
// Fetch All Categories for Filter
// ---------------------------------------------------------
$categories = array();
$query = 'SELECT id, name, uppercats, global_rank FROM ' . CATEGORIES_TABLE . ' ORDER BY global_rank ASC';
$result = pwg_query($query);
while ($row = pwg_db_fetch_assoc($result)) {
  $uppercats_str = (string)$row['uppercats'];
  $cat_name_str = (string)$row['name'];
  $depth = substr_count($uppercats_str, ',');
  $indent = str_repeat('&nbsp;&nbsp;&nbsp;', $depth);
  if ($depth > 0) $indent .= '- ';

  $categories[] = array(
    'id' => $row['id'],
    'name' => $cat_name_str,
    'uppercats' => $uppercats_str,
    'uppercats_arr' => explode(',', $uppercats_str),
    'display_name' => $indent . htmlspecialchars($cat_name_str)
  );
}

// ---------------------------------------------------------
// Default Page View Data
// ---------------------------------------------------------
$scan_stats = find_duplicates_get_scan_stats();
$total_images = $scan_stats['total'];
$hashed_images = $scan_stats['hashed'];
$failed_images = $scan_stats['failed'];

// Find Duplicates
$duplicates = array();

// If mode is 'time', we don't require full hashing.
$is_scan_complete = (($hashed_images + $failed_images) > 0 && ($hashed_images + $failed_images) >= $total_images);
$can_show_duplicates = ($fd_mode == 'time' || $is_scan_complete);

if ($can_show_duplicates)
{
  // Cache Setup
  $cache_dir = find_duplicates_ensure_cache_dir();
  $cache_secret = find_duplicates_get_cache_secret();
  $metadata_sig = find_duplicates_get_metadata_signature();

  // Cache key depends on heavy grouping parameters + DB metadata signature.
  // We use v15 to include low-entropy visual filtering and metadata signature invalidation.
  $cache_filename = $cache_dir . '/cache_v15_s' . $similarity_limit . '_a' . $same_album . '_h' . $hashed_images . '_n' . $total_images . '_m' . $fd_mode . '_t' . $fd_time_interval . '_d' . $metadata_sig . '_' . $cache_secret . '.json';

  $cache_valid = false;
  if (file_exists($cache_filename)) {
    // Load from cache
    $cached_data = @file_get_contents($cache_filename);
    if ($cached_data !== false && $cached_data !== '') {
      $decoded = json_decode($cached_data, true);
      if (is_array($decoded) && json_last_error() === JSON_ERROR_NONE) {
        $duplicates = $decoded;
        $cache_valid = true;
      }
    }
  }

  if (!$cache_valid) {
    $duplicates = array();
    // Generate data
    $max_diff = round((100 - $similarity_limit) / 100 * 64);
    
    if ($fd_mode == 'time') {
      // In time mode, we don't care about phash, so we can use a LEFT JOIN
      // or simply query from IMAGES_TABLE directly.
      $query = '
        SELECT i.id, i.path, i.name, i.file, i.date_creation, i.latitude, i.longitude, i.rotation, i.width, i.height, ic.category_id, c.name as cat_name
        FROM ' . IMAGES_TABLE . ' i
        LEFT JOIN ' . IMAGE_CATEGORY_TABLE . ' ic ON i.id = ic.image_id
        LEFT JOIN ' . CATEGORIES_TABLE . ' c ON ic.category_id = c.id
        ORDER BY i.date_creation ASC';
    } else {
      $query = '
        SELECT i.id, i.path, i.name, i.file, i.date_creation, i.latitude, i.longitude, i.rotation, i.width, i.height, h.phash, ic.category_id, c.name as cat_name
        FROM ' . FIND_DUPLICATES_TABLE . ' h
        INNER JOIN ' . IMAGES_TABLE . ' i ON h.image_id = i.id
        LEFT JOIN ' . IMAGE_CATEGORY_TABLE . ' ic ON i.id = ic.image_id
        LEFT JOIN ' . CATEGORIES_TABLE . ' c ON ic.category_id = c.id
        WHERE h.phash != \'failed\'
        ORDER BY i.date_creation ASC';
    }
      
    $result = pwg_query($query);
    
    $images_data = array();
    while ($row = pwg_db_fetch_assoc($result))
    {
      $img_id = $row['id'];
      if (!isset($images_data[$img_id])) {
        // Check for Motion Picture based on common vendor conventions (Pixel .MP, Samsung MotionPhoto, MVIMG, etc.)
        $has_motion = find_duplicates_is_motion_photo($row['file'], $row['name']);

        // Generate proper web URLs to prevent "file:///" errors in browsers
        $full_url = get_root_url() . $row['path'];
        $thumb_url = $full_url;
        if (class_exists('SrcImage') && class_exists('DerivativeImage')) {
          try {
            $src_img = new SrcImage($row);
            $thumb_type = defined('IMG_THUMB') ? IMG_THUMB : 'thumb';
            $deriv_thumb = new DerivativeImage($thumb_type, $src_img);
            $generated_thumb_url = $deriv_thumb->get_url();
            if (!empty($generated_thumb_url)) {
              $thumb_url = $generated_thumb_url;
            }
          } catch (Throwable $e) {
            // Fallback to full_url
          }
        }

        $images_data[$img_id] = array(
          'ID' => $row['id'],
          'PATH' => $row['path'],
          'FULL_URL' => $full_url,
          'THUMB_URL' => $thumb_url,
          'FILE' => $row['file'],
          'NAME' => $row['name'] ? $row['name'] : $row['file'],
          'URL' => get_root_url() . 'admin.php?page=photo-' . $row['id'],
          'PHASH' => isset($row['phash']) ? $row['phash'] : '',
          'DATE_CREATION' => $row['date_creation'],
          'HAS_GPS' => (!empty($row['latitude']) && !empty($row['longitude'])) ? 1 : 0,
          'HAS_MOTION' => $has_motion,
          'ALBUMS' => array()
        );
      }
      if ($row['category_id']) {
        $images_data[$img_id]['ALBUMS'][$row['category_id']] = $row['cat_name'];
      }
    }
    
    // Grouping logic
    $groups = array();
    
    if ($fd_mode == 'time') {
      $groups = find_duplicates_group_by_time($images_data, $fd_time_interval, $same_album);
    } else { // 'visual' mode
      $groups = find_duplicates_group_visual($images_data, $max_diff, $same_album);
    }
    
    foreach ($groups as $group_ids) {
      $group_images = array();
      $album_counts_for_group = array();
      $album_names_for_group = array();
      $lead_hash = '';
      $group_total_bytes = 0;
      $oldest_date = null;
      
      foreach ($group_ids as $idx => $id) {
        $img_data = $images_data[$id];

        // Calculate filesize lazily only for duplicate images
        if (!isset($img_data['FILE_SIZE_BYTES'])) {
          $file_path_abs = PHPWG_ROOT_PATH . $img_data['PATH'];
          $filesize_str = '';
          $bytes = 0;
          if (file_exists($file_path_abs)) {
            $bytes = filesize($file_path_abs);
            $filesize_str = find_duplicates_format_bytes($bytes);
          }
          $images_data[$id]['FILE_SIZE'] = $filesize_str;
          $images_data[$id]['FILE_SIZE_BYTES'] = $bytes;
          $img_data['FILE_SIZE'] = $filesize_str;
          $img_data['FILE_SIZE_BYTES'] = $bytes;
        }

        $group_total_bytes += $img_data['FILE_SIZE_BYTES'];

        if (!empty($img_data['DATE_CREATION']) && strpos($img_data['DATE_CREATION'], '0000-00-00') !== 0) {
          $ts = strtotime($img_data['DATE_CREATION']);
          if ($ts !== false && $ts > 0) {
            if ($oldest_date === null || $ts < $oldest_date) {
              $oldest_date = $ts;
            }
          }
        }
        
        $group_images[] = $img_data;
        if ($idx === 0) {
          $lead_hash = $images_data[$id]['PHASH'];
        }

        // Count album occurrences in the group
        if (!empty($img_data['ALBUMS'])) {
          foreach ($img_data['ALBUMS'] as $album_id => $a_name) {
            if (!isset($album_counts_for_group[$album_id])) {
              $album_counts_for_group[$album_id] = 0;
              $album_names_for_group[$album_id] = $a_name;
            }
            $album_counts_for_group[$album_id]++;
          }
        }
      }

      $album_name = '';
      if (!empty($album_counts_for_group)) {
        // Find album with the most photos (or first maximum on tie)
        $max_count = -1;
        $best_album_id = null;
        foreach ($album_counts_for_group as $album_id => $count) {
          if ($count > $max_count) {
            $max_count = $count;
            $best_album_id = $album_id;
          }
        }
        if ($best_album_id !== null) {
          $album_name = $album_names_for_group[$best_album_id];
        }
      }
      
      $duplicates[] = array(
        'PHASH' => $lead_hash . ($max_diff > 0 ? ' (~' . $similarity_limit . '%)' : ''),
        'BASE_ALBUM_NAME' => $album_name,
        'TOTAL_SIZE' => find_duplicates_format_bytes($group_total_bytes),
        'TOTAL_SIZE_BYTES' => $group_total_bytes,
        'OLDEST_DATE_TS' => $oldest_date,
        'IMAGES' => $group_images
      );
    }
    
    // Save to cache atomically without clearing other filter variants
    $tmp_cache_file = $cache_filename . '.' . uniqid('tmp_', true);
    $encoded_cache = json_encode($duplicates);
    if ($encoded_cache !== false && @file_put_contents($tmp_cache_file, $encoded_cache, LOCK_EX) !== false) {
      if (!@rename($tmp_cache_file, $cache_filename)) {
        @unlink($tmp_cache_file);
        @file_put_contents($cache_filename, $encoded_cache, LOCK_EX);
      }
    } elseif (file_exists($tmp_cache_file)) {
      @unlink($tmp_cache_file);
    }

    find_duplicates_prune_cache($cache_dir, 20);
  }
}

// ---------------------------------------------------------
// Filtering Phase (in-memory after loading/generating cache)
// ---------------------------------------------------------

// 1. Fetch current favorites state from DB to dynamically inject it
$all_ids = array();
foreach ($duplicates as $group) {
  foreach ($group['IMAGES'] as $img) {
    $img_id_int = (int)$img['ID'];
    $all_ids[$img_id_int] = $img_id_int;
  }
}

$favorites_map = array();
if (!empty($all_ids)) {
  $chunks = array_chunk(array_values($all_ids), 500);
  foreach ($chunks as $chunk) {
    $query = 'SELECT image_id, is_favorite FROM ' . FIND_DUPLICATES_TABLE . ' WHERE is_favorite = 1 AND image_id IN (' . implode(',', $chunk) . ')';
    $result = pwg_query($query);
    while ($row = pwg_db_fetch_assoc($result)) {
      $favorites_map[$row['image_id']] = true;
    }
  }
}

// 2. Determine allowed album IDs for filtering (selected album + its sub-albums)
$allowed_album_ids = array();
if ($fd_filter_album > 0) {
  $allowed_album_ids[$fd_filter_album] = true;
  $filter_album_str = (string)$fd_filter_album;
  foreach ($categories as $cat) {
    // If uppercats contains the selected album ID, it's a sub-album
    if (in_array($filter_album_str, $cat['uppercats_arr'])) {
      $allowed_album_ids[$cat['id']] = true;
    }
  }
}

// 3. Apply filtering for Search, Favorites and Album
$filter_result = find_duplicates_filter_groups($duplicates, $favorites_map, $allowed_album_ids, $fd_show_hidden, $fd_search_group);
$filtered_duplicates = $filter_result['groups'];
$total_images_in_groups = $filter_result['total_images_in_groups'];

// Sort Logic
$allowed_sorts = array('default', 'size_desc', 'size_asc', 'count_desc', 'count_asc', 'date_desc', 'date_asc', 'alpha_asc', 'alpha_desc');
$sort_opt = (isset($_GET['sort']) && in_array($_GET['sort'], $allowed_sorts, true)) ? $_GET['sort'] : 'default';
$filtered_duplicates = find_duplicates_sort_groups($filtered_duplicates, $sort_opt);

// Pagination logic
$pagination = find_duplicates_paginate_groups($filtered_duplicates, $current_page_idx, $items_per_page);
$total_duplicates_groups = $pagination['total_groups'];
$total_pages = $pagination['total_pages'];
$current_page_idx = $pagination['current_page'];
$duplicates_page = $pagination['items'];
$start_page = $pagination['start_page'];
$end_page = $pagination['end_page'];

$template->assign(array(
  'FD_DUPLICATES' => $duplicates_page,
  'FD_TOTAL_GROUPS' => $total_duplicates_groups,
  'FD_TOTAL_IMAGES_IN_GROUPS' => $total_images_in_groups,
  'FD_CURRENT_PAGE' => $current_page_idx,
  'FD_TOTAL_PAGES' => $total_pages,
  'FD_START_PAGE' => $start_page,
  'FD_END_PAGE' => $end_page,
  'FD_TOTAL_IMAGES' => $total_images,
  'FD_HASHED_IMAGES' => $hashed_images,
  'FD_FAILED_IMAGES' => $failed_images,
  'FD_FAILED_PERCENT' => ($total_images > 0) ? ($failed_images / $total_images) * 100 : 0,
  'FD_ACTION_URL' => FIND_DUPLICATES_ADMIN,
  'PWG_TOKEN' => get_pwg_token(),
  'FD_PAGE_NAME' => isset($_GET['page']) ? $_GET['page'] : 'plugin-' . FIND_DUPLICATES_ID,
  'FD_SIMILARITY' => $similarity_limit,
  'FD_SAME_ALBUM' => $same_album,
  'FD_MODE' => $fd_mode,
  'FD_SHOW_HIDDEN' => $fd_show_hidden,
  'FD_TIME_INTERVAL' => $fd_time_interval,
  'FD_SEARCH_GROUP' => $fd_search_group,
  'FD_TOTAL_SAVED_SPACE' => find_duplicates_format_bytes(isset($conf['find_duplicates_saved_space']) ? (int)$conf['find_duplicates_saved_space'] : 0),
  'FD_SORT' => htmlspecialchars($sort_opt),
  'FD_CATEGORIES' => $categories,
  'FD_FILTER_ALBUM' => $fd_filter_album,
  'FD_VERSION' => defined('FIND_DUPLICATES_VERSION') ? FIND_DUPLICATES_VERSION : '1.0.0',
));

$template->set_filenames(array('plugin_admin_content' => FIND_DUPLICATES_PATH . 'admin.tpl'));
$template->assign_var_from_handle('ADMIN_CONTENT', 'plugin_admin_content');
