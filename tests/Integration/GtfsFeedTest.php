<?php

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;
use TPT\Core\Database;
use TPT\Core\GtfsFeed;

/**
 * GTFS static import and export (backend/src/Core/GtfsFeed.php) against the real database.
 *
 * The fixture is tests/fixtures/gtfs/sample. Each test creates its own city and removes it afterwards.
 * The fixture route (FX1) is created by the import and removed afterwards, so no existing route is touched.
 */
#[CoversNothing]
class GtfsFeedTest extends TestCase
{
    private Database $db;
    private string $cityId;
    private string $workDir;

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->cityId = $this->db->fetchOne(
            "INSERT INTO cities (name, code, country, state_province, timezone, currency, population, area_sq_km, is_active)
             VALUES ('GTFS Test City', ?, 'Testland', 'Test', 'Africa/Harare', 'USD', 1, 1, true) RETURNING id",
            ['T' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3))]
        )['id'];
        $this->workDir = sys_get_temp_dir() . '/gtfs-test-' . bin2hex(random_bytes(4));
        mkdir($this->workDir, 0775, true);
    }

    protected function tearDown(): void
    {
        // Remove what the test created, in dependency order
        $this->db->execute(
            'DELETE FROM scheduled_trips WHERE id IN (
                SELECT st.scheduled_trip_id FROM stop_times st JOIN stops s ON s.id = st.stop_id WHERE s.city_id = ?
             )',
            [$this->cityId]
        );
        $this->db->execute('DELETE FROM stops WHERE city_id = ?', [$this->cityId]);
        $this->db->execute('DELETE FROM service_calendars WHERE city_id = ?', [$this->cityId]);
        $this->db->execute("DELETE FROM routes WHERE route_code = 'FX1'");
        $this->db->execute('DELETE FROM cities WHERE id = ?', [$this->cityId]);

        $this->removeTree($this->workDir);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
            $full = $path . '/' . $entry;
            is_dir($full) ? $this->removeTree($full) : unlink($full);
        }
        rmdir($path);
    }

    private function fixtureDir(): string
    {
        return dirname(__DIR__) . '/fixtures/gtfs/sample';
    }

    /** Copy the fixture into the work directory so a test can change one file. */
    private function copyFixture(): string
    {
        foreach (glob($this->fixtureDir() . '/*.txt') as $file) {
            copy($file, $this->workDir . '/' . basename($file));
        }
        return $this->workDir;
    }

    /** Rows of a CSV file as arrays keyed by the header, numbers compared as numbers. */
    private function readRows(string $dir, string $file, array $columns): array
    {
        $handle = fopen($dir . '/' . $file, 'rb');
        $header = fgetcsv($handle, 0, ',', '"', '');
        $rows = [];
        while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if ($cells === [null]) {
                continue;
            }
            $row = array_combine($header, $cells);
            $picked = [];
            foreach ($columns as $c) {
                $value = $row[$c] ?? '';
                $picked[$c] = is_numeric($value) ? (string) (float) $value : $value;
            }
            $rows[] = $picked;
        }
        fclose($handle);
        usort($rows, fn ($a, $b) => json_encode($a) <=> json_encode($b));
        return $rows;
    }

    private function countWhere(string $sql): int
    {
        return (int) $this->db->fetchOne($sql, [$this->cityId])['count'];
    }

    public function testRoundTripKeepsTheFeed(): void
    {
        $counts = GtfsFeed::import($this->cityId, $this->fixtureDir());
        $this->assertSame(3, $counts['stops']);
        $this->assertSame(2, $counts['service_calendars']);
        $this->assertSame(2, $counts['service_calendar_dates']);
        $this->assertSame(1, $counts['routes_created']);
        $this->assertSame(3, $counts['scheduled_trips']);
        $this->assertSame(7, $counts['stop_times']);

        $out = $this->workDir . '/export';
        GtfsFeed::export($this->cityId, $out);

        $this->assertSame(
            $this->readRows($this->fixtureDir(), 'stops.txt', ['stop_id', 'stop_name', 'stop_desc', 'stop_lat', 'stop_lon', 'wheelchair_boarding']),
            $this->readRows($out, 'stops.txt', ['stop_id', 'stop_name', 'stop_desc', 'stop_lat', 'stop_lon', 'wheelchair_boarding'])
        );
        $this->assertSame(
            $this->readRows($this->fixtureDir(), 'trips.txt', ['route_id', 'service_id', 'trip_id', 'trip_headsign', 'direction_id', 'block_id', 'wheelchair_accessible']),
            $this->readRows($out, 'trips.txt', ['route_id', 'service_id', 'trip_id', 'trip_headsign', 'direction_id', 'block_id', 'wheelchair_accessible'])
        );
        $this->assertSame(
            $this->readRows($this->fixtureDir(), 'stop_times.txt', ['trip_id', 'arrival_time', 'departure_time', 'stop_id', 'stop_sequence', 'pickup_type', 'drop_off_type']),
            $this->readRows($out, 'stop_times.txt', ['trip_id', 'arrival_time', 'departure_time', 'stop_id', 'stop_sequence', 'pickup_type', 'drop_off_type'])
        );
        $this->assertSame(
            $this->readRows($this->fixtureDir(), 'calendar_dates.txt', ['service_id', 'date', 'exception_type']),
            $this->readRows($out, 'calendar_dates.txt', ['service_id', 'date', 'exception_type'])
        );
        $this->assertSame(
            $this->readRows($this->fixtureDir(), 'calendar.txt', ['service_id', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'start_date', 'end_date']),
            $this->readRows($out, 'calendar.txt', ['service_id', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'start_date', 'end_date'])
        );
        $this->assertSame(
            $this->readRows($this->fixtureDir(), 'routes.txt', ['route_id', 'agency_id', 'route_long_name', 'route_type', 'route_color']),
            $this->readRows($out, 'routes.txt', ['route_id', 'agency_id', 'route_long_name', 'route_type', 'route_color'])
        );
    }

    public function testExportedFeedImportsAgainWithTheSameSchedule(): void
    {
        GtfsFeed::import($this->cityId, $this->fixtureDir());
        $out = $this->workDir . '/export';
        GtfsFeed::export($this->cityId, $out);

        // Importing the export replaces the schedule: nothing is doubled
        GtfsFeed::import($this->cityId, $out);
        $this->assertSame(3, $this->countWhere('SELECT COUNT(*) AS count FROM stops WHERE city_id = ?'));
        $this->assertSame(3, $this->countWhere(
            'SELECT COUNT(DISTINCT st.id) AS count FROM scheduled_trips st
             JOIN stop_times x ON x.scheduled_trip_id = st.id
             JOIN stops s ON s.id = x.stop_id WHERE s.city_id = ?'
        ));
        $this->assertSame(7, $this->countWhere(
            'SELECT COUNT(*) AS count FROM stop_times x JOIN stops s ON s.id = x.stop_id WHERE s.city_id = ?'
        ));
    }

    public function testBadFeedWritesNothing(): void
    {
        GtfsFeed::import($this->cityId, $this->fixtureDir());
        $before = $this->countWhere('SELECT COUNT(*) AS count FROM stops WHERE city_id = ?');

        $dir = $this->copyFixture();
        file_put_contents($dir . '/stop_times.txt',
            "trip_id,arrival_time,departure_time,stop_id,stop_sequence,pickup_type,drop_off_type\n" .
            "T1,07:00:00,07:00:00,NOPE,1,0,0\n"
        );

        try {
            GtfsFeed::import($this->cityId, $dir);
            $this->fail('An unknown stop_id must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("stop_id 'NOPE' is not in stops.txt", $e->getMessage());
        }

        $this->assertSame($before, $this->countWhere('SELECT COUNT(*) AS count FROM stops WHERE city_id = ?'));
    }

    public function testStationsAreRefusedNotDropped(): void
    {
        $dir = $this->copyFixture();
        file_put_contents($dir . '/stops.txt',
            "stop_id,stop_name,stop_desc,stop_lat,stop_lon,location_type,parent_station,wheelchair_boarding\n" .
            "S1,Central,,-17.8,31.05,1,,1\n"
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('location_type 1 is not supported');
        GtfsFeed::import($this->cityId, $dir);
    }

    public function testFrequenciesAreRefusedNotIgnored(): void
    {
        $dir = $this->copyFixture();
        file_put_contents($dir . '/frequencies.txt',
            "trip_id,start_time,end_time,headway_secs
T1,07:00:00,09:00:00,600
"
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('frequencies.txt is not supported');
        GtfsFeed::import($this->cityId, $dir);
    }
}
