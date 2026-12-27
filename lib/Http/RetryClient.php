<?php

declare(strict_types=1);

namespace Chip\Http;

use Chip\Exception\ChipApiException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class RetryClient implements ClientInterface
{
    /**
     * Methods that HTTP defines as idempotent. Retrying one of these cannot
     * duplicate a side effect on the server. POST and PATCH are excluded: a
     * 5xx response may arrive after the gateway has already created a purchase,
     * charged a token or issued a refund, so replaying the request can double
     * the money movement.
     */
    private const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE'];

    private LoggerInterface $logger;

    public function __construct(
        private readonly ClientInterface $client,
        private readonly int $maxRetries = 3,
        private readonly float $baseDelay = 1.0,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @param array<string, mixed> $options
     * @return \stdClass|array<string, mixed>|string
     */
    public function request(string $method, string $endpoint, array $options = []): \stdClass|array|string
    {
        $attempt = 0;

        while (true) {
            try {
                return $this->client->request($method, $endpoint, $options);
            } catch (ChipApiException $e) {
                $statusCode = $e->getCode();

                if (! $this->shouldRetry($method, $statusCode, $attempt)) {
                    throw $e;
                }

                $delay = $this->calculateDelay($e, $attempt);
                $attempt++;

                $this->logger->warning('CHIP API retry', [
                    'attempt' => $attempt,
                    'delay' => $delay,
                    'status' => $statusCode,
                    'endpoint' => $endpoint,
                ]);

                usleep((int) ($delay * 1_000_000));
            }
        }
    }

    private function shouldRetry(string $method, int $statusCode, int $attempt): bool
    {
        if ($attempt >= $this->maxRetries) {
            return false;
        }

        if (! in_array(strtoupper($method), self::IDEMPOTENT_METHODS, true)) {
            return false;
        }

        return $statusCode >= 500 || $statusCode === 429;
    }

    private function calculateDelay(ChipApiException $e, int $attempt): float
    {
        if ($e->getCode() === 429) {
            $body = $e->getResponseBody() ?? [];
            $retryAfter = $body['retry_after'] ?? null;

            if (is_numeric($retryAfter)) {
                return (float) $retryAfter;
            }
        }

        return $this->baseDelay * (2 ** $attempt);
    }
}
