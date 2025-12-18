<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Pool;

class CheckoutControllerr extends Controller
{
    public function checkoutRoom(string $roomLabel, ?string $token, ?string $siteId): array
    {
        $url = "https://www.samsunglynk.com/api/v1/pms/checkout?siteId={$siteId}";
        try {
            preg_match('/\d+/', $roomLabel, $m);
            $roomNo = $m[0] ?? $roomLabel;
            $checkininfo = json_encode(['roomNo' => (string)$roomNo]);

            // Log::info('Samsung Checkout Request', [
            //     'target_url' => $url,
            //     'method' => 'DELETE',
            //     'token_present' => !empty($token),
            //     'roomnumber' => $roomLabel,
            //     'payload_body' => 'Empty (DELETE request)', 
            // ]);

            $res = Http::withToken($token)
                ->withHeaders([
                    'roomnumber' => $roomLabel,
                    'checkininfo' => $checkininfo,
                    'Content-Type' => 'application/json',
                ])
                ->timeout(15)
                ->delete($url);

            $status = $res->status();
            $body = (string)$res->body();
            $contentType = strtolower($res->header('Content-Type', ''));

            // Log::info('Samsung Checkout Response Received', [
            //     'roomnumber' => $roomLabel,
            //     'status' => $status,
            //     'content_type' => $contentType,
            //     'body_preview' => substr($body, 0, 500), 
            // ]);

            if (str_contains($contentType, 'xml')) {
                if (preg_match('/<statuscode>\s*0\s*<\/statuscode>/', $body)) {
                    return ['ok' => true, 'resp' => $body];
                }
                return ['ok' => false, 'resp' => $body];
            }

            if (str_contains($contentType, 'json')) {
                $j = $res->json();
                if ((isset($j['status']) && in_array(strtolower($j['status']), ['ok','success'])) || (isset($j['code']) && intval($j['code']) === 0)) {
                    return ['ok' => true, 'resp' => $body];
                }
                return ['ok' => false, 'resp' => $body];
            }

            if ($res->successful()) {
                return ['ok' => true, 'resp' => $body];
            }
            return ['ok' => false, 'resp' => $body];
        } catch (\Throwable $e) {
            Log::error('checkoutRoom exception', ['room' => $roomLabel, 'err' => $e->getMessage()]);
            return ['ok' => false, 'resp' => $e->getMessage()];
        }
    }
}
