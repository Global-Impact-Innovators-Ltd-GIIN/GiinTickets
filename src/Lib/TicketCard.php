<?php
// GIIN Ticketing System - ticket card.
// One clean ordered layout for the sample ticket and the real ticket:
// short labels only, no paragraphs, no long wording.
// Header: the organising workspace with its official seal.
// Fixture: designed, the county flag badge beside each team name.
// Fields: event, teams, date, time, venue, gate, section, row, seat,
// price, QR code, ticket ID, buyer name. No em dashes or en dashes.

namespace GTS\Lib;

class TicketCard
{
    /** Render a ticket card. $t is a ticket row with gate_number and section_name. */
    public static function render(array $t, array $game, array $venue, bool $sample = false, ?array $workspace = null): string
    {
        $qr = $sample ? '' : Qr::dataUri(Tickets::qrPayload($t));
        $rows = [
            ['Event', ($game['league_name'] ?? 'Match') . ' - ' . $game['stage']],
            ['Date', date('l, j F Y', strtotime($game['starts_at']))],
            ['Time', date('g:i A', strtotime($game['starts_at']))],
            ['Venue', $venue['name']],
            ['Gate', 'Gate ' . (int) $t['gate_number']],
            ['Section', $t['section_name']],
            ['Row', $t['row_label']],
            ['Seat', (string) (int) $t['seat_number']],
            ['Price', Helpers::money((float) $t['price'])],
            ['Ticket ID', $t['ticket_code']],
            ['Buyer', $t['holder_name']],
        ];
        $grid = '';
        foreach ($rows as [$label, $value]) {
            $grid .= '<div class="tk-row"><span class="tk-label">' . Helpers::esc($label) . '</span><span class="tk-value">' . Helpers::esc($value) . '</span></div>';
        }
        $sampleBadge = $sample ? '<span class="pill pill-red">SAMPLE</span>' : '';
        // Gold OFFICIAL seal, generated fresh for each ticket: OFFICIAL with
        // the ticket's own seal code under it, taken from its signed token.
        // A seal copied onto another ticket does not match that ticket.
        // The literal OFFICIAL TICKET marking sits under the header on a
        // real ticket, so the issued ticket is unmistakable in My Tickets.
        $officialSeal = $sample ? '' : '<span class="official-seal"><span>OFFICIAL</span><span class="seal-code">' . Helpers::esc(Tickets::sealCode($t)) . '</span></span>';
        $officialMark = $sample ? '' : '<p class="official-mark"><span class="pill pill-gold">OFFICIAL TICKET</span></p>';
        $qrBlock = $sample
            ? '<div class="ticket-qr"><div class="qr-sample">QR CODE</div></div>'
            : '<div class="ticket-qr"><img src="' . $qr . '" width="190" height="190" alt="Ticket QR code"></div>';
        $header = '';
        if ($workspace !== null) {
            $seal = !empty($workspace['logo_path'])
                ? '<img class="ticket-seal" src="' . Helpers::esc($workspace['logo_path']) . '" alt="Official seal">'
                : '';
            $header = '<div class="ticket-header">' . $seal
                . '<div class="ticket-org"><strong>' . Helpers::esc($workspace['name']) . '</strong></div>'
                . '<span class="ticket-brand">GIIN Tickets</span>' . $sampleBadge . $officialSeal . '</div>';
        } else {
            $header = '<div class="ticket-header"><div class="ticket-org"><strong>GIIN Tickets</strong></div>' . $sampleBadge . $officialSeal . '</div>';
        }
        return '<article class="ticket">'
            . $header
            . $officialMark
            . '<div class="ticket-fixture">'
            . '<span class="fixture-team">' . Layout::flagBadge($game['home_flag'] ?? '') . ' ' . Helpers::esc($game['home_team']) . '</span>'
            . '<span class="fixture-vs">VS</span>'
            . '<span class="fixture-team">' . Helpers::esc($game['away_team']) . ' ' . Layout::flagBadge($game['away_flag'] ?? '') . '</span>'
            . '</div>'
            . '<div class="ticket-grid">' . $grid . '</div>'
            . $qrBlock
            . '<p class="ticket-note">One scan only.</p>'
            . '</article>';
    }

    /** Sample ticket shown in My Tickets before buying, marked SAMPLE. */
    public static function sample(array $game, array $venue, ?array $workspace = null): string
    {
        $t = [
            'ticket_code' => 'GTS-SAMPLE-01',
            'gate_number' => 9,
            'section_name' => 'Around the Field',
            'row_label' => 'A',
            'seat_number' => 1,
            'price' => 500.00,
            'holder_name' => 'Your name',
        ];
        return self::render($t, $game, $venue, true, $workspace);
    }
}
