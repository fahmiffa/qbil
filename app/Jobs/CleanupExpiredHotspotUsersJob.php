<?php

namespace App\Jobs;

use App\Models\HotspotUser;
use App\Models\Router;
use App\Services\MikrotikService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CleanupExpiredHotspotUsersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    // user yang tidak boleh dihapus oleh purge limit-uptime
    private array $except = ['admin', 'default-trial'];

    public function handle(): void
    {
        // =====================================================================
        // TIER 1: Voucher belum diaktivasi dan sudah lewat valid_until
        // =====================================================================
        $unactivatedExpired = HotspotUser::whereNotNull('valid_until')
            ->where('valid_until', '<=', now())
            ->whereNull('activated_at')
            ->get();

        foreach ($unactivatedExpired as $user) {
            try {
                $router = Router::where('user_id', $user->user_id)->first();
                if ($router && $router->is_active) {
                    $mikrotik = MikrotikService::getInstance($router);
                    $mikrotik->removeHotspotUser($user->username);
                }
                $user->delete();
                Log::info("[Cleanup][Tier1] Deleted unactivated voucher: {$user->username} (valid_until: {$user->valid_until})");
            } catch (\Exception $e) {
                Log::error("[Cleanup][Tier1] Failed ({$user->username}): " . $e->getMessage());
            }
        }

        // =====================================================================
        // TIER 2 + TIER 3 per router
        // =====================================================================
        $routers = Router::whereHas('user', function ($q) {
            $q->whereHas('features', function ($f) {
                $f->where('parameter', 'hotspot');
            });
        })->get();

        foreach ($routers as $router) {
            if (!$router->is_active) continue;

            try {
                $mikrotik = MikrotikService::getInstance($router);

                // Ambil data dari MikroTik sekali saja
                $mkUsers = collect($mikrotik->getHotspotUsers());

                // Nama user yang sudah dihapus pada run ini (hindari hapus dua kali)
                $removed = [];

                // -------------------------------------------------------------
                // TIER 2: Berdasarkan database (activated_at + masa_aktif paket)
                // -------------------------------------------------------------
                $dbUsers = HotspotUser::where('user_id', $router->user_id)
                    ->with('package')
                    ->get();

                foreach ($dbUsers as $dbUser) {
                    $mkUser = $mkUsers->firstWhere('name', $dbUser->username);
                    if (!$mkUser) continue;

                    $uptimeSec    = $this->parseMikrotikTime($mkUser['uptime'] ?? '0s');
                    $masaAktif    = $dbUser->package?->masa_aktif ?? '0s';
                    $masaAktifSec = $this->parseMikrotikTime($masaAktif);

                    // Activator: sudah login tapi activated_at belum tercatat
                    if ($uptimeSec > 0 && is_null($dbUser->activated_at) && $masaAktifSec > 0) {
                        $dbUser->update(['activated_at' => now()]);

                        $expTime    = now()->addSeconds($masaAktifSec);
                        $newComment = "masa_aktif:{$masaAktif}|exp:" . $expTime->format('Y/m/d-H:i:s');
                        $mikrotik->updateHotspotUserComment($dbUser->username, $newComment);

                        Log::info("[Cleanup][Activator] Activated user: {$dbUser->username} (Exp: " . $expTime->toDateTimeString() . ")");
                    }

                    // Cleanup: sudah aktif dan melewati masa berlaku
                    if (!is_null($dbUser->activated_at)) {
                        $expTime = $dbUser->activated_at->copy()->addSeconds($masaAktifSec);

                        if (now()->gte($expTime)) {
                            $mikrotik->removeHotspotUser($dbUser->username);
                            $dbUser->delete();
                            $removed[] = $dbUser->username;
                            Log::info("[Cleanup][Expired] Deleted user: {$dbUser->username}");
                        }
                    }
                }

                // -------------------------------------------------------------
                // TIER 3: Purge langsung dari data MikroTik (uptime >= limit-uptime)
                // Tidak memakai database sebagai sumber keputusan.
                // -------------------------------------------------------------
                foreach ($mkUsers as $mkUser) {
                    $name = $mkUser['name'] ?? null;

                    if (!$name || in_array($name, $this->except, true) || in_array($name, $removed, true)) {
                        continue;
                    }

                    $limitSec = $this->parseMikrotikTime($mkUser['limit-uptime'] ?? '0s');
                    $uptimeSec = $this->parseMikrotikTime($mkUser['uptime'] ?? '0s');

                    if ($limitSec <= 0 || $uptimeSec < $limitSec) {
                        continue;
                    }

                    $mikrotik->removeHotspotUser($name);

                    // Opsional: rapikan record DB agar tidak jadi yatim
                    HotspotUser::where('user_id', $router->user_id)
                        ->where('username', $name)
                        ->delete();

                    Log::info("[Cleanup][UptimeLimit] Router {$router->id}: deleted {$name} (uptime {$uptimeSec}s >= limit {$limitSec}s)");
                }
            } catch (\Exception $e) {
                Log::error("[Cleanup] Router {$router->id} error: " . $e->getMessage());
            }
        }
    }

    /**
     * Konversi durasi MikroTik ke detik.
     * Mendukung: "1w2d3h4m5s", "3d 06:16:37", "1d02:30:15", "06:16:37"
     */
    private function parseMikrotikTime(string $timeStr): int
    {
        $timeStr = trim($timeStr);
        if ($timeStr === '') return 0;

        $total = 0;

        // Bagian HH:MM:SS (jika ada)
        if (preg_match('/(\d+):(\d+):(\d+)\s*$/', $timeStr, $m)) {
            $total += ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (int) $m[3];
            $timeStr = trim(substr($timeStr, 0, -strlen($m[0])));
        }

        // Bagian w/d/h/m/s (jika ada)
        preg_match_all('/(\d+)([wdhms])/i', $timeStr, $matches, PREG_SET_ORDER);
        $map = ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];

        foreach ($matches as $x) {
            $total += (int) $x[1] * $map[strtolower($x[2])];
        }

        return $total;
    }
}