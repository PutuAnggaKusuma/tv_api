<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RefreshToken extends Command
{
    protected $signature = 'tv:refreshtoken';
    protected $description = 'Refresh Samsung Auth Token';

    public function handle()
    {
        // ambil credential dari .env (Anda simpan di TV_USERNAME / TV_PASSWORD)
        $clientId = env('TV_USERNAME');
        $clientSecret = env('TV_PASSWORD');
        $tokenUrl = 'https://www.samsunglynk.com/lynkcloud/account/oauth/token';

        if (! $clientId || ! $clientSecret) {
            $this->error('TV_USERNAME atau TV_PASSWORD belum diset di .env');
            return Command::FAILURE;
        }

        // kirim request sesuai Swagger: Authorization: Basic + body grant_type=client_credentials (form)
        try {
            $response = Http::withBasicAuth($clientId, $clientSecret)
                ->asForm()
                ->post($tokenUrl, ['grant_type' => 'client_credentials']);
        } catch (\Throwable $e) {
            Log::error('Exception requesting token', ['msg' => $e->getMessage()]);
            $this->error('Exception saat request token. Cek laravel.log');
            return Command::FAILURE;
        }

        // log respons untuk diagnosa jika gagal
        Log::info('Token endpoint response', ['status' => $response->status(), 'body' => $response->body()]);

        $token = $response->json('access_token') ?? null;

        if ($token) {
            // simpan token ke cache (TTL disesuaikan)
            Cache::put('access_token', $token, now()->addMinutes(35));
            $this->info('Access token refreshed and cached.');
            Log::info('Access token cached successfully.');
            return Command::SUCCESS;
        }

        $this->error('Failed to refresh access token. HTTP ' . $response->status() . ' - ' . $response->body());
        return Command::FAILURE;
    }
}
