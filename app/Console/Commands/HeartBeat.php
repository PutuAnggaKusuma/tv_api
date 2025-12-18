<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class HeartBeat extends Command
{

    protected $signature = 'tv:heartbeat';
    protected $description = 'Send heartbeat to Samsung TV API every two minutes';
    
    public function handle()
    {
        Log::info('tv:heartbeat started');

        $siteId = env('SITE_ID');
        $token = Cache::get('access_token');

        if (!$token) {
            Log::warning('tv:heartbeat no access_token in cache, attempting refresh');
            $this->call('tv:refreshtoken'); 
            $token = Cache::get('access_token');

            if (!$token) {
                Log::error('tv:heartbeat refresh token failed; aborting heartbeat');
                $this->error('Refresh token failed. Aborting.');
                return Command::FAILURE;
            }

            Log::info('tv:heartbeat token refreshed from tv:refreshtoken');
        } else {
            Log::info('tv:heartbeat token found in cache');
        }

        try {
            Log::info('tv:heartbeat sending request', ['siteId' => $siteId]);
            $response = Http::withToken($token)->post('https://www.samsunglynk.com/api/v1/pms/heartbeat', [
                'siteId' => $siteId,
            ]);
        } catch (\Throwable $e) {
            Log::error('tv:heartbeat http exception', ['message' => $e->getMessage()]);
            $this->error('Heartbeat request exception. See laravel.log');
            return Command::FAILURE;
        }

        Log::info('tv:heartbeat response', ['status' => $response->status(), 'body_preview' => substr($response->body(), 0, 1000)]);

        if ($response->successful()) {
            $this->info('HTTP ' . $response->status() . ' - ' . $response->body());
            Log::info('tv:heartbeat successful', ['status' => $response->status()]);
        } else {
            $this->error('Heartbeat failed: HTTP ' . $response->status());
            Log::warning('tv:heartbeat failed', ['status' => $response->status(), 'body' => $response->body()]);
        }

        return Command::SUCCESS;
    }
}
