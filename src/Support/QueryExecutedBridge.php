<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Support;

use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;

final class QueryExecutedBridge
{
    /**
     * @param array<string,\Infocyph\DBLayer\Connection\Connection> $connections
     * @param list<callable(array<string,mixed>):void> $listeners
     * @param callable(array<string,mixed>):void $appendQueryLog
     * @throws \Psr\Log\InvalidArgumentException
     */
    public static function handle(
        QueryExecuted $queryEvent,
        array $connections,
        ?Profiler $profiler,
        ?Logger $logger,
        bool $loggingQueries,
        array $listeners,
        callable $appendQueryLog,
    ): void {
        $profilerEnabled = $profiler !== null && $profiler->isEnabled();
        $loggerEnabled = $logger !== null && $logger->isEnabled();

        if (!QueryBridgeSupport::shouldHandle($loggingQueries, $profilerEnabled, $loggerEnabled, $listeners)) {
            return;
        }

        $payload = null;
        if ($loggingQueries || $listeners !== []) {
            $payload = QueryBridgeSupport::basePayload(
                $queryEvent->sql,
                $queryEvent->bindings,
                $queryEvent->time,
                $queryEvent->connection,
                $connections,
            ) + ['rows' => $queryEvent->rowsAffected];
        }

        if ($profilerEnabled) {
            $profiler->record($queryEvent->sql, $queryEvent->bindings, $queryEvent->time);
        }

        if ($loggerEnabled) {
            $logger->query($queryEvent->sql, $queryEvent->bindings, $queryEvent->time);
        }

        if ($payload !== null) {
            QueryBridgeSupport::dispatchPayload($listeners, $loggingQueries, $appendQueryLog, $payload);
        }
    }
}
