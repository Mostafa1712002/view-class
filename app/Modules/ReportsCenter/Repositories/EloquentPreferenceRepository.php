<?php

namespace App\Modules\ReportsCenter\Repositories;

use App\Modules\ReportsCenter\Repositories\Contracts\PreferenceRepository;
use Illuminate\Support\Facades\DB;

final class EloquentPreferenceRepository implements PreferenceRepository
{
    public function get(int $userId, string $key): mixed
    {
        $json = DB::table('user_preferences')->where('user_id', $userId)->where('key', $key)->value('value');

        return $json === null ? null : json_decode($json, flags: JSON_THROW_ON_ERROR);
    }

    public function put(int $userId, string $key, string $json): void
    {
        $now = now();
        DB::table('user_preferences')->upsert([
            'user_id' => $userId,
            'key' => $key,
            'value' => $json,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['user_id', 'key'], ['value', 'updated_at']);
    }
}
