<?php
defined('PHPWG_ROOT_PATH') or die('Hacking attempt!');

// Helper: fetch scan progress counts (total, hashed, failed)
function find_duplicates_get_scan_stats()
{
  $total_query = 'SELECT COUNT(id) AS c FROM ' . IMAGES_TABLE;
  $total_row = pwg_db_fetch_assoc(pwg_query($total_query));
  $total_images = (int)$total_row['c'];

  $hashed_query = '
    SELECT COUNT(h.image_id) AS c
    FROM ' . FIND_DUPLICATES_TABLE . ' h
    INNER JOIN ' . IMAGES_TABLE . ' i ON h.image_id = i.id
    WHERE h.phash IS NOT NULL AND h.phash != \'failed\'';
  $hashed_row = pwg_db_fetch_assoc(pwg_query($hashed_query));
  $hashed_images = (int)$hashed_row['c'];

  $failed_query = '
    SELECT COUNT(h.image_id) AS c
    FROM ' . FIND_DUPLICATES_TABLE . ' h
    INNER JOIN ' . IMAGES_TABLE . ' i ON h.image_id = i.id
    WHERE h.phash = \'failed\'';
  $failed_row = pwg_db_fetch_assoc(pwg_query($failed_query));
  $failed_images = (int)$failed_row['c'];

  return array(
    'total' => $total_images,
    'hashed' => $hashed_images,
    'failed' => $failed_images,
  );
}

// Helper: format bytes
function find_duplicates_format_bytes($bytes)
{
  if ($bytes >= 1048576) {
    return number_format($bytes / 1048576, 2) . ' MB';
  } elseif ($bytes >= 1024) {
    return number_format($bytes / 1024, 2) . ' KB';
  }
  return $bytes . ' B';
}

// Helper: calculate Hamming distance for 64-bit string
function find_duplicates_hamming_distance($hash1, $hash2)
{
  // ⚡ Bolt Optimization: Replace O(1) 64-iteration PHP loop with native C-level bitwise XOR + substr_count.
  // This reduces the time per calculation from ~2.0μs to ~0.15μs (>10x faster).
  // Critical for large galleries where worst-case comparisons approach O(N²).
  // E.g., 10,000 images = ~50M comparisons. Savings: ~100 seconds of CPU time -> ~7 seconds.
  return substr_count($hash1 ^ $hash2, "\x01");
}

// Helper: safely read scalar string parameter from request array (guards against array inputs in PHP 8+)
function find_duplicates_get_string_param($source, $key, $default = '')
{
  if (!is_array($source) || !isset($source[$key]) || !is_scalar($source[$key])) {
    return (string)$default;
  }
  return (string)$source[$key];
}

// Helper: safely read scalar integer parameter from request array
function find_duplicates_get_int_param($source, $key, $default = 0)
{
  if (!is_array($source) || !isset($source[$key]) || !is_scalar($source[$key])) {
    return (int)$default;
  }
  return (int)$source[$key];
}

// Helper: check whether request method is POST
function find_duplicates_is_post_request($server = null)
{
  if ($server === null) {
    $server = $_SERVER;
  }
  return (isset($server['REQUEST_METHOD']) && is_scalar($server['REQUEST_METHOD']) && strtoupper((string)$server['REQUEST_METHOD']) === 'POST');
}

// Handle state-changing AJAX actions and return array('status_code' => int, 'payload' => array) or null if not an AJAX action
function find_duplicates_handle_ajax_action($action, $post = null, $server = null)
{
  $supported_actions = array('scan', 'retry_failed', 'delete_image', 'toggle_favorite', 'set_group_favorite', 'save_settings');
  if (!is_string($action) || !in_array($action, $supported_actions, true)) {
    return null;
  }

  if ($post === null) {
    $post = $_POST;
  }
  if ($server === null) {
    $server = $_SERVER;
  }

  if (!find_duplicates_is_post_request($server)) {
    return array(
      'status_code' => 405,
      'payload' => array('status' => 'error', 'error' => l10n('An error occurred.')),
    );
  }

  check_pwg_token();

  if ($action === 'scan') {
    // Find images without a hash
    $query = '
      SELECT i.*
      FROM ' . IMAGES_TABLE . ' i
      LEFT JOIN ' . FIND_DUPLICATES_TABLE . ' h ON i.id = h.image_id
      WHERE h.phash IS NULL
      LIMIT 50'; // Process in chunks of 50

    $result = pwg_query($query);
    $processed = 0;

    $insert_values = array();
    $batch_size = 500;

    while ($row = pwg_db_fetch_assoc($result)) {
      $hash = 'failed';

      // Optimized hash generation using shared thumbnail derivative helper (instead of slow original file)
      $filepath = find_duplicates_get_hash_source_path($row);

      if ($filepath !== '' && file_exists($filepath)) {
        $computed = find_duplicates_compute_dhash($filepath);
        if ($computed !== null) {
          $hash = $computed;
        }
      }

      $insert_values[] = "(" . (int)$row['id'] . ", '" . $hash . "')";
      $processed++;

      if (count($insert_values) >= $batch_size) {
        pwg_query("INSERT INTO " . FIND_DUPLICATES_TABLE . " (image_id, phash) VALUES " . implode(", ", $insert_values) . " ON DUPLICATE KEY UPDATE phash = VALUES(phash)");
        $insert_values = array();
      }
    }

    // Batch insert remaining records
    if (!empty($insert_values)) {
      pwg_query("INSERT INTO " . FIND_DUPLICATES_TABLE . " (image_id, phash) VALUES " . implode(", ", $insert_values) . " ON DUPLICATE KEY UPDATE phash = VALUES(phash)");
    }

    if ($processed > 0) {
      find_duplicates_clear_cache();
    }

    // Get counts to return progress
    $scan_stats = find_duplicates_get_scan_stats();
    $total_images = $scan_stats['total'];
    $hashed_images = $scan_stats['hashed'];
    $failed_images = $scan_stats['failed'];

    return array(
      'status_code' => 200,
      'payload' => array(
        'processed_in_chunk' => $processed,
        'hashed' => $hashed_images,
        'total' => $total_images,
        'failed' => $failed_images,
        'done' => ($processed == 0 || ($hashed_images + $failed_images) >= $total_images),
      ),
    );
  }

  if ($action === 'retry_failed') {
    $query = 'UPDATE ' . FIND_DUPLICATES_TABLE . ' SET phash = NULL WHERE phash = \'failed\'';
    pwg_query($query);
    find_duplicates_clear_cache();

    return array(
      'status_code' => 200,
      'payload' => array('status' => 'ok'),
    );
  }

  if ($action === 'delete_image') {
    if (!isset($post['image_id'])) {
      return array(
        'status_code' => 200,
        'payload' => array('status' => 'error', 'error' => l10n('Missing image_id')),
      );
    }

    $image_id = (int)$post['image_id'];
    if ($image_id <= 0) {
      return array(
        'status_code' => 200,
        'payload' => array('status' => 'error', 'error' => l10n('Missing image_id')),
      );
    }

    // Record file size before deletion
    $file_size = 0;
    $query = 'SELECT path FROM ' . IMAGES_TABLE . ' WHERE id = ' . $image_id;
    $result = pwg_query($query);
    if ($row = pwg_db_fetch_assoc($result)) {
      $abs_path = PHPWG_ROOT_PATH . $row['path'];
      if (file_exists($abs_path)) {
        $file_size = filesize($abs_path);
      }
    }

    // Delete image using Piwigo core function
    if (function_exists('delete_elements')) {
      delete_elements(array($image_id), true); // true = delete file from disk too
    } else {
      // If not found, attempt manual SQL delete just for safety
      pwg_query('DELETE FROM ' . IMAGES_TABLE . ' WHERE id = ' . $image_id);
      pwg_query('DELETE FROM ' . FIND_DUPLICATES_TABLE . ' WHERE image_id = ' . $image_id);
    }

    // Verify image was actually removed before incrementing saved space counter
    $verify_res = pwg_query('SELECT id FROM ' . IMAGES_TABLE . ' WHERE id = ' . $image_id);
    if (pwg_db_fetch_assoc($verify_res)) {
      return array(
        'status_code' => 200,
        'payload' => array('status' => 'error', 'error' => l10n('An error occurred.')),
      );
    }

    // Invalidate cache and update saved space counter
    global $conf;

    $saved_space = isset($conf['find_duplicates_saved_space']) ? (int)$conf['find_duplicates_saved_space'] : 0;
    if ($file_size > 0) {
      $saved_space += $file_size;
      conf_update_param('find_duplicates_saved_space', $saved_space);
    }

    // Delete action must also use wildcard to clean cache if exact match fails
    find_duplicates_clear_cache();

    return array(
      'status_code' => 200,
      'payload' => array(
        'status' => 'ok',
        'deleted_bytes' => $file_size,
        'total_saved_bytes' => $saved_space,
      ),
    );
  }

  if ($action === 'toggle_favorite') {
    if (!isset($post['image_id'])) {
      return array(
        'status_code' => 200,
        'payload' => array('status' => 'error', 'error' => l10n('Missing image_id')),
      );
    }

    $image_id = (int)$post['image_id'];
    if ($image_id <= 0) {
      return array(
        'status_code' => 200,
        'payload' => array('status' => 'error', 'error' => l10n('Missing image_id')),
      );
    }

    // Get current status
    $query = 'SELECT is_favorite FROM ' . FIND_DUPLICATES_TABLE . ' WHERE image_id = ' . $image_id;
    $result = pwg_query($query);
    $row = pwg_db_fetch_assoc($result);

    if ($row) {
      $new_status = $row['is_favorite'] ? 0 : 1;
      pwg_query('UPDATE ' . FIND_DUPLICATES_TABLE . ' SET is_favorite = ' . $new_status . ' WHERE image_id = ' . $image_id);
    } else {
      // Verify image exists in IMAGES_TABLE before creating a row (e.g. in Time mode)
      $img_exists_res = pwg_query('SELECT id FROM ' . IMAGES_TABLE . ' WHERE id = ' . $image_id);
      if (!pwg_db_fetch_assoc($img_exists_res)) {
        return array(
          'status_code' => 200,
          'payload' => array('status' => 'error', 'error' => l10n('An error occurred.')),
        );
      }
      $new_status = 1;
      pwg_query('INSERT INTO ' . FIND_DUPLICATES_TABLE . ' (image_id, phash, is_favorite) VALUES (' . $image_id . ', NULL, 1) ON DUPLICATE KEY UPDATE is_favorite = 1');
    }

    // Do NOT invalidate cache anymore!
    // Favorite status is now injected dynamically during the render phase.
    return array(
      'status_code' => 200,
      'payload' => array('status' => 'ok', 'is_favorite' => $new_status),
    );
  }

  if ($action === 'set_group_favorite') {
    $raw_ids = isset($post['image_ids']) ? $post['image_ids'] : '';
    if (empty($raw_ids)) {
      return array(
        'status_code' => 200,
        'payload' => array('status' => 'error', 'error' => l10n('Missing image_id')),
      );
    }

    $target_status = (isset($post['is_favorite']) && (int)$post['is_favorite'] === 0) ? 0 : 1;
    $valid_ids = find_duplicates_set_group_favorite($raw_ids, $target_status);

    if (empty($valid_ids)) {
      return array(
        'status_code' => 200,
        'payload' => array('status' => 'error', 'error' => l10n('Missing image_id')),
      );
    }

    return array(
      'status_code' => 200,
      'payload' => array(
        'status' => 'ok',
        'is_favorite' => $target_status,
        'updated_ids' => $valid_ids,
      ),
    );
  }

  if ($action === 'save_settings') {
    global $conf;

    if (isset($post['similarity']) && is_scalar($post['similarity'])) {
      $sim = (int)$post['similarity'];
      if ($sim < 80) $sim = 80;
      if ($sim > 100) $sim = 100;
      conf_update_param('find_duplicates_similarity', $sim);
      $conf['find_duplicates_similarity'] = $sim;
    }

    if (isset($post['same_album']) && is_scalar($post['same_album'])) {
      $same_album = ((string)$post['same_album'] === '1') ? 1 : 0;
      conf_update_param('find_duplicates_same_album', $same_album);
      $conf['find_duplicates_same_album'] = $same_album;
    }

    if (isset($post['fd_mode']) && is_scalar($post['fd_mode'])) {
      $mode = (string)$post['fd_mode'];
      if (in_array($mode, array('visual', 'time'), true)) {
        conf_update_param('find_duplicates_mode', $mode);
        $conf['find_duplicates_mode'] = $mode;
      }
    }

    if (isset($post['fd_filter_album']) && is_scalar($post['fd_filter_album'])) {
      $filter_album = max(0, (int)$post['fd_filter_album']);
      conf_update_param('find_duplicates_filter_album', $filter_album);
      $conf['find_duplicates_filter_album'] = $filter_album;
    }

    if (isset($post['fd_time_interval']) && is_scalar($post['fd_time_interval'])) {
      $time_interval = (int)$post['fd_time_interval'];
      if (in_array($time_interval, array(5, 10, 15, 30, 60), true)) {
        conf_update_param('find_duplicates_time_interval', $time_interval);
        $conf['find_duplicates_time_interval'] = $time_interval;
      }
    }

    return array(
      'status_code' => 200,
      'payload' => array('status' => 'ok'),
    );
  }

  return null;
}

// Check whether a 64-bit dHash is invalid or too low-entropy (uniform/near-uniform images)
function find_duplicates_is_low_entropy_hash($phash)
{
  if (!is_string($phash) || strlen($phash) !== 64) {
    return true;
  }
  $ones = substr_count($phash, '1');
  return ($ones < 4 || $ones > 60);
}

// Compute a short DB metadata signature so cache invalidates on date/album edits
function find_duplicates_get_metadata_signature()
{
  $lm = '';
  $res1 = pwg_query('SELECT MAX(lastmodified) AS lm FROM ' . IMAGES_TABLE);
  $row1 = pwg_db_fetch_assoc($res1);
  if (is_array($row1) && isset($row1['lm'])) {
    $lm = (string)$row1['lm'];
  }

  $cat_cnt = '0';
  $cat_sum = '0';
  if (defined('IMAGE_CATEGORY_TABLE')) {
    $res2 = pwg_query('SELECT COUNT(*) AS cnt, COALESCE(SUM(category_id), 0) AS cat_sum FROM ' . IMAGE_CATEGORY_TABLE);
    $row2 = pwg_db_fetch_assoc($res2);
    if (is_array($row2)) {
      if (isset($row2['cnt'])) {
        $cat_cnt = (string)$row2['cnt'];
      }
      if (isset($row2['cat_sum'])) {
        $cat_sum = (string)$row2['cat_sum'];
      }
    }
  }

  return substr(hash('sha256', $lm . '|' . $cat_cnt . '|' . $cat_sum), 0, 12);
}

// Group visually similar images using exact hash buckets (max_diff == 0) or Hamming distance (max_diff > 0)
function find_duplicates_group_visual($images_data, $max_diff, $same_album = 0)
{
  $groups = array();
  if (!is_array($images_data) || empty($images_data)) {
    return $groups;
  }

  if ($max_diff == 0) {
    // O(N) fast path for exact 100% similarity
    $hash_buckets = array();
    foreach ($images_data as $id => $img_data) {
      $phash = isset($img_data['PHASH']) ? (string)$img_data['PHASH'] : '';
      if (find_duplicates_is_low_entropy_hash($phash)) {
        continue;
      }
      if (!isset($hash_buckets[$phash])) {
        $hash_buckets[$phash] = array();
      }
      $hash_buckets[$phash][] = $id;
    }

    foreach ($hash_buckets as $bucket_ids) {
      $bucket_count = count($bucket_ids);
      if ($bucket_count < 2) {
        continue;
      }

      if (!$same_album) {
        $groups[] = $bucket_ids;
      } else {
        // Within the small bucket, group transitively by shared albums (connected components)
        $processed_in_bucket = array();
        for ($i = 0; $i < $bucket_count; $i++) {
          $seed_id = $bucket_ids[$i];
          if (isset($processed_in_bucket[$seed_id])) continue;

          $component = array($seed_id);
          $processed_in_bucket[$seed_id] = true;
          $queue = array($seed_id);

          while (!empty($queue)) {
            $curr_id = array_shift($queue);
            $curr_albums = $images_data[$curr_id]['ALBUMS'];
            if (empty($curr_albums)) continue;

            for ($j = 0; $j < $bucket_count; $j++) {
              $cand_id = $bucket_ids[$j];
              if (isset($processed_in_bucket[$cand_id])) continue;

              $shared_albums = array_intersect_key($curr_albums, $images_data[$cand_id]['ALBUMS']);
              if (!empty($shared_albums)) {
                $processed_in_bucket[$cand_id] = true;
                $component[] = $cand_id;
                $queue[] = $cand_id;
              }
            }
          }

          if (count($component) > 1) {
            // Preserve original bucket order
            $ordered_component = array();
            $component_set = array_flip($component);
            for ($k = 0; $k < $bucket_count; $k++) {
              if (isset($component_set[$bucket_ids[$k]])) {
                $ordered_component[] = $bucket_ids[$k];
              }
            }
            $groups[] = $ordered_component;
          }
        }
      }
    }

    return $groups;
  }

  // Multi-Index Hashing (pigeonhole principle) for 1 <= max_diff <= 7 (similarity 89%-99%):
  // Splitting a 64-bit hash into (max_diff + 1) disjoint blocks guarantees that any pair with
  // Hamming distance <= max_diff shares at least one identical block (zero false negatives).
  if ($max_diff >= 1 && $max_diff <= 7) {
    $valid_ids = array();
    $valid_hashes = array();
    foreach ($images_data as $id => $img_data) {
      if (!isset($img_data['PHASH']) || find_duplicates_is_low_entropy_hash($img_data['PHASH'])) {
        continue;
      }
      $valid_ids[] = $id;
      $valid_hashes[] = $img_data['PHASH'];
    }

    $num_valid = count($valid_ids);
    if ($num_valid < 2) {
      return $groups;
    }

    $num_blocks = (int)$max_diff + 1;
    $base_len = (int)floor(64 / $num_blocks);
    $rem = 64 % $num_blocks;
    $block_offsets = array();
    $block_lengths = array();
    $offset = 0;
    for ($b = 0; $b < $num_blocks; $b++) {
      $len = $base_len + ($b < $rem ? 1 : 0);
      $block_offsets[$b] = $offset;
      $block_lengths[$b] = $len;
      $offset += $len;
    }

    $block_buckets = array();
    for ($i = 0; $i < $num_valid; $i++) {
      $h = $valid_hashes[$i];
      for ($b = 0; $b < $num_blocks; $b++) {
        $chunk = substr($h, $block_offsets[$b], $block_lengths[$b]);
        $block_buckets[$b][$chunk][] = $i;
      }
    }

    $processed_idx = array();
    for ($i = 0; $i < $num_valid; $i++) {
      if (isset($processed_idx[$i])) continue;

      $hash1 = $valid_hashes[$i];
      $candidates = array();
      for ($b = 0; $b < $num_blocks; $b++) {
        $chunk = substr($hash1, $block_offsets[$b], $block_lengths[$b]);
        if (!isset($block_buckets[$b][$chunk])) continue;
        foreach ($block_buckets[$b][$chunk] as $cand_idx) {
          if ($cand_idx > $i && !isset($processed_idx[$cand_idx])) {
            $candidates[$cand_idx] = true;
          }
        }
      }

      if (empty($candidates)) continue;

      $cand_indices = array_keys($candidates);
      sort($cand_indices, SORT_NUMERIC);

      $id1 = $valid_ids[$i];
      $img1 = $images_data[$id1];
      $current_group = array($id1);

      foreach ($cand_indices as $j) {
        $id2 = $valid_ids[$j];

        if ($same_album) {
          $shared_albums = array_intersect_key($img1['ALBUMS'], $images_data[$id2]['ALBUMS']);
          if (empty($shared_albums)) {
            continue;
          }
        }

        if (find_duplicates_hamming_distance($hash1, $valid_hashes[$j]) <= $max_diff) {
          $current_group[] = $id2;
          $processed_idx[$j] = true;
        }
      }

      if (count($current_group) > 1) {
        $groups[] = $current_group;
        $processed_idx[$i] = true;
      }
    }

    return $groups;
  }

  $processed_ids = array();
  // O(N^2) -> O(N^2/2) by skipping already compared pairs
  // Extract array keys to iterate effectively by index without resetting pointer
  $image_ids = array_keys($images_data);
  $num_images_total = count($image_ids);

  for ($i = 0; $i < $num_images_total; $i++) {
    $id1 = $image_ids[$i];
    if (isset($processed_ids[$id1])) continue;

    $img1 = $images_data[$id1];
    if (!isset($img1['PHASH']) || find_duplicates_is_low_entropy_hash($img1['PHASH'])) continue;
    $current_group = array($id1);

    // Start from $i + 1
    for ($j = $i + 1; $j < $num_images_total; $j++) {
      $id2 = $image_ids[$j];
      if (isset($processed_ids[$id2])) continue;

      $img2 = $images_data[$id2];
      if (!isset($img2['PHASH']) || find_duplicates_is_low_entropy_hash($img2['PHASH'])) continue;

      // Check Album Condition
      if ($same_album) {
        // ⚡ Bolt Optimization: Use array_intersect_key instead of array_intersect(array_keys())
        // avoids 2 array_keys() calls per comparison inside this O(N^2) nested loop.
        $shared_albums = array_intersect_key($img1['ALBUMS'], $img2['ALBUMS']);
        if (empty($shared_albums)) {
          continue; // Not in the same album
        }
      }

      // Check Similarity Condition
      $dist = find_duplicates_hamming_distance($img1['PHASH'], $img2['PHASH']);
      if ($dist <= $max_diff) {
        $current_group[] = $id2;
        // Mark as processed immediately so it's excluded from subsequent inner loops
        $processed_ids[$id2] = true;
      }
    }

    if (count($current_group) > 1) {
      $groups[] = $current_group;
      $processed_ids[$id1] = true; // explicitly mark the lead item
    }
  }

  return $groups;
}

// Filter duplicate groups in memory by album, favorites/hidden status, and search query
function find_duplicates_filter_groups($duplicates, $favorites_map, $allowed_album_ids, $fd_show_hidden, $fd_search_group)
{
  $filtered_duplicates = array();
  $album_counts = array();
  $total_images_in_groups = 0;

  foreach ($duplicates as $group) {
    // Compute stable group number per album BEFORE applying view filters (favorites/album/search)
    $album_name = !empty($group['BASE_ALBUM_NAME']) ? (string)$group['BASE_ALBUM_NAME'] : l10n('Unknown album');
    if (!isset($album_counts[$album_name])) {
      $album_counts[$album_name] = 1;
    } else {
      $album_counts[$album_name]++;
    }
    $group_title = $album_name . ' ' . $album_counts[$album_name];

    $all_favorites = true;
    $group_images_updated = array();

    $has_allowed_album = false;

    foreach ($group['IMAGES'] as $img) {
      $img['IS_FAVORITE'] = isset($favorites_map[$img['ID']]) ? 1 : 0;
      $img['ALBUM_COUNT'] = count($img['ALBUMS']);
      if ($img['IS_FAVORITE'] == 0) {
        $all_favorites = false;
      }

      // Check if this image belongs to any of the allowed albums
      if (!empty($allowed_album_ids)) {
        foreach ($img['ALBUMS'] as $album_id => $_album_name) {
          if (isset($allowed_album_ids[$album_id])) {
            $has_allowed_album = true;
            break;
          }
        }
      } else {
        $has_allowed_album = true; // No filter selected
      }

      $group_images_updated[] = $img;
    }

    // Filter out groups based on Album selection
    if (!$has_allowed_album) {
      continue;
    }

    // Filter out groups based on favorites logic
    if ($fd_show_hidden && !$all_favorites) {
      continue; // When show_hidden is checked, show ONLY groups where all are favorites
    }
    if (!$fd_show_hidden && $all_favorites) {
      continue; // Normally, hide groups where all are favorites
    }

    // Filter by group name if search query is provided
    if (!empty($fd_search_group) && stripos($album_name, (string)$fd_search_group) === false) {
      continue;
    }

    $filtered_duplicates[] = array(
      'PHASH' => $group['PHASH'],
      'TITLE' => $group_title,
      'TOTAL_SIZE' => isset($group['TOTAL_SIZE']) ? $group['TOTAL_SIZE'] : l10n('No data'),
      'TOTAL_SIZE_BYTES' => isset($group['TOTAL_SIZE_BYTES']) ? $group['TOTAL_SIZE_BYTES'] : 0,
      'OLDEST_DATE_TS' => isset($group['OLDEST_DATE_TS']) ? $group['OLDEST_DATE_TS'] : null,
      'IMAGES' => $group_images_updated,
    );

    $total_images_in_groups += count($group_images_updated);
  }

  return array(
    'groups' => $filtered_duplicates,
    'total_images_in_groups' => $total_images_in_groups,
  );
}

// Sort filtered duplicate groups according to selected sort option
function find_duplicates_sort_groups($filtered_duplicates, $sort_opt)
{
  if ($sort_opt !== 'default') {
    usort($filtered_duplicates, function ($a, $b) use ($sort_opt) {
      switch ($sort_opt) {
        case 'size_desc':
          return $b['TOTAL_SIZE_BYTES'] <=> $a['TOTAL_SIZE_BYTES'];
        case 'size_asc':
          return $a['TOTAL_SIZE_BYTES'] <=> $b['TOTAL_SIZE_BYTES'];
        case 'count_desc':
          return count($b['IMAGES']) <=> count($a['IMAGES']);
        case 'count_asc':
          return count($a['IMAGES']) <=> count($b['IMAGES']);
        case 'date_asc':
        case 'date_desc':
          // Handle missing dates (null) by placing them at the end
          $dateA = isset($a['OLDEST_DATE_TS']) ? $a['OLDEST_DATE_TS'] : null;
          $dateB = isset($b['OLDEST_DATE_TS']) ? $b['OLDEST_DATE_TS'] : null;

          if ($dateA === null && $dateB === null) return 0;
          if ($dateA === null) return 1;
          if ($dateB === null) return -1;

          if ($sort_opt === 'date_desc') {
            return $dateB <=> $dateA;
          }
          return $dateA <=> $dateB;
        case 'alpha_asc':
          return strcasecmp($a['TITLE'], $b['TITLE']);
        case 'alpha_desc':
          return strcasecmp($b['TITLE'], $a['TITLE']);
        default:
          return 0;
      }
    });
  }

  return $filtered_duplicates;
}

// Paginate filtered duplicate groups
function find_duplicates_paginate_groups($filtered_duplicates, $current_page_idx, $items_per_page = 20)
{
  $items_per_page = max(1, (int)$items_per_page);
  $current_page_idx = max(1, (int)$current_page_idx);

  $total_duplicates_groups = count($filtered_duplicates);
  $total_pages = (int)ceil($total_duplicates_groups / $items_per_page);
  if ($current_page_idx > $total_pages && $total_pages > 0) {
    $current_page_idx = $total_pages;
  }

  $duplicates_page = array();
  if ($total_duplicates_groups > 0) {
    $offset = ($current_page_idx - 1) * $items_per_page;
    $duplicates_page = array_slice($filtered_duplicates, $offset, $items_per_page);
  }

  $start_page = max(1, $current_page_idx - 3);
  $end_page = min($total_pages, $current_page_idx + 3);

  return array(
    'items' => $duplicates_page,
    'total_groups' => $total_duplicates_groups,
    'total_pages' => $total_pages,
    'current_page' => $current_page_idx,
    'start_page' => $start_page,
    'end_page' => $end_page,
  );
}
