<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\User;
use App\Services\MikrotikService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RollbackIsolir extends Command
{
    /**
     * Nama command console.
     *
     * @var string
     */
    protected $signature = 'billing:rollback-isolir
        {--file= : Path file log isolir (default: storage/logs/isolir.log)}
        {--date= : Tanggal log yang diproses, format YYYY-MM-DD (default: hari ini)}
        {--all-dates : Proses semua tanggal yang ada di file log}
        {--id-pelanggan=* : Batasi ke ID pelanggan tertentu (boleh diulang atau dipisah koma)}
        {--dry-run : Tampilkan rencana tanpa mengubah database maupun Mikrotik}
        {--skip-mikrotik : Hanya ubah status di database tanpa sinkronisasi Mikrotik}
        {--force : Langsung jalankan tanpa konfirmasi}';

    /**
     * Deskripsi command console.
     *
     * @var string
     */
    protected $description = 'Rollback pelanggan terisolir: ubah status kembali aktif dan sinkronkan ke Mikrotik API';

    public function handle(): int
    {
        $file = $this->option('file') ?: storage_path('logs/isolir.log');

        if (!is_file($file)) {
            $this->error("File log isolir tidak ditemukan: {$file}");
            $this->line('Gunakan --file=/path/ke/isolir.log atau salin log ke storage/logs/isolir.log');

            return self::FAILURE;
        }

        $date = $this->option('all-dates')
            ? null
            : ($this->option('date') ?: now()->toDateString());

        $entries = $this->parseLogFile($file, $date);

        $filterIds = collect($this->option('id-pelanggan'))
            ->flatMap(fn ($value) => explode(',', (string) $value))
            ->map(fn ($value) => trim($value))
            ->filter()
            ->values()
            ->all();

        if (!empty($filterIds)) {
            $entries = array_filter(
                $entries,
                fn ($entry) => in_array($entry['id_pelanggan'], $filterIds, true)
            );
        }

        $entries = array_values($entries);

        if (empty($entries)) {
            $this->error('Tidak ada entri PELANGGAN TERISOLIR yang cocok dengan filter.');

            return self::FAILURE;
        }

        [$targets, $missing] = $this->resolveCustomers($entries);

        $activeCount = $targets->filter(fn (Customer $c) => $c->status === 'active' && $c->isolated_at === null)->count();

        $this->info('=== ROLLBACK PELANGGAN TERISOLIR ===');
        $this->line("File log        : {$file}");
        $this->line('Filter tanggal  : ' . ($date ?? 'SEMUA'));
        if (!empty($filterIds)) {
            $this->line('Filter ID       : ' . implode(', ', $filterIds));
        }
        $this->line('Entri log       : ' . count($entries));
        $this->line('Cocok ke DB     : ' . $targets->count());
        $this->line('Sudah aktif     : ' . $activeCount);
        $this->line('Perlu rollback  : ' . ($targets->count() - $activeCount));
        $this->line('Tidak ditemukan : ' . count($missing));

        if (!empty($missing)) {
            $this->newLine();
            $this->warn('Entri log yang tidak ditemukan di database:');
            foreach ($missing as $entry) {
                $this->line("  - {$entry['id_pelanggan']} | {$entry['username']} | {$entry['name']}");
            }
        }

        if ($targets->isEmpty()) {
            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->table(
                ['ID Pelanggan', 'Nama', 'Username', 'Tipe', 'Status', 'Isolated At', 'Aksi'],
                $targets->map(fn (Customer $c) => [
                    $c->id_pelanggan,
                    $c->name,
                    $c->username,
                    $c->service_type,
                    $c->status,
                    $c->isolated_at?->format('Y-m-d H:i:s') ?? '-',
                    $c->status === 'active' && $c->isolated_at === null ? 'SKIP DB (tetap sync)' : 'ACTIVE + SYNC',
                ])->all()
            );
            $this->info('DRY RUN: tidak ada perubahan yang dilakukan.');

            return self::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm('Lanjutkan rollback ' . $targets->count() . ' pelanggan?', false)) {
            $this->warn('Dibatalkan.');

            return self::SUCCESS;
        }

        $skipMikrotik = (bool) $this->option('skip-mikrotik');
        $rollbackLogger = Log::build([
            'driver' => 'single',
            'path' => storage_path('logs/rollback-isolir.log'),
        ]);

        $userIds = $targets->pluck('user_id')->unique()->values();
        $users = User::with(['features', 'router'])->whereIn('id', $userIds)->get()->keyBy('id');
        $routersUsed = collect();

        $dbUpdated = 0;
        $syncOk = 0;
        $syncFailed = 0;
        $skippedSync = 0;
        $errors = 0;

        $bar = $this->output->createProgressBar($targets->count());
        $bar->start();

        foreach ($targets as $customer) {
            $bar->advance();

            $oldStatus = $customer->status;
            $oldIsolatedAt = $customer->isolated_at?->format('Y-m-d H:i:s');
            $syncLabel = 'SKIPPED';
            $mikrotikOk = true;

            if ($skipMikrotik) {
                $syncLabel = 'SKIPPED (--skip-mikrotik)';
                $skippedSync++;
            } else {
                $user = $users->get($customer->user_id);
                $router = $user?->router;

                if (!$user || !$user->hasFeature('mikrotik')) {
                    $syncLabel = 'SKIPPED (fitur mikrotik tidak aktif)';
                    $skippedSync++;
                } elseif (!$router) {
                    $syncLabel = 'SKIPPED (router tidak ditemukan)';
                    $skippedSync++;
                } else {
                    $routersUsed->put($router->id, $router);

                    try {
                        $mikrotik = MikrotikService::getInstance($router);
                        $syncLabel = $this->syncToMikrotik($mikrotik, $customer);
                        $syncOk++;
                    } catch (\Throwable $e) {
                        $mikrotikOk = false;
                        $syncFailed++;
                        $syncLabel = 'GAGAL: ' . $e->getMessage();
                        $rollbackLogger->error("ROLLBACK ISOLIR GAGAL MIKROTIK: {$customer->name} | ID: {$customer->id_pelanggan} | Username: {$customer->username} | Error: {$e->getMessage()}");
                    }
                }
            }

            try {
                if ($customer->status !== 'active' || $customer->isolated_at !== null) {
                    $customer->update([
                        'status' => 'active',
                        'isolated_at' => null,
                    ]);
                    $dbUpdated++;
                }
            } catch (\Throwable $e) {
                $errors++;
                $mikrotikOk = false;
                $rollbackLogger->error("ROLLBACK ISOLIR GAGAL DB: {$customer->name} | ID: {$customer->id_pelanggan} | Error: {$e->getMessage()}");
            }

            $rollbackLogger->info(
                "ROLLBACK ISOLIR: {$customer->name} | ID: {$customer->id_pelanggan} | Username: {$customer->username} "
                . "| Status: {$oldStatus} -> active | Isolated At: " . ($oldIsolatedAt ?? '-') . " -> - | Mikrotik: {$syncLabel}"
            );

            if (!$mikrotikOk) {
                $this->newLine();
                $this->warn("[GAGAL] {$customer->id_pelanggan} | {$customer->username} | {$syncLabel}");
            }
        }

        $bar->finish();
        $this->newLine(2);

        foreach ($routersUsed as $router) {
            Cache::forget("mk_ppp_secrets_{$router->id}");
            Cache::forget("mk_ppp_actives_{$router->id}");
        }

        $this->info('=== SELESAI ===');
        $this->line("Total diproses   : {$targets->count()}");
        $this->line("Database diubah  : {$dbUpdated}");
        $this->line("Mikrotik OK      : {$syncOk}");
        $this->line("Mikrotik gagal   : {$syncFailed}");
        $this->line("Sync dilewati    : {$skippedSync}");
        $this->line("Error DB         : {$errors}");
        $this->line('Log detail       : ' . storage_path('logs/rollback-isolir.log'));

        if (!empty($missing) || $syncFailed > 0 || $errors > 0) {
            $this->warn('Ada entri yang gagal/tidak ditemukan. Perbaiki penyebabnya lalu jalankan ulang command ini (aman diulang).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Parse baris "PELANGGAN TERISOLIR" dari file log.
     */
    private function parseLogFile(string $file, ?string $date): array
    {
        $entries = [];
        $lines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($file));

        $pattern = '/^\s*\[(?<date>\d{4}-\d{2}-\d{2})[^\]]*\]\s+\S+\.INFO:\s*'
            . 'PELANGGAN TERISOLIR:\s*(?<name>.*?)\s*\|\s*ID:\s*(?<id>[^|]+?)\s*'
            . '\|\s*Username:\s*(?<username>[^|]+?)\s*\|\s*User Admin:\s*(?<admin>.*?)\s*$/';

        foreach ($lines as $lineNo => $line) {
            if (!str_contains($line, 'PELANGGAN TERISOLIR')) {
                continue;
            }

            if (!preg_match($pattern, $line, $matches)) {
                $this->warn('Baris ' . ($lineNo + 1) . ' tidak dapat diparsing, dilewati: ' . trim($line));
                continue;
            }

            if ($date !== null && $matches['date'] !== $date) {
                continue;
            }

            $key = trim($matches['admin']) . '|' . trim($matches['id']) . '|' . trim($matches['username']);

            if (isset($entries[$key])) {
                continue;
            }

            $entries[$key] = [
                'date' => $matches['date'],
                'name' => trim($matches['name']),
                'id_pelanggan' => trim($matches['id']),
                'username' => trim($matches['username']),
                'admin' => trim($matches['admin']),
            ];
        }

        return $entries;
    }

    /**
     * Cocokkan entri log ke data Customer di database.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: array}
     */
    private function resolveCustomers(array $entries): array
    {
        $adminCache = [];
        $resolved = [];
        $missing = [];

        foreach ($entries as $entry) {
            $adminName = $entry['admin'];

            if (!array_key_exists($adminName, $adminCache)) {
                $adminCache[$adminName] = User::where('name', $adminName)->first();
            }

            $admin = $adminCache[$adminName];

            $query = Customer::query()
                ->where('id_pelanggan', $entry['id_pelanggan'])
                ->where('username', $entry['username']);

            if ($admin) {
                $query->where('user_id', $admin->id);
            }

            $customer = $query->first();

            if (!$customer) {
                // Fallback: cocokkan berdasarkan ID pelanggan saja (username di log bisa berbeda)
                $fallback = Customer::query()->where('id_pelanggan', $entry['id_pelanggan']);
                if ($admin) {
                    $fallback->where('user_id', $admin->id);
                }
                $customer = $fallback->first();

                if ($customer) {
                    $this->warn("Username beda untuk {$entry['id_pelanggan']} (log: {$entry['username']}, DB: {$customer->username}); memakai data DB.");
                }
            }

            if (!$customer) {
                $missing[] = $entry;
                continue;
            }

            $resolved[$customer->id] = $customer;
        }

        return [collect(array_values($resolved)), $missing];
    }

    /**
     * Sinkronkan satu pelanggan ke Mikrotik agar kembali aktif.
     * Mengikuti logika RemoveIsolirJob / ProvisionCustomerJob::applyActivation().
     */
    private function syncToMikrotik(MikrotikService $mikrotik, Customer $customer): string
    {
        $actions = [];

        if ($customer->service_type === 'pppoe' && $customer->username) {
            $mikrotik->enablePppSecret($customer->username);
            $actions[] = "enablePppSecret({$customer->username})";

            if ($customer->ip_address) {
                $mikrotik->removeFromAddressList($customer->ip_address, 'ISOLIR');
                $actions[] = "removeFromAddressList({$customer->ip_address}, ISOLIR)";
            }
        } elseif ($customer->service_type === 'static') {
            if ($customer->ip_address) {
                $mikrotik->removeFromAddressList($customer->ip_address, 'ISOLIR');
                $actions[] = "removeFromAddressList({$customer->ip_address}, ISOLIR)";
            }

            if ($customer->mac_address) {
                $mikrotik->setDhcpLeaseStateByMac($customer->mac_address, false);
                $actions[] = "enableDhcpLease({$customer->mac_address})";
            }
        } elseif ($customer->service_type === 'hotspot' && $customer->username) {
            $mikrotik->enableHotspotUser($customer->username);
            $actions[] = "enableHotspotUser({$customer->username})";
        } else {
            $actions[] = 'SKIPPED (data service_type/username tidak lengkap)';
        }

        return empty($actions) ? 'OK' : implode(', ', $actions);
    }
}
