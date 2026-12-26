<?php

namespace App\MQTT;

use App\Models\Device;
use Illuminate\Http\Resources\Json\JsonResource;

/** Commands for firmware 895, which reads `msgType` envelopes from its `user/get` topic. */
class NativeCommand
{
    public static function applies(Device $device): bool
    {
        return $device->serial_number === config('axera.serial');
    }

    public static function propertySet(Device $device, array $changes): AnswerDTO
    {
        if (array_key_exists('feed', $changes)) {
            unset($changes['feed']);
            $changes['feed_get'] = '1';
        }

        return self::message($device, ['msgType' => 1, 'payload' => $changes]);
    }

    public static function service(Device $device, string $service, array $params): AnswerDTO
    {
        return self::message($device, ['msgType' => 2, 'payload' => $params, 'type' => $service]);
    }

    private static function message(Device $device, array $body): AnswerDTO
    {
        return new AnswerDTO(
            topic: sprintf('/%s/%s/user/get', $device->productKey(), $device->deviceName()),
            message: new JsonResource([...$body, 'timestamp' => time()]),
        );
    }
}
