<?php

declare(strict_types=1);

use Chip\Exception\ClientException;
use Chip\Exception\ServerException;
use Chip\Http\ClientInterface;
use Chip\Http\RetryClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Retries must never replay a request that can move money or create a side
 * effect. POST operations such as refund, charge, capture and create can be
 * committed by the gateway before a 5xx reaches the client; retrying them
 * duplicates the operation.
 */
final class RetrySafetyTest extends TestCase
{
    /**
     * @param array<int, mixed> $responses
     * @return array{0: \Chip\ChipApi, 1: object{count: int}}
     */
    private function api(array $responses): array
    {
        $counter = new class () {
            public int $count = 0;
        };

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(function (RequestInterface $request) use ($counter): RequestInterface {
            ++$counter->count;

            return $request;
        }));

        return [
            new \Chip\ChipApi('brand', 'key', 'https://gate.chip-in.asia/api/v1/', ['handler' => $stack]),
            $counter,
        ];
    }

    public function testRefundIsNotRetriedOnServerError(): void
    {
        [$api, $counter] = $this->api([
            new Response(500, [], '{"detail": "Internal server error"}'),
            new Response(500, [], '{"detail": "Internal server error"}'),
            new Response(500, [], '{"detail": "Internal server error"}'),
            new Response(500, [], '{"detail": "Internal server error"}'),
        ]);

        try {
            $api->purchases->refund('p1', 1000);
            $this->fail('Expected ServerException');
        } catch (ServerException $e) {
            $this->assertSame(1, $counter->count, 'a refund POST must not be replayed after a 5xx');
        }
    }

    public function testChargeIsNotRetriedOnRateLimit(): void
    {
        [$api, $counter] = $this->api([
            new Response(429, [], '{"detail": "Too many requests", "retry_after": 0}'),
            new Response(429, [], '{"detail": "Too many requests", "retry_after": 0}'),
        ]);

        try {
            $api->purchases->charge('p1', 'token');
            $this->fail('Expected ClientException');
        } catch (ClientException $e) {
            $this->assertSame(1, $counter->count, 'a charge POST must not be replayed');
        }
    }

    public function testCreatePurchaseIsNotRetriedOnServerError(): void
    {
        [$api, $counter] = $this->api([
            new Response(503, [], '{"detail": "Service unavailable"}'),
            new Response(503, [], '{"detail": "Service unavailable"}'),
        ]);

        try {
            $api->purchases->create(new \Chip\Model\Purchase());
            $this->fail('Expected ServerException');
        } catch (ServerException $e) {
            $this->assertSame(1, $counter->count, 'a create POST must not be replayed after a 5xx');
        }
    }

    public function testGetIsStillRetriedOnServerError(): void
    {
        [$api, $counter] = $this->api([
            new Response(500, [], '{"detail": "Internal server error"}'),
            new Response(200, [], '{"id": "p1"}'),
        ]);

        $purchase = $api->purchases->get('p1');

        $this->assertSame('p1', $purchase->id);
        $this->assertSame(2, $counter->count, 'GET is idempotent and may be retried');
    }

    public function testPutIsStillRetriedOnServerError(): void
    {
        $calls = 0;
        $client = new class ($calls) implements ClientInterface {
            public function __construct(private int &$calls)
            {
            }

            public function request(string $method, string $endpoint, array $options = []): array
            {
                $this->calls++;

                if ($this->calls === 1) {
                    throw new ServerException('Internal server error', 500, []);
                }

                return ['ok' => true];
            }
        };

        $retry = new RetryClient($client, 3, 0.0);
        $result = $retry->request('PUT', 'webhooks/wh_1/');

        $this->assertSame(['ok' => true], $result);
        $this->assertSame(2, $calls, 'PUT is idempotent and may be retried');
    }
}
