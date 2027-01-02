<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Support;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryFailed;

/** @internal Facade query observability bridge. */
final class QueryBridgeSupport
{
    /**
     * @param array<string,Connection> $connections
     * @param list<callable(array<string,mixed>):void> $listeners
     * @param callable(array<string,mixed>):void $appendQueryLog
     * @throws \Psr\Log\InvalidArgumentException
     */
    public static function handle(
        QueryExecuted|QueryFailed $event,
        array $connections,
        ?Profiler $profiler,
        ?Logger $logger,
        bool $loggingQueries,
        array $listeners,
        callable $appendQueryLog,
    ): void {
        $profilerEnabled = $profiler !== null && $profiler->isEnabled();
        $loggerEnabled = $logger !== null && $logger->isEnabled();

        if ($profilerEnabled) {
            $profiler->record($event->sql, $event->bindings, $event->time);
        }

        if ($loggerEnabled) {
            self::log($event, $logger);
        }

        if (!$loggingQueries && $listeners === []) {
            return;
        }

        $payload = self::payload($event, $connections);
        foreach ($listeners as $listener) {
            $listener($payload);
        }

        if ($loggingQueries) {
            $appendQueryLog($payload);
        }
    }

    /** @throws \Psr\Log\InvalidArgumentException */
    private static function log(QueryExecuted|QueryFailed $event, Logger $logger): void
    {
        if ($event instanceof QueryFailed) {
            $logger->error(sprintf(
                'Query failed [statement: %s] [fingerprint: %s] [attempts: %d]',
                $event->statement,
                $event->fingerprint,
                $event->attempts,
            ), $event->exception);

            return;
        }

        $logger->query($event->sql, $event->bindings, $event->time);
    }

    /**
     * @param array<string,Connection> $connections
     * @return array<string,mixed>
     */
    private static function payload(QueryExecuted|QueryFailed $event, array $connections): array
    {
        $payload = [
            'query' => $event->sql,
            'bindings' => array_values($event->bindings),
            'time' => $event->time,
            'connection' => array_find_key($connections, static fn(Connection $candidate): bool => $candidate === $event->connection),
        ];

        return $event instanceof QueryExecuted ? $payload + ['rows' => $event->rowsAffected] : $payload + [
            'rows' => null,
            'error' => $event->error,
            'statement' => $event->statement,
            'fingerprint' => $event->fingerprint,
            'attempts' => $event->attempts,
            'exception' => $event->exceptionClass,
        ];
    }
}
