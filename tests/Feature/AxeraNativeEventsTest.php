<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\History;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use PhpMqtt\Client\Facades\MQTT;
use Tests\TestCase;

class AxeraNativeEventsTest extends TestCase
{
    private const STATE = '{"wifi":{"ssid":"test","rsq":-47,"bssid":"001122334455"},"hardware":2,"firmware":"895","ir":0,"door":1,"food":2,"bowl":0,"feeding":0,"eating":0,"other":"PowerSRC:0,Ip:192.168.1.20"}';

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.enable.homeassistant' => false,
            'app.timezone' => 'Etc/GMT+4',
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);

        $metadata = array_merge(json_decode(file_get_contents(base_path('scripts/axera/profiles/d4h-895.json')), true), [
            'serial_number' => 'TESTSERIAL', 'mqtt_subdomain' => 'test-product', 'secret' => 'test-secret',
            'petkit_id' => 123, 'address' => '192.168.1.20', 'timezone' => -4, 'locale' => 'en_US',
            'mac' => '001122334455', 'bt_mac' => '001122334456', 'ap_mac' => '', 'chip_id' => 'test-chip',
            'app_conf' => ['camera_enable' => 1, 'mic_enable' => 1, 'factor1' => 10],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'axera-test-');
        file_put_contents($path, json_encode($metadata, JSON_THROW_ON_ERROR));
        $this->artisan('localkit:import-axera', ['path' => $path])->assertExitCode(0);
        unlink($path);
        $this->device = Device::sole();
    }

    private function send(string $suffix, array $message): void
    {
        $topic = '/test-product/d_d4h_TESTSERIAL/user/update/'.$suffix;
        $topics = $this->device->definition()->stateTopics();
        $this->assertArrayHasKey($topic, $topics);
        $topics[$topic]($this->device, $topic, json_decode(json_encode($message), false));
    }

    public function test_eat_events_become_one_activity_entry(): void
    {
        $this->send('event', [
            'identifier' => 'eat_start', 'event_id' => '123_1791586582', 'timestamp' => 1791586582,
            'content' => '{"mark":1791586572,"start_time":1791586582,"eat_video":1}', 'state' => self::STATE,
        ]);
        $this->send('event', [
            'identifier' => 'eat_over', 'event_id' => '123_1791586582', 'timestamp' => 1791586712,
            'content' => '{"pet_id":101321794,"start_time":1791586582,"percent":11}', 'state' => self::STATE,
        ]);

        $history = History::sole();
        $this->assertSame('EAT', $history->type);
        $this->assertSame(11, $history->parameters['percent']);
        $this->assertSame(1791586572, $history->parameters['mark']);
    }

    public function test_pet_detect_without_state_is_recorded(): void
    {
        $this->send('event', [
            'identifier' => 'pet_detect', 'event_id' => '123_1791585323', 'timestamp' => 1791585328,
            'content' => '{"mark":1791585323,"start_time":1791585323,"eat_video":1}',
        ]);

        $this->assertSame('DETECT', History::sole()->type);
    }

    public function test_unhandled_identifier_is_ignored(): void
    {
        $this->send('event', ['identifier' => 'pet_discern', 'event_id' => '123_1', 'content' => '{}', 'state' => self::STATE]);

        $this->assertSame(0, History::count());
    }

    public function test_property_update_refreshes_state(): void
    {
        $state = json_decode(self::STATE, true);
        $state['food'] = 0;
        $this->send('property', $state);

        $this->assertSame('food_empty', $this->device->fresh()->error);
    }

    public function test_stale_utc_offset_is_sent_once(): void
    {
        config(['app.timezone' => 'America/New_York']);
        Carbon::setTestNow('2027-01-15 12:00:00');

        $connection = Mockery::mock(\PhpMqtt\Client\Contracts\MqttClient::class);
        $connection->shouldReceive('publish')->once()->withArgs(function (string $topic, string $message) {
            return $topic === '/test-product/d_d4h_TESTSERIAL/user/get'
                && json_decode($message, true)['payload'] === ['timezone' => '-5.0', 'feed_get' => '1'];
        });
        $connection->shouldReceive('disconnect')->once();
        MQTT::shouldReceive('connection')->with('publisher')->once()->andReturn($connection);

        $this->send('property', json_decode(self::STATE, true));
        $this->send('property', json_decode(self::STATE, true));

        $this->assertEquals(-5, $this->device->fresh()->timezone);
        Carbon::setTestNow();
    }
}
