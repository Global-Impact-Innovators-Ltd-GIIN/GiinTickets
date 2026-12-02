<?php
// GIIN Ticketing System - public ticket view by signed code (?code=).
// Accepts a ticket code (GTS-...) or a full signed QR payload (GTS1:...).
// The rotating gate code is shown BELOW the ticket card, never inside it,
// and refreshes by polling the index.php rotating endpoint every 30 seconds.
// No em dashes or en dashes in this file.

require __DIR__ . '/../src/bootstrap.php';

use GTS\Lib\Database;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;
use GTS\Lib\TicketCard;
use GTS\Lib\Tickets;
use GTS\Pages\Buyer;

$workspace = Database::fetch(
    "SELECT * FROM workspaces WHERE slug = 'ministry-youth-sports' LIMIT 1"
);
$code = trim(Helpers::get('code', ''));
$ticket = null;
if ($code !== '') {
    if (strpos($code, 'GTS1:') === 0) {
        $ticket = Tickets::verifyPayload($code);
    } else {
        $row = Database::fetch("SELECT * FROM tickets WHERE ticket_code = ? LIMIT 1", [$code]);
        if ($row !== null && Tickets::signatureMatches($row)) {
            $ticket = $row;
        }
    }
}

if ($ticket === null) {
    $body = '<h1>Ticket not found</h1>'
        . '<p class="muted">This code is not a real GIIN ticket. Check the link and try again.</p>'
        . '<p><a class="btn" href="index.php?page=hub" data-tip="Back to home">Back to home</a></p>';
    echo Layout::page('Ticket not found', $workspace, $body, 'index.php?page=hub', 'Back');
    exit;
}

$full = Database::fetch(
    "SELECT t.*, g.gate_number, s.name AS section_name FROM tickets t"
    . " JOIN gates g ON g.id = t.gate_id JOIN sections s ON s.id = t.section_id WHERE t.id = ? LIMIT 1",
    [(int) $ticket['id']]
);
$order = Database::fetch("SELECT * FROM orders WHERE id = ? LIMIT 1", [(int) $ticket['order_id']]);
$game = Database::fetch(
    "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.id = ? LIMIT 1",
    [(int) $order['game_id']]
);
$venue = Database::fetch("SELECT * FROM venues WHERE id = ? LIMIT 1", [(int) $game['venue_id']]);
$gameWorkspace = Database::fetch(
    "SELECT * FROM workspaces WHERE id = ? LIMIT 1",
    [(int) ($game['workspace_id'] ?? 0)]
);
if ($gameWorkspace === null) {
    $gameWorkspace = $workspace;
}

// PDF download: ticket.php?code=<ticket_code>&format=pdf sends the official
// ticket PDF (Ministry header with seal, fixture with county flags, signed
// single-use QR code) for a valid or used ticket, so the buyer can show it
// at the gate with no data.
if (Helpers::get('format', '') === 'pdf') {
    if ($ticket['status'] !== 'valid' && $ticket['status'] !== 'used') {
        Helpers::flash('error', 'This ticket is not valid for entry.');
        Helpers::redirect('index.php?page=mytickets');
    }
    \GTS\Lib\TicketPdf::send($full, $game, $venue, $gameWorkspace);
}

$statusPill = $ticket['status'] === 'valid'
    ? '<span class="pill pill-green">Valid</span>'
    : '<span class="pill pill-red">' . Helpers::esc(match ($ticket['status']) {
        'used' => 'Used',
        'refunded' => 'Refund approved',
        'refunded_paid' => 'Refund paid',
        'reserved' => 'Reserved',
        default => ucfirst($ticket['status']),
    }) . '</span>';
$refundNote = '';
if ($ticket['status'] === 'refunded') {
    $refundNote = '<p class="muted">Your refund was approved. The money is on its way to you. Your seat stays held until the money reaches you.</p>';
} elseif ($ticket['status'] === 'refunded_paid') {
    $refundNote = '<p class="muted">Your refund was paid. The money has been sent to you. This ticket is closed and the seat is free again.</p>';
} elseif ($ticket['status'] === 'valid') {
    $latestRefund = Database::fetch("SELECT * FROM refunds WHERE ticket_id = ? ORDER BY id DESC LIMIT 1", [(int) $ticket['id']]);
    if ($latestRefund !== null && $latestRefund['status'] === 'requested') {
        $refundNote = '<p class="muted">Refund requested. The workspace admin is looking at it and will contact you on your phone number or email.</p>';
    } elseif ($latestRefund !== null && $latestRefund['status'] === 'rejected') {
        $refundNote = '<p class="muted">Your refund request was not approved. Your ticket is still valid and you can still use it.</p>';
    }
}
$body = '<h1>Your ticket</h1><p>' . $statusPill . '</p>'
    . TicketCard::render($full, $game, $venue, false, $gameWorkspace)
    . $refundNote;
if ($ticket['status'] === 'valid') {
    $body .= Buyer::rotatingBlock($full);
    $body .= Buyer::rotatingScript();
    $body .= '<p><a class="btn" href="ticket.php?code=' . Helpers::esc($ticket['ticket_code']) . '&amp;format=pdf" data-tip="Download this ticket as a PDF">Download PDF</a></p>';
} elseif ($ticket['status'] === 'used') {
    $body .= '<p><a class="btn" href="ticket.php?code=' . Helpers::esc($ticket['ticket_code']) . '&amp;format=pdf" data-tip="Download this ticket as a PDF">Download PDF</a></p>';
    $body .= '<p class="muted">This ticket was already used at the gate.</p>';
} else {
    $body .= '<p class="muted">This ticket is not valid for entry.</p>';
}
$body .= '<p><a class="btn btn-ghost" href="index.php?page=mytickets" data-tip="See all your tickets">My Tickets</a></p>'
    . '<p class="muted">Gate staff can validate tickets offline with the printed manifest.</p>';

echo Layout::page('Your ticket', $gameWorkspace, $body, 'index.php?page=hub', 'Back');
