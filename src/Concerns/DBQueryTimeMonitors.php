<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Concerns;

use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuted;

trait DBQueryTimeMonitors
{
    /**
     * Evaluate cumulative query-time thresholds and fire callbacks once.
     */
    private static function evaluateQueryTimeMonitors(QueryExecuted $event): void
    {
        foreach (static::$queryTimeMonitors as $index => $monitor) {
            if ($monitor['fired']) {
                continue;
            }

            $monitor['cumulative_ms'] += $event->time;
            $monitor['fired'] = $monitor['cumulative_ms'] >= $monitor['threshold_ms'];
            static::$queryTimeMonitors[$index] = $monitor;

            if ($monitor['fired']) {
                self::invokeQueryTimeMonitor($monitor['callback'], $event);
            }
        }
    }
}
