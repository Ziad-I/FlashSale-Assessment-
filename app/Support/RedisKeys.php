<?php


namespace App\Support;


class RedisKeys
{
    public static function productAvailable(int $productId): string
    {
        return "product:{$productId}:available";
    }


    public static function holdKey(string $holdId): string
    {
        return "hold:{$holdId}";
    }


    public static function holdsExpiry(): string
    {
        return "holds:expiry";
    }


    public static function holdLock(string $holdId): string
    {
        return "hold:{$holdId}:lock";
    }
}
