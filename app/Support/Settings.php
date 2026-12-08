<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Read/write admin-configurable business policies.
 *
 *   Settings::get('booking.cancel_cutoff_hours')  // 2 (default) or DB override
 *
 * Only keys declared in config('uhc.settings') are allowed, so a typo fails loudly
 * instead of silently returning null.
 */
class Settings
{
    private const CACHE_KEY = 'uhc.settings.overrides';

    public static function get(string $key): mixed
    {
        $defaults = config('uhc.settings');

        if (! array_key_exists($key, $defaults)) {
            throw new InvalidArgumentException("Unknown setting [{$key}].");
        }

        return self::overrides()[$key] ?? $defaults[$key];
    }

    /** @return array<string, mixed> every known setting with its effective value */
    public static function all(): array
    {
        return array_merge(config('uhc.settings'), array_intersect_key(self::overrides(), config('uhc.settings')));
    }

    public static function set(string $key, mixed $value, ?int $updatedBy = null): void
    {
        if (! array_key_exists($key, config('uhc.settings'))) {
            throw new InvalidArgumentException("Unknown setting [{$key}].");
        }

        Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $updatedBy ?? auth()->id()]);
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<string, mixed> */
    private static function overrides(): array
    {
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn () => Setting::query()->pluck('value', 'key')->all(),
        );
    }
}
