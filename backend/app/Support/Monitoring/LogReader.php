<?php

namespace App\Support\Monitoring;

use Illuminate\Support\Carbon;

/**
 * storage/logs की सबसे नई laravel*.log file का आख़िरी हिस्सा पढ़कर entries बनाओ (सिर्फ़ पढ़ना)।
 * पूरी file नहीं — बड़ी files पर भी तेज़; इसलिए गिनती "पढ़े गए हिस्से" की होती है (window दिखाते हैं)।
 */
class LogReader
{
    public const ERROR_LEVELS = ['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR'];

    public const LEVELS = ['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR', 'WARNING', 'NOTICE', 'INFO', 'DEBUG'];

    public function __construct(private readonly int $maxBytes = 2_000_000) {}

    /** @return array{path: string, size: int, modified_at: string}|null */
    public function file(): ?array
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        if ($files === []) {
            return null;
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return ['path' => $files[0], 'size' => (int) filesize($files[0]), 'modified_at' => Carbon::createFromTimestamp(filemtime($files[0]))->toIso8601String()];
    }

    /**
     * नई से पुरानी entries।
     *
     * @return array{entries: list<array<string, mixed>>, scanned_bytes: int, truncated: bool, file: array<string, mixed>|null}
     */
    public function entries(?string $minLevel = null, ?string $search = null, int $limit = 100): array
    {
        $file = $this->file();
        if (! $file) {
            return ['entries' => [], 'scanned_bytes' => 0, 'truncated' => false, 'file' => null];
        }

        $offset = max(0, $file['size'] - $this->maxBytes);
        $handle = fopen($file['path'], 'rb');
        fseek($handle, $offset);
        $chunk = (string) stream_get_contents($handle);
        fclose($handle);
        if ($offset > 0) {
            // अधूरी पहली line छोड़ो
            $chunk = substr($chunk, (int) strpos($chunk, "\n") + 1);
        }

        $allowed = $minLevel ? array_slice(self::LEVELS, 0, array_search(strtoupper($minLevel), self::LEVELS, true) + 1) : self::LEVELS;
        $entries = [];
        $current = null;
        foreach (preg_split('/\r?\n/', $chunk) as $line) {
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T][0-9:.+\-]+)\] ([\w\-]+)\.([A-Z]+): (.*)$/', $line, $m)) {
                if ($current) {
                    $entries[] = $current;
                }
                $current = ['time' => $m[1], 'environment' => $m[2], 'level' => $m[3], 'message' => $m[4], 'trace' => []];
            } elseif ($current && $line !== '' && count($current['trace']) < 40) {
                $current['trace'][] = $line;
            }
        }
        if ($current) {
            $entries[] = $current;
        }

        $out = [];
        foreach (array_reverse($entries) as $e) {
            if (! in_array($e['level'], $allowed, true)) {
                continue;
            }
            if ($search && stripos($e['message'], $search) === false) {
                continue;
            }
            $out[] = [
                'time' => $this->time($e['time']),
                'level' => strtolower($e['level']),
                'environment' => $e['environment'],
                'message' => SecretMasker::mask(mb_strimwidth($e['message'], 0, 2000, '…')),
                'trace' => SecretMasker::mask(implode("\n", array_slice($e['trace'], 0, 15))),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return ['entries' => $out, 'scanned_bytes' => strlen($chunk), 'truncated' => $offset > 0, 'file' => $file];
    }

    /** पिछले X घंटों में error-level entries (पढ़े गए हिस्से में) */
    public function errorCount(int $hours = 24): int
    {
        $since = now()->subHours($hours);

        return collect($this->entries('error', null, 5000)['entries'])
            ->filter(fn ($e) => $e['time'] !== null && Carbon::parse($e['time'])->gte($since))
            ->count();
    }

    private function time(string $raw): ?string
    {
        try {
            // Laravel log का समय app timezone में लिखा होता है
            return Carbon::parse($raw, config('app.timezone'))->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
