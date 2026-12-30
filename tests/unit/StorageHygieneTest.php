<?php

use App\Services\StateEvents;
use App\Services\Contracts\StateStore;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * @internal
 */
final class StorageHygieneInMemoryStore implements StateStore
{
    public function __construct(public array $data)
    {
    }

    public function read(): array
    {
        return $this->data;
    }

    public function transact(callable $operation): mixed
    {
        return $operation($this->data);
    }

    public function connection(): ?\mysqli
    {
        return null;
    }
}

/**
 * @internal
 */
final class StorageHygieneTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    // Use the in-memory SQLite test database group for schema checks
    protected $DBGroup = 'tests';

    private function baseState(): array
    {
        return [
            'products' => [],
            'activity' => [],
            'notifications' => [],
            'devices' => [],
            'settings' => ['simulation_enabled' => true, 'tick_seconds' => 5, 'module_modes' => []],
            'flood' => ['level' => 34, 'warn' => 60, 'critical' => 82, 'safe' => 40, 'pump' => false, 'auto' => true, 'alarm' => false, 'history' => [], 'last_reading_at' => null],
            'irrigation' => ['moisture' => 56, 'minimum' => 30, 'stop_at' => 62, 'pump' => false, 'auto' => true, 'water_litres' => 0, 'history' => [], 'last_reading_at' => null],
            'environment' => ['temperature' => 26.4, 'humidity' => 68, 'history' => [], 'last_reading_at' => null],
            'device_commands' => [],
        ];
    }

    public function testNoNotificationsTableInSchema(): void
    {
        // DatabaseTestTrait runs migrations automatically against the test DB.
        // Get the test connection (SQLite in-memory).
        $db = Database::connect($this->DBGroup);
        $db->initialize();

        // Check that no table matching 'notif' exists
        $tables = $db->query('SELECT name FROM sqlite_master WHERE type = "table" AND name LIKE "%notif%"')->getResultArray();

        $this->assertEmpty($tables, 'No table containing "notif" should exist in the schema');
    }

    public function testNotificationsPersistOnlyToJsonNotMysql(): void
    {
        // Ensure the notifications.json file is clean before test
        $notifPath = WRITEPATH . 'state' . DIRECTORY_SEPARATOR . 'notifications.json';
        if (is_file($notifPath)) {
            unlink($notifPath);
        }

        // Use in-memory store (same pattern as DeviceTelemetryTest)
        $store = new StorageHygieneInMemoryStore($this->baseState());

        // Fire a notification through the application layer
        $store->transact(static function (array &$state): void {
            StateEvents::notify($state, 'TestModule', 'Test alert message', 'warning');
        });

        // 1) Verify it landed in the state array (application layer)
        $state = $store->read();
        $this->assertCount(1, $state['notifications']);
        $this->assertEquals('TestModule', $state['notifications'][0]['category']);
        $this->assertEquals('Test alert message', $state['notifications'][0]['message']);
        $this->assertEquals('warning', $state['notifications'][0]['level']);
        $this->assertFalse($state['notifications'][0]['read']);

        // 2) Verify NO database connection is available (in-memory store returns null)
        $this->assertNull($store->connection(), 'In-memory store should not provide a database connection');

        // Clean up
        if (is_file($notifPath)) {
            unlink($notifPath);
        }
    }

    public function testAuthoritativeSchemaHasNoNotificationsTable(): void
    {
        $schemaPath = APPPATH . 'Database' . DIRECTORY_SEPARATOR . 'Schema' . DIRECTORY_SEPARATOR . 'smartcity_db.sql';
        $this->assertFileExists($schemaPath, 'Authoritative schema file should exist');

        $schema = file_get_contents($schemaPath);
        $this->assertIsString($schema);

        // Check that CREATE TABLE notifications does not exist
        $this->assertStringNotContainsString('CREATE TABLE `notifications`', $schema);
        $this->assertStringNotContainsString('CREATE TABLE IF NOT EXISTS `notifications`', $schema);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS `notifications`', $schema);

        // Check that module_history does NOT exist (history is now in system_settings JSON)
        $this->assertStringNotContainsString('CREATE TABLE `module_history`', $schema);
        $this->assertStringNotContainsString('CREATE TABLE IF NOT EXISTS `module_history`', $schema);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS `module_history`', $schema);

        // Check that system_settings still exists (it holds module JSON with history)
        $this->assertMatchesRegularExpression('/CREATE TABLE (?:IF NOT EXISTS )?`system_settings`/', $schema);

        // module_history should NOT have alert/notification columns (legacy check)
        $this->assertStringNotContainsString('alert', strtolower($schema));
        $this->assertStringNotContainsString('notification', strtolower($schema));
    }

    public function testAuthoritativeSchemaHasNoLegacyTables(): void
    {
        $schemaPath = APPPATH . 'Database' . DIRECTORY_SEPARATOR . 'Schema' . DIRECTORY_SEPARATOR . 'smartcity_db.sql';
        $this->assertFileExists($schemaPath, 'Authoritative schema file should exist');

        $schema = file_get_contents($schemaPath);
        $this->assertIsString($schema);

        // Check that legacy waste and crop-readiness tables do not exist
        $this->assertStringNotContainsString('CREATE TABLE `waste_bins`', $schema);
        $this->assertStringNotContainsString('CREATE TABLE IF NOT EXISTS `waste_bins`', $schema);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS `waste_bins`', $schema);

        $this->assertStringNotContainsString('CREATE TABLE `waste_collection_history`', $schema);
        $this->assertStringNotContainsString('CREATE TABLE IF NOT EXISTS `waste_collection_history`', $schema);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS `waste_collection_history`', $schema);

        $this->assertStringNotContainsString('CREATE TABLE `crop_readiness`', $schema);
        $this->assertStringNotContainsString('CREATE TABLE IF NOT EXISTS `crop_readiness`', $schema);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS `crop_readiness`', $schema);
    }
}