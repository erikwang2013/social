<?php
// Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
namespace app\ws;

/**
 * Redis 短连接封装（对照 JwtHelper 的裸 \Redis 惯例）。
 * ponytail: 每次调用新建连接，Redis 故障时静默返回 null —— 网关降级为本机直推，不因 Redis 挂掉而断线。
 */
final class WsRedis
{
    public static function call(callable $fn)
    {
        try {
            return $fn(self::conn());
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 原子弹出列表前 $limit 条（Lua LRANGE+LTRIM，多消费者/多节点下不重复不丢帧） */
    public static function popList(string $key, int $limit): array
    {
        return self::call(function ($r) use ($key, $limit) {
            $script = "local items = redis.call('LRANGE', KEYS[1], 0, tonumber(ARGV[1]) - 1)\n"
                . "if #items > 0 then redis.call('LTRIM', KEYS[1], #items, -1) end\n"
                . "return items";
            $res = $r->eval($script, [$key, $limit], 1);
            return is_array($res) ? $res : [];
        }) ?? [];
    }

    /** 原子取出整个列表并删除（冲刷离线队列，防两节点并发重复投递） */
    public static function takeList(string $key): array
    {
        return self::call(function ($r) use ($key) {
            $script = "local items = redis.call('LRANGE', KEYS[1], 0, -1)\n"
                . "if #items > 0 then redis.call('DEL', KEYS[1]) end\n"
                . "return items";
            $res = $r->eval($script, [$key], 1);
            return is_array($res) ? $res : [];
        }) ?? [];
    }

    /** 临时队列入队：裁剪 cap 条 + ttl 秒过期，防消费方离线时无限堆积 */
    public static function pushCapped(string $key, string $value, int $cap, int $ttl): void
    {
        self::call(function ($r) use ($key, $value, $cap, $ttl) {
            $r->rPush($key, $value);
            $r->lTrim($key, -$cap, -1);
            $r->expire($key, $ttl);
            return true;
        });
    }

    private static function conn(): \Redis
    {
        $redis = new \Redis();
        $redis->connect(env('REDIS_HOST', '127.0.0.1'), (int) env('REDIS_PORT', 6379), 1.0);
        return $redis;
    }
}
