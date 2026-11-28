<?php
use PHPUnit\Framework\TestCase;

class MaintainIncTest extends TestCase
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

    public function testInstallCreatesHashesTable()
    {
        $maintain = new find_duplicates_maintain('find_duplicates');
        $errors = [];
        $maintain->install('1.1.11', $errors);

        $queries = get_captured_queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `piwigo_find_duplicates_hashes`', $queries[0]);
        $this->assertStringContainsString('`is_favorite` tinyint(1) NOT NULL DEFAULT 0', $queries[0]);
        $this->assertEmpty($errors);
    }

    public function testActivateCreatesTableUpgradesColumnAndSetsDefaultConfigOnlyWhenMissing()
    {
        global $conf, $mock_fetch_assoc_result, $mock_conf_updates;

        // First activation: no column yet, no config yet
        $mock_fetch_assoc_result = false;
        $maintain = new find_duplicates_maintain('find_duplicates');
        $errors = [];
        $maintain->activate('1.1.11', $errors);

        $queries = get_captured_queries();
        $this->assertCount(3, $queries);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `piwigo_find_duplicates_hashes`', $queries[0]);
        $this->assertSame("SHOW COLUMNS FROM `piwigo_find_duplicates_hashes` LIKE 'is_favorite'", $queries[1]);
        $this->assertSame("ALTER TABLE `piwigo_find_duplicates_hashes` ADD COLUMN `is_favorite` tinyint(1) NOT NULL DEFAULT 0", $queries[2]);

        $this->assertSame(100, $conf['find_duplicates_similarity']);
        $this->assertSame(0, $conf['find_duplicates_same_album']);
        $this->assertCount(2, $mock_conf_updates);

        // Second activation with existing custom values: must NOT overwrite them
        reset_captured_queries();
        $mock_fetch_assoc_result = ['Field' => 'is_favorite'];
        $conf['find_duplicates_similarity'] = 92;
        $conf['find_duplicates_same_album'] = 1;

        $maintain->activate('1.1.11', $errors);

        $this->assertEmpty($mock_conf_updates);
        $this->assertSame(92, $conf['find_duplicates_similarity']);
        $this->assertSame(1, $conf['find_duplicates_same_album']);
    }

    public function testDeactivatePreservesTableAndData()
    {
        $maintain = new find_duplicates_maintain('find_duplicates');
        $maintain->deactivate();

        $this->assertEmpty(get_captured_queries(), 'Deactivate must not drop table or run destructive queries.');
    }

    public function testUpdateEnsuresTableAndFavoriteColumn()
    {
        global $mock_fetch_assoc_result;
        $mock_fetch_assoc_result = false;

        $maintain = new find_duplicates_maintain('find_duplicates');
        $errors = [];
        $maintain->update('1.1.10', '1.1.11', $errors);

        $queries = get_captured_queries();
        $this->assertCount(3, $queries);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `piwigo_find_duplicates_hashes`', $queries[0]);
        $this->assertSame("SHOW COLUMNS FROM `piwigo_find_duplicates_hashes` LIKE 'is_favorite'", $queries[1]);
        $this->assertSame("ALTER TABLE `piwigo_find_duplicates_hashes` ADD COLUMN `is_favorite` tinyint(1) NOT NULL DEFAULT 0", $queries[2]);
    }

    public function testUninstallDropsTableRemovesConfigPreservesSavedSpaceAndRemovesCacheDir()
    {
        global $conf, $mock_conf_deletes;

        $conf['find_duplicates_similarity'] = 95;
        $conf['find_duplicates_same_album'] = 1;
        $conf['find_duplicates_mode'] = 'time';
        $conf['find_duplicates_filter_album'] = 3;
        $conf['find_duplicates_time_interval'] = 30;
        $conf['find_duplicates_saved_space'] = 5242880;

        $cacheDir = find_duplicates_ensure_cache_dir();
        file_put_contents($cacheDir . '/cache_v15_uninstall.json', '[]');
        $this->assertDirectoryExists($cacheDir);

        $maintain = new find_duplicates_maintain('find_duplicates');
        $maintain->uninstall();

        $queries = get_captured_queries();
        $this->assertSame(['DROP TABLE IF EXISTS `piwigo_find_duplicates_hashes`;'], $queries);

        $this->assertSame([
            'find_duplicates_similarity',
            'find_duplicates_same_album',
            'find_duplicates_mode',
            'find_duplicates_filter_album',
            'find_duplicates_time_interval',
            'find_duplicates_cache_secret',
        ], $mock_conf_deletes);
        $this->assertSame(5242880, $conf['find_duplicates_saved_space'], 'find_duplicates_saved_space must be preserved on uninstall.');
        $this->assertDirectoryDoesNotExist($cacheDir, 'Cache directory must be completely removed on uninstall.');
    }
}
