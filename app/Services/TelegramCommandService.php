<?php

namespace App\Services;

/**
 * Rule-based replies for the SIMAWAR Telegram bot. No AI and read-only: each
 * command reads the same services as the dashboards. Replies stay Indonesian,
 * like every other SIMAWAR notification, and every value is HTML-escaped.
 */
class TelegramCommandService
{
    private const TOP_ANOMALIES = 5;

    public function __construct(
        private readonly OperationalDigestService $digest,
        private readonly PatternAnomalyService $patterns,
        private readonly SiteProfileService $profiles,
    ) {
    }

    /** The reply for one message, or null when the text is not a command. */
    public function reply(string $text): ?string
    {
        // "/site@nama_bot ABC001" is how Telegram sends commands in groups.
        if (preg_match('/^\/([A-Za-z0-9_]+)(?:@\w+)?(?:\s+(.*))?$/su', trim($text), $matches) !== 1) {
            return null;
        }

        return match (strtolower($matches[1])) {
            'ringkasan' => $this->summary(),
            'anomali' => $this->anomalies(),
            'site' => $this->site(trim($matches[2] ?? '')),
            'kesehatan' => $this->health(),
            default => $this->help(),
        };
    }

    private function help(): string
    {
        return implode("\n", [
            '<b>Perintah SIMAWAR</b>',
            '/ringkasan - ringkasan alert saat ini',
            '/anomali - Anomali Pola tagihan listrik teratas',
            '/site &lt;Site ID&gt; - data singkat satu site',
            '/kesehatan - data terlambat dan temuan kualitas data',
            '/help - daftar perintah',
        ]);
    }

    /** The Data Health lines of the digest, also when everything is fine. */
    private function health(): string
    {
        $lines = $this->digest->dataHealthLines();

        return implode("\n", [
            '<b>Data Health</b>',
            ...($lines === [] ? ['Semua data terbaru dan tidak ada temuan kualitas data.'] : $lines),
            '',
            'Contoh baris dan unduhan Excel: menu avatar &gt; Data Health di SIMAWAR.',
        ]);
    }

    private function summary(): string
    {
        return $this->digest->telegramMessage('Ringkasan saat ini')
            ?? 'Tidak ada kondisi yang perlu diperhatikan saat ini.';
    }

    private function anomalies(): string
    {
        $lines = ['<b>Anomali Pola</b>'];
        foreach (['pln' => 'Centralized', 'inbuilding' => 'Inbuilding'] as $source => $label) {
            $rows = $this->patterns->detect($source)['rows'];
            $lines[] = '';
            $lines[] = '<b>'.$label.'</b>: '.$this->number(count($rows)).' temuan';
            foreach (array_slice($rows, 0, self::TOP_ANOMALIES) as $row) {
                $lines[] = '• '.e($row['site_id']).' ('.e($row['period']).'): '.$this->rupiah($row['current'])
                    .', naik '.number_format($row['increase_percent'], 1, ',', '.').'% dari median';
            }
        }

        return implode("\n", $lines);
    }

    private function site(string $siteId): string
    {
        if ($siteId === '') {
            return 'Tulis Site ID setelah perintah, contoh: /site ABC001';
        }

        $profile = $this->profiles->profile($siteId);
        if ($profile === null) {
            return 'Tidak ada data untuk Site ID '.e(mb_substr(SiteProfileService::normalize($siteId), 0, 50)).'.';
        }

        $identity = $profile['identity'];
        $lines = ['<b>'.e($profile['site_id']).'</b>'.($profile['site_name'] ? ' - '.e($profile['site_name']) : '')];
        foreach (['site_class' => 'Kelas', 'city' => 'Kota', 'nop' => 'NOP'] as $key => $label) {
            if (filled($identity[$key] ?? null)) {
                $lines[] = $label.': '.e($identity[$key]);
            }
        }

        if ($pnl = $profile['pnl'][0] ?? null) {
            $lines[] = '';
            $lines[] = '<b>Profit &amp; Loss '.e($pnl['period']).'</b>';
            $lines[] = 'Revenue: '.$this->rupiah($pnl['revenue']);
            $lines[] = 'Cost: '.$this->rupiah($pnl['cost']);
            $lines[] = ($pnl['profit_loss'] < 0 ? 'Loss: ' : 'Profit: ').$this->rupiah(abs($pnl['profit_loss']));
        }

        foreach (['sewa_lahan' => 'Sewa Lahan', 'combat' => 'Combat'] as $key => $label) {
            // Leases are sorted by end date, so the last one is the current term.
            $leases = $profile[$key];
            if ($lease = end($leases)) {
                $lines[] = '';
                $lines[] = '<b>'.$label.'</b>: '.e($lease['lease_status']).' (berakhir '.e($lease['end_date'] ?? '-').')';
            }
        }

        return implode("\n", $lines);
    }

    private function number(int $value): string
    {
        return number_format($value, 0, ',', '.');
    }

    private function rupiah(float $value): string
    {
        return 'Rp '.number_format($value, 0, ',', '.');
    }
}
