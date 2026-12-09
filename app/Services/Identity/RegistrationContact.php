<?php

namespace App\Services\Identity;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Contact comparison only. Never rewrites an existing account's identifiers. */
final class RegistrationContact
{
    public static function compactPhone(string $value): string
    {
        return preg_replace('/[\s().-]+/u', '', trim($value)) ?? trim($value);
    }

    public static function phoneAliases(string $value): array
    {
        $raw = trim($value);
        $compact = self::compactPhone($raw);
        // India-local formats only. Keep explicitly foreign country codes distinct.
        if (preg_match('/^(?:\+91|0091|91|0)?([0-9]{10})$/D', $compact, $m)) {
            $n = $m[1];
            return ['+91'.$n, $n, '91'.$n, '0'.$n, '0091'.$n];
        }
        if (preg_match('/^\+[0-9]{7,15}$/D', $compact)) {
            return [$compact];
        }
        return [$raw];
    }

    public static function phoneKey(string $value): string
    {
        return self::phoneAliases($value)[0];
    }

    public static function emailKey(string $value): string
    {
        return strtolower(trim($value));
    }

    // The existing trusted snapshot importer used this older algorithm. Do not
    // invalidate already-approved historical identities by changing their HMAC.
    public static function legacyPhoneKey(string $value): string
    {
        $value = trim($value);
        return preg_match('/^(?:\+91|91)?([6-9][0-9]{9})$/D', $value, $m)
            ? '+91'.$m[1] : $value;
    }

    public static function query(string $field, string $value): Builder
    {
        if ($field === 'phone') {
            $aliases = self::phoneAliases($value);
            return User::query()->where(function (Builder $q) use ($aliases, $value) {
                $q->whereIn(DB::raw('TRIM(phone)'), $aliases)
                  ->orWhereIn(DB::raw("REGEXP_REPLACE(phone, '[[:space:]().-]', '')"), $aliases)
                  ->orWhere('phone', trim($value));
            });
        }
        if ($field === 'email') {
            return User::query()->whereRaw("LOWER(REGEXP_REPLACE(email, '^[[:space:]]+|[[:space:]]+$', '')) = ?", [self::emailKey($value)]);
        }
        if ($field === 'temp_token') {
            return User::query()->whereRaw('BINARY temp_token = ?', [$value]);
        }
        throw new \InvalidArgumentException('Unsupported registration identifier.');
    }
}
