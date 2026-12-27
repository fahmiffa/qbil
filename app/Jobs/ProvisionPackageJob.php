<?php

namespace App\Jobs;

use App\Models\Package;
use App\Models\Router;
use App\Services\MikrotikService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProvisionPackageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $backoff = 60;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Package $package,
        public string $action = 'create',
        public ?string $oldProfileName = null,
        public ?array $extraData = []
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if ($this->package->tipe === 'STATIC') {
            return;
        }

        // Check if user has mikrotik feature
        $user = \App\Models\User::find($this->package->user_id);
        if ($user && !$user->hasFeature('mikrotik')) {
            return;
        }

        try {
            // Prioritas: router yang diasosiasikan ke paket ini
            // Fallback: router pertama milik user (backward compatible)
            $router = $this->package->router
                ?? Router::where('user_id', $this->package->user_id)->oldest()->first();

            if (!$router) return;

            if (!$router->is_active) {
                Log::info("ProvisionPackageJob: Router '{$router->name}' is disabled. Skipping provisioning.");
                return;
            }

            $mikrotik = MikrotikService::getInstance($router);
            $rateLimit = $this->package->speed_upload . '/' . $this->package->speed_download;

            if ($this->action === 'delete') {
                $this->deleteProfile($mikrotik);
            } elseif ($this->action === 'sync_quota') {
                $this->syncHotspotQuota($mikrotik);
            } else {
                $this->upsertProfile($mikrotik, $rateLimit);
            }
        } catch (\Exception $e) {
            Log::error("Package Provisioning Error ({$this->package->id}): " . $e->getMessage());
        }
    }

    private function upsertProfile(MikrotikService $mikrotik, string $rateLimit): void
    {
        $tipe = strtoupper($this->package->tipe);

        if ($tipe === 'HOTSPOT') {
            $profiles = $mikrotik->getHotspotProfiles();
            $existing = collect($profiles)->firstWhere('name', $this->oldProfileName ?: $this->package->mikrotik_profile);

            $sharedUsers = $this->extraData['shared_users'] ?? '1';
            $addressPool = $this->extraData['address_pool'] ?? 'none';
            $sessionTimeout = $this->extraData['session_timeout'] ?? '8h';

            $onLogin = $this->package->mergeHotspotOnLogin($existing['on-login'] ?? '');

            if ($existing) {
                $mikrotik->updateHotspotProfileFull($existing['.id'], $this->package->mikrotik_profile, $rateLimit, $sharedUsers, $addressPool, $sessionTimeout, $onLogin);
            } else {
                $mikrotik->addHotspotProfileFull($this->package->mikrotik_profile, $rateLimit, $sharedUsers, $addressPool, $sessionTimeout, $onLogin);
            }

            // Sinkronkan kuota ke semua user yang sudah memakai profile ini
            $mikrotik->syncHotspotProfileUsersQuota(
                $this->package->mikrotik_profile,
                $this->package->getQuotaUploadBytes(),
                $this->package->getQuotaDownloadBytes()
            );
        } else {
            // PPPOE / PPP
            $profiles = $mikrotik->getPppProfiles();
            $existing = collect($profiles)->firstWhere('name', $this->oldProfileName ?: $this->package->mikrotik_profile);

            $localAddress = $this->extraData['local_address'] ?? null;
            $remoteAddress = $this->extraData['remote_address'] ?? null;

            if ($existing) {
                $mikrotik->updatePppProfileFull($existing['.id'], $this->package->mikrotik_profile, $rateLimit, $localAddress, $remoteAddress);
            } else {
                $mikrotik->addPppProfile($this->package->mikrotik_profile, $rateLimit, $localAddress, $remoteAddress);
            }
        }
    }

    private function syncHotspotQuota(MikrotikService $mikrotik): void
    {
        if (strtoupper($this->package->tipe) !== 'HOTSPOT') {
            return;
        }

        $profiles = $mikrotik->getHotspotProfiles();
        $existing = collect($profiles)->firstWhere('name', $this->package->mikrotik_profile);

        if (!$existing) {
            return;
        }

        $onLogin = $this->package->mergeHotspotOnLogin($existing['on-login'] ?? '');
        $mikrotik->updateHotspotProfileOnLogin($existing['.id'], $onLogin);

        $mikrotik->syncHotspotProfileUsersQuota(
            $this->package->mikrotik_profile,
            $this->package->getQuotaUploadBytes(),
            $this->package->getQuotaDownloadBytes()
        );
    }

    private function deleteProfile(MikrotikService $mikrotik): void
    {
        $tipe = strtoupper($this->package->tipe);
        if ($tipe === 'HOTSPOT') {
            $profiles = $mikrotik->getHotspotProfiles();
            $existing = collect($profiles)->firstWhere('name', $this->package->mikrotik_profile);
            if ($existing) {
                $mikrotik->removeHotspotProfile($existing['.id']);
            }
        } else {
            $profiles = $mikrotik->getPppProfiles();
            $existing = collect($profiles)->firstWhere('name', $this->package->mikrotik_profile);
            if ($existing) {
                $mikrotik->removePppProfileById($existing['.id']);
            }
        }
    }
}
