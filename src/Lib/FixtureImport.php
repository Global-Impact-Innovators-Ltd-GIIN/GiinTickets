<?php
// GIIN Ticketing System - fixture import.
// Reads PDF, Word (.docx), Excel (.xlsx), CSV and text. No AI: the parser
// reads the file, the organiser reviews what was read, then Generate builds
// the game cards sorted by date and time. Old .doc files get an honest
// message to save as .docx first. No em dashes or en dashes in this file.

namespace GTS\Lib;

class FixtureImport
{
    public static function allowedExtensions(): array
    {
        return ['pdf', 'docx', 'doc', 'xlsx', 'xls', 'csv', 'txt'];
    }

    public static function detectType(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }

    /** Extract plain text from an uploaded fixture file. */
    public static function extractText(string $path, string $type): string
    {
        return match ($type) {
            'csv', 'txt' => (string) file_get_contents($path),
            'docx' => self::extractDocx($path),
            'xlsx', 'xls' => self::extractXlsx($path),
            'pdf' => self::extractPdf($path),
            'doc' => throw new \RuntimeException('This is an old Word .doc file. Save it as .docx in Word and upload it again.'),
            default => throw new \RuntimeException('File type .' . $type . ' is not supported. Use PDF, Word, Excel, CSV or text.'),
        };
    }

    private static function extractDocx(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Could not open the Word file.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false) {
            throw new \RuntimeException('This Word file has no readable text.');
        }
        $xml = str_replace(['</w:p>', '</w:tr>'], "\n", $xml);
        $xml = preg_replace('/<w:tab[^>]*>/', "\t", $xml);
        $text = strip_tags($xml);
        return html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    }

    private static function extractXlsx(string $path): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Could not open the Excel file.');
        }
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $xml = simplexml_load_string($sharedXml);
            foreach ($xml->si as $si) {
                $shared[] = (string) $si->t;
            }
        }
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheetXml === false) {
            // Fall back to the first sheet found.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_starts_with($name, 'xl/worksheets/sheet')) {
                    $sheetXml = $zip->getFromString($name);
                    break;
                }
            }
        }
        $zip->close();
        if ($sheetXml === false) {
            throw new \RuntimeException('This Excel file has no readable sheet.');
        }
        $lines = [];
        $xml = simplexml_load_string($sheetXml);
        foreach ($xml->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $type = (string) ($c['t'] ?? '');
                if ($type === 's') {
                    $cells[] = $shared[(int) $c->v] ?? '';
                } elseif ($type === 'inlineStr') {
                    $cells[] = (string) $c->is->t;
                } else {
                    $cells[] = (string) ($c->v ?? '');
                }
            }
            $lines[] = implode("\t", $cells);
        }
        return implode("\n", $lines);
    }

    /** Basic PDF text extraction: FlateDecode streams, Tj and TJ operators. */
    private static function extractPdf(string $path): string
    {
        $data = file_get_contents($path);
        if ($data === false) {
            throw new \RuntimeException('Could not read the PDF file.');
        }
        $text = '';
        if (preg_match_all('/stream\r?\n(.*?)endstream/s', $data, $matches)) {
            foreach ($matches[1] as $stream) {
                $stream = trim($stream);
                $decoded = @gzuncompress($stream);
                if ($decoded === false) {
                    $decoded = $stream;
                }
                $text .= self::pdfStreamText($decoded) . "\n";
            }
        }
        if (trim($text) === '') {
            $text = self::pdfStreamText($data);
        }
        return $text;
    }

    private static function pdfStreamText(string $data): string
    {
        $out = '';
        // Literal strings shown with Tj, and arrays shown with TJ.
        if (preg_match_all('/\((?:[^()\\\\]|\\\\.)*\)\s*Tj/', $data, $m)) {
            foreach ($m[0] as $item) {
                $s = substr($item, 0, strrpos($item, ')'));
                $s = substr($s, 1);
                $out .= stripcslashes($s);
            }
        }
        if (preg_match_all('/\[((?:[^\[\]]|\[[^\]]*\])*)\]\s*TJ/', $data, $m)) {
            foreach ($m[1] as $arr) {
                if (preg_match_all('/\((?:[^()\\\\]|\\\\.)*\)/', $arr, $parts)) {
                    foreach ($parts[0] as $p) {
                        $out .= stripcslashes(substr($p, 1, -1));
                    }
                }
            }
        }
        // BT ... ET blocks often separate lines; add a newline per block.
        return $out;
    }

    /**
     * Parse fixture text into games. Each game: home, away, date (Y-m-d),
     * time (H:i), venue, stage, sport (football, kickball or null when
     * the line names no sport), raw line. Lines without two teams and a
     * date are skipped and reported.
     */
    public static function parseFixture(string $text): array
    {
        $games = [];
        $skipped = [];
        $lines = preg_split('/\r\n|\r|\n/', $text);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $game = self::parseLine($line);
            if ($game === null) {
                $skipped[] = $line;
                continue;
            }
            $games[] = $game;
        }
        usort($games, fn($a, $b) => strcmp($a['date'] . ' ' . $a['time'], $b['date'] . ' ' . $b['time']));
        return ['games' => $games, 'skipped' => $skipped];
    }

    private static function parseLine(string $line): ?array
    {
        // A leading sport label ("Kickball: Bomi vs Bong" or
        // "Football - Montserrado vs Nimba") names the sport and is
        // stripped before the teams are read, so it never lands in a
        // team name. A sport named anywhere else in the line is also
        // picked up, and a line with no sport keeps sport null.
        $sport = self::findSport($line);
        $rawLine = $line;
        $line = preg_replace('/^\s*(kickball|football|soccer)\s*[:\-]\s*/i', '', $line) ?? $line;
        // Split on tabs, commas, pipes, dashes or "vs" separators.
        $parts = preg_split('/\t|\||,/', $line);
        $parts = array_values(array_filter(array_map('trim', $parts), fn($p) => $p !== ''));
        $joined = implode(' ', $parts);
        // Teams: "Home vs Away" or "Home v Away".
        if (!preg_match('/(.+?)\s+(?:vs\.?|v\.?)\s+(.+)/i', $joined, $m)) {
            return null;
        }
        $home = trim($m[1]);
        $rest = trim($m[2]);
        // The away name ends where a date, time or venue begins.
        $away = $rest;
        $after = '';
        if (preg_match('/^(.+?)\s+(\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{4}|\d{1,2}\s+\w+\s+\d{4}.*)$/i', $rest, $am)) {
            $away = trim($am[1]);
            $after = trim($am[2]);
        }
        $date = self::findDate($joined);
        if ($date === null) {
            return null;
        }
        $time = self::findTime($joined) ?? '16:00';
        $stage = self::findStage($joined);
        $venue = self::findVenue($joined);
        return [
            'home' => $home,
            'away' => $away,
            'date' => $date,
            'time' => $time,
            'venue' => $venue,
            'stage' => $stage,
            'sport' => $sport,
            'raw' => $rawLine,
        ];
    }

    /** Sport of a fixture line: football, kickball or null. Soccer
     * means football. The leading label wins over a word later in
     * the line, so "Kickball: ... football ..." is still kickball. */
    private static function findSport(string $text): ?string
    {
        if (preg_match('/^\s*(kickball|football|soccer)\s*[:\-]/i', $text, $m)) {
            return strtolower($m[1]) === 'kickball' ? 'kickball' : 'football';
        }
        $lower = strtolower($text);
        if (str_contains($lower, 'kickball')) {
            return 'kickball';
        }
        if (str_contains($lower, 'football') || str_contains($lower, 'soccer')) {
            return 'football';
        }
        return null;
    }

    private static function findDate(string $text): ?string
    {
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})/', $text, $m)) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        if (preg_match('/(\d{1,2})\/(\d{1,2})\/(\d{4})/', $text, $m)) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
        }
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        if (preg_match('/(\d{1,2})\s+([A-Za-z]+)\s+(\d{4})/', $text, $m)) {
            $mon = $months[strtolower(substr($m[2], 0, 3))] ?? null;
            if ($mon !== null) {
                return sprintf('%04d-%02d-%02d', (int) $m[3], $mon, (int) $m[1]);
            }
        }
        return null;
    }

    private static function findTime(string $text): ?string
    {
        if (preg_match('/(\d{1,2}):(\d{2})\s*([AP]M)?/i', $text, $m)) {
            $h = (int) $m[1];
            if (!empty($m[3])) {
                if (strtoupper($m[3]) === 'PM' && $h < 12) {
                    $h += 12;
                }
                if (strtoupper($m[3]) === 'AM' && $h === 12) {
                    $h = 0;
                }
            }
            return sprintf('%02d:%02d', $h, (int) $m[2]);
        }
        return null;
    }

    private static function findStage(string $text): string
    {
        $lower = strtolower($text);
        if (str_contains($lower, 'final') && !str_contains($lower, 'semi') && !str_contains($lower, 'quarter')) {
            return 'Final';
        }
        if (str_contains($lower, 'semi')) {
            return 'Semifinal';
        }
        if (str_contains($lower, 'quarter')) {
            return 'Quarterfinal';
        }
        if (str_contains($lower, 'friendly') || str_contains($lower, 'international')) {
            return 'Friendly';
        }
        return 'Group stage';
    }

    private static function findVenue(string $text): string
    {
        if (preg_match('/\b(SKD[^,|\t]*|Samuel Kanyon Doe[^,|\t]*)/i', $text, $m)) {
            return trim($m[1]);
        }
        return 'SKD Sports Complex';
    }

    /** Default section prices for generated games, by section name. */
    public static function defaultPrices(): array
    {
        return [
            'Around the Field' => 500.00,
            'Popular Stand' => 1000.00,
            'Main Grandstand' => 1500.00,
            'VIP Stand' => 2500.00,
        ];
    }

    /**
     * Generate draft games (hidden) from parsed games. Returns inserted ids.
     * Prices follow the stage: group 1.0, quarterfinal 1.5, semifinal 2.0,
     * final 3.0 times the default section price.
     */
    public static function generate(int $workspaceId, int $leagueId, int $venueId, array $games): array
    {
        $multiplier = ['Group stage' => 1.0, 'Quarterfinal' => 1.5, 'Semifinal' => 2.0, 'Final' => 3.0, 'Friendly' => 1.0];
        $sections = Database::fetchAll("SELECT * FROM sections WHERE venue_id = ? ORDER BY sort", [$venueId]);
        $prices = self::defaultPrices();
        $ids = [];
        Database::begin();
        try {
            foreach ($games as $g) {
                $startsAt = $g['date'] . ' ' . $g['time'] . ':00';
                Database::run(
                    "INSERT INTO games (league_id, workspace_id, venue_id, home_team, away_team, starts_at, stage, sport, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'hidden', ?)",
                    [$leagueId, $workspaceId, $venueId, $g['home'], $g['away'], $startsAt, $g['stage'], $g['sport'] ?? null, Database::now()]
                );
                $gameId = (int) Database::lastInsertId();
                $mult = $multiplier[$g['stage']] ?? 1.0;
                foreach ($sections as $s) {
                    $base = $prices[$s['name']] ?? 500.00;
                    Database::run(
                        "INSERT INTO game_sections (game_id, section_id, price, currency) VALUES (?, ?, ?, 'LD')",
                        [$gameId, (int) $s['id'], round($base * $mult, 2)]
                    );
                }
                $ids[] = $gameId;
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            throw $e;
        }
        return $ids;
    }
}
