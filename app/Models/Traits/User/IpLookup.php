<?php

namespace App\Models\Traits\User;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

trait IpLookup
{
    protected static function getCountryFromIp(string $ip): string
    {
        if (empty($ip) || (filter_var($ip, FILTER_VALIDATE_IP) && ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            return 'Unidentified IP';
        }

        return Cache::remember("country_{$ip}", now()->addMinutes(10), function () use ($ip) {
            try {
                $response = Http::timeout(5)
                    ->connectTimeout(2)
                    ->retry(2, 100)
                    ->get("http://ip-api.com/json/{$ip}");

                if ($response->successful() && $response->json('status') === 'success') {
                    return $response->json('country') ?? '🌎';
                }

                return 'Unidentified IP';

            } catch (Throwable $e) {
                return 'Unidentified IP';
            }
        });
    }

    public function getUserCountryAttribute(): string
    {
        return static::getCountryFromIp($this->ip ?? '');
    }
}
