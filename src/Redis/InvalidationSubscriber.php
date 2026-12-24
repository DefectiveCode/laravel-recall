<?php

declare(strict_types=1);

namespace DefectiveCode\Recall\Redis;

use DefectiveCode\Recall\Protocol\RespParser;
use DefectiveCode\Recall\Protocol\RespWriter;
use DefectiveCode\Recall\Protocol\Types\Push;
use DefectiveCode\Recall\Protocol\Types\Error;
use DefectiveCode\Recall\Protocol\Types\Integer;
use DefectiveCode\Recall\Protocol\Types\RespNull;
use DefectiveCode\Recall\Protocol\Types\RespArray;
use DefectiveCode\Recall\Protocol\Types\BulkString;
use DefectiveCode\Recall\Exceptions\ConnectionException;

class InvalidationSubscriber
{
    public const INVALIDATION_CHANNEL = '__redis__:invalidate';

    protected ?StreamSocket $socket = null;

    protected ?RespParser $parser = null;

    protected RespWriter $writer;

    protected int $connectionId = 0;

    protected bool $subscribed = false;

    /**
     * @param  array{host: string, port: int, password?: string|null, username?: string|null, database?: int, timeout?: float, scheme?: string, tracking_prefixes?: array<string>}  $config
     */
    public function __construct(
        protected array $config,
    ) {
        $this->writer = new RespWriter;
    }

    public function connect(): void
    {
        $this->socket = $socket = new StreamSocket(
            $this->config['host'],
            $this->config['port'],
            $this->config['timeout'] ?? 5.0,
            $this->config['scheme'] ?? 'tcp',
        );

        $socket->connect();
        $this->parser = $parser = new RespParser($socket);

        $this->authenticate($socket, $parser);
        $this->selectDatabase($socket, $parser);
        $this->fetchConnectionId($socket, $parser);
    }

    public function getConnectionId(): int
    {
        return $this->connectionId;
    }

    public function subscribe(): void
    {
        if ($this->subscribed) {
            return;
        }

        $socket = $this->socket;
        $parser = $this->parser;

        if ($socket === null || $parser === null) {
            throw new ConnectionException('Not connected to Redis server');
        }

        $prefixes = $this->config['tracking_prefixes'] ?? [];

        if ($prefixes !== []) {
            $this->enableBroadcastTracking($socket, $parser, $prefixes);
        }

        $command = $this->writer->subscribe(self::INVALIDATION_CHANNEL);
        $socket->write($command);

        $reply = $parser->parse();

        if (! $this->isSubscribeConfirmation($reply)) {
            $detail = $reply instanceof Error ? $reply->getValue() : 'unexpected reply';
            $this->close();

            throw new ConnectionException("Failed to subscribe to the invalidation channel: {$detail}");
        }

        $socket->setNonBlocking();
        $this->subscribed = true;
    }

    /**
     * Read all pending invalidation messages (non-blocking).
     *
     * @return array<string> List of invalidated keys, or ['__flush_all__'] for FLUSHALL/FLUSHDB
     */
    public function readInvalidations(): array
    {
        if (! $this->subscribed || $this->socket === null || $this->parser === null) {
            return [];
        }

        $invalidatedKeys = [];

        while ($this->socket->hasData()) {
            try {
                $message = $this->parser->parse();
                $keys = $this->parseInvalidationMessage($message);
                $invalidatedKeys = array_merge($invalidatedKeys, $keys);
            } catch (\Throwable) {
                break;
            }
        }

        return $invalidatedKeys;
    }

    public function close(): void
    {
        if ($this->socket !== null) {
            $this->socket->close();
            $this->socket = null;
        }
        $this->subscribed = false;
    }

    public function isConnected(): bool
    {
        return $this->socket !== null && $this->socket->isConnected();
    }

    protected function isSubscribeConfirmation(mixed $reply): bool
    {
        if (! $reply instanceof RespArray && ! $reply instanceof Push) {
            return false;
        }

        $first = $reply->getElements()[0] ?? null;

        return $first instanceof BulkString && strtolower($first->getValue()) === 'subscribe';
    }

    /**
     * @param  array<string>  $prefixes
     */
    protected function enableBroadcastTracking(StreamSocket $socket, RespParser $parser, array $prefixes): void
    {
        $socket->write($this->writer->trackingBroadcast($this->connectionId, $prefixes));

        $response = $parser->parse();

        if ($response instanceof Error) {
            $this->close();

            throw new ConnectionException("Failed to enable CLIENT TRACKING on the subscriber: {$response->getValue()}");
        }
    }

    protected function fetchConnectionId(StreamSocket $socket, RespParser $parser): void
    {
        $command = $this->writer->clientId();
        $socket->write($command);

        $response = $parser->parse();

        if ($response instanceof Integer) {
            $this->connectionId = $response->getValue();
        } else {
            throw new ConnectionException('Failed to get connection ID');
        }
    }

    /**
     * @return array<string>
     */
    protected function parseInvalidationMessage(mixed $message): array
    {
        if (! $message instanceof RespArray) {
            return [];
        }

        $elements = $message->getElements();

        if (count($elements) < 3) {
            return [];
        }

        $type = $elements[0] instanceof BulkString ? $elements[0]->getValue() : '';
        $channel = $elements[1] instanceof BulkString ? $elements[1]->getValue() : '';

        if ($type !== 'message' || $channel !== self::INVALIDATION_CHANNEL) {
            return [];
        }

        $keysElement = $elements[2];

        if ($keysElement instanceof RespNull) {
            return ['__flush_all__'];
        }

        if ($keysElement instanceof RespArray) {
            $keys = [];
            foreach ($keysElement->getElements() as $keyElement) {
                if ($keyElement instanceof BulkString) {
                    $keys[] = $keyElement->getValue();
                }
            }

            return $keys;
        }

        return [];
    }

    protected function authenticate(StreamSocket $socket, RespParser $parser): void
    {
        $password = $this->config['password'] ?? null;

        if ($password === null || $password === '') {
            return;
        }

        $username = $this->config['username'] ?? null;
        $command = $this->writer->auth($password, $username);

        $socket->write($command);
        $response = $parser->parse();

        if ($response instanceof Error) {
            throw new ConnectionException("Authentication failed: {$response->getValue()}");
        }
    }

    protected function selectDatabase(StreamSocket $socket, RespParser $parser): void
    {
        $database = $this->config['database'] ?? 0;

        if ($database === 0) {
            return;
        }

        $command = $this->writer->select($database);
        $socket->write($command);
        $response = $parser->parse();

        if ($response instanceof Error) {
            throw new ConnectionException("Failed to select database: {$response->getValue()}");
        }
    }
}
