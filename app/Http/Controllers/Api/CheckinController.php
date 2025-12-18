<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Pool;
use App\Http\Controllers\Api\CheckoutControllerr;

class CheckinController extends Controller
{
    /**
     * Menerima payload, normalisasi, buat items, filter terhadap cache,
     * kirim checkin batch ke Samsung dan lakukan reconcile (checkout jika tamu pindah).
     */
    public function receiveAndSend(Request $request)
    {
        $payload = $request->all();
        Log::info('receiveAndSend called', [
            'ip' => $request->ip(),
            'payload_sample' => is_array($payload) ? array_slice($payload, 0, 5) : $payload,
            'payload_count' => is_array($payload) ? count($payload) : null,
            'time' => now()->toDateTimeString(),
        ]);

        $siteId = env('SITE_ID');

        $records = $this->normalizePayload($request);
        $records = $this->generateUidForRecords($records);

        $token = $this->ensureToken();
        if (!$token) {
            return response()->json(['status' => 'error', 'message' => 'No token'], 500);
        }

        $items = $this->buildItemsFromRecords($records);

        $guestLatest = [];
        foreach ($items as $it) {
            $gid = (string)($it['id'] ?? $it['uid'] ?? '');
            if ($gid === '') continue;
            if (! isset($guestLatest[$gid]) || intval($it['ts']) > intval($guestLatest[$gid]['ts'])) {
                $guestLatest[$gid] = [
                    'room' => $it['roomnumber'],
                    'guest' => $it['guestname'],
                    'ts' => intval($it['ts']),
                    'gid' => $gid,
                ];
            }
        }

        $cacheKey = 'checkin_sent_map';
        $sentMap = Cache::get($cacheKey, []);
        $moveMap = Cache::get('checkin_move_map', []);
        Log::info('Cache (room=>guest+ts) before filtering', [
            'cache_key' => $cacheKey,
            'count' => count($sentMap),
            'sample' => array_slice($sentMap, 0, 20),
        ]);

        $toSendItems = array_values(array_filter($items, function($it) use ($sentMap, $moveMap) {
            $room = $it['roomnumber'];
            $guest = $it['guestname'];
            $ts = intval($it['ts'] ?? 0);
            $id  = isset($it['id']) ? (string)$it['id'] : null;

            if (isset($sentMap[$room]) && !empty($sentMap[$room]['checked_out'])) {
                $checkoutTs = intval($sentMap[$room]['checkout_ts'] ?? 0);
                if ($ts <= $checkoutTs) {
                    return false;
                }
            }

            if (! isset($sentMap[$room])) {
                return true;
            }

            if ($id !== null) {
                preg_match('/\d+/', $room, $mRoom);
                $baseRoom = $mRoom[0] ?? null;
                foreach ($sentMap as $rName => $meta) {
                    if (isset($meta['id']) && (string)$meta['id'] === $id && ($meta['guest'] ?? null) === $guest && $rName !== $room) {
                        preg_match('/\d+/', $rName, $mRName);
                        $baseRName = $mRName[0] ?? null;
                        if ($baseRoom !== null && $baseRName !== null && $baseRoom === $baseRName) {
                            // same base room (variant), not a move, continue to normal logic
                        } else {
                            return true; // actual move to different base room
                        }
                    }
                }
            }

            $stored = $sentMap[$room];
            $storedGuest = $stored['guest'] ?? null;
            $storedTs = intval($stored['ts'] ?? 0);

            if ($storedGuest === $guest) {
                // allow a reverse-move back to a previous room if move history says so
                if ($id !== null && isset($moveMap[$id]) && is_array($moveMap[$id])) {
                    preg_match('/\d+/', $room, $mIn);
                    $incomingBase = $mIn[0] ?? null;
                    $last = $moveMap[$id];
                    if (! empty($incomingBase) && isset($last['from'], $last['to']) && $last['from'] === $incomingBase && $last['to'] !== $incomingBase) {
                        // this is a reverse move back to original room within the tracked window
                        return true;
                    }
                }
                return false;
            }

            return $ts > $storedTs;
        }));

        Log::info('After room+guest+ts filtering - items to actually send', [
            'total_items' => count($items),
            'to_send_count' => count($toSendItems),
        ]);

        if (count($toSendItems) === 0) {
            Log::info('No new items to send. Exiting.');
            return response()->json(['sent' => 0, 'message' => 'No new items'], 200);
        }

        Log::info('Items built for sending', [
            'items_count' => count($toSendItems),
            'items_preview' => array_slice($toSendItems, 0, 10),
        ]);

        $url = "https://www.samsunglynk.com/api/v1/pms/checkin?siteId={$siteId}";

        $sendResult = $this->sendItems($toSendItems, $token, $url, $sentMap);

        $newCache = $sendResult['new_cache'] ?? $sentMap;
        Cache::put($cacheKey, $newCache, now()->addDays(7));
        Log::info('Cache updated after sending', [
            'cache_key' => $cacheKey,
            'new_count' => count($newCache),
            'new_sample' => array_slice($newCache, 0, 20),
        ]);

        $checkoutController = app(CheckoutControllerr::class);
        foreach ($guestLatest as $gid => $g) {
            // collect all rooms in cache that belong to this guest (could be variants)
            $matchingRooms = [];
            foreach ($newCache as $rName => $meta) {
                if (isset($meta['id']) && (string)$meta['id'] === (string)$gid && (isset($meta['guest']) && $meta['guest'] === $g['guest'])) {
                    $matchingRooms[] = [$rName, $meta];
                }
            }
            if (empty($matchingRooms)) continue;

            $newRoom = $g['room'];
            preg_match('/\d+/', (string)$newRoom, $mNew);
            $baseNew = $mNew[0] ?? null;

            // determine distinct old bases that differ from new base
            $oldBases = [];
            foreach ($matchingRooms as [$rName, $meta]) {
                preg_match('/\d+/', (string)$rName, $mOld);
                $baseOld = $mOld[0] ?? null;
                if ($baseOld === null) continue;
                if ($baseNew !== null && $baseOld === $baseNew) {
                    // same base (variants) -> no move
                    continue;
                }
                $oldBases[$baseOld] = true;
            }

            if (empty($oldBases)) continue;

            foreach (array_keys($oldBases) as $baseOld) {
                // check timestamp guard using one of the variants meta
                $sampleRoom = $matchingRooms[0][0] ?? null;
                $oldMetaSample = null;
                foreach ($matchingRooms as [$rName, $meta]) {
                    preg_match('/\d+/', (string)$rName, $mR);
                    $b = $mR[0] ?? null;
                    if ($b === $baseOld) { $oldMetaSample = $meta; break; }
                }
                $incomingTs = intval($g['ts'] ?? 0);
                $oldTs = intval($oldMetaSample['ts'] ?? 0);
                if ($incomingTs < $oldTs) continue;

                // perform checkout for all variants of the old base
                $variants = $this->roomVariantsForNumber($baseOld);
                $anySuccess = false;
                foreach ($variants as $variantRoom) {
                    $stored = $newCache[$variantRoom] ?? null;
                    if (! empty($stored['checked_out'])) continue; // already tombstoned

                    Log::info('Detected guest moved - will checkout old room variant', ['gid' => $gid, 'from_variant' => $variantRoom, 'to' => $newRoom]);
                    $chk = $checkoutController->checkoutRoom($variantRoom, $token, $siteId);
                    if ($chk['ok']) {
                        $anySuccess = true;
                        $checkoutTs = time();
                        $newCache[$variantRoom] = [
                            'checked_out' => true,
                            'checkout_ts' => $checkoutTs,
                        ];
                        Log::info('Old room variant tombstone set after successful checkout', ['room' => $variantRoom, 'gid' => $gid, 'checkout_ts' => $checkoutTs]);
                    } else {
                        Log::warning('Checkout failed for variant during reconcile', ['room' => $variantRoom, 'gid' => $gid, 'resp' => $chk['resp'] ?? null]);
                    }
                }

                if ($anySuccess) {
                    // record move history so reverse-move is allowed within window
                    $moveMap[$gid] = [
                        'from' => $baseOld,
                        'to' => $baseNew,
                        'ts' => time(),
                    ];
                    Cache::put('checkin_move_map', $moveMap, now()->addHours(4));
                    // persist newCache after processing this base
                    Cache::put($cacheKey, $newCache, now()->addDays(7));
                }
            }
        }

        return response()->json([
            'status' => empty($sendResult['failures']) ? 'ok' : 'partial',
            'sent' => $sendResult['sent_count'],
            'failed_count' => count($sendResult['failures']),
            'failures' => $sendResult['failures'],
        ], empty($sendResult['failures']) ? 200 : 207);
    }

    /**
     * Normalisasi payload menjadi koleksi record (terima array atau {data:[]})
     */
    private function normalizePayload(Request $request): Collection
    {
        $payload = $request->all();
        $rows = isset($payload[0]) ? $payload : ($payload['data'] ?? []);

        $out = [];
        $seq = 0;
        foreach ($rows as $r) {
            $seq++;
            $rec = [];
            // copy relevant fields with sane keys
            $rec['id'] = isset($r['id']) ? trim((string)$r['id']) : (isset($r['regno']) ? trim((string)$r['regno']) : null);
            $rec['room_number'] = trim((string)($r['room_number'] ?? $r['roomno'] ?? $r['room_no'] ?? ''));
            $rec['guest_name'] = isset($r['guest_name']) ? trim((string)$r['guest_name']) : (isset($r['guestname']) ? trim((string)$r['guestname']) : '');
            $rec['gih_status'] = isset($r['gih_status']) ? trim((string)$r['gih_status']) : (isset($r['gihstatus']) ? trim((string)$r['gihstatus']) : null);
            // try to find a created/arrival timestamp even if the exported key has
            // small variations or trailing spaces (e.g. "created_at ").
            $createdVal = null;
            foreach ($r as $k => $v) {
                $lk = strtolower(trim($k));
                if (str_contains($lk, 'created') || str_contains($lk, 'arrival')) {
                    $createdVal = $v;
                    break;
                }
            }
            $rec['created_at'] = $createdVal;

            // metadata
            $rec['__payload_seq'] = $seq;
            $rec['__received_ts'] = time();

            // basic validation: require gih_status == 'I'
            if ($rec['gih_status'] !== null && strtoupper($rec['gih_status']) !== 'I') {
                Log::info('normalizePayload skipping non-inhouse record', ['seq' => $seq, 'gih_status' => $rec['gih_status']]);
                continue;
            }

            // required fields: room_number and guest_name (id optional but preferred)
            if ($rec['room_number'] === '' || $rec['guest_name'] === '') {
                Log::warning('normalizePayload skipping record missing room or guest', ['seq' => $seq, 'id' => $rec['id'], 'room' => $rec['room_number']]);
                continue;
            }

            // parse created_at to timestamp if present — be robust to ISO formats
            $ts = null;
            if (! empty($rec['created_at'])) {
                $createdRaw = trim((string)$rec['created_at']);
                try {
                    $tz = config('app.timezone') ?: 'UTC';
                    $dt = new \DateTimeImmutable($createdRaw, new \DateTimeZone($tz));
                    $ts = $dt->getTimestamp();
                } catch (\Throwable $e) {
                    $parsed = strtotime($createdRaw);
                    if ($parsed !== false) $ts = $parsed;
                }
            }
            $rec['__parsed_ts'] = $ts; // may be null

            $out[] = $rec;
        }

        // dedupe by id (regno) if present, keep the one with largest parsed_ts or last seen
        $byId = [];
        $result = [];
        foreach ($out as $r) {
            $id = $r['id'] ?? null;
            if ($id) {
                if (! isset($byId[$id])) {
                    $byId[$id] = $r;
                } else {
                    $existing = $byId[$id];
                    $eTs = intval($existing['__parsed_ts'] ?? 0);
                    $nTs = intval($r['__parsed_ts'] ?? 0);
                    if ($nTs >= $eTs) {
                        $byId[$id] = $r;
                    }
                }
            } else {
                $result[] = $r;
            }
        }
        // merge deduped ids
        foreach ($byId as $r) $result[] = $r;

        return collect($result);
    }

    /**
     * Pastikan setiap record memiliki __uid (prioritas id -> room_number -> hash)
     */
    private function generateUidForRecords(Collection $records): Collection
    {
        return $records->map(function ($r) {
            $idField = $r['id'] ?? null;
            $room = $r['room_number'] ?? $r['roomno'] ?? $r['room_no'] ?? null;
            if (! empty($idField)) {
                $uid = (string) $idField;
            } elseif (! empty($room)) {
                $uid = (string) $room . '_' . ($r['__payload_seq'] ?? uniqid());
            } else {
                $uid = md5(json_encode([
                    $r['room_number'] ?? null,
                    $r['guest_name'] ?? null,
                    $r['created_at'] ?? null,
                ]));
            }
            $r['__uid'] = $uid;
            return $r;
        });
    }

    /**
     * Ambil atau refresh access token (cache -> oauth -> artisan fallback)
     */
    private function ensureToken(): ?string
    {
        $token = Cache::get('access_token');
        if ($token) {
            return $token;
        }

        try {
            $resp = Http::post('https://www.samsunglynk.com/lynkcloud/account/oauth/token', [
                'username' => env('TV_USERNAME'),
                'password' => env('TV_PASSWORD'),
            ]);

            if ($resp->successful()) {
                $token = $resp->json('access_token') ?? null;
                if ($token) {
                    Cache::put('access_token', $token, now()->addMinutes(35));
                    Log::info('Access token obtained from oauth endpoint and cached.');
                    return $token;
                }

                Log::warning('Token response OK but access_token missing', ['body' => $resp->body()]);
            } else {
                Log::warning('Token request failed', ['status' => $resp->status(), 'body' => $resp->body()]);
            }
        } catch (\Throwable $e) {
            Log::error('Exception when requesting token directly', ['message' => $e->getMessage()]);
        }

        try {
            Artisan::call('tv:refreshtoken');
            $token = Cache::get('access_token');
            if ($token) {
                Log::info('Access token obtained via artisan tv:refreshtoken and cached.');
                return $token;
            }
            Log::warning('tv:refreshtoken executed but token still missing from cache.');
        } catch (\Throwable $e) {
            Log::error('Exception when calling artisan tv:refreshtoken', ['message' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Buat daftar item (room variants) dari records, sertakan id, guestname dan ts
     */
    private function buildItemsFromRecords(Collection $toSend): array
    {
        $items = [];

        $makeRoom = function ($number, $suffix = null) {
            $base = 'ROOM ' . trim((string)$number);
            return $suffix ? ($base . ' ' . $suffix) : $base;
        };

        foreach ($toSend as $rIndex => $r) {
            $rawRoom = $r['room_number'] ?? $r['roomno'] ?? $r['room_no'] ?? '';
            preg_match('/\d+/', (string)$rawRoom, $m);
            $num = $m[0] ?? trim((string)$rawRoom);
    
            $guestNameRaw = $r['guest_name'] ?? $r['guestname'] ?? '';
            $idForGuest = $r['id'] ?? $r['__uid'];
            $guestnameFormatted = trim(preg_replace('/\\s+/', ' ', $guestNameRaw)) . ':' . $idForGuest;

            $tableId = $r['id'] ?? null;

            // prefer parsed ts from normalize; fallback to server received or now
            $rawTs = $r['__parsed_ts'] ?? null;
            $ts = $rawTs ? intval($rawTs) : (intval($r['__received_ts'] ?? 0) ?: time());

            $variants = [];

            if (in_array($num, ['5101','5102','5103'])) {
                $variants[] = $makeRoom($num, 'BED ROOM');
                $variants[] = $makeRoom($num, 'LIVING ROOM');
            } elseif ($num === '4101') {
                $variants[] = $makeRoom($num, 'BED ROOM');
                $variants[] = $makeRoom($num, 'KIDS');
            } elseif ($num === '4105') {
                $variants[] = $makeRoom($num, 'KIDS');
                $variants[] = $makeRoom($num, 'MAIN');
            } elseif ($num === '4014') {
                $variants[] = $makeRoom($num, 'KIDS');
            } else {
                $variants[] = $makeRoom($num);
            }

            foreach ($variants as $roomLabel) {
                $item = [
                    'uid' => $r['__uid'],
                    'id' => $tableId,
                    'roomnumber' => $roomLabel,
                    'guestname' => $guestnameFormatted,
                    'ts' => $ts,
                    '__payload_seq' => $r['__payload_seq'] ?? null,
                    '__received_ts' => $r['__received_ts'] ?? time(),
                ];
                // structured per-item log for easier inspection
                Log::info('item_built', [
                    'uid' => $item['uid'],
                    'id' => $item['id'],
                    'room' => $item['roomnumber'],
                    'guest' => $item['guestname'],
                    'ts' => $item['ts'],
                    'payload_seq' => $item['__payload_seq'],
                    'received_ts' => $item['__received_ts'],
                ]);

                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Kirim items secara paralel, proses respons dan update cache untuk setiap sukses
     */
    private function sendItems(array $items, string $token, string $url, array $startingCache): array
    {
        $cacheKey = 'checkin_sent_map';
        $sentMap = $startingCache;
        $sentCount = 0;
        $failures = [];

        Log::info('sendItems target URL', ['url' => $url, 'items_total' => count($items)]);

        $toSend = array_values(array_filter($items, function ($it) use ($sentMap) {
            $room = $it['roomnumber'];
            $guest = $it['guestname'];
            $ts = intval($it['ts'] ?? 0);
            $id  = isset($it['id']) ? (string)$it['id'] : null;

            if (isset($sentMap[$room]) && !empty($sentMap[$room]['checked_out'])) {
                $checkoutTs = intval($sentMap[$room]['checkout_ts'] ?? 0);
                if ($ts <= $checkoutTs) {
                    return false;
                }
            }

            if (! isset($sentMap[$room])) {
                return true;
            }

            if ($id !== null) {
                preg_match('/\d+/', $room, $mRoom);
                $baseRoom = $mRoom[0] ?? null;
                foreach ($sentMap as $rName => $meta) {
                    if (isset($meta['id']) && (string)$meta['id'] === $id && ($meta['guest'] ?? null) === $guest && $rName !== $room) {
                        preg_match('/\d+/', $rName, $mRName);
                        $baseRName = $mRName[0] ?? null;
                        if ($baseRoom !== null && $baseRName !== null && $baseRoom === $baseRName) {
                            // same base room (variant), not a move, continue to normal logic
                        } else {
                            return true; // actual move to different base room
                        }
                    }
                }
            }

            $stored = $sentMap[$room];
            $storedGuest = $stored['guest'] ?? null;
            $storedTs = intval($stored['ts'] ?? 0);

            if ($storedGuest === $guest) {
                return false;
            }

            return $ts > $storedTs;
        }));

        Log::info('sendItems after cache filter', ['to_send_count' => count($toSend)]);

        if (count($toSend) === 0) {
            return [
                'sent_count' => 0,
                'failures' => [],
                'new_cache' => $sentMap,
            ];
        }

        // Ensure that when a record has multiple room-variants (e.g. ROOM 4101 BED ROOM & KIDS)
        // we attempt to send all variants in the same run. Build a uid->items map and
        // expand the toSend list to include other variants for the same numeric base.
        $itemsByUid = [];
        foreach ($items as $it) {
            $itemsByUid[$it['uid']][] = $it;
        }

        $expandedMap = [];
        foreach ($toSend as $it) {
            $key = $it['uid'].'|'.preg_replace('/\s+/', '_', $it['roomnumber']);
            $expandedMap[$key] = $it;
            // include other variants for same uid & base
            preg_match('/\d+/', (string)$it['roomnumber'], $m);
            $base = $m[0] ?? null;
            if ($base && isset($itemsByUid[$it['uid']])) {
                foreach ($itemsByUid[$it['uid']] as $cand) {
                    preg_match('/\d+/', (string)$cand['roomnumber'], $mc);
                    $cb = $mc[0] ?? null;
                    if ($cb === $base) {
                        $k2 = $cand['uid'].'|'.preg_replace('/\s+/', '_', $cand['roomnumber']);
                        if (! isset($expandedMap[$k2])) {
                            // only include if not tombstoned (checked_out) with newer ts
                            $stored = $sentMap[$cand['roomnumber']] ?? null;
                            $checkoutTs = intval($stored['checkout_ts'] ?? 0);
                            $candTs = intval($cand['ts'] ?? 0);
                            if (! (!empty($stored['checked_out']) && $candTs <= $checkoutTs)) {
                                $expandedMap[$k2] = $cand;
                            }
                        }
                    }
                }
            }
        }

        $toSend = array_values($expandedMap);

        $poolSize = 8;
        $chunks = array_chunk($toSend, $poolSize);

        foreach ($chunks as $chunkIndex => $chunk) {
            $map = [];
            foreach ($chunk as $it) {
                $reqKey = $it['uid'] . '|' . preg_replace('/\s+/', '_', $it['roomnumber']);
                $map[$reqKey] = $it;
                Log::info('Queueing for pool', ['req_key' => $reqKey, 'uid' => $it['uid'], 'room' => $it['roomnumber'], 'guest' => $it['guestname']]);
            }

            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $token, $url) {
                        $requests = [];
                        foreach ($chunk as $it) {
                            $reqKey = $it['uid'] . '|' . preg_replace('/\s+/', '_', $it['roomnumber']);
                            $requests[$reqKey] = $pool->as($reqKey)
                                ->withToken($token)
                                ->acceptJson()
                                ->withHeaders([
                                    'Content-Type' => 'application/json',
                                    'roomnumber' => $it['roomnumber'],
                                    'guestname' => $it['guestname'],
                                ])
                                ->timeout(20)
                                ->withOptions(['connect_timeout' => 5])
                                ->post($url, '{}');
                        }
                    return $requests;
                });
            } catch (\Throwable $e) {
                Log::error('Http::pool exception', ['exception' => $e->getMessage(), 'chunkIndex' => $chunkIndex]);
                foreach ($chunk as $it) {
                    $failures[] = ['uid' => $it['uid'], 'error' => 'pool_exception: '.$e->getMessage()];
                }
                usleep(200000);
                continue;
            }

            foreach ($responses as $uid => $res) {
                $it = $map[$uid] ?? null;
                if (! $it) {
                    continue;
                }

                $status = $res->status();
                $contentType = strtolower($res->header('Content-Type', ''));
                $body = (string) $res->body();
                $room = $it['roomnumber'];
                $guest = $it['guestname'];
                $ts = intval($it['ts'] ?? time());

                Log::info('Samsung response (pool)', [
                    'uid' => $uid,
                    'roomnumber' => $room,
                    'guestname' => $guest,
                    'status' => $status,
                    'content_type' => $contentType,
                    'body_preview' => substr($body, 0, 1000),
                ]);

                if (str_contains($contentType, 'text/html')) {
                    $bodyPreview = substr($body, 0, 500);
                    $failures[] = ['uid' => $uid, 'http' => $status, 'body' => 'html_response'];
                    Log::warning('send_failed', ['uid' => $uid, 'room' => $room, 'http' => $status, 'body_preview' => $bodyPreview]);
                    continue;
                }

                    if (str_contains($contentType, 'xml')) {
                    if (preg_match('/<statuscode>\s*0\s*<\/statuscode>/', $body)) {
                        $sentCount++;
                        $sentMap[$room] = [
                            'guest' => $guest,
                            'ts' => $ts,
                            'id' => $it['id'] ?? null,
                        ];
                        // also mark other variants of the same base room as sent
                        preg_match('/\d+/', (string)$room, $mroom);
                        $baseNum = $mroom[0] ?? null;
                        if ($baseNum) {
                            foreach ($this->roomVariantsForNumber($baseNum) as $variantRoom) {
                                $storedTs = intval($sentMap[$variantRoom]['ts'] ?? 0);
                                if ($storedTs < $ts) {
                                    $sentMap[$variantRoom] = [
                                        'guest' => $guest,
                                        'ts' => $ts,
                                        'id' => $it['id'] ?? null,
                                    ];
                                }
                            }
                        }
                        Log::info('sent_item', ['uid' => $uid, 'room' => $room, 'guest' => $guest, 'ts' => $ts, 'id' => $it['id'] ?? null]);
                    } else {
                        $bodyPreview = substr($body, 0, 500);
                        $failures[] = ['uid' => $uid, 'http' => $status, 'body' => $body];
                        Log::warning('send_failed', ['uid' => $uid, 'room' => $room, 'http' => $status, 'body_preview' => $bodyPreview]);
                    }
                    continue;
                }

                if (str_contains($contentType, 'json')) {
                    $json = $res->json();
                    $ok = false;
                    if (isset($json['status']) && in_array(strtolower((string)$json['status']), ['ok', 'success'], true)) {
                        $ok = true;
                    } elseif (isset($json['code']) && intval($json['code']) === 0) {
                        $ok = true;
                    }
                    if ($ok) {
                        $sentCount++;
                        $sentMap[$room] = [
                            'guest' => $guest,
                            'ts' => $ts,
                            'id' => $it['id'] ?? null,
                        ];
                        // also mark other variants of the same base room as sent
                        preg_match('/\d+/', (string)$room, $mroomJson);
                        $baseNumJson = $mroomJson[0] ?? null;
                        if ($baseNumJson) {
                            foreach ($this->roomVariantsForNumber($baseNumJson) as $variantRoomJson) {
                                $storedTs = intval($sentMap[$variantRoomJson]['ts'] ?? 0);
                                if ($storedTs < $ts) {
                                    $sentMap[$variantRoomJson] = [
                                        'guest' => $guest,
                                        'ts' => $ts,
                                        'id' => $it['id'] ?? null,
                                    ];
                                }
                            }
                        }
                        Log::info('sent_item', ['uid' => $uid, 'room' => $room, 'guest' => $guest, 'ts' => $ts, 'id' => $it['id'] ?? null]);
                    } else {
                        $bodyPreview = substr($body, 0, 500);
                        $failures[] = ['uid' => $uid, 'http' => $status, 'body' => $body];
                        Log::warning('send_failed', ['uid' => $uid, 'room' => $room, 'http' => $status, 'body_preview' => $bodyPreview]);
                    }
                    continue;
                }

                if ($res->successful()) {
                    $sentCount++;
                    $sentMap[$room] = [
                        'guest' => $guest,
                        'ts' => $ts,
                        'id' => $it['id'] ?? null,
                    ];
                    // also mark other variants for same base number
                    preg_match('/\d+/', (string)$room, $mroomSucc);
                    $baseNumSucc = $mroomSucc[0] ?? null;
                    if ($baseNumSucc) {
                        foreach ($this->roomVariantsForNumber($baseNumSucc) as $variantRoomSucc) {
                            $storedTs = intval($sentMap[$variantRoomSucc]['ts'] ?? 0);
                            if ($storedTs < $ts) {
                                $sentMap[$variantRoomSucc] = [
                                    'guest' => $guest,
                                    'ts' => $ts,
                                    'id' => $it['id'] ?? null,
                                ];
                            }
                        }
                    }
                    Log::info('sent_item', ['uid' => $uid, 'room' => $room, 'guest' => $guest, 'ts' => $ts, 'id' => $it['id'] ?? null]);
                } else {
                    $bodyPreview = substr($body, 0, 500);
                    $failures[] = ['uid' => $uid, 'http' => $status, 'body' => $body];
                    Log::warning('send_failed', ['uid' => $uid, 'room' => $room, 'http' => $status, 'body_preview' => $bodyPreview]);
                }
            }

            usleep(100000);
        }

        Cache::put($cacheKey, $sentMap, now()->addDays(7));
        Log::info('Cache updated after sendItems', ['cache_key' => $cacheKey, 'new_count' => count($sentMap)]);

        return [
            'sent_count' => $sentCount,
            'failures' => $failures,
            'new_cache' => $sentMap,
        ];
    }

    /**
     * Given a numeric room number return the expected room label variants.
     */
    private function roomVariantsForNumber(string $num): array
    {
        $make = function ($n, $suffix = null) {
            $base = 'ROOM ' . trim((string)$n);
            return $suffix ? ($base . ' ' . $suffix) : $base;
        };

        $variants = [];
        if (in_array($num, ['5101','5102','5103'])) {
            $variants[] = $make($num, 'BED ROOM');
            $variants[] = $make($num, 'LIVING ROOM');
        } elseif ($num === '4101') {
            $variants[] = $make($num, 'BED ROOM');
            $variants[] = $make($num, 'KIDS');
        } elseif ($num === '4105') {
            $variants[] = $make($num, 'KIDS');
            $variants[] = $make($num, 'MAIN');
        } elseif ($num === '4014') {
            $variants[] = $make($num, 'KIDS');
        } else {
            $variants[] = $make($num);
        }

        return $variants;
    }
}