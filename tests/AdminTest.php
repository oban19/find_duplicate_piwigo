<?php
use PHPUnit\Framework\TestCase;

class AdminTest extends TestCase
{
    protected function setUp(): void
    {
        global $conf;
        $conf = [];
        reset_captured_queries();
        find_duplicates_clear_cache(true);
    }

    protected function tearDown(): void
    {
        find_duplicates_clear_cache(true);
    }

    private function createDummyPng(string $relPath): string
    {
        $absPath = PHPWG_ROOT_PATH . ltrim($relPath, '/\\');
        $dir = dirname($absPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $im = imagecreatetruecolor(32, 32);
        for ($y = 0; $y < 32; $y++) {
            for ($x = 0; $x < 32; $x++) {
                $v = ($x * 8 + $y * 4) % 256;
                imagesetpixel($im, $x, $y, imagecolorallocate($im, $v, $v, $v));
            }
        }
        imagepng($im, $absPath);
        if (is_resource($im)) {
            imagedestroy($im);
        } else {
            unset($im);
        }
        return $absPath;
    }

    public function testFormatBytes()
    {
        $this->assertSame('0 B', find_duplicates_format_bytes(0));
        $this->assertSame('512 B', find_duplicates_format_bytes(512));
        $this->assertSame('1.00 KB', find_duplicates_format_bytes(1024));
        $this->assertSame('2.50 KB', find_duplicates_format_bytes(2560));
        $this->assertSame('1.00 MB', find_duplicates_format_bytes(1048576));
        $this->assertSame('1.50 MB', find_duplicates_format_bytes(1572864));
    }

    public function testHammingDistance()
    {
        $zeros = str_repeat('0', 64);
        $ones = str_repeat('1', 64);
        $this->assertSame(0, find_duplicates_hamming_distance($zeros, $zeros));
        $this->assertSame(64, find_duplicates_hamming_distance($zeros, $ones));
        $this->assertSame(3, find_duplicates_hamming_distance('111' . str_repeat('0', 61), $zeros));
    }

    public function testAjaxRejectsNonPostWith405AndIgnoresUnknownActions()
    {
        global $mock_pwg_token_calls;

        $this->assertNull(find_duplicates_handle_ajax_action('', [], ['REQUEST_METHOD' => 'GET']));
        $this->assertNull(find_duplicates_handle_ajax_action('unknown_action', [], ['REQUEST_METHOD' => 'POST']));
        $this->assertNull(find_duplicates_handle_ajax_action(['scan'], [], ['REQUEST_METHOD' => 'POST']));

        foreach (['scan', 'retry_failed', 'delete_image', 'toggle_favorite', 'set_group_favorite', 'save_settings'] as $action) {
            $res = find_duplicates_handle_ajax_action($action, [], ['REQUEST_METHOD' => 'GET']);
            $this->assertSame(405, $res['status_code'], "Action {$action} must reject GET with 405.");
            $this->assertSame('error', $res['payload']['status']);
        }
        $this->assertSame(0, $mock_pwg_token_calls, 'CSRF check should not run when method is rejected.');
    }

    public function testAjaxEnforcesCsrfTokenBeforeExecutingAction()
    {
        global $mock_pwg_token_throw, $mock_pwg_token_calls;
        $mock_pwg_token_throw = true;

        try {
            find_duplicates_handle_ajax_action('retry_failed', [], ['REQUEST_METHOD' => 'POST']);
            $this->fail('Expected CSRF token exception was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Invalid CSRF token', $e->getMessage());
        }

        $this->assertSame(1, $mock_pwg_token_calls);
        $this->assertEmpty(get_captured_queries(), 'No DB query should run if CSRF validation fails.');
    }

    public function testAjaxScanProcessesChunkUpdatesDbClearsCacheAndReturnsProgress()
    {
        global $mock_fetch_assoc_queue, $mock_pwg_token_calls;

        $relOk = 'upload/scan_ok.png';
        $this->createDummyPng($relOk);

        $cacheDir = find_duplicates_ensure_cache_dir();
        $staleCache = $cacheDir . '/cache_v15_stale.json';
        file_put_contents($staleCache, '[]');

        // Queue: 2 rows for scan loop, false to end loop, then 3 count rows for find_duplicates_get_scan_stats()
        $mock_fetch_assoc_queue = [
            ['id' => 10, 'path' => $relOk],
            ['id' => 11, 'path' => 'upload/missing.png'],
            false,
            ['c' => '5'], // total
            ['c' => '1'], // hashed
            ['c' => '1'], // failed
        ];

        $res = find_duplicates_handle_ajax_action('scan', [], ['REQUEST_METHOD' => 'POST']);

        $this->assertSame(1, $mock_pwg_token_calls);
        $this->assertSame(200, $res['status_code']);
        $this->assertSame(2, $res['payload']['processed_in_chunk']);
        $this->assertSame(1, $res['payload']['hashed']);
        $this->assertSame(1, $res['payload']['failed']);
        $this->assertSame(5, $res['payload']['total']);
        $this->assertFalse($res['payload']['done']);
        $this->assertFileDoesNotExist($staleCache, 'Scan must invalidate cache when images are processed.');

        $queries = get_captured_queries();
        $this->assertStringContainsString('INSERT INTO piwigo_find_duplicates_hashes (image_id, phash) VALUES', $queries[1]);
        $this->assertStringContainsString("(11, 'failed')", $queries[1]);
    }

    public function testAjaxRetryFailedResetsFailedHashesAndClearsCache()
    {
        global $mock_pwg_token_calls;

        $cacheDir = find_duplicates_ensure_cache_dir();
        $staleCache = $cacheDir . '/cache_v15_retry.json';
        file_put_contents($staleCache, '[]');

        $res = find_duplicates_handle_ajax_action('retry_failed', [], ['REQUEST_METHOD' => 'POST']);

        $this->assertSame(1, $mock_pwg_token_calls);
        $this->assertSame(200, $res['status_code']);
        $this->assertSame(['status' => 'ok'], $res['payload']);
        $this->assertFileDoesNotExist($staleCache);
        $this->assertSame(
            ["UPDATE piwigo_find_duplicates_hashes SET phash = NULL WHERE phash = 'failed'"],
            get_captured_queries()
        );
    }

    public function testAjaxDeleteImageValidationAndSuccessFlow()
    {
        global $mock_fetch_assoc_queue, $mock_deleted_elements, $mock_conf_updates, $conf;

        // Missing or non-positive image_id
        $resMissing = find_duplicates_handle_ajax_action('delete_image', [], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame('error', $resMissing['payload']['status']);

        $resInvalid = find_duplicates_handle_ajax_action('delete_image', ['image_id' => '0'], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame('error', $resInvalid['payload']['status']);

        // Valid deletion with existing file
        $relFile = 'upload/to_delete.png';
        $absFile = $this->createDummyPng($relFile);
        $expectedBytes = filesize($absFile);

        $cacheDir = find_duplicates_ensure_cache_dir();
        $staleCache = $cacheDir . '/cache_v15_delete.json';
        file_put_contents($staleCache, '[]');

        $conf['find_duplicates_saved_space'] = 1000;
        $mock_fetch_assoc_queue = [
            ['path' => $relFile],
            false, // Verification query confirms image was deleted from IMAGES_TABLE
        ];

        $res = find_duplicates_handle_ajax_action('delete_image', ['image_id' => '42'], ['REQUEST_METHOD' => 'POST']);

        $this->assertSame(200, $res['status_code']);
        $this->assertSame('ok', $res['payload']['status']);
        $this->assertSame($expectedBytes, $res['payload']['deleted_bytes']);
        $this->assertSame(1000 + $expectedBytes, $res['payload']['total_saved_bytes']);
        $this->assertCount(1, $mock_deleted_elements);
        $this->assertSame([42], $mock_deleted_elements[0]['ids']);
        $this->assertTrue($mock_deleted_elements[0]['delete_files']);
        $this->assertCount(1, $mock_conf_updates);
        $this->assertSame('find_duplicates_saved_space', $mock_conf_updates[0]['param']);
        $this->assertSame(1000 + $expectedBytes, $mock_conf_updates[0]['value']);
        $this->assertFileDoesNotExist($staleCache);
    }

    public function testAjaxDeleteImageDoesNotIncrementSavedSpaceIfRecordRemains()
    {
        global $mock_fetch_assoc_queue, $mock_conf_updates, $conf;

        $relFile = 'upload/undeletable.png';
        $this->createDummyPng($relFile);

        $conf['find_duplicates_saved_space'] = 1000;
        $mock_fetch_assoc_queue = [
            ['path' => $relFile],
            ['id' => '42'], // Verification query shows row still exists
        ];

        $res = find_duplicates_handle_ajax_action('delete_image', ['image_id' => '42'], ['REQUEST_METHOD' => 'POST']);

        $this->assertSame(200, $res['status_code']);
        $this->assertSame('error', $res['payload']['status']);
        $this->assertEmpty($mock_conf_updates, 'saved_space must not be updated when deletion failed.');
        $this->assertSame(1000, $conf['find_duplicates_saved_space']);
    }

    public function testSafeParamHelpersIgnoreArrayAndObjectInputs()
    {
        $source = [
            'str' => 'hello',
            'num' => '42',
            'arr' => ['a', 'b'],
            'obj' => new stdClass(),
        ];

        $this->assertSame('hello', find_duplicates_get_string_param($source, 'str', 'def'));
        $this->assertSame('def', find_duplicates_get_string_param($source, 'arr', 'def'));
        $this->assertSame('def', find_duplicates_get_string_param($source, 'obj', 'def'));
        $this->assertSame('def', find_duplicates_get_string_param($source, 'missing', 'def'));

        $this->assertSame(42, find_duplicates_get_int_param($source, 'num', 7));
        $this->assertSame(7, find_duplicates_get_int_param($source, 'arr', 7));
        $this->assertSame(7, find_duplicates_get_int_param($source, 'obj', 7));
        $this->assertSame(7, find_duplicates_get_int_param($source, 'missing', 7));
    }

    public function testAjaxSaveSettingsPersistsValidatedParamsViaPost()
    {
        global $conf, $mock_pwg_token_calls, $mock_conf_updates;
        $conf['find_duplicates_filter_album'] = 9;

        $res = find_duplicates_handle_ajax_action(
            'save_settings',
            [
                'similarity' => '70', // clamped to 80
                'same_album' => '1',
                'fd_mode' => 'time',
                'fd_time_interval' => '30',
                // fd_filter_album omitted -> should stay 9
            ],
            ['REQUEST_METHOD' => 'POST']
        );

        $this->assertSame(1, $mock_pwg_token_calls);
        $this->assertSame(200, $res['status_code']);
        $this->assertSame(['status' => 'ok'], $res['payload']);
        $this->assertSame(80, $conf['find_duplicates_similarity']);
        $this->assertSame(1, $conf['find_duplicates_same_album']);
        $this->assertSame('time', $conf['find_duplicates_mode']);
        $this->assertSame(30, $conf['find_duplicates_time_interval']);
        $this->assertSame(9, $conf['find_duplicates_filter_album']);
        $this->assertCount(4, $mock_conf_updates);

        // Array or invalid values must be safely ignored without TypeError
        reset_captured_queries();
        $resBad = find_duplicates_handle_ajax_action(
            'save_settings',
            [
                'similarity' => ['95'],
                'fd_mode' => 'invalid_mode',
                'fd_time_interval' => '999',
            ],
            ['REQUEST_METHOD' => 'POST']
        );
        $this->assertSame(['status' => 'ok'], $resBad['payload']);
        $this->assertEmpty($mock_conf_updates);
    }

    public function testMultiIndexHashingMatchesBruteForceReference()
    {
        // Build deterministic dataset with clustered and distinct high-entropy 64-bit hashes
        $seeds = [
            str_repeat('10', 32),
            str_repeat('1100', 16),
            str_repeat('10110010', 8),
        ];

        $flipBits = function (string $hash, array $positions): string {
            $chars = str_split($hash);
            foreach ($positions as $pos) {
                $chars[$pos] = ($chars[$pos] === '1') ? '0' : '1';
            }
            return implode('', $chars);
        };

        $images = [];
        $id = 1;
        foreach ($seeds as $seedIdx => $seed) {
            $albumA = $seedIdx + 1;
            $albumB = $seedIdx + 10;
            $images[$id++] = ['PHASH' => $seed, 'ALBUMS' => [$albumA => "A{$albumA}"]];
            $images[$id++] = ['PHASH' => $flipBits($seed, [0]), 'ALBUMS' => [$albumA => "A{$albumA}"]];
            $images[$id++] = ['PHASH' => $flipBits($seed, [5, 21, 47]), 'ALBUMS' => [$albumB => "B{$albumB}"]];
            $images[$id++] = ['PHASH' => $flipBits($seed, [2, 14, 29, 44, 60]), 'ALBUMS' => [$albumA => "A{$albumA}"]];
            $images[$id++] = ['PHASH' => $flipBits($seed, [1, 9, 17, 25, 33, 41, 49]), 'ALBUMS' => [$albumA => "A{$albumA}"]];
            $images[$id++] = ['PHASH' => $flipBits($seed, [0, 8, 16, 24, 32, 40, 48, 56]), 'ALBUMS' => [$albumA => "A{$albumA}"]];
        }

        $bruteForce = function (array $data, int $maxDiff, int $sameAlbum): array {
            $ids = array_keys($data);
            $n = count($ids);
            $processed = [];
            $groups = [];
            for ($i = 0; $i < $n; $i++) {
                $id1 = $ids[$i];
                if (isset($processed[$id1])) continue;
                $h1 = $data[$id1]['PHASH'];
                if (find_duplicates_is_low_entropy_hash($h1)) continue;
                $grp = [$id1];
                for ($j = $i + 1; $j < $n; $j++) {
                    $id2 = $ids[$j];
                    if (isset($processed[$id2])) continue;
                    $h2 = $data[$id2]['PHASH'];
                    if (find_duplicates_is_low_entropy_hash($h2)) continue;
                    if ($sameAlbum && empty(array_intersect_key($data[$id1]['ALBUMS'], $data[$id2]['ALBUMS']))) {
                        continue;
                    }
                    if (find_duplicates_hamming_distance($h1, $h2) <= $maxDiff) {
                        $grp[] = $id2;
                        $processed[$id2] = true;
                    }
                }
                if (count($grp) > 1) {
                    $groups[] = $grp;
                    $processed[$id1] = true;
                }
            }
            return $groups;
        };

        foreach ([1, 2, 3, 5, 7, 8] as $maxDiff) {
            foreach ([0, 1] as $sameAlbum) {
                $expected = $bruteForce($images, $maxDiff, $sameAlbum);
                $actual = find_duplicates_group_visual($images, $maxDiff, $sameAlbum);
                $this->assertSame($expected, $actual, "Mismatch for max_diff={$maxDiff}, same_album={$sameAlbum}");
            }
        }
    }

    public function testAjaxToggleFavoriteCoversExistingNewAndMissingImages()
    {
        global $mock_fetch_assoc_queue;

        // Invalid image_id
        $resBad = find_duplicates_handle_ajax_action('toggle_favorite', ['image_id' => '-5'], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame('error', $resBad['payload']['status']);

        // 1. Existing row: 0 -> 1
        reset_captured_queries();
        $mock_fetch_assoc_queue = [
            ['is_favorite' => '0'],
        ];
        $resOn = find_duplicates_handle_ajax_action('toggle_favorite', ['image_id' => '15'], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame(['status' => 'ok', 'is_favorite' => 1], $resOn['payload']);
        $this->assertSame(
            'UPDATE piwigo_find_duplicates_hashes SET is_favorite = 1 WHERE image_id = 15',
            get_captured_queries()[1]
        );

        // 2. Existing row: 1 -> 0
        reset_captured_queries();
        $mock_fetch_assoc_queue = [
            ['is_favorite' => '1'],
        ];
        $resOff = find_duplicates_handle_ajax_action('toggle_favorite', ['image_id' => '15'], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame(['status' => 'ok', 'is_favorite' => 0], $resOff['payload']);
        $this->assertSame(
            'UPDATE piwigo_find_duplicates_hashes SET is_favorite = 0 WHERE image_id = 15',
            get_captured_queries()[1]
        );

        // 3. No hash row yet, but image exists in IMAGES_TABLE -> insert row with is_favorite = 1
        reset_captured_queries();
        $mock_fetch_assoc_queue = [
            false,
            ['id' => '22'],
        ];
        $resInsert = find_duplicates_handle_ajax_action('toggle_favorite', ['image_id' => '22'], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame(['status' => 'ok', 'is_favorite' => 1], $resInsert['payload']);
        $this->assertStringContainsString('INSERT INTO piwigo_find_duplicates_hashes (image_id, phash, is_favorite) VALUES (22, NULL, 1)', get_captured_queries()[2]);

        // 4. Image does not exist in IMAGES_TABLE -> error
        reset_captured_queries();
        $mock_fetch_assoc_queue = [
            false,
            false,
        ];
        $resMissing = find_duplicates_handle_ajax_action('toggle_favorite', ['image_id' => '999'], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame('error', $resMissing['payload']['status']);
    }

    public function testAjaxSetGroupFavoriteEndpoint()
    {
        $resEmpty = find_duplicates_handle_ajax_action('set_group_favorite', ['image_ids' => ''], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame('error', $resEmpty['payload']['status']);

        $resInvalid = find_duplicates_handle_ajax_action('set_group_favorite', ['image_ids' => 'abc,-1'], ['REQUEST_METHOD' => 'POST']);
        $this->assertSame('error', $resInvalid['payload']['status']);

        $resOk = find_duplicates_handle_ajax_action(
            'set_group_favorite',
            ['image_ids' => '7,8,7', 'is_favorite' => '0'],
            ['REQUEST_METHOD' => 'POST']
        );
        $this->assertSame(200, $resOk['status_code']);
        $this->assertSame('ok', $resOk['payload']['status']);
        $this->assertSame(0, $resOk['payload']['is_favorite']);
        $this->assertSame([7, 8], $resOk['payload']['updated_ids']);
    }

    public function testVisualGroupingExact100PercentBucketAndSameAlbum()
    {
        $hashA = str_repeat('10', 32);
        $hashB = str_repeat('01', 32);

        $images = [
            1 => ['PHASH' => $hashA, 'ALBUMS' => [10 => 'Trip']],
            2 => ['PHASH' => $hashA, 'ALBUMS' => [20 => 'Work']],
            3 => ['PHASH' => $hashA, 'ALBUMS' => [10 => 'Trip']],
            4 => ['PHASH' => $hashB, 'ALBUMS' => [10 => 'Trip']],
            5 => ['PHASH' => 'invalid_short', 'ALBUMS' => [10 => 'Trip']],
            6 => ['PHASH' => 'invalid_short', 'ALBUMS' => [10 => 'Trip']],
        ];

        // Without same_album: 1, 2, 3 grouped together; invalid hashes skipped
        $this->assertSame([[1, 2, 3]], find_duplicates_group_visual($images, 0, 0));

        // With same_album: only 1 and 3 share album 10
        $this->assertSame([[1, 3]], find_duplicates_group_visual($images, 0, 1));

        // Transitive same_album in 100% bucket: 10 (A) <-> 20 (A,B) <-> 30 (B) form one connected component
        $transitive = [
            10 => ['PHASH' => $hashA, 'ALBUMS' => [1 => 'A']],
            20 => ['PHASH' => $hashA, 'ALBUMS' => [1 => 'A', 2 => 'B']],
            30 => ['PHASH' => $hashA, 'ALBUMS' => [2 => 'B']],
        ];
        $this->assertSame([[10, 20, 30]], find_duplicates_group_visual($transitive, 0, 1));
    }

    public function testVisualGroupingHammingWithAndWithoutSameAlbum()
    {
        $base = str_repeat('10', 32); // 32 ones (high entropy)
        $diff2 = '01' . substr($base, 2); // Hamming distance 2
        $diff5 = '01010' . substr($base, 5); // Hamming distance 5

        $images = [
            10 => ['PHASH' => $base, 'ALBUMS' => [1 => 'A']],
            20 => ['PHASH' => $diff2, 'ALBUMS' => [2 => 'B']],
            30 => ['PHASH' => $diff2, 'ALBUMS' => [1 => 'A']],
            40 => ['PHASH' => $diff5, 'ALBUMS' => [1 => 'A']],
        ];

        // max_diff = 3 without same_album: 10, 20, 30 match; 40 is too far (dist 5)
        $this->assertSame([[10, 20, 30]], find_duplicates_group_visual($images, 3, 0));

        // max_diff = 3 with same_album: 10 and 30 share album 1; 20 is in album 2
        $this->assertSame([[10, 30]], find_duplicates_group_visual($images, 3, 1));
    }

    public function testIsLowEntropyHashAndVisualGroupingSkipsUniformImages()
    {
        $this->assertTrue(find_duplicates_is_low_entropy_hash('short'));
        $this->assertTrue(find_duplicates_is_low_entropy_hash(str_repeat('0', 64)));
        $this->assertTrue(find_duplicates_is_low_entropy_hash('111' . str_repeat('0', 61)));
        $this->assertFalse(find_duplicates_is_low_entropy_hash('1111' . str_repeat('0', 60)));
        $this->assertFalse(find_duplicates_is_low_entropy_hash(str_repeat('1', 60) . '0000'));
        $this->assertTrue(find_duplicates_is_low_entropy_hash(str_repeat('1', 61) . '000'));
        $this->assertTrue(find_duplicates_is_low_entropy_hash(str_repeat('1', 64)));

        $uniformDark = str_repeat('0', 64);
        $uniformBright = str_repeat('1', 64);
        $realHash = str_repeat('10', 32);

        $images = [
            1 => ['PHASH' => $uniformDark, 'ALBUMS' => [1 => 'A']],
            2 => ['PHASH' => $uniformDark, 'ALBUMS' => [1 => 'A']],
            3 => ['PHASH' => $uniformBright, 'ALBUMS' => [1 => 'A']],
            4 => ['PHASH' => $uniformBright, 'ALBUMS' => [1 => 'A']],
            5 => ['PHASH' => $realHash, 'ALBUMS' => [1 => 'A']],
            6 => ['PHASH' => $realHash, 'ALBUMS' => [1 => 'A']],
        ];

        // Both exact (max_diff = 0) and fuzzy (max_diff = 3) must ignore low-entropy hashes
        $this->assertSame([[5, 6]], find_duplicates_group_visual($images, 0, 0));
        $this->assertSame([[5, 6]], find_duplicates_group_visual($images, 3, 0));
    }

    public function testGetMetadataSignatureChangesOnDateOrCategoryUpdate()
    {
        global $mock_fetch_assoc_queue;

        $mock_fetch_assoc_queue = [
            ['lm' => '2026-01-01 10:00:00'],
            ['cnt' => '100', 'cat_sum' => '550'],
        ];
        $sig1 = find_duplicates_get_metadata_signature();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $sig1);

        // Same DB state -> same signature
        $mock_fetch_assoc_queue = [
            ['lm' => '2026-01-01 10:00:00'],
            ['cnt' => '100', 'cat_sum' => '550'],
        ];
        $this->assertSame($sig1, find_duplicates_get_metadata_signature());

        // Updated lastmodified -> different signature
        $mock_fetch_assoc_queue = [
            ['lm' => '2026-01-02 12:00:00'],
            ['cnt' => '100', 'cat_sum' => '550'],
        ];
        $sig2 = find_duplicates_get_metadata_signature();
        $this->assertNotSame($sig1, $sig2);

        // Moved photo between albums (same count, different category_id sum) -> different signature
        $mock_fetch_assoc_queue = [
            ['lm' => '2026-01-01 10:00:00'],
            ['cnt' => '100', 'cat_sum' => '555'],
        ];
        $sig3 = find_duplicates_get_metadata_signature();
        $this->assertNotSame($sig1, $sig3);
    }

    public function testFilterGroupsByAlbumFavoritesHiddenAndSearch()
    {
        $duplicates = [
            [
                'PHASH' => 'h1',
                'BASE_ALBUM_NAME' => 'Holiday',
                'TOTAL_SIZE' => '2.00 MB',
                'TOTAL_SIZE_BYTES' => 2097152,
                'OLDEST_DATE_TS' => 1700000000,
                'IMAGES' => [
                    ['ID' => 1, 'ALBUMS' => [10 => 'Holiday']],
                    ['ID' => 2, 'ALBUMS' => [10 => 'Holiday', 11 => 'Sub']],
                ],
            ],
            [
                'PHASH' => 'h2',
                'BASE_ALBUM_NAME' => 'Holiday',
                'TOTAL_SIZE' => '1.00 MB',
                'TOTAL_SIZE_BYTES' => 1048576,
                'OLDEST_DATE_TS' => 1700000100,
                'IMAGES' => [
                    ['ID' => 3, 'ALBUMS' => [10 => 'Holiday']],
                    ['ID' => 4, 'ALBUMS' => [10 => 'Holiday']],
                ],
            ],
            [
                'PHASH' => 'h3',
                'BASE_ALBUM_NAME' => '',
                'TOTAL_SIZE' => '500 B',
                'TOTAL_SIZE_BYTES' => 500,
                'OLDEST_DATE_TS' => null,
                'IMAGES' => [
                    ['ID' => 5, 'ALBUMS' => [20 => 'Other']],
                    ['ID' => 6, 'ALBUMS' => [20 => 'Other']],
                ],
            ],
        ];

        // Group 2 has all photos marked favorite
        $favoritesMap = [3 => true, 4 => true];

        // Normal view (show_hidden = 0): hides group 2, keeps groups 1 & 3
        $normal = find_duplicates_filter_groups($duplicates, $favoritesMap, [], 0, '');
        $this->assertCount(2, $normal['groups']);
        $this->assertSame(4, $normal['total_images_in_groups']);
        $this->assertSame('Holiday 1', $normal['groups'][0]['TITLE']);
        $this->assertSame('Unknown album 1', $normal['groups'][1]['TITLE']);
        $this->assertSame(2, $normal['groups'][0]['IMAGES'][1]['ALBUM_COUNT']);

        // Hidden favorites view (show_hidden = 1): shows ONLY group 2 and preserves its stable group number ('Holiday 2')
        $hidden = find_duplicates_filter_groups($duplicates, $favoritesMap, [], 1, '');
        $this->assertCount(1, $hidden['groups']);
        $this->assertSame('h2', $hidden['groups'][0]['PHASH']);
        $this->assertSame('Holiday 2', $hidden['groups'][0]['TITLE']);
        $this->assertSame(1, $hidden['groups'][0]['IMAGES'][0]['IS_FAVORITE']);

        // Album filter (only album 11 - subalbum)
        $byAlbum = find_duplicates_filter_groups($duplicates, $favoritesMap, [11 => true], 0, '');
        $this->assertCount(1, $byAlbum['groups']);
        $this->assertSame('h1', $byAlbum['groups'][0]['PHASH']);

        // Case-insensitive search filter
        $bySearch = find_duplicates_filter_groups($duplicates, $favoritesMap, [], 0, 'holi');
        $this->assertCount(1, $bySearch['groups']);
        $this->assertSame('h1', $bySearch['groups'][0]['PHASH']);
    }

    public function testSortGroupsAllModesIncludingNullDates()
    {
        $groups = [
            ['TITLE' => 'Beta 1', 'TOTAL_SIZE_BYTES' => 300, 'OLDEST_DATE_TS' => 2000, 'IMAGES' => [1, 2]],
            ['TITLE' => 'alpha 1', 'TOTAL_SIZE_BYTES' => 100, 'OLDEST_DATE_TS' => null, 'IMAGES' => [1, 2, 3, 4]],
            ['TITLE' => 'Gamma 1', 'TOTAL_SIZE_BYTES' => 200, 'OLDEST_DATE_TS' => 1000, 'IMAGES' => [1, 2, 3]],
        ];

        $titles = function ($list) {
            return array_column($list, 'TITLE');
        };

        $this->assertSame(['Beta 1', 'alpha 1', 'Gamma 1'], $titles(find_duplicates_sort_groups($groups, 'default')));
        $this->assertSame(['Beta 1', 'Gamma 1', 'alpha 1'], $titles(find_duplicates_sort_groups($groups, 'size_desc')));
        $this->assertSame(['alpha 1', 'Gamma 1', 'Beta 1'], $titles(find_duplicates_sort_groups($groups, 'size_asc')));
        $this->assertSame(['alpha 1', 'Gamma 1', 'Beta 1'], $titles(find_duplicates_sort_groups($groups, 'count_desc')));
        $this->assertSame(['Beta 1', 'Gamma 1', 'alpha 1'], $titles(find_duplicates_sort_groups($groups, 'count_asc')));
        // Null dates always at the end
        $this->assertSame(['Beta 1', 'Gamma 1', 'alpha 1'], $titles(find_duplicates_sort_groups($groups, 'date_desc')));
        $this->assertSame(['Gamma 1', 'Beta 1', 'alpha 1'], $titles(find_duplicates_sort_groups($groups, 'date_asc')));
        $this->assertSame(['alpha 1', 'Beta 1', 'Gamma 1'], $titles(find_duplicates_sort_groups($groups, 'alpha_asc')));
        $this->assertSame(['Gamma 1', 'Beta 1', 'alpha 1'], $titles(find_duplicates_sort_groups($groups, 'alpha_desc')));
    }

    public function testPaginateGroups()
    {
        $items = range(1, 55);

        // Middle page
        $p2 = find_duplicates_paginate_groups($items, 2, 20);
        $this->assertSame(55, $p2['total_groups']);
        $this->assertSame(3, $p2['total_pages']);
        $this->assertSame(2, $p2['current_page']);
        $this->assertCount(20, $p2['items']);
        $this->assertSame(21, $p2['items'][0]);
        $this->assertSame(1, $p2['start_page']);
        $this->assertSame(3, $p2['end_page']);

        // Out-of-bounds page clamped to last page
        $p99 = find_duplicates_paginate_groups($items, 99, 20);
        $this->assertSame(3, $p99['current_page']);
        $this->assertCount(15, $p99['items']);

        // Empty list
        $pEmpty = find_duplicates_paginate_groups([], 1, 20);
        $this->assertSame(0, $pEmpty['total_groups']);
        $this->assertSame(0, $pEmpty['total_pages']);
        $this->assertSame([], $pEmpty['items']);
    }
}
