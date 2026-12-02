<?php
// GIIN Ticketing System - seats, holds and the seat map model.
// A seat identity is section plus row plus seat number within the row.
// No two seats share one identity; checkUniqueness proves it.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Seats
{
    /**
     * Ticket statuses that occupy a seat: the seat cannot be held
     * or sold to anyone else while one of these tickets exists for
     * it. A refunded ticket still occupies its seat: the refund was
     * approved but the money has not reached the fan yet. Only once
     * the refund is marked paid does the ticket become
     * 'refunded_paid', which does not occupy the seat, so the seat
     * can be sold again.
     */
    public const OCCUPYING = ['valid', 'used', 'reserved', 'refunded'];

    /** The occupying statuses as a SQL IN list. */
    private static function occupyingList(): string
    {
        return "('" . implode("','", self::OCCUPYING) . "')";
    }

    public static function holdMinutes(): int
    {
        return (int) (gts_config('hold_minutes') ?? 10);
    }

    /** Delete expired holds. Called lazily on every seat read. */
    public static function releaseExpiredHolds(): void
    {
        Database::run("DELETE FROM holds WHERE expires_at < ?", [Database::now()]);
    }

    /** State of one seat for one game: available, held, held_by_me, sold. */
    public static function seatState(int $gameId, int $seatId, string $sessionKey): string
    {
        self::releaseExpiredHolds();
        // A reserved ticket (order created, payment pending) also blocks
        // the seat, or two buyers could pay for the same seat.
        $sold = Database::fetch(
            "SELECT id FROM tickets WHERE game_id = ? AND seat_id = ? AND status IN " . self::occupyingList() . " LIMIT 1",
            [$gameId, $seatId]
        );
        if ($sold !== null) {
            return 'sold';
        }
        $hold = Database::fetch(
            "SELECT session_key FROM holds WHERE game_id = ? AND seat_id = ? LIMIT 1",
            [$gameId, $seatId]
        );
        if ($hold === null) {
            return 'available';
        }
        return $hold['session_key'] === $sessionKey ? 'held_by_me' : 'held';
    }

    /** FOR UPDATE on MySQL only. SQLite has no FOR UPDATE; its write transaction already serialises writers. */
    private static function lockClause(): string
    {
        return Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
    }

    /** Hold seats for the session. Returns held seat ids, failed seat ids and errors. */
    public static function holdSeats(string $sessionKey, int $gameId, array $seatIds): array
    {
        self::releaseExpiredHolds();
        $held = [];
        $failed = [];
        $errors = [];
        $expires = gmdate('Y-m-d H:i:s', time() + self::holdMinutes() * 60);
        Database::begin();
        try {
            foreach ($seatIds as $seatId) {
                $seatId = (int) $seatId;
                $seat = Database::fetch("SELECT * FROM seats WHERE id = ?" . self::lockClause(), [$seatId]);
                if ($seat === null) {
                    $failed[] = $seatId;
                    $errors[] = 'Seat not found.';
                    continue;
                }
                $label = $seat['row_label'] . $seat['seat_number'];
                // Lock the seat row and any hold row for this seat, so two
                // buyers reaching for the same seat at the same moment are
                // serialised: the first hold wins, the second is refused.
                // The UNIQUE(game_id, seat_id) index is the backstop.
                $sold = Database::fetch(
                    "SELECT id FROM tickets WHERE game_id = ? AND seat_id = ? AND status IN " . self::occupyingList() . " LIMIT 1" . self::lockClause(),
                    [$gameId, $seatId]
                );
                if ($sold !== null) {
                    $failed[] = $seatId;
                    $errors[] = 'Seat ' . $label . ' was just sold.';
                    continue;
                }
                $hold = Database::fetch(
                    "SELECT session_key FROM holds WHERE game_id = ? AND seat_id = ? LIMIT 1" . self::lockClause(),
                    [$gameId, $seatId]
                );
                if ($hold === null) {
                    try {
                        Database::run(
                            "INSERT INTO holds (session_key, game_id, seat_id, expires_at, created_at) VALUES (?, ?, ?, ?, ?)",
                            [$sessionKey, $gameId, $seatId, $expires, Database::now()]
                        );
                        $held[] = $seatId;
                    } catch (\Throwable $e) {
                        // Another session took the seat in the same moment.
                        // The UNIQUE(game_id, seat_id) index refused the
                        // second hold, so only that seat fails, not the batch.
                        $failed[] = $seatId;
                        $errors[] = 'Seat ' . $label . ' was just taken by someone else.';
                    }
                } elseif ($hold['session_key'] === $sessionKey) {
                    Database::run(
                        "UPDATE holds SET expires_at = ? WHERE game_id = ? AND seat_id = ? AND session_key = ?",
                        [$expires, $gameId, $seatId, $sessionKey]
                    );
                    $held[] = $seatId;
                } else {
                    $failed[] = $seatId;
                    $errors[] = 'Seat ' . $label . ' was just taken by someone else.';
                }
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            $errors[] = 'Could not hold the seats. Please try again.';
        }
        return ['held' => $held, 'failed' => $failed, 'errors' => $errors, 'expires_at' => $expires];
    }

    /**
     * Nearest free seats to one seat in the same gate, offered when the
     * seat a buyer wanted was just taken. Distance is by row then seat
     * number, same row first. Returns up to $count seat rows.
     */
    public static function nearestFree(int $gameId, int $gateId, int $seatId, int $count = 3): array
    {
        $seat = Database::fetch("SELECT * FROM seats WHERE id = ? LIMIT 1", [$seatId]);
        if ($seat === null) {
            return [];
        }
        self::releaseExpiredHolds();
        $soldIds = Database::fetchAll(
            "SELECT seat_id FROM tickets WHERE game_id = ? AND status IN " . self::occupyingList(),
            [$gameId]
        );
        $heldIds = Database::fetchAll("SELECT seat_id FROM holds WHERE game_id = ?", [$gameId]);
        $blocked = [];
        foreach (array_merge($soldIds, $heldIds) as $row) {
            $blocked[(int) $row['seat_id']] = true;
        }
        $candidates = Database::fetchAll(
            "SELECT * FROM seats WHERE gate_id = ? AND id <> ? ORDER BY row_label, seat_number",
            [$gateId, $seatId]
        );
        $free = [];
        foreach ($candidates as $c) {
            if (isset($blocked[(int) $c['id']])) {
                continue;
            }
            $rowDist = abs(ord((string) $c['row_label']) - ord((string) $seat['row_label']));
            $numDist = abs((int) $c['seat_number'] - (int) $seat['seat_number']);
            $c['distance'] = $rowDist * 10 + $numDist;
            $free[] = $c;
        }
        usort($free, fn($a, $b) => $a['distance'] <=> $b['distance']);
        return array_slice($free, 0, $count);
    }

    public static function releaseHolds(string $sessionKey, ?int $gameId = null): void
    {
        if ($gameId === null) {
            Database::run("DELETE FROM holds WHERE session_key = ?", [$sessionKey]);
        } else {
            Database::run("DELETE FROM holds WHERE session_key = ? AND game_id = ?", [$sessionKey, $gameId]);
        }
    }

    /** Seats of one gate for one game, each with its state for this session. */
    public static function gateSeats(int $gameId, int $gateId, string $sessionKey): array
    {
        self::releaseExpiredHolds();
        $seats = Database::fetchAll(
            "SELECT * FROM seats WHERE gate_id = ? ORDER BY row_label, seat_number",
            [$gateId]
        );
        foreach ($seats as &$s) {
            $s['state'] = self::seatState($gameId, (int) $s['id'], $sessionKey);
        }
        return $seats;
    }

    /** Counts per gate for a game: available, held, sold. */
    public static function gateSummary(int $gameId): array
    {
        self::releaseExpiredHolds();
        $gates = Database::fetchAll(
            "SELECT g.*, s.name AS section_name FROM gates g JOIN sections s ON s.id = g.section_id ORDER BY g.gate_number"
        );
        $out = [];
        foreach ($gates as $g) {
            $sold = (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE t.gate_id = ? AND o.game_id = ? AND t.status IN ('valid','used')",
                [(int) $g['id'], $gameId]
            );
            $held = (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM holds WHERE game_id = ? AND seat_id IN (SELECT id FROM seats WHERE gate_id = ?)",
                [$gameId, (int) $g['id']]
            );
            // Refund approved but not yet paid: the ticket is refunded
            // yet the seat is still blocked, so it is neither sold nor
            // available. It gets its own count so the row adds up.
            $blocked = (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE t.gate_id = ? AND o.game_id = ? AND t.status = 'refunded'",
                [(int) $g['id'], $gameId]
            );
            $total = (int) $g['seat_count'];
            $out[] = [
                'gate' => $g,
                'total' => $total,
                'sold' => $sold,
                'held' => $held,
                'blocked' => $blocked,
                'available' => max(0, $total - $sold - $held - $blocked),
            ];
        }
        return $out;
    }

    /**
     * Live availability for one game: total seats at the game's venue,
     * sold, held, refund blocked and available. The same counts the
     * per gate summary reports, added up in four queries instead of
     * three per gate, so a game card can show "X tickets left" without
     * running the full summary for every game on the events page.
     */
    public static function gameAvailability(int $gameId, int $venueId): array
    {
        self::releaseExpiredHolds();
        $total = (int) Database::fetchColumn(
            "SELECT COALESCE(SUM(seat_count), 0) FROM gates WHERE venue_id = ?",
            [$venueId]
        );
        $sold = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.game_id = ? AND t.status IN ('valid','used')",
            [$gameId]
        );
        $held = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM holds WHERE game_id = ?",
            [$gameId]
        );
        // Refund approved but not yet paid: the seat stays blocked, so
        // it is neither sold nor available.
        $blocked = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.game_id = ? AND t.status = 'refunded'",
            [$gameId]
        );
        return [
            'total' => $total,
            'sold' => $sold,
            'held' => $held,
            'blocked' => $blocked,
            'available' => max(0, $total - $sold - $held - $blocked),
        ];
    }

    /** Count duplicate seat identities in a venue. Must be zero. A seat
     * identity is gate plus row plus seat number within the row, matching
     * the UNIQUE(gate_id, row_label, seat_number) index in Schema. */
    public static function checkUniqueness(int $venueId): int
    {
        $row = Database::fetch(
            "SELECT COUNT(*) AS c FROM (SELECT gate_id, row_label, seat_number, COUNT(*) AS n FROM seats WHERE gate_id IN (SELECT id FROM gates WHERE venue_id = ?) GROUP BY gate_id, row_label, seat_number HAVING n > 1) d",
            [$venueId]
        );
        return (int) ($row['c'] ?? 0);
    }

    /** Find adjacent available seats in a gate (family seating). */
    public static function adjacentSeats(int $gameId, int $gateId, int $count, string $sessionKey): array
    {
        $seats = self::gateSeats($gameId, $gateId, $sessionKey);
        $byRow = [];
        foreach ($seats as $s) {
            if ($s['state'] === 'available' || $s['state'] === 'held_by_me') {
                $byRow[$s['row_label']][] = $s;
            }
        }
        foreach ($byRow as $rowSeats) {
            $run = [];
            $last = 0;
            foreach ($rowSeats as $s) {
                if ((int) $s['seat_number'] === $last + 1) {
                    $run[] = $s;
                } else {
                    $run = [$s];
                }
                $last = (int) $s['seat_number'];
                if (count($run) === $count) {
                    return array_map(fn($x) => (int) $x['id'], $run);
                }
            }
        }
        return [];
    }
}
