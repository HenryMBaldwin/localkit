<?php

namespace Tests\Feature;

use App\Models\Device;
use App\MQTT\FeedRealtimeMessage;
use App\MQTT\PropertySetMessage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AxeraNativeCommandsTest extends TestCase
{
    private const TOPIC = '/test-product/d_d4h_TESTSERIAL/user/get';

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.enable.homeassistant' => false,
            'axera.serial' => 'TESTSERIAL',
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

    public function test_settings_are_sent_as_a_property_set_envelope(): void
    {
        $message = PropertySetMessage::send($this->device, ['volume' => 3, 'surplusControl' => 1]);
        $body = json_decode($message->getMessage(), true);

        $this->assertSame(self::TOPIC, $message->getTopic());
        $this->assertSame(1, $body['msgType']);
        $this->assertSame(['volume' => 3, 'surplusControl' => 1], $body['payload']);
        $this->assertArrayNotHasKey('type', $body);
        $this->assertIsInt($body['timestamp']);
    }

    public function test_schedule_change_asks_the_feeder_to_pull(): void
    {
        $body = json_decode(PropertySetMessage::send($this->device, ['feed' => '{"schedule":[]}'])->getMessage(), true);

        $this->assertSame(['feed_get' => '1'], $body['payload']);
    }

    public function test_manual_feed_is_sent_as_a_service_envelope(): void
    {
        $message = FeedRealtimeMessage::send($this->device, ['amount' => 20]);
        $body = json_decode($message->getMessage(), true);

        $this->assertSame(self::TOPIC, $message->getTopic());
        $this->assertSame(2, $body['msgType']);
        $this->assertSame('feed_realtime', $body['type']);
        $this->assertSame(20, $body['payload']['amount']);
        $this->assertMatchesRegularExpression('/^r_\d{8}_\d{4}-1$/', $body['payload']['id']);
    }

    public function test_other_devices_keep_the_aliyun_topics(): void
    {
        config(['axera.serial' => 'ANOTHER']);

        $this->assertSame(
            '/sys/test-product/d_d4h_TESTSERIAL/thing/service/property/set',
            PropertySetMessage::send($this->device, ['volume' => 3])->getTopic(),
        );
        $this->assertSame(
            '/sys/test-product/d_d4h_TESTSERIAL/thing/service/feed_realtime',
            FeedRealtimeMessage::send($this->device, ['amount' => 20])->getTopic(),
        );
    }
}
