<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Package extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'price', 'speed_download', 'speed_upload', 'mikrotik_profile',
        'user_id', 'router_id', 'tipe', 'limit_time', 'masa_aktif', 'valid_duration', 'address_pool',
        'burst_upload', 'burst_download', 'burst_threshold', 'limit_at', 'burst_duration', 'priority',
        'quota_upload', 'quota_download',
    ];

    protected $casts = [
        'price' => 'integer',
    ];

    public const HOTSPOT_QUOTA_SCRIPT_START = '# qbill-quota-start';
    public const HOTSPOT_QUOTA_SCRIPT_END = '# qbill-quota-end';

    /**
     * Konversi kuota (contoh: "5G", "500M", "1024K") ke bytes.
     * Mengembalikan null jika kosong/tidak valid (berarti unlimited).
     */
    public static function parseQuotaToBytes($quota): ?int
    {
        if ($quota === null) return null;

        $quota = trim((string) $quota);
        if ($quota === '') return null;

        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([KMGT]?)B?$/i', $quota, $m)) {
            return null;
        }

        $value = (float) $m[1];
        if ($value <= 0) return null;

        $unit = strtoupper($m[2] ?? '');
        $multiplier = match ($unit) {
            'K' => 1024,
            'M' => 1048576,
            'G' => 1073741824,
            'T' => 1099511627776,
            default => 1,
        };

        return (int) round($value * $multiplier);
    }

    public function getQuotaUploadBytes(): ?int
    {
        return self::parseQuotaToBytes($this->quota_upload);
    }

    public function getQuotaDownloadBytes(): ?int
    {
        return self::parseQuotaToBytes($this->quota_download);
    }

    /**
     * Format bytes kuota menjadi teks ringkas, contoh: 10G, 500M.
     */
    public static function formatQuotaBytes(?int $bytes, int $decimals = 2): string
    {
        if ($bytes === null || $bytes <= 0) {
            return '-';
        }

        foreach (['T' => 1099511627776, 'G' => 1073741824, 'M' => 1048576, 'K' => 1024] as $unit => $multiplier) {
            if ($bytes >= $multiplier) {
                $value = $bytes / $multiplier;
                $formatted = rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
                return $formatted . $unit;
            }
        }

        return $bytes . 'B';
    }

    public static function formatQuotaForDisplay($quota): string
    {
        return self::formatQuotaBytes(self::parseQuotaToBytes($quota));
    }

    /**
     * Script on-login MikroTik untuk menerapkan kuota per user pada profile ini.
     * limit-bytes-in = upload, limit-bytes-out = download.
     */
    public function getHotspotQuotaScript(): ?string
    {
        $uploadBytes = $this->getQuotaUploadBytes();
        $downloadBytes = $this->getQuotaDownloadBytes();

        if ($uploadBytes === null && $downloadBytes === null) {
            return null;
        }

        $limitIn = $uploadBytes ?? 0;
        $limitOut = $downloadBytes ?? 0;

        return self::HOTSPOT_QUOTA_SCRIPT_START . "\n"
            . ':local qbillHotspotUser [/ip hotspot user find name=$user]' . "\n"
            . ':if ([:len $qbillHotspotUser] > 0) do={' . "\n"
            . "    /ip hotspot user set \$qbillHotspotUser limit-bytes-in={$limitIn} limit-bytes-out={$limitOut}\n"
            . '}' . "\n"
            . self::HOTSPOT_QUOTA_SCRIPT_END;
    }

    /**
     * Gabungkan script kuota ke on-login profile yang sudah ada tanpa menghapus script lain.
     */
    public function mergeHotspotOnLogin(?string $existingOnLogin): string
    {
        $existing = (string) ($existingOnLogin ?? '');
        $pattern = '/\s*' . preg_quote(self::HOTSPOT_QUOTA_SCRIPT_START, '/')
            . '.*?' . preg_quote(self::HOTSPOT_QUOTA_SCRIPT_END, '/') . '\s*/s';

        $base = trim((string) preg_replace($pattern, "\n", $existing));
        $quotaScript = $this->getHotspotQuotaScript();

        if ($quotaScript === null) {
            return $base;
        }

        return $base === '' ? $quotaScript : $base . "\n" . $quotaScript;
    }

    /**
     * Ambil nilai limit-bytes-in/out (bytes) dari script on-login, jika ada.
     *
     * @return array{upload: ?int, download: ?int}
     */
    public static function extractQuotaBytesFromOnLogin(?string $onLogin): array
    {
        $upload = null;
        $download = null;

        if ($onLogin) {
            if (preg_match('/limit-bytes-in=(\d+)/', $onLogin, $m) && (int) $m[1] > 0) {
                $upload = (int) $m[1];
            }
            if (preg_match('/limit-bytes-out=(\d+)/', $onLogin, $m) && (int) $m[1] > 0) {
                $download = (int) $m[1];
            }
        }

        return ['upload' => $upload, 'download' => $download];
    }

    /**
     * Konversi string durasi MikroTik (contoh: "1d", "12h", "30d") ke detik.
     */
    public function getMasaAktifSeconds(): int
    {
        return self::parseDurationToSeconds($this->masa_aktif ?? '');
    }

    public function getValidDurationSeconds(): int
    {
        return self::parseDurationToSeconds($this->valid_duration ?? '');
    }

    public static function parseDurationToSeconds(string $duration): int
    {
        if (empty($duration)) return 0;
        $total = 0;
        preg_match_all('/([\d.]+)([wdhms])/i', $duration, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $v = (float) $m[1];
            switch (strtolower($m[2])) {
                case 'w': $total += (int)($v * 604800); break;
                case 'd': $total += (int)($v * 86400);  break;
                case 'h': $total += (int)($v * 3600);   break;
                case 'm': $total += (int)($v * 60);     break;
                case 's': $total += (int)$v;            break;
            }
        }
        return $total;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function router()
    {
        return $this->belongsTo(Router::class);
    }

    public function customers()
    {
        return $this->hasMany(Customer::class);
    }

    /**
     * Generate MikroTik rate-limit string.
     * Format: max-limit [burst-limit [burst-threshold [burst-time [priority [limit-at]]]]]
     */
    public function getMikrotikRateLimit(): string
    {
        $maxLimit = ($this->speed_upload ?: '0') . '/' . ($this->speed_download ?: '0');
        
        if (empty($this->burst_upload) && empty($this->burst_download)) {
            return $maxLimit;
        }

        $burstLimit = ($this->burst_upload ?: $this->speed_upload) . '/' . ($this->burst_download ?: $this->speed_download);
        
        // Threshold
        $thresholdUpload = '0';
        $thresholdDownload = '0';
        if ($this->burst_threshold) {
            $thresholdUpload = $this->calculatePercentage($this->speed_upload, $this->burst_threshold);
            $thresholdDownload = $this->calculatePercentage($this->speed_download, $this->burst_threshold);
        }
        $burstThreshold = $thresholdUpload . '/' . $thresholdDownload;

        $burstTime = ($this->burst_duration ?: '1') . '/' . ($this->burst_duration ?: '1');
        $priority = $this->priority ?: '8';

        // Limit At
        $limitAtUpload = '0';
        $limitAtDownload = '0';
        if ($this->limit_at) {
            $limitAtUpload = $this->calculatePercentage($this->speed_upload, $this->limit_at);
            $limitAtDownload = $this->calculatePercentage($this->speed_download, $this->limit_at);
        }
        $limitAt = $limitAtUpload . '/' . $limitAtDownload;

        return "{$maxLimit} {$burstLimit} {$burstThreshold} {$burstTime} {$priority} {$limitAt}";
    }

    private function calculatePercentage($value, $percentage): string
    {
        if (!$value) return '0';
        if (preg_match('/^(\d+)(K|M)$/i', $value, $matches)) {
            $val = (int)$matches[1];
            $unit = strtoupper($matches[2]);
            
            // Convert everything to K for precision
            $valK = ($unit === 'M') ? $val * 1024 : $val;
            $resK = floor($valK * ($percentage / 100));
            
            return $resK . 'k';
        }
        return '0';
    }
}
