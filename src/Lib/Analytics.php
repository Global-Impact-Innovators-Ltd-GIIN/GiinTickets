<?php
// GIIN Ticketing System - analytics.
// Period bucketing is done in PHP so the same code works on MySQL and SQLite.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Analytics
{
    public static function totals(int $workspaceId): array
    {
        $tickets = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND t.status IN ('valid','used')",
            [$workspaceId]
        );
        $revenue = (float) Database::fetchColumn(
            "SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND status = 'paid'",
            [$workspaceId]
        );
        $entries = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND t.status = 'used'",
            [$workspaceId]
        );
        $games = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM games WHERE workspace_id = ? AND status = 'published'",
            [$workspaceId]
        );
        return ['tickets' => $tickets, 'revenue' => $revenue, 'entries' => $entries, 'games' => $games];
    }

    /** Bucket key for a datetime string and a period. */
    private static function bucket(string $datetime, string $period): string
    {
        $ts = strtotime($datetime);
        return match ($period) {
            'minute' => date('Y-m-d H:i', $ts),
            'hour' => date('Y-m-d H:00', $ts),
            'week' => date('Y-\WW', $ts),
            'month' => date('Y-m', $ts),
            default => date('Y-m-d', $ts),
        };
    }

    /**
     * Sales and revenue per period. $period is minute, hour, day, week or month.
     * Returns ordered buckets with ticket count and revenue.
     */
    public static function salesByPeriod(int $workspaceId, string $period, string $from, string $to): array
    {
        $orders = Database::fetchAll(
            "SELECT created_at, total_amount FROM orders WHERE game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND status = 'paid' AND created_at BETWEEN ? AND ? ORDER BY created_at",
            [$workspaceId, $from, $to]
        );
        $buckets = [];
        foreach ($orders as $o) {
            $key = self::bucket($o['created_at'], $period);
            $buckets[$key] ??= ['label' => $key, 'tickets' => 0, 'revenue' => 0.0];
            $buckets[$key]['tickets']++;
            $buckets[$key]['revenue'] += (float) $o['total_amount'];
        }
        ksort($buckets);
        return array_values($buckets);
    }

    public static function revenueByMethod(int $workspaceId, string $from, string $to): array
    {
        $rows = Database::fetchAll(
            "SELECT payment_method, COUNT(*) AS n, COALESCE(SUM(total_amount),0) AS revenue FROM orders WHERE game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND status = 'paid' AND created_at BETWEEN ? AND ? GROUP BY payment_method ORDER BY revenue DESC",
            [$workspaceId, $from, $to]
        );
        $methods = Payments::methods();
        foreach ($rows as &$r) {
            $r['label'] = $methods[$r['payment_method']] ?? $r['payment_method'];
        }
        return $rows;
    }

    public static function salesByGate(int $gameId): array
    {
        return Database::fetchAll(
            "SELECT g.gate_number, COUNT(t.id) AS sold, COALESCE(SUM(t.price),0) AS revenue FROM tickets t JOIN gates g ON g.id = t.gate_id WHERE t.status IN ('valid','used') AND t.order_id IN (SELECT id FROM orders WHERE game_id = ?) GROUP BY g.gate_number ORDER BY g.gate_number",
            [$gameId]
        );
    }

    public static function entriesByGate(int $gameId): array
    {
        return Database::fetchAll(
            "SELECT g.gate_number, COUNT(t.id) AS entries FROM tickets t JOIN gates g ON g.id = t.gate_id WHERE t.status = 'used' AND t.order_id IN (SELECT id FROM orders WHERE game_id = ?) GROUP BY g.gate_number ORDER BY g.gate_number",
            [$gameId]
        );
    }

    public static function salesBySection(int $gameId): array
    {
        return Database::fetchAll(
            "SELECT s.name, COUNT(t.id) AS sold, COALESCE(SUM(t.price),0) AS revenue FROM tickets t JOIN sections s ON s.id = t.section_id WHERE t.status IN ('valid','used') AND t.order_id IN (SELECT id FROM orders WHERE game_id = ?) GROUP BY s.name ORDER BY s.name",
            [$gameId]
        );
    }

    /** Stream rows as a CSV download. */
    public static function exportCsv(string $filename, array $header, array $rows): void
    {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fputcsv($out, $header);
        foreach ($rows as $row) {
            fputcsv($out, array_values($row));
        }
        fclose($out);
        exit;
    }
}
