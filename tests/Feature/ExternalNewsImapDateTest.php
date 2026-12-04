<?php
namespace Tests\Feature;

use App\Services\ExternalNewsIntakeService;
use Tests\TestCase;

class ExternalNewsImapDateTest extends TestCase
{
    private function extract(mixed $message, string $headers = ''): mixed
    {
        $service = (new \ReflectionClass(ExternalNewsIntakeService::class))->newInstanceWithoutConstructor();
        return (new \ReflectionMethod($service, 'extractServerInternalDate'))->invoke($service, $message, $headers);
    }

    public function test_real_webklex_shape_uses_full_raw_server_timestamp_and_timezone(): void
    {
        $response = \Mockery::mock(\Webklex\PHPIMAP\Connection\Protocols\Response::class);
        $response->shouldReceive('validate')->once()->andReturnSelf();
        $response->shouldReceive('getResponse')->once()->andReturn([
            '* 1 FETCH (UID 42 INTERNALDATE "04-Dec-2026 00:01:00 +0000")',
            '* 2 FETCH (UID 43539 INTERNALDATE "04-Dec-2026 14:20:58 -0300")',
        ]);
        $protocol = \Mockery::mock(\Webklex\PHPIMAP\Connection\Protocols\ImapProtocol::class);
        $protocol->shouldReceive('fetch')->with('INTERNALDATE', [43539])->once()->andReturn($response);
        $client = \Mockery::mock(\Webklex\PHPIMAP\Client::class);
        $client->shouldReceive('getConnection')->once()->andReturn($protocol);
        $message = \Mockery::mock(\Webklex\PHPIMAP\Message::class);
        $message->shouldReceive('getUid')->once()->andReturn(43539);
        $message->shouldReceive('getClient')->once()->andReturn($client);
        $date = $this->extract($message);
        $this->assertSame('2026-12-04T17:20:58+00:00', $date->utc()->toIso8601String());
    }

    public function test_folded_received_header_preserves_server_receipt_time(): void
    {
        $date = $this->extract(new \stdClass(), "Received: by receiver.example\r\n\twith ESMTP id test;\r\n\tFri, 04 Dec 2026 14:20:58 -0300\r\nDate: Thu, 01 Jan 1970 00:00:00 +0000\r\n");
        $this->assertSame('2026-12-04T17:20:58+00:00', $date->utc()->toIso8601String());
    }

    public function test_sender_date_alone_is_not_server_receipt_evidence(): void
    {
        $this->assertNull($this->extract(new \stdClass(), "Date: Fri, 04 Dec 2026 14:20:58 -0300\r\n"));
    }
}
