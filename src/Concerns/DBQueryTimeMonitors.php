<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Concerns;

use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;

trait DBQueryTimeMonitors
{
    private static function evaluateQueryTimeMonitor(int $index, QueryExecuted $event): void
    {
        $monitor = static::$queryTimeMonitors[$index] ?? null;
        if ($monitor === null || $monitor['fired']) {
            return;
        }

        $monitor['cumulative_ms'] += $event->time;
        $monitor['fired'] = $monitor['cumulative_ms'] >= $monitor['threshold_ms'];
        static::$queryTimeMonitors[$index] = $monitor;

        if ($monitor['fired']) {
            self::invokeQueryTimeMonitor($monitor['callback'], $event);
        }
    }

    /**
     * Evaluate cumulative query-time thresholds and fire callbacks once.
     */
    private static function evaluateQueryTimeMonitors(QueryExecuted $event): void
    {
        foreach (array_keys(static::$queryTimeMonitors) as $index) {
            self::evaluateQueryTimeMonitor($index, $event);
        }
    }
}
